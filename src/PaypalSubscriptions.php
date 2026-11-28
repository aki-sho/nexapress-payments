<?php

declare(strict_types=1);

namespace NexaPressPayments;

use RuntimeException;

final class PaypalSubscriptions
{
    private const BASE = '/v1/billing/subscriptions';
    private const SALES = '/v1/payments/sale/';
    private const REFUNDS = '/v1/payments/refund/';

    public static function create(array $order, string $return, string $cancel): array
    {
        $ref = $order['ref'];
        $product = Gateways::paypal('POST', '/v1/catalogs/products', ['name' => $order['title'], 'type' => 'SERVICE'], 'prod-' . $ref);
        $productId = self::requiredId($product, 'PROD-');
        $gross = (int)$order['gross'];
        $first = (int)$order['total'];
        $cycles = $first === $gross ? [] : [self::cycle('TRIAL', 1, 1, $first)];
        $cycles[] = self::cycle('REGULAR', count($cycles) + 1, 0, $gross);
        $plan = Gateways::paypal('POST', '/v1/billing/plans', [
            'product_id' => $productId, 'name' => $order['title'], 'status' => 'ACTIVE', 'billing_cycles' => $cycles,
            'payment_preferences' => ['auto_bill_outstanding' => false, 'payment_failure_threshold' => 1],
        ], 'plan-' . $ref);
        $contract = Gateways::paypal('POST', self::BASE, [
            'plan_id' => self::requiredId($plan, 'P-'), 'custom_id' => $ref,
            'application_context' => [
                'return_url' => $return, 'cancel_url' => $cancel, 'shipping_preference' => 'NO_SHIPPING',
                'user_action' => 'SUBSCRIBE_NOW',
            ],
        ], 'sub-' . $ref);
        return [self::requiredId($contract, 'I-'), WalletPayments::approvalUrl($contract)];
    }

    private static function cycle(string $type, int $sequence, int $cycles, int $amount): array
    {
        return [
            'frequency' => ['interval_unit' => 'MONTH', 'interval_count' => 1],
            'tenure_type' => $type, 'sequence' => $sequence, 'total_cycles' => $cycles,
            'pricing_scheme' => ['fixed_price' => ['value' => (string)$amount, 'currency_code' => 'JPY']],
        ];
    }

    private static function requiredId(array $object, string $prefix): string
    {
        $id = Gateways::id($object['id'] ?? null);
        if (!str_starts_with($id, $prefix)) {
            throw new RuntimeException('Missing PayPal subscription resource ID.');
        }
        return $id;
    }

    private static function details(array $order): array
    {
        $id = WalletPayments::raw($order['checkout'], 'paypal');
        if (!str_starts_with($id, 'I-')) {
            throw new RuntimeException('Missing PayPal subscription ID.');
        }
        $remote = Gateways::paypal('GET', self::BASE . '/' . $id);
        if (($remote['id'] ?? '') !== $id || ($remote['custom_id'] ?? '') !== $order['ref'] ||
            (isset($remote['quantity']) && (string)$remote['quantity'] !== '1')) {
            throw new RuntimeException('The PayPal subscription did not match the order.');
        }
        return $remote;
    }

    public static function cancelPending(array $order): bool
    {
        if (!$order['checkout']) {
            // The approval link was never sent to a buyer.
            return true;
        }
        $remote = self::details($order);
        if (self::hasPayments($remote)) {
            return false;
        }
        if (!in_array($remote['status'] ?? '', ['CANCELLED', 'EXPIRED'], true)) {
            Gateways::paypal('POST', self::BASE . '/' . $remote['id'] . '/cancel', ['reason' => 'Buyer cancelled checkout.']);
            $remote = self::details($order);
        }
        return !self::hasPayments($remote) && in_array($remote['status'] ?? '', ['CANCELLED', 'EXPIRED'], true);
    }

    public static function sync(array $order): string
    {
        $remote = self::details($order);
        return self::syncDetails($order, $remote);
    }

    private static function syncDetails(array $order, array $remote, ?array $notice = null): string
    {
        $state = $remote['status'] ?? '';
        if (in_array($state, ['APPROVAL_PENDING', 'APPROVED'], true)) {
            return $order['status'];
        }
        $state = match ($state) {
            'ACTIVE' => 'active',
            'SUSPENDED' => 'paused',
            'CANCELLED', 'EXPIRED' => 'canceled',
            default => throw new RuntimeException('Unknown PayPal subscription status.'),
        };
        $start = Gateways::timestamp($remote['start_time'] ?? null);
        if (!$start) {
            throw new RuntimeException('Missing PayPal subscription start time.');
        }
        if ($state === 'canceled' && $order['status'] === 'pending' && !self::hasPayments($remote)) {
            Db::transaction(static function () use ($order): void {
                Ledger::lockMember((int)$order['member_id']);
                Ledger::release(Ledger::order((int)$order['id'], true), 'canceled');
            });
            return 'canceled';
        }
        $transactions = [];
        $last = $notice ? Gateways::timestamp($notice['create_time'] ?? null) :
            Gateways::timestamp($remote['billing_info']['last_payment']['time'] ?? null);
        if ($last !== null) {
            $transactions = self::transactions($remote['id'], $last);
            if ($notice) {
                $sale = Gateways::id($notice['id'] ?? null);
                $transactions = array_values(array_filter($transactions, static fn(array $t): bool => ($t['id'] ?? '') === $sale));
                if (!$transactions) {
                    throw new RuntimeException('PayPal has not yet reported the subscription transaction.');
                }
            }
        }
        $subscription = WalletPayments::stored('paypal', $remote['id']);
        return Db::transaction(static function () use ($order, $remote, $state, $start, $transactions, $subscription): string {
            Ledger::lockMember((int)$order['member_id']);
            $initial = Ledger::order((int)$order['id'], true);
            $table = Db::t('subscriptions');
            Db::run("INSERT INTO {$table} (mode,provider_id,initial_order,member_id,product_id,status,cancel_at_end)
                VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),cancel_at_end=VALUES(cancel_at_end)",
                [Stripe::mode(), $subscription, $initial['id'], $initial['member_id'], $initial['product_id'], $state, (int)($state === 'canceled')]);
            $next = Gateways::timestamp($remote['billing_info']['next_billing_time'] ?? null);
            if ($initial['status'] === 'pending' && (int)$initial['total'] === 0 &&
                ($state === 'active' || self::hasPayments($remote))) {
                self::book($initial, $subscription, null, 0, $start, self::periodEnd($start, $start, $next));
                $initial = Ledger::order((int)$initial['id'], true);
            }
            foreach ($transactions as $item) {
                $time = Gateways::timestamp($item['time'] ?? null);
                $sale = Gateways::id($item['id'] ?? null);
                $total = Gateways::yen($item['amount_with_breakdown']['gross_amount'] ?? null);
                if ($time === null || $sale === '' || $total === null || $total < 1 ||
                    !in_array($item['status'] ?? '', ['COMPLETED', 'PARTIALLY_REFUNDED'], true)) {
                    throw new RuntimeException('The PayPal subscription payment is not confirmed.');
                }
                $first = self::monthsElapsed($start, $time) === 0;
                if ($first && !in_array($initial['status'], ['pending', 'paid', 'refunded'], true)) {
                    throw new RuntimeException('The initial PayPal subscription payment did not match an open order.');
                }
                $expected = (int)$initial[$first ? 'total' : 'gross'];
                if ($expected !== $total) {
                    throw new RuntimeException('The PayPal subscription amount did not match the agreed price.');
                }
                $payment = WalletPayments::stored('paypal', $sale);
                $line = $first ? $initial : self::renewal($initial, $subscription, $payment, $total, $time);
                $last = Gateways::timestamp($remote['billing_info']['last_payment']['time'] ?? null);
                $end = self::periodEnd($start, $time, $time === $last ? $next : null);
                self::book($line, $subscription, $payment, $total, $time, $end);
                $initial = Ledger::order((int)$initial['id'], true);
            }
            return $initial['status'];
        });
    }

    private static function hasPayments(array $remote): bool
    {
        return isset($remote['billing_info']['last_payment']['time']);
    }

    private static function transactions(string $id, int $time): array
    {
        $query = http_build_query([
            'start_time' => gmdate('Y-m-d\TH:i:s\Z', $time - 86400),
            'end_time' => gmdate('Y-m-d\TH:i:s\Z', max($time + 60, min(time(), $time + 86400))),
        ], '', '&', PHP_QUERY_RFC3986);
        $remote = Gateways::paypal('GET', self::BASE . '/' . $id . '/transactions?' . $query);
        return array_values(array_filter($remote['transactions'] ?? [], static fn(array $item): bool =>
            in_array($item['status'] ?? '', ['COMPLETED', 'PARTIALLY_REFUNDED'], true)));
    }

    private static function renewal(array $initial, string $subscription, string $payment, int $amount, int $time): array
    {
        $table = Db::t('orders');
        $row = Db::one("SELECT * FROM {$table} WHERE mode=? AND invoice=? FOR UPDATE", [Stripe::mode(), $payment]);
        if ($row) {
            if ($row['subscription'] !== $subscription || (int)$row['member_id'] !== (int)$initial['member_id']) {
                throw new RuntimeException('The PayPal sale was linked to a different contract.');
            }
            return $row;
        }
        $reward = (int)$initial['total'] > 0 ? intdiv((int)$initial['reward'] * $amount, (int)$initial['total']) : 0;
        $product = Catalog::product((int)$initial['product_id']);
        if ($product) {
            $reward = $product['earns_points'] ? intdiv($amount * (int)Db::settings()['points_rate'], 100) : 0;
        }
        Db::run("INSERT INTO {$table} (ref,mode,provider,member_id,product_id,kind,title,units,days,gross,total,
            reward,reward_days,status,subscription,invoice,started_at) VALUES (?,?,?,?,?,'monthly',?,0,0,?,?,?,?,'pending',?,?,?)",
            [bin2hex(random_bytes(16)), Stripe::mode(), 'paypal', $initial['member_id'], $initial['product_id'], $initial['title'],
            $amount, $amount, $reward, $initial['reward_days'], $subscription, $payment, $time]);
        return Ledger::order(Db::id(), true);
    }

    private static function book(array $order, string $subscription, ?string $payment, int $amount, int $time, int $end): void
    {
        Ledger::settle($order, $amount, $payment, $payment, $subscription, $time, $end, $payment === null ? 0 : null);
        $table = Db::t('subscriptions');
        Db::run("UPDATE {$table} SET current_end=GREATEST(COALESCE(current_end,0), ?) WHERE mode=? AND provider_id=?",
            [$end, Stripe::mode(), $subscription]);
    }

    private static function monthsElapsed(int $start, int $time): int
    {
        $months = ((int)gmdate('Y', $time) - (int)gmdate('Y', $start)) * 12 + (int)gmdate('n', $time) - (int)gmdate('n', $start);
        // PayPal's processing time may differ slightly from the scheduled time on the billing day.
        if ($months > 0 && gmdate('Y-m-d', $time) < gmdate('Y-m-d', self::monthAt($start, $months))) {
            $months--;
        }
        return max(0, $months);
    }

    private static function periodEnd(int $start, int $time, ?int $next): int
    {
        $expected = self::monthAt($start, self::monthsElapsed($start, $time) + 1);
        return $next !== null && $next > $time && abs($next - $expected) < 86400 ? $next : $expected;
    }

    private static function monthAt(int $start, int $offset): int
    {
        $month = gmmktime(0, 0, 0, (int)gmdate('n', $start) + $offset, 1, (int)gmdate('Y', $start));
        return gmmktime((int)gmdate('G', $start), (int)gmdate('i', $start), (int)gmdate('s', $start),
            (int)gmdate('n', $month), min((int)gmdate('j', $start), (int)gmdate('t', $month)), (int)gmdate('Y', $month));
    }

    public static function notify(string $type, array $resource): void
    {
        if ($type === 'PAYMENT.SALE.REFUNDED') {
            $refund = Gateways::id($resource['id'] ?? null);
            if ($refund !== '') {
                self::refundNotice($refund);
            }
            return;
        }
        $sale = $type === 'PAYMENT.SALE.COMPLETED';
        if (!$sale && !in_array($type, ['BILLING.SUBSCRIPTION.ACTIVATED', 'BILLING.SUBSCRIPTION.CANCELLED',
            'BILLING.SUBSCRIPTION.SUSPENDED', 'BILLING.SUBSCRIPTION.EXPIRED', 'BILLING.SUBSCRIPTION.PAYMENT.FAILED'], true)) {
            return;
        }
        $id = Gateways::id($sale ? ($resource['billing_agreement_id'] ?? null) : ($resource['id'] ?? null));
        if (!str_starts_with($id, 'I-')) {
            return;
        }
        $order = WalletPayments::byCheckout('paypal', $id);
        if ($order && $order['kind'] === 'monthly') {
            WalletPayments::locked($order, static fn(array $current) =>
                self::syncDetails($current, self::details($current), $sale ? $resource : null));
        }
    }

    public static function refund(array $order, string $payment, int $amount, string $key): void
    {
        $result = Gateways::paypal('POST', self::SALES . $payment . '/refund', [
            'amount' => ['total' => (string)$amount, 'currency' => 'JPY'], 'invoice_number' => $key,
        ], 'sale-' . $key);
        self::recordRefund($result, $payment, $key);
    }

    public static function refundNotice(string $id): void
    {
        $result = Gateways::paypal('GET', self::REFUNDS . $id);
        $payment = Gateways::id($result['sale_id'] ?? null);
        if (($result['id'] ?? '') !== $id || $payment === '') {
            throw new RuntimeException('The PayPal subscription refund could not be linked to its sale.');
        }
        self::recordRefund($result, $payment, $result['invoice_number'] ?? null);
    }

    private static function recordRefund(array $result, string $payment, mixed $request): void
    {
        $id = Gateways::id($result['id'] ?? null);
        if ($id === '' || ($result['sale_id'] ?? '') !== $payment) {
            throw new RuntimeException('The PayPal subscription refund could not be verified.');
        }
        $status = match ($result['state'] ?? '') {
            'completed' => 'succeeded', 'pending' => 'pending', 'failed' => 'failed', 'cancelled' => 'canceled',
            default => throw new RuntimeException('Unknown PayPal subscription refund status.'),
        };
        $money = $result['amount'] ?? [];
        $amount = Gateways::yen(['value' => $money['total'] ?? null, 'currency' => $money['currency'] ?? null]);
        Db::transaction(static fn() => Ledger::recordRefund('paypal', WalletPayments::stored('paypal', $payment),
            WalletPayments::stored('paypal-sale', $id), 'jpy', $amount, $status, $request,
            Gateways::timestamp($result['create_time'] ?? null) ?? time()));
    }
}
