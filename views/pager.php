<?php if ($listing['pages'] > 1): ?>
    <nav class="nxp-toolbar nxp-pager" aria-label="履歴のページ">
        <?php if ($listing['page'] > 1): ?><a href="<?= e($linkPage($listing['page'] - 1)) ?>">前へ</a><?php endif; ?>
        <span><?= (int)$listing['page'] ?> / <?= (int)$listing['pages'] ?></span>
        <?php if ($listing['page'] < $listing['pages']): ?><a href="<?= e($linkPage($listing['page'] + 1)) ?>">次へ</a><?php endif; ?>
    </nav>
<?php endif; ?>
