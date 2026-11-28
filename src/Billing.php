<?php

declare(strict_types=1);

namespace NexaPressPayments;

use DomainException;

final class Billing
{
    private static function lockCycle(string $period): array
    {
        $mode = Stripe::mode();
        $table = Db::t('cycles');
        Db::run("INSERT INTO {$table} (mode,period) VALUES (?,?) ON DUPLICATE KEY UPDATE period=VALUES(period)", [$mode, $period]);
        return Db::one("SELECT closed_at FROM {$table} WHERE mode=? AND period=? FOR UPDATE", [$mode, $period]);
    }

    public static function record(int $member, int $product, string $reference, int $qty, int $when, string $note = ''): void
    {
        Db::prepare();
        self::validateEntry($reference, $qty, $note);
        if ($when < 946684800 || date('Y-m-d', $when) > date('Y-m-d')) {
            throw new DomainException('利用日を確認してください。');
        }
        Db::transaction(static function () use ($member, $product, $reference, $qty, $when, $note): void {
            $cycle = self::lockCycle(date('Y-m', $when));
            $table = Db::t('usage');
            $mode = Stripe::mode();
            $existing = Db::one("SELECT qty,occurred_at FROM {$table} WHERE mode=? AND member_id=? AND product_id=? AND reference=? FOR UPDATE",
                [$mode, $member, $product, $reference]);
            if ($existing && (int)$existing['qty'] === $qty && (int)$existing['occurred_at'] === $when) {
                return;
            }
            if ($existing || $cycle['closed_at'] !== null) {
                throw new DomainException('締め済みの月または登録済みの利用記録です。');
            }
            Ledger::lockMember($member, true);
            $item = Catalog::product($product, true);
            if (!$item || $item['kind'] !== 'usage' || !$item['active']) {
                throw new DomainException('受付中の従量課金商品を選んでください。');
            }
            $unitPrice = (int)$item['price'];
            if ($qty * $unitPrice > Catalog::MAX_CHARGE) {
                throw new DomainException('利用額が請求の上限を超えています。');
            }
            Db::run("INSERT INTO {$table} (mode,member_id,product_id,reference,qty,unit_price,occurred_at,note) VALUES (?,?,?,?,?,?,?,?)",
                [$mode, $member, $product, $reference, $qty, $unitPrice, $when, $note]);
        });
    }

    public static function voidUsage(int $id): void
    {
        $table = Db::t('usage');
        $mode = Stripe::mode();
        $row = Db::one("SELECT occurred_at FROM {$table} WHERE id=? AND mode=?", [$id, $mode]);
        if (!$row) {
            throw new DomainException('利用記録を選んでください。');
        }
        Db::transaction(static function () use ($table, $mode, $id, $row): void {
            if (self::lockCycle(date('Y-m', (int)$row['occurred_at']))['closed_at'] !== null) {
                throw new DomainException('締め済みの利用記録は取り消せません。');
            }
            Db::run("UPDATE {$table} SET canceled_at=? WHERE id=? AND mode=? AND order_id IS NULL AND canceled_at IS NULL",
                [time(), $id, $mode]);
        });
    }

    public static function close(string $period): int
    {
        Db::prepare();
        [$start, $end] = Catalog::month($period);
        if ($end > time()) {
            throw new DomainException('月末を過ぎた利用分を選んでください。');
        }
        return Db::transaction(static function () use ($period, $start, $end): int {
            if (self::lockCycle($period)['closed_at'] !== null) {
                return 0;
            }
            $mode = Stripe::mode();
            $usage = Db::t('usage');
            $orders = Db::t('orders');
            $products = Db::t('products');
            $bills = Db::run("SELECT u.member_id,u.product_id,p.title,SUM(u.qty) AS units,SUM(u.qty*u.unit_price) AS amount
                FROM {$usage} u JOIN {$products} p ON p.id=u.product_id WHERE u.mode=? AND u.order_id IS NULL AND u.canceled_at IS NULL
                AND u.occurred_at>=? AND u.occurred_at<? GROUP BY u.member_id,u.product_id,p.title ORDER BY u.member_id,u.product_id",
                [$mode, $start, $end])->fetchAll();
            foreach ($bills as $bill) {
                $amount = (int)$bill['amount'];
                if ($amount > Catalog::MAX_CHARGE || (float)$bill['units'] > 4294967295) {
                    throw new DomainException('会員 #' . $bill['member_id'] . ' の月間利用額が上限を超えています。');
                }
                Ledger::lockMember((int)$bill['member_id']);
                Db::run("INSERT INTO {$orders} (ref,mode,member_id,product_id,kind,title,units,days,gross,total,billing_period,started_at,status)
                    VALUES (?,?,?,?,'usage',?,?,0,?,?,?,?,'due')",
                    [bin2hex(random_bytes(16)), $mode, $bill['member_id'], $bill['product_id'], $bill['title'], $bill['units'],
                        $amount, $amount, $period, time()]);
                Db::run("UPDATE {$usage} SET order_id=? WHERE mode=? AND member_id=? AND product_id=? AND order_id IS NULL
                    AND canceled_at IS NULL AND occurred_at>=? AND occurred_at<?",
                    [Db::id(), $mode, $bill['member_id'], $bill['product_id'], $start, $end]);
            }
            Db::run('UPDATE ' . Db::t('cycles') . ' SET closed_at=? WHERE mode=? AND period=?', [time(), $mode, $period]);
            return count($bills);
        });
    }

    public static function consumeTicket(int $order, string $reference, int $qty, string $note = ''): void
    {
        Db::prepare();
        self::validateEntry($reference, $qty, $note);
        Db::transaction(static function () use ($order, $reference, $qty, $note): void {
            $sample = Ledger::order($order);
            if (!$sample || $sample['kind'] !== 'ticket') {
                throw new DomainException('回数券の購入番号を確認してください。');
            }
            Ledger::lockMember((int)$sample['member_id'], true);
            $grants = Db::t('grants');
            $moves = Db::t('ticket_moves');
            $grant = Db::one("SELECT * FROM {$grants} WHERE order_id=? AND mode=? FOR UPDATE", [$order, Stripe::mode()]);
            $previous = Db::one("SELECT qty FROM {$moves} WHERE order_id=? AND reference=?", [$order, $reference]);
            if ($previous && (int)$previous['qty'] === $qty) {
                return;
            }
            if ($previous || !$grant || $grant['revoked'] || ($grant['expires_at'] && (int)$grant['expires_at'] <= time())
                || (int)$grant['remaining'] < $qty) {
                throw new DomainException('受付番号、回数券の残り回数、有効期限を確認してください。');
            }
            Db::run("UPDATE {$grants} SET remaining=remaining-? WHERE order_id=?", [$qty, $order]);
            Db::run("INSERT INTO {$moves} (order_id,reference,qty,note,occurred_at) VALUES (?,?,?,?,?)",
                [$order, $reference, $qty, $note, time()]);
        });
    }

    private static function validateEntry(string $reference, int $qty, string $note): void
    {
        if (!preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $reference) || $qty < 1 || $qty > 1000000 ||
            !preg_match('/\A[^\x00-\x1f\x7f]{0,240}\z/u', $note)) {
            throw new DomainException('受付番号・数量・備考を確認してください。');
        }
    }
}
