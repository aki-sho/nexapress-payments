<?php

use NexaPressPayments\Controller;
use NexaPressPayments\Gateways;
use NexaPressPayments\WalletPayments;

$paypalStatus = $dashboard['paypal_status'];
$paypalSaved = in_array($paypalStatus, ['connected', 'changed'], true);
$paypalReady = in_array($paypalStatus, ['connected', 'environment'], true);
$paypalDashboard = $testing ? 'https://developer.paypal.com/dashboard/applications/sandbox' :
    'https://developer.paypal.com/dashboard/applications/live';
?>
<section class="nxp-panel" aria-labelledby="nxp-paypal-title">
    <h2 id="nxp-paypal-title">PayPal の接続</h2>
    <p class="nxp-meta"><?= $testing ? 'テスト決済（Sandbox）' : '本番決済（Live）' ?></p>
    <?php if (($notice['area'] ?? '') === 'paypal'): ?>
        <?php require __DIR__ . '/notice.php'; ?>
    <?php endif; ?>
    <?php if ($paypalReady): ?>
        <p class="nxp-meta"><?= $paypalStatus === 'environment' ? 'サーバーの環境変数で接続を設定済みです。' :
            '接続確認済み。PayPalの決済通知先を登録しました。' ?></p>
    <?php elseif ($paypalStatus === 'changed'): ?>
        <p class="nxp-notice" role="status">公開サイトのURLが変わりました。下の「PayPalに接続して保存」で決済通知先を登録してください。</p>
    <?php elseif ($paypalStatus === 'unavailable'): ?>
        <p class="nxp-notice nxp-error" role="alert">保存済みの接続情報を読み込めません。PayPalのClient IDとSecretをもう一度入力してください。</p>
    <?php endif; ?>

    <?php if ($paypalStatus !== 'environment'): ?>
        <ol class="nxp-list nxp-setup">
            <li>
                <h3>PayPalでClient IDとSecretをコピーする</h3>
                <a class="nxp-button" href="<?= e($paypalDashboard) ?>" target="_blank" rel="noopener">PayPalの<?= $testing ? 'Sandbox' : 'Live' ?>を開く</a>
                <?php if ($testing): ?>
                    <p>PayPalで左の <strong>Sandbox</strong> を選び、<strong>REST API apps</strong> の一覧にある青い <strong>Default Application</strong> をクリックします。決済に使うアプリを作成済みの場合は、その名前をクリックします。</p>
                <?php else: ?>
                    <p>PayPalで左の <strong>Live</strong> を選び、<strong>REST API apps</strong> の一覧から決済に使うアプリ名をクリックします。</p>
                <?php endif; ?>
                <p>開いたアプリの <strong>Client ID</strong> と <strong>Secret</strong> を、それぞれ右のコピーアイコンでコピーします。</p>
            </li>
            <li>
                <h3>この画面に貼り付けて保存する</h3>
                <?php if (!$dashboard['paypal_secure']): ?>
                    <p class="nxp-notice">管理画面をHTTPSで開くと、接続情報を入力できます。</p>
                <?php elseif (!$dashboard['paypal_endpoint']): ?>
                    <p class="nxp-notice">先にこの画面上部の <a href="#nxp-site-url">「決済後に戻るサイトのURL」</a> に公開サイトのHTTPS URLを入力し、「保存」を押します。</p>
                <?php else: ?>
                    <form method="post" action="<?= $action('connect-paypal') ?>" id="nxp-paypal-connect" class="nxp-form">
                        <?= $csrf ?>
                        <input type="hidden" name="paypal_mode" value="<?= e($dashboard['mode']) ?>">
                        <div class="nxp-fields">
                            <label>PayPalのClient ID
                                <input type="text" name="paypal_client_id" maxlength="256" autocomplete="off" spellcheck="false"
                                    autocapitalize="off" <?= $paypalSaved ? 'placeholder="保存済み"' : 'required' ?>>
                            </label>
                            <label>PayPalのSecret
                                <input type="password" name="paypal_secret" maxlength="256" autocomplete="new-password"
                                    <?= $paypalSaved ? 'placeholder="保存済み"' : 'required' ?>>
                            </label>
                        </div>
                        <?php if ($paypalSaved): ?>
                            <p class="nxp-meta">保存済みの情報で再確認する場合は空欄のまま押します。Secretを更新する場合は、両方の欄を入力します。</p>
                        <?php endif; ?>
                        <div><button type="submit">PayPalに接続して保存</button></div>
                        <p class="nxp-meta">接続と、このサイトへの決済通知の登録を確認します。</p>
                    </form>
                <?php endif; ?>
            </li>
        </ol>
    <?php endif; ?>

    <?php if ($testing && $paypalReady): ?>
        <div class="nxp-entry">
            <h3>サンドボックスで購入を確認する</h3>
            <p><a href="<?= e(Controller::adminUrl('products')) ?>">商品・プラン</a>で公開した商品を、<a href="<?= e(url('payments/plans')) ?>">公開ページ</a>で会員として開き、「決済方法」でPayPalを選びます。</p>
            <p>PayPalの支払い画面には、PayPal Developer の <strong>Testing Tools → Sandbox Accounts</strong> にある <strong>Personal</strong> のテストアカウントでログインします。支払い後、CMSの <a href="<?= e(Controller::adminUrl('orders')) ?>">決済・返金</a> で「支払済み」を確認します。</p>
        </div>
    <?php endif; ?>

    <details>
        <summary>決済通知先とサーバー管理者向けの設定</summary>
        <div class="nxp-copy-row">
            <label for="nxp-paypal-webhook">PayPalのWebhook URL
                <input id="nxp-paypal-webhook" type="text" value="<?= e($webhook . '/paypal') ?>" readonly data-webhook-url>
            </label>
            <button type="button" data-copy-webhook="nxp-paypal-webhook">コピー</button>
        </div>
        <p id="nxp-paypal-webhook-feedback" class="nxp-meta" role="status"></p>
        <p>PayPal側で通知を確認するには、アプリ詳細の <strong><?= $testing ? 'Sandbox Webhooks' : 'Live Webhooks' ?></strong> を開きます。同じ通知先を手動で登録する場合は、次のイベントを選びます。</p>
        <ul class="nxp-list"><?php foreach (WalletPayments::PAYPAL_EVENTS as $event): ?><li><code><?= e($event) ?></code></li><?php endforeach; ?></ul>
        <p>サーバーの環境変数で管理する場合は、Client ID・Secretと同じアプリのWebhook IDを設定します。</p>
        <ul class="nxp-list"><?php foreach (Gateways::VARIABLES['paypal'] as $variable): ?><li><code><?= e($environment . $variable) ?></code></li><?php endforeach; ?></ul>
    </details>
</section>
