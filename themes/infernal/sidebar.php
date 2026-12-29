<section id="sidebar" class="col-3 right">
    <header>
        <h1 class="site-title"><a href="<?= BASE_URL ?>/"><?php echo $this->getParam('site_title'); ?></a></h1>
        <p class="site-tagline"><?php echo $this->getParam('site_subtitle'); ?></p>
    </header>
    <nav>
        <ul>
            <li><a href="<?= BASE_URL ?>/">home</a></li>
            <li><a href="<?= BASE_URL ?>/blog">blog</a></li>
            <li><a href="<?= BASE_URL ?>/fanzines">fanzines</a></li>
            <li><a href="<?= BASE_URL ?>/widmo">widmo</a></li>
            <li><a href="<?= BASE_URL ?>/oldies">oldies</a></li>
            <li><a href="<?= BASE_URL ?>/misc">misc.</a></li>
            <li><a href="<?= BASE_URL ?>/contact">contact</a></li>
        </ul>
    </nav>
</section>