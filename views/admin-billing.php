<div class="nxp-grid">
    <form method="post" action="<?= $action('usage') ?>" class="nxp-panel nxp-form">
        <h2>従量課金の利用量を記録</h2><?= $csrf ?>
        <label>会員番号<input type="number" name="member" min="1" required></label>
        <label>従量課金商品<select name="product" required><option value="">選択</option>
            <?php foreach ($dashboard['products'] as $item): if ($item['kind'] !== 'usage' || !$item['active']) { continue; } ?>
                <option value="<?= (int)$item['id'] ?>"><?= e($item['title']) ?>（<?= $yen($item['price']) ?>/単位）</option>
            <?php endforeach; ?>
        </select></label>
        <div class="nxp-fields">
            <label>利用日<input type="date" name="day" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required></label>
            <label>利用量<input type="number" name="qty" min="1" max="1000000" required></label>
        </div>
        <label>受付番号<input name="reference" maxlength="64" pattern="[A-Za-z0-9._\-]+" required></label>
        <label>備考<input name="note" maxlength="240"></label>
        <div><button type="submit">利用量を保存</button></div>
    </form>
    <form method="post" action="<?= $action('ticket') ?>" class="nxp-panel nxp-form">
        <h2>回数券を消化</h2><?= $csrf ?>
        <label>回数券の購入番号<input type="number" name="order" min="1" required></label>
        <label>利用回数<input type="number" name="qty" min="1" max="1000000" value="1" required></label>
        <label>受付番号<input name="reference" maxlength="64" pattern="[A-Za-z0-9._\-]+" required></label>
        <label>備考<input name="note" maxlength="240"></label>
        <div><button type="submit">利用回数を保存</button></div>
    </form>
    <form method="post" action="<?= $action('close') ?>" class="nxp-panel nxp-form">
        <h2>月次締め</h2><?= $csrf ?>
        <p>決定した月の利用分を集計します。会員はマイページから請求を確認し、支払えます。</p>
        <label>対象月<input type="month" name="period" max="<?= date('Y-m', strtotime('first day of last month')) ?>"
            value="<?= date('Y-m', strtotime('first day of last month')) ?>" required></label>
        <div><button type="submit">利用分を締めて請求を作成</button></div>
        <?php foreach ($dashboard['cycles'] as $cycle): if (!$cycle['closed_at']) { continue; } ?>
            <p class="nxp-meta"><?= e($cycle['period']) ?> · 締め済み <?= $date($cycle['closed_at']) ?></p>
        <?php endforeach; ?>
    </form>
</div>
<div class="nxp-panel nxp-scroll">
    <h2>直近の利用記録</h2>
    <table><thead><tr><th>利用日</th><th>会員・商品</th><th>受付番号</th><th>金額</th><th>備考</th><th>状態</th></tr></thead><tbody>
    <?php foreach ($dashboard['usage'] as $row): ?>
        <tr><td><?= $date($row['occurred_at'], 'Y-m-d') ?></td><td>#<?= (int)$row['member_id'] ?> <?= e($row['title']) ?></td>
            <td><?= e($row['reference']) ?></td><td><?= $yen($row['unit_price']) ?> × <?= (int)$row['qty'] ?></td><td><?= e($row['note']) ?></td>
            <td><?php if ($row['order_id']): ?>請求 #<?= (int)$row['order_id'] ?>
                <?php elseif ($row['canceled_at']): ?>取消済み
                <?php else: ?><form method="post" action="<?= $action('void-usage') ?>"><?= $csrf ?>
                    <input type="hidden" name="id" value="<?= (int)$row['id'] ?>"><button type="submit">利用記録を取り消す</button>
                </form><?php endif; ?></td></tr>
    <?php endforeach; ?></tbody></table>
</div>
<div class="nxp-panel nxp-scroll">
    <h2>直近の回数券利用</h2>
    <table><thead><tr><th>日時</th><th>購入番号・商品</th><th>会員</th><th>受付番号</th><th>回数</th><th>備考</th></tr></thead><tbody>
    <?php foreach ($dashboard['tickets'] as $row): ?>
        <tr><td><?= $date($row['occurred_at']) ?></td><td>#<?= (int)$row['order_id'] ?> <?= e($row['title']) ?></td><td>#<?= (int)$row['member_id'] ?></td>
            <td><?= e($row['reference']) ?></td><td><?= (int)$row['qty'] ?></td><td><?= e($row['note']) ?></td></tr>
    <?php endforeach; ?></tbody></table>
</div>
