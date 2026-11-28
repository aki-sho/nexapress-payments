<?php

declare(strict_types=1);

namespace NexaPressPayments;

use app\Core\Database;
use DomainException;
use RuntimeException;

final class Ledger
{
    public static function lockMember(int $id, bool $active = false): ?array
    {
        $row = Db::one('SELECT id, email, verified_at, disabled_at, session_version FROM ' . Database::table('nxm_members') .
            ' WHERE id = ? FOR UPDATE', [$id]);
        if ($active && (!$row || $row['verified_at'] === null || $row['disabled_at'] !== null)) {
            throw new DomainException('有効な会員アカウントが必要です。');
        }
        return $row;
    }

    public static function order(int $id, bool $lock = false): ?array
    {
        return Db::one('SELECT * FROM ' . Db::t('orders') . ' WHERE id = ? AND mode = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$id, Stripe::mode()]);
    }

    public static function byRef(string $ref): ?array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $ref)) {
            return null;
        }
        return Db::one('SELECT * FROM ' . Db::t('orders') . ' WHERE ref = ? AND mode = ?', [$ref, Stripe::mode()]);
    }

    public static function reserve(array $member, int $productId, int $billId, string $code, int $points, string $provider = 'stripe'): array
    {
        $settings = Db::settings();
        return Db::transaction(static function () use ($member, $productId, $billId, $code, $points, $provider, $settings): array {
            $memberId = (int)$member['id'];
            $account = self::lockMember($memberId, true);
            if ((int)$account['session_version'] !== (int)$member['session_version']) {
                throw new DomainException('会員情報が更新されました。ログインし直してください。');
            }
            $mode = Stripe::mode();
            $orders = Db::t('orders');
            $bill = $billId > 0 ? self::order($billId, true) : null;
            if ($billId > 0 && (!$bill || (int)$bill['member_id'] !== $memberId ||
                $bill['kind'] !== 'usage' || !in_array($bill['status'], ['due','pending'], true))) {
                throw new DomainException('支払える利用明細を選んでください。');
            }
            if ($bill) {
                if ($bill['status'] === 'pending') {
                    return self::resume($bill, $provider);
                }
                $productId = (int)$bill['product_id'];
            } else {
                $pending = Db::one("SELECT * FROM {$orders} WHERE mode = ? AND member_id = ? AND product_id = ?
                    AND billing_period IS NULL AND status = 'pending' ORDER BY id DESC LIMIT 1 FOR UPDATE",
                    [$mode, $memberId, $productId]);
                if ($pending) {
                    return self::resume($pending, $provider);
                }
            }
            $product = Db::one('SELECT * FROM ' . Db::t('products') . ' WHERE id = ? FOR UPDATE', [$productId]);
            if (!$product || (!$bill && (!$product['active'] || $product['kind'] === 'usage'))) {
                throw new DomainException('現在申し込める商品を選んでください。');
            }
            $kind = $bill['kind'] ?? $product['kind'];
            if (!Gateways::supports($provider, $kind)) {
                throw new DomainException('この商品で利用できる決済方法を選んでください。');
            }
            if ($kind === 'monthly') {
                $subscription = Db::one('SELECT provider_id FROM ' . Db::t('subscriptions') . "
                    WHERE mode = ? AND member_id = ? AND product_id = ?
                    AND status IN ('active','trialing','past_due','incomplete','unpaid','paused') LIMIT 1", [$mode, $memberId, $productId]);
                if ($subscription) {
                    throw new DomainException('この月額プランには既に契約があります。');
                }
            }
            if ($kind === 'single') {
                $owned = Db::one('SELECT order_id FROM ' . Db::t('grants') . '
                    WHERE mode = ? AND member_id = ? AND product_id = ? AND revoked = 0 LIMIT 1', [$mode, $memberId, $productId]);
                if ($owned) {
                    throw new DomainException('この商品は購入済みです。');
                }
            }
            $gross = (int)($bill['gross'] ?? $product['price']);
            [$coupon, $discount] = self::discount($code, $productId, $memberId, $gross);
            if ($points > 0 && (!$product['accepts_points'] || ($discount > 0 && !$settings['coupon_stack']))) {
                throw new DomainException('この支払いにポイントを適用できません。');
            }
            if ($points > $gross - $discount) {
                throw new DomainException('利用ポイントが支払い金額を超えています。');
            }
            $total = $gross - $discount - $points;
            if ($total > 0 && $total < Catalog::MIN_CHARGE) {
                throw new DomainException('割引後のお支払い金額は50円以上、または0円にしてください。');
            }
            $reward = $product['earns_points'] ? intdiv($total * (int)$settings['points_rate'], 100) : 0;
            $ref = $bill['ref'] ?? bin2hex(random_bytes(16));
            $now = time();
            $expires = $now + 3600;
            $values = [$gross, $total, $coupon, $discount, $points, $reward, (int)$settings['points_days'], $now, $expires];
            if ($bill) {
                $id = (int)$bill['id'];
                Db::run("UPDATE {$orders} SET gross=?, total=?, coupon_id=?, coupon_discount=?, points=?, reward=?,
                    reward_days=?, started_at=?, expires_at=?, provider=?, status='pending' WHERE id=?", [...$values, $provider, $id]);
            } else {
                Db::run("INSERT INTO {$orders} (ref,mode,member_id,product_id,kind,title,units,days,gross,total,
                    coupon_id,coupon_discount,points,reward,reward_days,started_at,expires_at,provider,status)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'pending')",
                    [$ref, $mode, $memberId, $productId, $kind, $product['title'], $product['units'], $product['days'], ...$values, $provider]);
                $id = Db::id();
            }
            if ($points > 0) {
                self::reservePoints($memberId, $id, $points, $now);
            }
            return self::order($id);
        });
    }

    private static function resume(array $order, string $provider): array
    {
        if ($order['provider'] !== $provider) {
            throw new DomainException('購入履歴から前回の申込を確認してください。決済方法の変更は前回の申込を取り消してから行えます。');
        }
        return $order;
    }

    private static function discount(string $code, int $product, int $member, int $gross): array
    {
        if ($code === '') {
            return [null, 0];
        }
        $coupon = Db::one('SELECT * FROM ' . Db::t('coupons') . ' WHERE code = ? FOR UPDATE', [strtoupper($code)]);
        if (!$coupon || !$coupon['active'] || ($coupon['expires_at'] !== null && (int)$coupon['expires_at'] <= time())
            || ($coupon['product_id'] !== null && (int)$coupon['product_id'] !== $product)) {
            throw new DomainException('利用できるクーポンを確認してください。');
        }
        $orders = Db::t('orders');
        $count = Db::one("SELECT COUNT(*) AS total, COALESCE(SUM(member_id = ?),0) AS own FROM {$orders}
            WHERE mode = ? AND coupon_id = ? AND status IN ('pending','paid','refunded') FOR UPDATE",
            [$member, Stripe::mode(), $coupon['id']]);
        $before = $coupon['first_only'] && Db::one("SELECT id FROM {$orders}
            WHERE mode = ? AND member_id = ? AND status IN ('pending','paid','refunded') LIMIT 1 FOR UPDATE", [Stripe::mode(), $member]);
        if ($before || ($coupon['total_limit'] && (int)$count['total'] >= (int)$coupon['total_limit'])
            || ($coupon['member_limit'] && (int)$count['own'] >= (int)$coupon['member_limit'])) {
            throw new DomainException('このクーポンの利用条件を確認してください。');
        }
        $value = (int)$coupon['discount_value'];
        return [(int)$coupon['id'], min($gross, $coupon['discount_type'] === 'percent' ? intdiv($gross * $value, 100) : $value)];
    }

    public static function points(int $member): array
    {
        return Db::one('SELECT COALESCE(SUM(remaining),0) AS balance, MIN(expires_at) AS next_expiry FROM ' . Db::t('point_lots') .
            ' WHERE mode = ? AND member_id = ? AND remaining > 0 AND expires_at > ?', [Stripe::mode(), $member, time()]);
    }

    private static function reservePoints(int $member, int $order, int $amount, int $now): void
    {
        $lots = Db::t('point_lots');
        $uses = Db::t('point_uses');
        $rows = Db::run("SELECT id, remaining FROM {$lots} WHERE mode = ? AND member_id = ?
            AND remaining > 0 AND expires_at > ? ORDER BY expires_at,id FOR UPDATE",
            [Stripe::mode(), $member, $now])->fetchAll();
        $left = $amount;
        foreach ($rows as $row) {
            $take = min($left, (int)$row['remaining']);
            Db::run("UPDATE {$lots} SET remaining = remaining - ? WHERE id = ?", [$take, $row['id']]);
            Db::run("INSERT INTO {$uses} (order_id,lot_id,qty) VALUES (?,?,?)", [$order, $row['id'], $take]);
            $left -= $take;
            if ($left === 0) {
                self::move($member, $order, 'reserve', -$amount, '支払いに使うポイントを確保');
                return;
            }
        }
        throw new DomainException('利用できるポイント残高をご確認ください。');
    }

    private static function restorePoints(array $order): void
    {
        $lots = Db::t('point_lots');
        $uses = Db::t('point_uses');
        $rows = Db::run("SELECT l.*, u.qty FROM {$uses} u JOIN {$lots} l ON l.id = u.lot_id WHERE u.order_id = ? FOR UPDATE",
            [$order['id']])->fetchAll();
        $credit = 0;
        foreach ($rows as $lot) {
            $amount = min((int)$lot['qty'], max(0, (int)$lot['initial_points'] - (int)$lot['retracted'] - (int)$lot['remaining']));
            if ((int)$lot['expires_at'] > time() && $amount > 0) {
                Db::run("UPDATE {$lots} SET remaining = remaining + ? WHERE id = ?", [$amount, $lot['id']]);
                $credit += $amount;
            }
        }
        Db::run("DELETE FROM {$uses} WHERE order_id = ?", [$order['id']]);
        if ($credit > 0) {
            self::move((int)$order['member_id'], (int)$order['id'], 'restore', $credit, '確保したポイントを返還');
        }
    }

    private static function addPoints(int $member, ?int $order, int $points, int $expires, string $reason, ?string $grantKey = null): void
    {
        if ($points <= 0 || $expires <= time()) {
            return;
        }
        Db::run('INSERT INTO ' . Db::t('point_lots') . ' (mode,member_id,source_order,initial_points,remaining,expires_at,grant_key)
            VALUES (?,?,?,?,?,?,?)', [Stripe::mode(), $member, $order, $points, $points, $expires, $grantKey]);
        self::move($member, $order, 'earn', $points, $reason);
    }

    private static function move(int $member, ?int $order, string $type, int $delta, string $message): void
    {
        Db::run('INSERT INTO ' . Db::t('point_moves') . ' (mode,member_id,order_id,kind,delta,description,created_at)
            VALUES (?,?,?,?,?,?,?)', [Stripe::mode(), $member, $order, $type, $delta, $message, time()]);
    }

    public static function campaign(int $member, int $amount, int $days, string $reason, string $key): void
    {
        Db::transaction(static function () use ($member, $amount, $days, $reason, $key): void {
            self::lockMember($member, true);
            if (!Db::one('SELECT id FROM ' . Db::t('point_lots') . ' WHERE mode=? AND grant_key=?', [Stripe::mode(), $key])) {
                self::addPoints($member, null, $amount, time() + $days * 86400, $reason, $key);
            }
        });
    }

    public static function release(array $order, string $status): void
    {
        if ($order['status'] !== 'pending') {
            return;
        }
        self::restorePoints($order);
        $orders = Db::t('orders');
        if ($order['billing_period'] !== null) {
            Db::run("UPDATE {$orders} SET status='due', ref=?, total=gross, coupon_id=NULL, coupon_discount=0,
                points=0, reward=0, checkout=NULL, checkout_url=NULL, expires_at=NULL WHERE id=?",
                [bin2hex(random_bytes(16)), $order['id']]);
            return;
        }
        Db::run("UPDATE {$orders} SET status=?, checkout_url=NULL WHERE id=?", [$status, $order['id']]);
    }

    public static function settle(array $order, int $amount, ?string $intent, ?string $invoice, ?string $subscription,
        int $paidAt, ?int $subscriptionEnd, ?int $fee): void
    {
        if (in_array($order['status'], ['paid','refunded'], true)) {
            if ((int)$order['paid'] !== $amount || ($intent !== null && $order['intent'] !== null && $order['intent'] !== $intent)
                || ($invoice !== null && $order['invoice'] !== null && $order['invoice'] !== $invoice)) {
                throw new RuntimeException('A different provider payment is already linked to this order.');
            }
            if ($fee !== null) {
                Db::run('UPDATE ' . Db::t('orders') . ' SET fee=? WHERE id=?', [$fee, $order['id']]);
            }
            return;
        }
        if ($order['status'] !== 'pending' || $amount !== (int)$order['total'] || ($amount > 0 && $intent === null)) {
            throw new RuntimeException('The confirmed payment did not match the reserved order.');
        }
        $id = (int)$order['id'];
        $member = (int)$order['member_id'];
        Db::run('UPDATE ' . Db::t('orders') . " SET status='paid', paid=?, intent=?, invoice=?, subscription=?,
            paid_at=?, fee=?, checkout_url=NULL WHERE id=?", [$amount, $intent, $invoice, $subscription, $paidAt, $fee, $id]);
        if ($order['kind'] !== 'usage') {
            $expiry = match ($order['kind']) {
                'monthly' => $subscriptionEnd ?? throw new RuntimeException('Missing subscription billing period.'),
                'pass' => $paidAt + (int)$order['days'] * 86400,
                'ticket' => $order['days'] ? $paidAt + (int)$order['days'] * 86400 : null,
                default => null,
            };
            $remaining = $order['kind'] === 'ticket' ? (int)$order['units'] : null;
            Db::run('INSERT INTO ' . Db::t('grants') . ' (order_id,mode,member_id,product_id,expires_at,remaining)
                VALUES (?,?,?,?,?,?)', [$id, Stripe::mode(), $member, $order['product_id'], $expiry, $remaining]);
        }
        if ($order['points']) {
            self::move($member, $id, 'spend', 0, '支払いに使用したポイントを確定');
        }
        self::addPoints($member, $id, (int)$order['reward'], $paidAt + (int)$order['reward_days'] * 86400, '購入特典');
    }

    public static function applyRefund(array $object): void
    {
        $intent = Stripe::id($object['payment_intent'] ?? null, 'pi_');
        $refundId = Stripe::id($object['id'] ?? null, 're_');
        self::recordRefund('stripe', $intent, $refundId, $object['currency'] ?? null, $object['amount'] ?? null,
            $object['status'] ?? 'pending', $object['metadata']['nxp_refund'] ?? null, (int)($object['created'] ?? time()));
    }

    public static function recordRefund(string $provider, string $intent, string $refundId, mixed $currency,
        mixed $amount, string $status, mixed $request, int $created): void
    {
        $orders = Db::t('orders');
        $sample = $intent !== '' ? Db::one("SELECT id,member_id FROM {$orders} WHERE mode=? AND provider=? AND intent=?",
            [Stripe::mode(), $provider, $intent]) : null;
        if (!$sample) {
            if ($request) {
                throw new RuntimeException('Refund arrived before the payment record.');
            }
            return;
        }
        if ($refundId === '' || $currency !== 'jpy' || !is_int($amount) || $amount < 1) {
            throw new RuntimeException('The refund could not be matched to the payment.');
        }
        self::lockMember((int)$sample['member_id']);
        $order = self::order((int)$sample['id'], true);
        $refunds = Db::t('refunds');
        $request = is_string($request) && preg_match('/\A[a-f0-9]{32}\z/', $request) ? $request : null;
        if (!in_array($status, ['pending','requires_action','succeeded','failed','canceled'], true)) {
            throw new RuntimeException('The refund status is unknown.');
        }
        $existing = Db::one("SELECT * FROM {$refunds} WHERE mode=? AND (provider_id=? OR request_key=?) FOR UPDATE",
            [Stripe::mode(), $refundId, $request]);
        if ($existing) {
            if ((int)$existing['order_id'] !== (int)$order['id'] || (int)$existing['amount'] !== $amount ||
                ($existing['provider_id'] !== null && $existing['provider_id'] !== $refundId)) {
                throw new RuntimeException('The refund did not match its original request.');
            }
            if (($existing['status'] === 'succeeded' && $status !== 'succeeded') ||
                (in_array($existing['status'], ['failed','canceled'], true) && in_array($status, ['pending','requires_action'], true))) {
                return;
            }
            Db::run("UPDATE {$refunds} SET provider_id=?, status=? WHERE id=?", [$refundId, $status, $existing['id']]);
        } else {
            Db::run("INSERT INTO {$refunds} (mode,provider_id,request_key,order_id,amount,status,created_at)
                VALUES (?,?,?,?,?,?,?)", [Stripe::mode(), $refundId, $request, $order['id'], $amount, $status, $created]);
        }
        $confirmed = (int)Db::run("SELECT COALESCE(SUM(amount),0) FROM {$refunds} WHERE order_id=? AND status='succeeded'",
            [$order['id']])->fetchColumn();
        if ($confirmed > (int)$order['paid']) {
            throw new RuntimeException('The refund total exceeded the settled payment.');
        }
        if ($confirmed <= (int)$order['refunded']) {
            return;
        }
        $full = $confirmed === (int)$order['paid'];
        Db::run("UPDATE {$orders} SET refunded=?,status=? WHERE id=?", [$confirmed, $full ? 'refunded' : 'paid', $order['id']]);
        $lots = Db::t('point_lots');
        $lot = Db::one("SELECT * FROM {$lots} WHERE source_order=? FOR UPDATE", [$order['id']]);
        if ($lot) {
            $target = intdiv((int)$lot['initial_points'] * $confirmed, (int)$order['paid']);
            $reclaimed = min((int)$lot['remaining'], max(0, $target - (int)$lot['retracted']));
            Db::run("UPDATE {$lots} SET retracted=?,remaining=remaining-? WHERE id=?", [$target, $reclaimed, $lot['id']]);
            if ($reclaimed > 0) {
                self::move((int)$order['member_id'], (int)$order['id'], 'refund', -$reclaimed, '返金に伴う購入特典の調整');
            }
        }
        if ($full) {
            Db::run('UPDATE ' . Db::t('grants') . ' SET revoked=1 WHERE order_id=?', [$order['id']]);
            self::restorePoints($order);
        }
    }
}
