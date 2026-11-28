<?php

use app\Core\Csrf;
use NexaPressPayments\Catalog;
use NexaPressPayments\Controller;
use NexaPressPayments\Gateways;

$token = Csrf::token();
$csrf = '<input type="hidden" name="_csrf_token" value="' . e($token) . '">';
$endpoint = static fn(string $action): string => e(url('payments/' . $action));
$yen = [Controller::class, 'yen'];
$date = [Controller::class, 'date'];
$status = [Controller::class, 'status'];
?>
<section class="nx-payments nxp-public" aria-labelledby="nxp-title">
    <h1 id="nxp-title"><?= e($title) ?></h1>
    <?php require __DIR__ . '/notice.php'; ?>
    <?php if ($screen === 'unavailable'): ?>
        <p>現在、商品・契約の画面を利用できません。</p>
    <?php else: ?>
        <nav class="nxp-toolbar" aria-label="商品と契約">
            <a href="<?= $endpoint('plans') ?>" <?= $screen === 'plans' ? 'aria-current="page"' : '' ?>>商品・プラン</a>
            <?php if ($member): ?>
                <a href="<?= $endpoint('account') ?>" <?= $screen === 'account' ? 'aria-current="page"' : '' ?>>購入・契約</a>
                <a href="<?= e(url('members/profile')) ?>">会員マイページ</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>

    <?php if ($screen === 'plans'): ?>
        <?php if (!$data['products']): ?><p>現在申し込める商品はありません。</p><?php endif; ?>
        <?php if (!$data['providers']['single'] && $data['products']): ?><p class="nxp-notice">決済の受付準備中です。</p><?php endif; ?>
        <div class="nxp-grid">
            <?php foreach ($data['products'] as $item): ?>
                <?php $options = $data['providers'][$item['kind'] === 'monthly' ? 'monthly' : 'single']; ?>
                <article class="nxp-panel nxp-plan">
                    <p class="nxp-meta"><?= e(Catalog::KINDS[$item['kind']]) ?></p>
                    <h2><?= e($item['title']) ?></h2>
                    <p class="nxp-price"><?= $yen($item['price']) ?><?php
                        if ($item['kind'] === 'monthly') {
                            echo ' <small>/ 月</small>';
                        } elseif ($item['kind'] === 'usage') {
                            echo ' <small>/ 単位</small>';
                        }
                    ?></p>
                    <?php if ($item['description'] !== ''): ?><p><?= nl2br(e($item['description'])) ?></p><?php endif; ?>
                    <?php if ($item['kind'] === 'monthly'): ?>
                        <p class="nxp-meta">毎月自動更新。クーポンと使用ポイントは初回に適用します。</p>
                    <?php elseif ($item['kind'] === 'ticket'): ?>
                        <p class="nxp-meta"><?= (int)$item['units'] ?> 回分 · <?= $item['days'] ? '購入から ' . (int)$item['days'] . ' 日間' : '有効期限なし' ?></p>
                    <?php elseif ($item['kind'] === 'pass'): ?>
                        <p class="nxp-meta">購入から <?= (int)$item['days'] ?> 日間利用できます。</p>
                    <?php elseif ($item['kind'] === 'usage'): ?>
                        <p class="nxp-meta">月ごとの利用明細を発行します。発行後に「購入・契約」から支払えます。</p>
                    <?php endif; ?>
                    <?php if ($options && $item['kind'] !== 'usage'): ?>
                        <?php if ($member): ?>
                            <form method="post" action="<?= $endpoint('checkout') ?>" class="nxp-form">
                                <?= $csrf ?><input type="hidden" name="product" value="<?= (int)$item['id'] ?>">
                                <details>
                                    <summary>クーポン<?= $item['accepts_points'] ? '・ポイント' : '' ?>を使う</summary>
                                    <label>クーポンコード<input name="coupon" maxlength="40" autocomplete="off"></label>
                                    <?php if ($item['accepts_points']): ?>
                                        <label>使用ポイント（1 pt = 1円）<input type="number" name="points" min="0" max="<?= (int)$item['price'] ?>"></label>
                                    <?php endif; ?>
                                </details>
                                <label>決済方法<select name="provider">
                                    <?php foreach ($options as $key => $label): ?>
                                        <option value="<?= e($key) ?>"><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select></label>
                                <div><button type="submit">支払いへ進む</button></div>
                            </form>
                        <?php else: ?>
                            <a class="nxp-button" href="<?= e(Controller::url('members/login', ['return' => url('payments/plans')])) ?>">会員ログインして申し込む</a>
                        <?php endif; ?>
                    <?php elseif ($item['kind'] === 'monthly' && $data['providers']['single']): ?>
                        <p class="nxp-meta">この月額プランは決済の受付準備中です。</p>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>

    <?php elseif ($screen === 'account'): ?>
        <?php if ($data['returned']): ?><p class="nxp-notice">支払いの結果は、決済サービスからの確認後に購入履歴へ反映されます。</p><?php endif; ?>
        <div class="nxp-grid">
            <article class="nxp-panel">
                <h2>利用可能なポイント</h2>
                <p class="nxp-price"><?= number_format((int)$data['points']['balance']) ?> <small>pt</small></p>
                <?php if ($data['points']['next_expiry']): ?><p>最短有効期限 <?= $date($data['points']['next_expiry']) ?></p><?php endif; ?>
            </article>
            <article class="nxp-panel">
                <h2>有効な購入・閲覧権</h2>
                <?php if (!$data['grants']): ?><p>有効な購入はありません。</p><?php endif; ?>
                <ul class="nxp-list">
                    <?php foreach ($data['grants'] as $grant): ?>
                        <li><?= e($grant['title']) ?> <span class="nxp-meta">#<?= (int)$grant['order_id'] ?>
                            <?= $grant['expires_at'] ? ' · 期限 ' . $date($grant['expires_at']) : '' ?>
                            <?= $grant['remaining'] !== null ? ' · 残り ' . (int)$grant['remaining'] . ' 回' : '' ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </article>
        </div>
        <?php if ($data['bills']): ?>
            <div class="nxp-panel">
                <h2>未払い・決済中</h2>
                <?php foreach ($data['bills'] as $bill): ?>
                    <?php
                    $pending = $bill['status'] === 'pending';
                    $options = $data['providers'][$bill['kind'] === 'monthly' ? 'monthly' : 'single'];
                    if ($pending) {
                        $options = array_intersect_key($options, [$bill['provider'] => true]);
                    }
                    ?>
                    <div class="nxp-entry">
                        <h3><?= e($bill['title']) ?> <span class="nxp-meta">#<?= (int)$bill['id'] ?></span></h3>
                        <p><?= e($bill['billing_period'] ?? '') ?> <?= $yen($bill['total']) ?> · <?= e($status($bill['status'])) ?>
                            <?= $pending ? ' · ' . e(Gateways::LABELS[$bill['provider']]) : '' ?>
                            <?= $bill['failure_at'] ? ' · 支払い失敗' : '' ?></p>
                        <?php if ($options && (!$pending || $bill['checkout_url'] || !$bill['checkout'])): ?>
                        <form method="post" action="<?= $endpoint('checkout') ?>" class="nxp-inline">
                            <?= $csrf ?>
                            <?php if ($bill['kind'] === 'usage'): ?>
                                <input type="hidden" name="bill" value="<?= (int)$bill['id'] ?>">
                                <?php if ($bill['status'] === 'due'): ?>
                                    <label>クーポン<input name="coupon" maxlength="40" autocomplete="off"></label>
                                    <label>使用ポイント<input type="number" name="points" min="0" max="<?= (int)$bill['gross'] ?>"></label>
                                <?php endif; ?>
                            <?php else: ?>
                                <input type="hidden" name="product" value="<?= (int)$bill['product_id'] ?>">
                            <?php endif; ?>
                            <?php if ($pending): ?>
                                <input type="hidden" name="provider" value="<?= e($bill['provider']) ?>">
                            <?php else: ?>
                                <label>決済方法<select name="provider">
                                    <?php foreach ($options as $key => $label): ?>
                                        <option value="<?= e($key) ?>"><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select></label>
                            <?php endif; ?>
                            <button type="submit"><?= $bill['status'] === 'pending' ? '決済を再開' : '支払いへ進む' ?></button>
                        </form>
                        <?php endif; ?>
                        <?php if ($options && $pending && $bill['provider'] !== 'stripe'): ?>
                            <form method="post" action="<?= $endpoint('confirm') ?>" class="nxp-inline nxp-secondary">
                                <?= $csrf ?><input type="hidden" name="order" value="<?= (int)$bill['id'] ?>">
                                <button type="submit">決済状況を確認</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($options && $pending && ($bill['checkout'] || $bill['provider'] === 'paypal')): ?>
                            <form method="post" action="<?= $endpoint('cancel') ?>" class="nxp-inline nxp-secondary">
                                <?= $csrf ?><input type="hidden" name="order" value="<?= (int)$bill['id'] ?>">
                                <button type="submit">決済を取り消す</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <div class="nxp-panel nxp-scroll">
            <h2>月額契約</h2>
            <?php if (!$data['subscriptions']): ?><p>契約履歴はありません。</p><?php endif; ?>
            <ul class="nxp-list">
                <?php foreach ($data['subscriptions'] as $sub): ?>
                    <li><?= e($sub['title']) ?> · <?= e(Gateways::LABELS[$sub['provider']]) ?> · <?= e($status($sub['status'])) ?>
                        <?php if ($sub['current_end']): ?> · <?= $sub['cancel_at_end'] ? '終了日' : '現在の契約期間末' ?> <?= $date($sub['current_end'], 'Y-m-d') ?><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if (in_array('stripe', array_column($data['subscriptions'], 'provider'), true) &&
                $data['has_customer'] && isset($data['providers']['monthly']['stripe'])): ?>
                <form method="post" action="<?= $endpoint('portal') ?>"><?= $csrf ?><button type="submit">Stripeの支払い方法・契約を管理する</button></form>
            <?php endif; ?>
            <?php if (in_array('paypal', array_column($data['subscriptions'], 'provider'), true)): ?>
                <a class="nxp-button" href="<?= \NexaPressPayments\Stripe::mode() === 'test'
                    ? 'https://www.sandbox.paypal.com/myaccount/autopay/' : 'https://www.paypal.com/myaccount/autopay/' ?>">PayPalの自動支払いを管理する</a>
            <?php endif; ?>
        </div>
        <div class="nxp-panel nxp-scroll">
            <h2>購入・支払い履歴</h2>
            <?php $listing = $data['orders']; ?>
            <?php if (!$listing['rows']): ?><p>購入履歴はありません。</p><?php endif; ?>
            <table><thead><tr><th>購入番号・商品</th><th>決済方法</th><th>支払額</th><th>状態</th><th>支払日時</th></tr></thead><tbody>
            <?php foreach ($listing['rows'] as $row): ?>
                <tr><td>#<?= (int)$row['id'] ?> <?= e($row['title']) ?> <small><?= e($row['billing_period'] ?? '') ?></small></td>
                    <td><?= $row['status'] === 'due' ? '—' : e(Gateways::LABELS[$row['provider']]) ?></td>
                    <td><?= $row['paid_at'] ? $yen($row['paid']) : '—' ?><?= $row['refunded'] ? ' · 返金 ' . $yen($row['refunded']) : '' ?></td>
                    <td><?= e($status($row['status'])) ?><?= $row['failure_at'] && $row['status'] === 'pending' ? ' · 支払い失敗' : '' ?></td>
                    <td><?= $date($row['paid_at']) ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
            <?php $linkPage = static fn(int $page): string => Controller::url('payments/account', ['p' => $page]); require __DIR__ . '/pager.php'; ?>
        </div>
        <?php if ($data['moves']): ?>
            <div class="nxp-panel nxp-scroll">
                <h2>ポイント履歴</h2><?php $moves = $data['moves']; require __DIR__ . '/point-history.php'; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>
