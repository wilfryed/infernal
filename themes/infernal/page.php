<?php $this->getTemplatePart('header'); ?>
<h2><?= $page->getTitle() ?></h2>

<article>
    <?= $page->getContent() ?>
</article>