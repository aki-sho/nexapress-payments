<?php

declare(strict_types=1);

namespace NexaPressPayments;

use app\Core\Database;

final class Report
{
    public static function month(string $period): array
    {
        [$start, $end] = Catalog::month($period);
        $mode = Stripe::mode();
        $orders = Db::t('orders');
        $refunds = Db::t('refunds');
        $sales = Db::one("SELECT COUNT(*) AS count,COALESCE(SUM(paid),0) AS sales,COALESCE(SUM(fee),0) AS fee,
            COALESCE(SUM(paid>0 AND fee IS NULL),0) AS missing,COALESCE(SUM(coupon_discount),0) AS discounts,COALESCE(SUM(points),0) AS points
            FROM {$orders} WHERE mode=? AND paid_at>=? AND paid_at<?", [$mode, $start, $end]);
        $sales['refund'] = Db::run("SELECT COALESCE(SUM(amount),0) FROM {$refunds}
            WHERE mode=? AND status='succeeded' AND created_at>=? AND created_at<?", [$mode, $start, $end])->fetchColumn();
        $sales['kinds'] = Db::run("SELECT kind,COUNT(*) AS count,SUM(paid) AS sales FROM {$orders}
            WHERE mode=? AND paid_at>=? AND paid_at<? GROUP BY kind", [$mode, $start, $end])->fetchAll();
        $sales['payouts'] = Db::run('SELECT * FROM ' . Db::t('payouts') .
            ' WHERE mode=? AND arrival_at>=? AND arrival_at<? ORDER BY arrival_at DESC, provider_id',
            [$mode, $start, $end])->fetchAll();
        return $sales;
    }

    public static function ordersForMonth(string $period): array
    {
        [$start, $end] = Catalog::month($period);
        return Db::run('SELECT id,member_id,title,kind,paid_at,gross,coupon_discount,points,paid,refunded,fee,provider FROM ' . Db::t('orders') .
            ' WHERE mode=? AND paid_at>=? AND paid_at<? ORDER BY paid_at,id', [Stripe::mode(), $start, $end])->fetchAll();
    }

    public static function orders(int $member, int $page, bool $admin = false): array
    {
        $orders = Db::t('orders');
        $filter = $admin && $member === 0 ? '' : ' AND o.member_id=?';
        $values = $filter === '' ? [Stripe::mode()] : [Stripe::mode(), $member];
        $count = (int)Db::run("SELECT COUNT(*) FROM {$orders} o WHERE o.mode=?{$filter}", $values)->fetchColumn();
        $pages = max(1, (int)ceil($count / 30));
        $page = min($pages, max(1, $page));
        $offset = ($page - 1) * 30;
        $members = Database::table('nxm_members');
        $grants = Db::t('grants');
        $refunds = Db::t('refunds');
        $rows = Db::run("SELECT o.*,m.display_name,g.remaining,g.expires_at AS grant_end,g.revoked,
                (SELECT COALESCE(SUM(r.amount),0) FROM {$refunds} r WHERE r.order_id=o.id
                    AND r.status IN ('requested','pending','requires_action','succeeded')) AS refund_reserved
            FROM {$orders} o LEFT JOIN {$members} m ON m.id=o.member_id LEFT JOIN {$grants} g ON g.order_id=o.id
            WHERE o.mode=?{$filter} ORDER BY o.id DESC LIMIT 30 OFFSET {$offset}", $values)->fetchAll();
        return ['rows' => $rows, 'page' => $page, 'pages' => $pages];
    }

    public static function member(int $member): array
    {
        $mode = Stripe::mode();
        $orders = Db::t('orders');
        $products = Db::t('products');
        return [
            'bills' => Db::run("SELECT * FROM {$orders} WHERE mode=? AND member_id=? AND status IN ('pending','due')
                AND (kind<>'monthly' OR subscription IS NULL) ORDER BY id DESC", [$mode, $member])->fetchAll(),
            'subscriptions' => Db::run('SELECT s.*,p.title,o.provider FROM ' . Db::t('subscriptions') . " s JOIN {$products} p ON p.id=s.product_id
                JOIN {$orders} o ON o.id=s.initial_order
                WHERE s.mode=? AND s.member_id=? ORDER BY initial_order DESC", [$mode, $member])->fetchAll(),
            'grants' => Db::run('SELECT g.*,o.title,o.kind FROM ' . Db::t('grants') . " g JOIN {$orders} o ON o.id=g.order_id
                WHERE g.mode=? AND g.member_id=? AND g.revoked=0 AND (g.expires_at IS NULL OR g.expires_at>?)
                AND (g.remaining IS NULL OR g.remaining>0) ORDER BY g.order_id DESC", [$mode, $member, time()])->fetchAll(),
            'moves' => self::moves($member),
            'points' => Ledger::points($member),
            'has_customer' => Db::one('SELECT provider_id FROM ' . Db::t('customers') . ' WHERE mode=? AND member_id=?', [$mode, $member]) !== null,
        ];
    }

    public static function moves(int $member): array
    {
        return Db::run('SELECT * FROM ' . Db::t('point_moves') . ' WHERE mode=? AND member_id=? ORDER BY id DESC LIMIT 50',
            [Stripe::mode(), $member])->fetchAll();
    }

    public static function billing(): array
    {
        $mode = Stripe::mode();
        $products = Db::t('products');
        return [
            'usage' => Db::run('SELECT u.*,p.title FROM ' . Db::t('usage') . " u JOIN {$products} p ON p.id=u.product_id
                WHERE u.mode=? ORDER BY u.id DESC LIMIT 50", [$mode])->fetchAll(),
            'cycles' => Db::run('SELECT period,closed_at FROM ' . Db::t('cycles') .
                ' WHERE mode=? ORDER BY period DESC LIMIT 24', [$mode])->fetchAll(),
            'tickets' => Db::run('SELECT t.*,o.member_id,o.title FROM ' . Db::t('ticket_moves') . ' t JOIN ' . Db::t('orders') .
                ' o ON o.id=t.order_id WHERE o.mode=? ORDER BY t.id DESC LIMIT 50', [$mode])->fetchAll(),
        ];
    }

    public static function refunds(int $member): array
    {
        $orders = Db::t('orders');
        $condition = $member > 0 ? ' AND o.member_id=?' : '';
        return Db::run('SELECT r.*,o.title,o.provider FROM ' . Db::t('refunds') . " r JOIN {$orders} o ON o.id=r.order_id
            WHERE r.mode=?{$condition} ORDER BY r.id DESC LIMIT 50", $member > 0 ? [Stripe::mode(), $member] : [Stripe::mode()])->fetchAll();
    }
}
