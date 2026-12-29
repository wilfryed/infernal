<?php $this->getTemplatePart('header'); ?>
<div class="row">
    <?php $this->getTemplatePart('sidebar'); ?>
    <div class="col-9">
        <h2><?= $title ?></h2>
        <div class="row">
        <?php foreach ($entries as $entry): ?>
            <article class="col-4">
                <a href="<?= $entry->getUrl() ?>">
                <img src="<?= $entry->getThumbnail() ?>">
                <h3><?= $entry->getTitle() ?></h3>
                </a>
            </article>
        <?php endforeach; ?>
        </div>
        <?php if ($pageCount > 1): ?>
        <nav class="row pagination">
            <?php if ($currentPage > 1): ?>
                <a href="?page=<?= $currentPage - 1 ?>" rel="prev">← Newer</a>
            <?php endif; ?>
            <span><?= $currentPage ?> / <?= $pageCount ?></span>
            <?php if ($currentPage < $pageCount): ?>
                <a href="?page=<?= $currentPage + 1 ?>" rel="next">Older →</a>
            <?php endif; ?>
        </nav>
        <?php endif; ?>
    </div>
</div>