<?php if ($notice): ?>
    <p class="nxp-notice<?= $notice['error'] ? ' nxp-error' : '' ?>" role="<?= $notice['error'] ? 'alert' : 'status' ?>"><?= e($notice['message']) ?></p>
<?php endif; ?>
