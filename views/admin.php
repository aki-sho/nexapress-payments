<?php

use app\Core\Csrf;
use NexaPressPayments\Catalog;
use NexaPressPayments\Controller;
use NexaPressPayments\Stripe;

$dashboard = Controller::dashboard();
$tab = $dashboard['tab'];
$notice = $dashboard['notice'];
$token = Csrf::token();
$csrf = '<input type="hidden" name="_csrf_token" value="' . e($token) . '">';
$action = static fn(string $name): string => e(url(Controller::ADMIN . '/manage/' . $name));
$yen = [Controller::class, 'yen'];
$date = [Controller::class, 'date'];
$status = [Controller::class, 'status'];
add_action('admin_head', [Controller::class, 'css']);
?>
<section class="nx-payments">
    <h1>収益・決済管理</h1>
    <?php require __DIR__ . '/notice.php'; ?>
    <?php if (!$dashboard['ready']): ?>
        <p class="nxp-panel">NexaPress 会員機能 1.1.0 以降を有効にしてください。</p>
    <?php else: ?>
        <p class="nxp-meta">決済モード <?= $dashboard['mode'] === 'live' ? '本番' : 'テスト' ?> · <?= $dashboard['configured'] ? 'Stripe 設定済み' : 'Stripe 未設定' ?></p>
        <nav class="nxp-toolbar" aria-label="収益・決済管理メニュー">
            <?php foreach (Controller::TABS as $key => $label): ?>
                <a href="<?= e(Controller::adminUrl($key)) ?>" <?= $key === $tab ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
            <a href="<?= e(url('payments/plans')) ?>">公開ページ</a>
        </nav>

        <?php if ($tab === 'sales'): ?>
            <?php $sales = $dashboard['sales']; ?>
            <div class="nxp-toolbar">
                <form action="<?= e(url(Controller::ADMIN . '/dashboard')) ?>" method="get" class="nxp-inline">
                    <input type="hidden" name="tab" value="sales">
                    <label>集計月<input type="month" name="month" value="<?= e($dashboard['month']) ?>" required></label>
                    <button type="submit">表示</button>
                </form>
                <a href="<?= e(Controller::url(Controller::ADMIN . '/sales.csv', ['month' => $dashboard['month']])) ?>">売上CSV</a>
                <?php if ($dashboard['configured']): ?>
                    <form method="post" action="<?= $action('reconcile') ?>"><?= $csrf ?><button type="submit">Stripe と同期</button></form>
                <?php endif; ?>
            </div>
            <dl class="nxp-metrics">
                <div><dt>支払額</dt><dd><?= $yen($sales['sales']) ?></dd></div>
                <div><dt>返金額</dt><dd><?= $yen($sales['refund']) ?></dd></div>
                <div><dt>取得済み決済手数料</dt><dd><?= $yen($sales['fee']) ?></dd></div>
                <div><dt>差引</dt><dd><?= $sales['missing'] ? '集計待ち' : $yen((int)$sales['sales'] - (int)$sales['refund'] - (int)$sales['fee']) ?></dd></div>
            </dl>
            <?php if ($sales['missing']): ?><p class="nxp-meta">未取得の手数料が <?= (int)$sales['missing'] ?> 件あります。</p><?php endif; ?>
            <section class="nxp-panel nxp-scroll">
                <h2>販売方式ごとの売上</h2>
                <p class="nxp-meta">支払確定 <?= (int)$sales['count'] ?> 件 · クーポン割引 <?= $yen($sales['discounts']) ?> · 使用ポイント <?= number_format((int)$sales['points']) ?> pt</p>
                <table><thead><tr><th>販売方式</th><th>件数</th><th>支払額</th></tr></thead><tbody>
                <?php foreach ($sales['kinds'] as $row): ?>
                    <tr><td><?= e(Catalog::KINDS[$row['kind']]) ?></td><td><?= (int)$row['count'] ?></td><td><?= $yen($row['sales']) ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
            </section>
            <section class="nxp-panel nxp-scroll">
                <h2>Stripe からの入金</h2>
                <?php if (!$sales['payouts']): ?><p>この月の入金記録はありません。</p><?php endif; ?>
                <table><thead><tr><th>到着予定日</th><th>入金額</th><th>状態</th><th>Stripe ID</th></tr></thead><tbody>
                <?php foreach ($sales['payouts'] as $row): ?>
                    <tr><td><?= $date($row['arrival_at'], 'Y-m-d') ?></td><td><?= $yen($row['amount']) ?></td>
                        <td><?= $row['status'] === 'paid' ? '入金済み' : e($status($row['status'])) ?></td><td><?= e($row['provider_id']) ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
            </section>

        <?php elseif ($tab === 'products'): ?>
            <?php $edit = $dashboard['edit']; ?>
            <form class="nxp-panel nxp-form" method="post" action="<?= $action('product') ?>" id="nxp-product">
                <h2><?= $edit ? '商品・プランを編集' : '商品・プランを追加' ?></h2>
                <?= $csrf ?><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
                <label>商品名<input name="title" maxlength="120" value="<?= e($edit['title'] ?? '') ?>" required></label>
                <label>説明<textarea name="description" maxlength="1000" rows="3"><?= e($edit['description'] ?? '') ?></textarea></label>
                <div class="nxp-fields">
                    <label>販売方式<select name="kind">
                        <?php foreach (Catalog::KINDS as $key => $label): ?>
                            <option value="<?= e($key) ?>" <?= ($edit['kind'] ?? '') === $key ? 'selected' : ($edit ? 'disabled' : '') ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>販売価格・単価（円）<input type="number" name="price" min="50" max="99999999" value="<?= e((string)($edit['price'] ?? '')) ?>" required></label>
                    <label>回数券の回数<input type="number" name="units" min="1" max="1000000" value="<?= (int)(($edit['units'] ?? 0) ?: 1) ?>"></label>
                    <label>回数券・期間パスの有効日数<input type="number" name="days" min="0" max="36500" value="<?= (int)($edit['days'] ?? 0) ?>"></label>
                </div>
                <p class="nxp-meta">回数券は0日で無期限です。期間パスには1日以上を指定してください。月額プランの価格変更は新規の契約に適用されます。</p>
                <div class="nxp-toolbar">
                    <label class="nxp-check"><input type="checkbox" name="active" value="1" <?= ($edit['active'] ?? 0) ? 'checked' : '' ?>> 販売する</label>
                    <label class="nxp-check"><input type="checkbox" name="earns_points" value="1" <?= ($edit['earns_points'] ?? 1) ? 'checked' : '' ?>> 購入特典ポイントを付ける</label>
                    <label class="nxp-check"><input type="checkbox" name="accepts_points" value="1" <?= ($edit['accepts_points'] ?? 1) ? 'checked' : '' ?>> ポイントを使える</label>
                </div>
                <div class="nxp-toolbar"><button type="submit">保存</button><?php if ($edit): ?><a href="<?= e(Controller::adminUrl('products')) ?>">商品を追加</a><?php endif; ?></div>
            </form>
            <div class="nxp-panel nxp-scroll">
                <table><thead><tr><th>商品番号・商品名</th><th>販売方式</th><th>価格・単価</th><th>状態</th><th>操作</th></tr></thead><tbody>
                <?php foreach ($dashboard['products'] as $item): ?>
                    <tr><td>#<?= (int)$item['id'] ?> <?= e($item['title']) ?></td><td><?= e(Catalog::KINDS[$item['kind']]) ?></td>
                        <td><?= $yen($item['price']) ?></td><td><?= $item['active'] ? '販売中' : '停止中' ?></td>
                        <td><a href="<?= e(Controller::adminUrl('products', ['edit' => $item['id']])) ?>#nxp-product">編集</a></td></tr>
                <?php endforeach; ?></tbody></table>
            </div>

        <?php elseif ($tab === 'access'): ?>
            <form class="nxp-inline" method="get" action="<?= e(url(Controller::ADMIN . '/dashboard')) ?>">
                <input type="hidden" name="tab" value="access">
                <label>公開対象を名前または番号で探す<input name="q" maxlength="120" value="<?= e($dashboard['query']) ?>"></label>
                <button type="submit">検索</button>
            </form>
            <form class="nxp-panel nxp-form" method="post" action="<?= $action('bind') ?>">
                <h2>購入者限定の閲覧条件を追加</h2>
                <p>対象に複数の商品を設定すると、いずれかの有効な購入で閲覧できます。</p>
                <?php if (!Catalog::forumReady()): ?><p class="nxp-meta">コミュニティカテゴリを設定するにはコミュニティ拡張 1.1.0 以降を有効にしてください。</p><?php endif; ?>
                <?= $csrf ?>
                <div class="nxp-fields">
                    <label>閲覧権を付ける商品<select name="product" required><option value="">選択</option>
                        <?php foreach ($dashboard['products'] as $item): if ($item['kind'] === 'usage') { continue; } ?>
                            <option value="<?= (int)$item['id'] ?>"><?= e($item['title']) ?>（<?= e(Catalog::KINDS[$item['kind']]) ?>）</option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>公開対象<select name="resource" required><option value="">選択</option>
                        <?php foreach ($dashboard['resources'] as $kind => $entries): if (!$entries) { continue; } ?>
                            <optgroup label="<?= e(Catalog::RESOURCES[$kind]) ?>">
                            <?php foreach ($entries as $entry): ?>
                                <option value="<?= e($kind) ?>:<?= (int)$entry['id'] ?>"><?= e($entry['title']) ?> #<?= (int)$entry['id'] ?></option>
                            <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select></label>
                </div>
                <div><button type="submit">閲覧条件を保存</button></div>
            </form>
            <div class="nxp-panel nxp-scroll">
                <h2>登録済みの閲覧条件</h2>
                <table><thead><tr><th>対象</th><th>商品</th><th>操作</th></tr></thead><tbody>
                <?php foreach ($dashboard['bound'] as $rule): ?>
                    <tr><td><?= e(Catalog::RESOURCES[$rule['kind']]) ?> #<?= (int)$rule['resource_id'] ?></td><td><?= e($rule['title']) ?></td>
                        <td><form method="post" action="<?= $action('unbind') ?>">
                            <?= $csrf ?><input type="hidden" name="resource" value="<?= e($rule['kind']) ?>:<?= (int)$rule['resource_id'] ?>">
                            <input type="hidden" name="product" value="<?= (int)$rule['product_id'] ?>"><button type="submit">購入条件を解除</button>
                        </form></td></tr>
                <?php endforeach; ?>
                </tbody></table>
            </div>

        <?php elseif ($tab === 'orders'): ?>
            <?php $listing = $dashboard['orders']; $filter = $dashboard['member']; ?>
            <form method="get" action="<?= e(url(Controller::ADMIN . '/dashboard')) ?>" class="nxp-inline">
                <input type="hidden" name="tab" value="orders">
                <label>会員番号で絞り込む<input name="member" type="number" min="1" value="<?= $filter ?: '' ?>"></label><button type="submit">表示</button>
            </form>
            <div class="nxp-panel nxp-scroll">
                <h2>決済履歴</h2>
                <table><thead><tr><th>購入番号・商品</th><th>会員</th><th>支払額</th><th>状態</th><th>支払日時</th><th>返金</th></tr></thead><tbody>
                <?php foreach ($listing['rows'] as $row): ?>
                    <?php $remaining = (int)$row['paid'] - (int)$row['refund_reserved']; ?>
                    <tr><td>#<?= (int)$row['id'] ?> <?= e($row['title']) ?> <small><?= e($row['billing_period'] ?? '') ?></small></td>
                        <td>#<?= (int)$row['member_id'] ?> <?= e($row['display_name'] ?? '') ?></td><td><?= $yen($row['paid']) ?></td>
                        <td><?= e($status($row['status'])) ?><?= $row['failure_at'] && $row['status'] === 'pending' ? ' · 支払い失敗' : '' ?></td>
                        <td><?= $date($row['paid_at']) ?></td><td>
                        <?php if ($row['refunded']): ?><p><?= $yen($row['refunded']) ?> 返金済み</p><?php endif; ?>
                        <?php if ($dashboard['configured'] && $row['intent'] && $remaining > 0): ?>
                            <details><summary>返金を依頼</summary><form method="post" action="<?= $action('refund') ?>" class="nxp-inline">
                                <?= $csrf ?><input type="hidden" name="order" value="<?= (int)$row['id'] ?>">
                                <input type="hidden" name="member_filter" value="<?= $filter ?>">
                                <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
                                <label>返金額（円）<input type="number" name="amount" min="1" max="<?= $remaining ?>" required></label>
                                <button type="submit">返金を送信</button>
                            </form></details>
                        <?php endif; ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
                <?php $linkPage = static fn(int $page): string => Controller::adminUrl('orders', array_filter(['member' => $filter, 'p' => $page])); require __DIR__ . '/pager.php'; ?>
            </div>
            <div class="nxp-panel nxp-scroll">
                <h2>返金履歴</h2>
                <table><thead><tr><th>購入番号・商品</th><th>金額</th><th>状態</th><th>日時</th><th>操作</th></tr></thead><tbody>
                <?php foreach ($dashboard['refunds'] as $row): ?>
                    <tr><td>#<?= (int)$row['order_id'] ?> <?= e($row['title']) ?></td><td><?= $yen($row['amount']) ?></td>
                        <td><?= e($status($row['status'])) ?></td><td><?= $date($row['created_at']) ?></td>
                        <td><?php if ($row['status'] === 'requested' && $dashboard['configured'] && $row['request_key']): ?>
                            <form action="<?= $action('refund') ?>" method="post"><?= $csrf ?>
                                <input type="hidden" name="order" value="<?= (int)$row['order_id'] ?>">
                                <input type="hidden" name="amount" value="<?= (int)$row['amount'] ?>">
                                <input type="hidden" name="member_filter" value="<?= $filter ?>">
                                <input type="hidden" name="request_key" value="<?= e($row['request_key']) ?>"><button type="submit">送信を再確認</button>
                            </form><?php endif; ?></td></tr>
                <?php endforeach; ?></tbody></table>
            </div>

        <?php elseif ($tab === 'billing'): ?>
            <?php require __DIR__ . '/admin-billing.php'; ?>
        <?php elseif ($tab === 'discounts'): ?>
            <?php require __DIR__ . '/admin-discounts.php'; ?>
        <?php else: ?>
            <?php $settings = $dashboard['settings']; ?>
            <form class="nxp-panel nxp-form" method="post" action="<?= $action('settings') ?>">
                <h2>接続とポイントの設定</h2><?= $csrf ?>
                <label>決済後に戻るサイトのURL<input type="url" name="site_url" maxlength="500" placeholder="https://example.com" value="<?= e($settings['site_url']) ?>" required></label>
                <div class="nxp-fields">
                    <label>購入ポイント還元率（%）<input type="number" name="rate" min="0" max="100" value="<?= (int)$settings['points_rate'] ?>" required></label>
                    <label>購入特典ポイントの有効日数<input type="number" name="days" min="1" max="36500" value="<?= (int)$settings['points_days'] ?>" required></label>
                </div>
                <label class="nxp-check"><input type="checkbox" name="coupon_stack" value="1" <?= $settings['coupon_stack'] ? 'checked' : '' ?>> クーポンとポイントの併用を許可する</label>
                <div><button type="submit">保存</button></div>
            </form>
            <div class="nxp-panel">
                <h2>Stripe の接続</h2>
                <p>サーバーの環境変数 <code>NEXAPRESS_PAYMENTS_MODE</code>、<code>NEXAPRESS_PAYMENTS_STRIPE_KEY</code>、<code>NEXAPRESS_PAYMENTS_WEBHOOK_SECRET</code> を設定してください。</p>
                <p>Webhook URL <code><?= e($settings['site_url'] ?: rtrim(url(''), '/')) ?>/payments/webhook</code> · API バージョン <code><?= e(Stripe::VERSION) ?></code></p>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>
