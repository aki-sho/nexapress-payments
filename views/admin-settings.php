<?php

use NexaPressPayments\Controller;
use NexaPressPayments\Gateways;
use NexaPressPayments\Stripe;

$settings = $dashboard['settings'];
$checks = $dashboard['stripe_checks'];
$testing = $dashboard['mode'] === 'test';
$keyPrefix = $testing ? 'sk_test_' : 'sk_live_';
$webhook = $settings['site_url'] === '' ? url('payments/webhook') : rtrim($settings['site_url'], '/') . '/payments/webhook';
$environment = 'NEXAPRESS_PAYMENTS_' . strtoupper($dashboard['mode']) . '_';
?>
<nav class="nxp-toolbar" aria-label="決済サービスの設定">
    <a href="#nxp-paypal-title">PayPal の接続</a>
    <a href="#nxp-paypay-title">PayPay の接続</a>
    <a href="#nxp-stripe-title">Stripe の接続</a>
</nav>
<form class="nxp-panel nxp-form" method="post" action="<?= $action('settings') ?>">
    <h2>接続とポイントの設定</h2><?= $csrf ?>
    <label>決済後に戻るサイトのURL
        <input id="nxp-site-url" type="url" name="site_url" maxlength="500" placeholder="https://example.com"
            data-site-path="<?= e(url('')) ?>" value="<?= e($settings['site_url']) ?>" required>
    </label>
    <p class="nxp-meta">商品を公開するサイトのURLを保存します。保存したURLが、下のWebhookの送信先にも使われます。</p>
    <div class="nxp-fields">
        <label>購入ポイント還元率（%）<input type="number" name="rate" min="0" max="100" value="<?= (int)$settings['points_rate'] ?>" required></label>
        <label>購入特典ポイントの有効日数<input type="number" name="days" min="1" max="36500" value="<?= (int)$settings['points_days'] ?>" required></label>
    </div>
    <label class="nxp-check">
        <input type="checkbox" name="coupon_stack" value="1" <?= $settings['coupon_stack'] ? 'checked' : '' ?>>
        クーポンとポイントの併用を許可する
    </label>
    <div><button type="submit">保存</button></div>
</form>

<?php require __DIR__ . '/admin-paypal.php'; ?>

<section class="nxp-panel" aria-labelledby="nxp-paypay-title">
        <h2 id="nxp-paypay-title">PayPay の接続</h2>
        <ol class="nxp-list nxp-setup">
            <li>
                <h3>PayPay の接続情報を確認する</h3>
                <a class="nxp-button" href="https://developer.paypay.ne.jp/dashboard/home" target="_blank" rel="noopener">PayPay for Developersを開く</a>
                <p>PayPay for Developersで、<?= $testing ? 'サンドボックスの' : '本番契約の' ?>APIキー・APIシークレット・加盟店IDを確認します。</p>
            </li>
            <li>
                <h3>決済通知を登録する</h3>
                <p><?= $testing ? 'PayPay for Developersの「Open API設定」で、Webhook URLに入力します。' :
                    'PayPayの本番契約で、決済通知の送信先として次のURLを登録します。' ?></p>
                <div class="nxp-copy-row">
                    <label for="nxp-paypay-webhook">PayPay のWebhook URL
                        <input id="nxp-paypay-webhook" type="text" value="<?= e($webhook . '/paypay') ?>" readonly data-webhook-url>
                    </label>
                    <button type="button" data-copy-webhook="nxp-paypay-webhook">コピー</button>
                </div>
                <p id="nxp-paypay-webhook-feedback" class="nxp-meta" role="status"></p>
            </li>
            <li>
                <h3>PHPの環境変数を設定する</h3>
                <p><code>NEXAPRESS_PAYMENTS_MODE</code> が <code><?= e($dashboard['mode']) ?></code> のときは、次の環境変数に設定します。</p>
                <?php $paypayLabels = ['APIキー', 'APIシークレット', '加盟店ID']; ?>
                <dl><?php foreach (Gateways::VARIABLES['paypay'] as $index => $variable): ?>
                    <dt><?= e($paypayLabels[$index]) ?></dt><dd><code><?= e($environment . $variable) ?></code></dd>
                <?php endforeach; ?></dl>
                <p>設定後にこの画面を再読み込みし、上部に「PayPay 設定済み」が表示されることを確認します。</p>
                <?php if ($testing): ?>
                    <p><a href="<?= e(url('payments/plans')) ?>">公開ページ</a>で会員としてログインし、決済方法にPayPayを選んでテストします。</p>
                <?php endif; ?>
            </li>
        </ol>
</section>

<section class="nxp-panel" aria-labelledby="nxp-stripe-title">
    <h2 id="nxp-stripe-title">Stripe の接続</h2>
    <ol class="nxp-list nxp-setup">
        <li>
            <h3>Stripeで秘密キーを確認する</h3>
            <a class="nxp-button" href="https://dashboard.stripe.com/" target="_blank" rel="noopener">Stripeダッシュボードを開く</a>
            <?php if ($testing): ?>
                <p>Stripeの画面左上のアカウント名を押し、<strong>「サンドボックスに切り替え」</strong>でテスト環境を選びます。初回は同じメニューでサンドボックスを作成できます。</p>
            <?php else: ?>
                <p>Stripeの画面左上から、決済に使う本番アカウントを選びます。</p>
            <?php endif; ?>
            <p>Stripeの <strong>「APIキー」</strong> で <code><?= e($keyPrefix) ?></code> から始まる秘密キーを確認します。</p>
        </li>
        <li>
            <h3>StripeからCMSに届く支払い通知を設定する</h3>
            <a class="nxp-button" href="https://dashboard.stripe.com/webhooks" target="_blank" rel="noopener">StripeのWebhook設定を開く</a>
            <p>同じStripeアカウントでWebhookの送信先を作成し、このURLを入力します。</p>
            <div class="nxp-copy-row">
                <label for="nxp-webhook-url">Webhook URL
                    <input id="nxp-webhook-url" type="text" value="<?= e($webhook) ?>" readonly data-webhook-url>
                </label>
                <button id="nxp-copy-webhook" type="button" data-copy-webhook="nxp-webhook-url">コピー</button>
            </div>
            <p id="nxp-webhook-feedback" class="nxp-meta" role="status"></p>
            <p>イベントの取得元は <strong>Your account</strong>、形式は <strong>Snapshot</strong>、APIバージョンは <code><?= e(Stripe::VERSION) ?></code> を選びます。単品購入のテストで使うイベントは <code>checkout.session.completed</code> です。</p>
            <p>送信先を作成したら、その詳細にある署名シークレット <code>whsec_</code> を確認します。 <a href="https://github.com/aki-sho/nexapress-payments#stripe-への接続" target="_blank" rel="noopener">月額・返金・入金も含めたイベント一覧</a></p>
        </li>
        <li>
            <h3>WebサーバーのPHP環境変数に設定する</h3>
            <p>WebサーバーでこのサイトのPHPに渡される環境変数に、次の名前と値を設定します。設定後にこの画面を再読み込みします。</p>
            <div class="nxp-scroll">
                <table class="nxp-setup-table">
                    <thead><tr><th scope="col">設定項目</th><th scope="col">値または操作</th><th scope="col">現在の状態</th></tr></thead>
                    <tbody>
                        <tr><th scope="row">決済モード</th><td><code>NEXAPRESS_PAYMENTS_MODE</code> に <code><?= e($dashboard['mode']) ?></code></td><td><?= $testing ? 'テスト' : '本番' ?></td></tr>
                        <tr><th scope="row">サイトURL</th><td>この画面の「決済後に戻るサイトのURL」を保存</td><td><?= $checks['site_url'] ? '保存済み' : '要設定' ?></td></tr>
                        <tr><th scope="row">Stripeの秘密キー</th><td><code>NEXAPRESS_PAYMENTS_STRIPE_KEY</code> に手順1の秘密キー</td><td><?= $checks['api_key'] ? '形式を確認済み' : '要確認' ?></td></tr>
                        <tr><th scope="row">Webhookの署名シークレット</th><td><code>NEXAPRESS_PAYMENTS_WEBHOOK_SECRET</code> に手順2の署名シークレット</td><td><?= $checks['webhook_secret'] ? '形式を確認済み' : '要確認' ?></td></tr>
                        <tr><th scope="row">PHPのcURL</th><td>PHPのcURL拡張を有効にする</td><td><?= $checks['curl'] ? '有効' : '要設定' ?></td></tr>
                    </tbody>
                </table>
            </div>
        </li>
        <?php if ($testing): ?>
            <li>
                <h3>テスト購入で接続を確認する</h3>
                <p>画面上部に「Stripe 設定済み」が出たら、<a href="<?= e(Controller::adminUrl('products')) ?>">商品・プラン</a>で単品100円のテスト商品を登録します。「販売する」にチェックして保存します。</p>
                <p><a href="<?= e(url('payments/plans')) ?>">公開ページ</a>を開き、会員でログインして「支払いへ進む」を押します。Stripeのテストカードで支払い、<a href="<?= e(Controller::adminUrl('orders')) ?>">決済・返金</a>で「支払済み」を確認します。 <a href="https://docs.stripe.com/testing#testing-interactively" target="_blank" rel="noopener">Stripeのテストカード</a></p>
            </li>
        <?php endif; ?>
    </ol>
</section>
<script>
(() => {
    const site = document.getElementById('nxp-site-url');
    if (site.value === '') {
        site.value = new URL(site.dataset.sitePath, window.location.origin).href.replace(/\/$/, '');
    }

    const paypal = document.getElementById('nxp-paypal-connect');
    paypal?.addEventListener('submit', () => {
        const button = paypal.querySelector('button[type="submit"]');
        button.disabled = true;
        button.textContent = 'PayPalに接続中…';
    });

    document.querySelectorAll('[data-webhook-url]').forEach(input => {
        input.value = new URL(input.value, window.location.origin).href;
    });
    document.querySelectorAll('[data-copy-webhook]').forEach(button => {
        button.addEventListener('click', async () => {
            const webhook = document.getElementById(button.dataset.copyWebhook);
            const feedback = button.id === 'nxp-copy-webhook' ? 'nxp-webhook-feedback' : webhook.id + '-feedback';
            let copied = false;
            try {
                await navigator.clipboard.writeText(webhook.value);
                copied = true;
            } catch {
                webhook.focus();
                webhook.select();
                try {
                    copied = document.execCommand('copy');
                } catch {}
            }
            document.getElementById(feedback).textContent = copied
                ? 'Webhook URLをコピーしました。'
                : 'Webhook URLを選択しました。キーボードや右クリックでコピーしてください。';
        });
    });
})();
</script>
