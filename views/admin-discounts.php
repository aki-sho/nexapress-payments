<?php
use NexaPressPayments\Controller;

$edit = null;
foreach ($dashboard['coupons'] as $coupon) {
    if ((int)$coupon['id'] === $dashboard['edit']) {
        $edit = $coupon;
        break;
    }
}
?>
<div class="nxp-grid">
    <form method="post" action="<?= $action('coupon') ?>" class="nxp-panel nxp-form" id="nxp-coupon">
        <h2><?= $edit ? 'クーポンを編集' : 'クーポンを登録' ?></h2>
        <?= $csrf ?><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
        <label>クーポンコード<input name="code" maxlength="40" pattern="[A-Za-z0-9_\-]+" value="<?= e($edit['code'] ?? '') ?>" required></label>
        <div class="nxp-fields">
            <label>割引方法<select name="discount_type">
                <option value="fixed">定額（円）</option><option value="percent" <?= ($edit['discount_type'] ?? '') === 'percent' ? 'selected' : '' ?>>割引率（%）</option>
            </select></label>
            <label>割引値<input type="number" name="discount_value" min="1" max="99999999" value="<?= e((string)($edit['discount_value'] ?? '')) ?>" required></label>
            <label>対象商品<select name="product"><option value="0">全商品</option>
                <?php foreach ($dashboard['products'] as $item): ?>
                    <option value="<?= (int)$item['id'] ?>" <?= (int)($edit['product_id'] ?? 0) === (int)$item['id'] ? 'selected' : '' ?>><?= e($item['title']) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>有効期限<input type="date" name="expires" value="<?= !empty($edit['expires_at']) ? date('Y-m-d', (int)$edit['expires_at'] - 1) : '' ?>"></label>
            <label>全会員の上限回数<input type="number" name="total_limit" min="0" max="100000000" value="<?= (int)($edit['total_limit'] ?? 0) ?>"></label>
            <label>1会員の上限回数<input type="number" name="member_limit" min="0" max="100000000" value="<?= (int)($edit['member_limit'] ?? 0) ?>"></label>
        </div>
        <p class="nxp-meta">上限回数が0の場合は無制限です。月額会員の割引は初回に適用します。</p>
        <label class="nxp-check"><input type="checkbox" name="first_only" value="1" <?= ($edit['first_only'] ?? 0) ? 'checked' : '' ?>> サイトでの初回購入限定</label>
        <label class="nxp-check"><input type="checkbox" name="active" value="1" <?= ($edit['active'] ?? 1) ? 'checked' : '' ?>> 有効にする</label>
        <div class="nxp-toolbar"><button type="submit">保存</button><?php if ($edit): ?><a href="<?= e(Controller::adminUrl('discounts')) ?>">クーポンを登録</a><?php endif; ?></div>
    </form>
    <form method="post" action="<?= $action('campaign') ?>" class="nxp-panel nxp-form">
        <h2>キャンペーンポイントを付与</h2><?= $csrf ?>
        <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
        <input type="hidden" name="member_filter" value="<?= (int)$dashboard['member'] ?>">
        <label>会員番号<input type="number" name="member" min="1" value="<?= $dashboard['member'] ?: '' ?>" required></label>
        <label>付与ポイント<input type="number" name="amount" min="1" max="99999999" required></label>
        <label>有効日数<input type="number" name="days" min="1" max="36500" value="365" required></label>
        <label>付与理由<input name="reason" maxlength="240" required></label>
        <div><button type="submit">ポイントを付与</button></div>
    </form>
</div>
<div class="nxp-panel nxp-scroll">
    <h2>クーポン一覧</h2>
    <table><thead><tr><th>コード</th><th>割引</th><th>状態</th><th>操作</th></tr></thead><tbody>
    <?php foreach ($dashboard['coupons'] as $item): ?>
        <tr><td><?= e($item['code']) ?></td><td><?= $item['discount_type'] === 'percent' ? (int)$item['discount_value'] . '%' : $yen($item['discount_value']) ?></td>
            <td><?= !$item['active'] ? '無効' : ($item['expires_at'] && (int)$item['expires_at'] <= time() ? '期限切れ' : '有効') ?></td>
            <td><a href="<?= e(Controller::adminUrl('discounts', ['edit' => $item['id']])) ?>#nxp-coupon">編集</a></td></tr>
    <?php endforeach; ?></tbody></table>
</div>
<div class="nxp-panel nxp-scroll">
    <h2>会員のポイント履歴</h2>
    <form method="get" action="<?= e(url(Controller::ADMIN . '/dashboard')) ?>" class="nxp-inline">
        <input type="hidden" name="tab" value="discounts"><label>会員番号<input type="number" name="member" min="1" value="<?= $dashboard['member'] ?: '' ?>" required></label>
        <button type="submit">履歴を表示</button>
    </form>
    <?php if ($dashboard['points']): ?>
        <p>利用可能 <?= number_format((int)$dashboard['points']['balance']) ?> pt · 最短有効期限 <?= $date($dashboard['points']['next_expiry']) ?></p>
        <?php $moves = $dashboard['moves']; require __DIR__ . '/point-history.php'; ?>
    <?php endif; ?>
</div>
