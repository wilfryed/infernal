<?php

/**
 * Guards the online grimoire: HTTPS, password, session, and forged requests.
 */
class Warden
{
    private const SEALS = 'grimoire/seals';
    private const MAX_ATTEMPTS = 5;
    private const LOCK_TIME = 900;
    private const IDLE_TIME = 1800;
    private const MIN_LENGTH = 12;

    private string $hash;

    public function __construct(string $hash)
    {
        $this->hash = $hash;
    }

    /**
     * No password in the configuration: the online grimoire is disabled.
     */
    public function isEnabled(): bool
    {
        return $this->hash !== '';
    }

    /**
     * The configuration must hold a hash, never the password itself.
     */
    public function isHashValid(): bool
    {
        return !empty(password_get_info($this->hash)['algo']);
    }

    /**
     * HTTPS everywhere, except on the author's own computer.
     */
    public function isConnectionSafe(): bool
    {
        if (Gatekeeper::isSecure()) {
            return true;
        }

        $host = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '');

        return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
            && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            && !isset($_SERVER['HTTP_X_FORWARDED_FOR']);
    }

    public function startSession(): void
    {
        session_name('infernal_grimoire');
        session_start([
            'use_strict_mode' => true,
            'use_only_cookies' => true,
            'cookie_lifetime' => 0,
            'cookie_path' => BASE_URL . '/grimoire/',
            'cookie_secure' => Gatekeeper::isSecure(),
            'cookie_httponly' => true,
            'cookie_samesite' => 'Strict',
            'cache_limiter' => ''
        ]);

        $_SESSION['token'] ??= bin2hex(random_bytes(32));
    }

    public function isLoggedIn(): bool
    {
        // Tied to the hash: a new password closes every session
        if (
            !isset($_SESSION['seal'], $_SESSION['seen'])
            || !hash_equals($this->getSeal(), $_SESSION['seal'])
            || time() - $_SESSION['seen'] > self::IDLE_TIME
        ) {
            return false;
        }

        $_SESSION['seen'] = time();

        return true;
    }

    /**
     * Try to log in. Returns an error message, or null on success.
     */
    public function logIn(string $password): ?string
    {
        if (!is_dir(self::SEALS) && !@mkdir(self::SEALS, 0775)) {
            return 'The grimoire/ folder must be writable to log in.';
        }

        // Locked during the whole check: attempts cannot run in parallel
        $file = @fopen(self::SEALS . '/attempts.json', 'c+');

        if (!$file || !flock($file, LOCK_EX)) {
            return 'The grimoire/seals/ folder must be writable to log in.';
        }

        $now = time();
        $visitor = $this->getVisitor();

        $attempts = array_filter(
            json_decode((string) stream_get_contents($file), true) ?: [],
            fn($attempt) => $attempt['time'] > $now - self::LOCK_TIME
        );

        $count = $attempts[$visitor]['count'] ?? 0;

        if ($count >= self::MAX_ATTEMPTS) {
            fclose($file);
            return 'Too many attempts. Try again in 15 minutes.';
        }

        $success = password_verify($password, $this->hash);

        if ($success) {
            unset($attempts[$visitor]);
        } else {
            $attempts[$visitor] = ['count' => $count + 1, 'time' => $now];
        }

        $json = json_encode($attempts);

        // An attempt that cannot be counted must not be allowed
        $saved = ftruncate($file, 0) && rewind($file) && fwrite($file, $json) === strlen($json) && fflush($file);
        fclose($file);

        if (!$saved) {
            return 'The grimoire/seals/ folder must be writable to log in.';
        }

        if (!$success) {
            return 'Wrong password.';
        }

        session_regenerate_id(true);

        $_SESSION = [
            'token' => bin2hex(random_bytes(32)),
            'seal' => $this->getSeal(),
            'seen' => $now
        ];

        return null;
    }

    public function logOut(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['token'] = bin2hex(random_bytes(32));
    }

    public function getToken(): string
    {
        return $_SESSION['token'];
    }

    public function isTokenValid(mixed $token): bool
    {
        return is_string($token) && hash_equals($_SESSION['token'], $token);
    }

    /**
     * Hash a new password, or return null when it is too weak.
     */
    public static function hashPassword(string $password): ?string
    {
        // bcrypt ignores everything after 72 bytes, and rejects null bytes
        if (strlen($password) < self::MIN_LENGTH || strlen($password) > 72 || str_contains($password, "\0")) {
            return null;
        }

        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    private function getSeal(): string
    {
        return hash('sha256', 'grimoire' . $this->hash);
    }

    private function getVisitor(): string
    {
        $address = $_SERVER['REMOTE_ADDR'] ?? '';
        $binary = @inet_pton($address);

        // One IPv6 subscriber owns a whole /64 network
        if ($binary !== false && strlen($binary) === 16) {
            $address = bin2hex(substr($binary, 0, 8));
        }

        return hash('sha256', $address);
    }
}
