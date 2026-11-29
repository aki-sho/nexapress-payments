<?php

declare(strict_types=1);

namespace NexaPressPayments;

use DomainException;
use RuntimeException;

final class Payments
{
    public static function customer(int $member, ?string $email = null): string
    {
        $customers = Db::t('customers');
        $current = Db::one("SELECT provider_id FROM {$customers} WHERE member_id = ? AND mode = ?", [$member, Stripe::mode()]);
        if ($current) {
            return $current['provider_id'];
        }
        if ($email === null) {
            throw new DomainException('決済契約はまだありません。');
        }
        $scope = substr(hash('sha256', Db::settings()['site_url']), 0, 24);
        // Mutable fields such as the email address are kept out of the creation key's payload.
        $created = Stripe::request('POST', 'customers', ['metadata' => ['nxp_site' => $scope, 'nxp_member' => (string)$member]],
            'nxp-customer-' . $scope . '-' . $member);
        $id = Stripe::id($created, 'cus_');
        if ($id === '') {
            throw new RuntimeException('Stripe customer ID is missing.');
        }
        Db::run("INSERT INTO {$customers} (member_id, mode, provider_id) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE member_id=member_id",
            [$member, Stripe::mode(), $id]);
        return self::customer($member);
    }

    public static function start(array $member, int $product, int $bill, string $coupon, int $points, string $provider = 'stripe'): ?string
    {
        if (!Gateways::configured($provider)) {
            throw new DomainException('この決済方法を利用するにはサイト管理者の接続設定が必要です。');
        }
        if ($provider === 'paypal' && !PaypalConnection::checkoutReady()) {
            throw new DomainException('PayPalで新たに申し込むにはサイト管理者による接続の再確認が必要です。');
        }
        $order = Ledger::reserve($member, $product, $bill, $coupon, $points, $provider);
        if ($provider !== 'stripe') {
            return WalletPayments::start($order);
        }
        if ((int)$order['total'] === 0 && $order['kind'] !== 'monthly') {
            Db::transaction(static function () use ($order): void {
                Ledger::lockMember((int)$order['member_id']);
                $locked = Ledger::order((int)$order['id'], true);
                Ledger::settle($locked, 0, null, null, null, time(), null, 0);
            });
            return null;
        }
        if ($order['checkout']) {
            if ((int)$order['expires_at'] > time() && $order['checkout_url']) {
                return Stripe::redirectUrl($order['checkout_url'], 'checkout.stripe.com');
            }
            $state = Stripe::request('GET', 'checkout/sessions/' . $order['checkout']);
            if (($state['status'] ?? '') === 'expired') {
                self::release($order, 'canceled', $order['checkout']);
                throw new DomainException('前回の決済リンクは期限切れです。改めて申し込めます。');
            }
            throw new DomainException('前回の支払い状況を確認中です。購入履歴をご確認ください。');
        }
        $site = Db::settings()['site_url'];
        $monthly = $order['kind'] === 'monthly';
        $customer = self::customer((int)$member['id'], $member['email']);
        $metadata = ['nxp_ref' => $order['ref']];
        $price = [
            'currency' => 'jpy',
            'unit_amount' => $monthly ? (int)$order['gross'] : (int)$order['total'],
            'product_data' => ['name' => $order['title']],
        ];
        if ($monthly) {
            $price['recurring'] = ['interval' => 'month'];
        }
        $arguments = [
            'mode' => $monthly ? 'subscription' : 'payment',
            'customer' => $customer,
            'payment_method_types' => ['card'],
            'client_reference_id' => $order['ref'],
            'metadata' => $metadata,
            'line_items' => [['quantity' => 1, 'price_data' => $price]],
            'expires_at' => (int)$order['expires_at'],
            'success_url' => $site . '/payments/account?status=return',
            'cancel_url' => $site . '/payments/account',
        ];
        if ($monthly) {
            $arguments['payment_method_collection'] = 'always';
            $arguments['subscription_data'] = ['metadata' => $metadata];
            $discount = (int)$order['gross'] - (int)$order['total'];
            if ($discount > 0) {
                $coupon = Stripe::request('POST', 'coupons', ['duration' => 'once', 'amount_off' => $discount, 'currency' => 'jpy',
                    'name' => 'NexaPress 初回割引'], 'nxp-coupon-' . $order['ref']);
                $couponId = $coupon['id'] ?? '';
                if (!is_string($couponId) || !preg_match('/\A[A-Za-z0-9_]{1,180}\z/', $couponId)) {
                    throw new RuntimeException('Stripe coupon ID is missing.');
                }
                $arguments['discounts'] = [['coupon' => $couponId]];
            }
        } else {
            $arguments['payment_intent_data'] = ['metadata' => $metadata];
        }
        try {
            $session = Stripe::request('POST', 'checkout/sessions', $arguments, 'nxp-checkout-' . $order['ref']);
        } catch (StripeError $error) {
            if ($error->httpStatus === 400) {
                self::release($order, 'failed', null);
            }
            throw $error;
        }
        $checkout = Stripe::id($session, 'cs_');
        $url = Stripe::redirectUrl($session['url'] ?? null, 'checkout.stripe.com');
        if ($checkout === '') {
            throw new RuntimeException('Stripe checkout session ID is missing.');
        }
        Db::run('UPDATE ' . Db::t('orders') . ' SET checkout=?, checkout_url=? WHERE id=? AND ref=? AND status=' .
            "'pending' AND (checkout IS NULL OR checkout=?)", [$checkout, $url, $order['id'], $order['ref'], $checkout]);
        return $url;
    }

    public static function abort(int $member, int $id): void
    {
        $order = Ledger::order($id);
        if (!$order || (int)$order['member_id'] !== $member || $order['status'] !== 'pending') {
            throw new DomainException('決済中の申込を選択してください。');
        }
        if ($order['provider'] !== 'stripe') {
            WalletPayments::abort($order);
            return;
        }
        if (!$order['checkout']) {
            throw new DomainException('決済中の申込を選択してください。');
        }
        $session = Stripe::request('GET', 'checkout/sessions/' . $order['checkout']);
        if (($session['status'] ?? '') === 'open') {
            $session = Stripe::request('POST', 'checkout/sessions/' . $order['checkout'] . '/expire', [], 'nxp-expire-' . $order['ref']);
        }
        if (($session['status'] ?? '') !== 'expired') {
            throw new DomainException('決済の状態が更新されました。購入履歴をご確認ください。');
        }
        self::release($order, 'canceled', $order['checkout']);
    }

    private static function release(array $order, string $state, ?string $checkout): void
    {
        Db::transaction(static function () use ($order, $state, $checkout): void {
            Ledger::lockMember((int)$order['member_id']);
            $locked = Ledger::order((int)$order['id'], true);
            if ($locked && $locked['ref'] === $order['ref'] && ($locked['checkout'] === null || $locked['checkout'] === $checkout)
                && $locked['subscription'] === null) {
                Ledger::release($locked, $state);
            }
        });
    }

    public static function portal(int $member): string
    {
        $session = Stripe::request('POST', 'billing_portal/sessions',
            ['customer' => self::customer($member), 'return_url' => Db::settings()['site_url'] . '/payments/account']);
        return Stripe::redirectUrl($session['url'] ?? null, 'billing.stripe.com');
    }

    public static function notify(array $event): void
    {
        $events = Db::t('events');
        $mode = Stripe::mode();
        $eventId = $event['id'];
        if (Db::one("SELECT provider_id FROM {$events} WHERE mode=? AND provider_id=?", [$mode, $eventId])) {
            return;
        }
        $object = $event['data']['object'] ?? null;
        if (!is_array($object)) {
            throw new RuntimeException('Stripe event is missing an object.');
        }
        $type = $event['type'];
        $subscription = null;
        if (in_array($type, ['invoice.paid','invoice.payment_failed','customer.subscription.updated','customer.subscription.deleted'], true)) {
            $raw = str_starts_with($type, 'invoice.')
                ? ($object['subscription'] ?? $object['parent']['subscription_details']['subscription'] ?? null)
                : $object;
            $id = Stripe::id($raw, 'sub_');
            if ($id !== '') {
                $subscription = Stripe::request('GET', 'subscriptions/' . $id);
            }
        }
        if (in_array($type, ['refund.created','refund.updated','refund.failed'], true)) {
            $id = Stripe::id($object, 're_');
            if ($id !== '') {
                $object = Stripe::request('GET', 'refunds/' . $id);
            }
        }
        if (in_array($type, ['payout.created','payout.updated','payout.paid','payout.failed','payout.canceled'], true)) {
            $id = Stripe::id($object, 'po_');
            if ($id !== '') {
                $object = Stripe::request('GET', 'payouts/' . $id);
            }
        }
        $intent = Stripe::id($object['payment_intent'] ?? $object['payments']['data'][0]['payment']['payment_intent'] ?? null, 'pi_');
        $ref = $object['metadata']['nxp_ref'] ?? $object['client_reference_id'] ?? null;
        $tracked = ($subscription && !empty($subscription['metadata']['nxp_ref'])) || (is_string($ref) && Ledger::byRef($ref));
        $fee = ($intent !== '' && $tracked && in_array($type, ['invoice.paid','checkout.session.completed','checkout.session.async_payment_succeeded'], true))
            ? self::fee($intent) : null;
        Db::transaction(static function () use ($events, $mode, $eventId, $object, $subscription, $type, $intent, $fee, $event): void {
            $insert = Db::run("INSERT INTO {$events} (mode,provider_id,processed_at) VALUES (?,?,?)
                ON DUPLICATE KEY UPDATE processed_at=processed_at", [$mode, $eventId, time()]);
            if ($insert->rowCount() === 0) {
                return;
            }
            $when = max(1, min(time(), (int)($event['created'] ?? time())));
            switch ($type) {
                case 'checkout.session.completed':
                case 'checkout.session.async_payment_succeeded':
                    self::completeSession($object, $intent, $fee, $when);
                    break;
                case 'checkout.session.expired':
                case 'checkout.session.async_payment_failed':
                    $order = self::linkedOrder($object['metadata']['nxp_ref'] ?? null);
                    $checkout = Stripe::id($object, 'cs_');
                    if ($order && $checkout !== '' && ($order['checkout'] === null || $order['checkout'] === $checkout) &&
                        $order['subscription'] === null && self::hasCustomer($order, $object['customer'] ?? null)) {
                        Ledger::release($order, $type === 'checkout.session.expired' ? 'canceled' : 'failed');
                    }
                    break;
                case 'payment_intent.payment_failed':
                    $order = self::linkedOrder($object['metadata']['nxp_ref'] ?? null);
                    if ($order && (int)$order['total'] === (int)($object['amount'] ?? -1) &&
                        ($object['currency'] ?? '') === 'jpy' && self::hasCustomer($order, $object['customer'] ?? null)) {
                        Db::run('UPDATE ' . Db::t('orders') . ' SET failure_at=? WHERE id=? AND status=' . "'pending'", [$when, $order['id']]);
                    }
                    break;
                case 'invoice.paid':
                case 'invoice.payment_failed':
                    if ($subscription) {
                        self::invoice($object, $subscription, $type === 'invoice.paid', $intent, $fee, $when);
                    }
                    break;
                case 'customer.subscription.updated':
                case 'customer.subscription.deleted':
                    if ($subscription) {
                        self::saveSubscription($subscription);
                    }
                    break;
                case 'refund.created':
                case 'refund.updated':
                case 'refund.failed':
                    Ledger::applyRefund($object);
                    break;
                case 'payout.created':
                case 'payout.updated':
                case 'payout.paid':
                case 'payout.failed':
                case 'payout.canceled':
                    self::payout($object);
                    break;
            }
        });
    }

    private static function linkedOrder(mixed $ref): ?array
    {
        $sample = is_string($ref) ? Ledger::byRef($ref) : null;
        if (!$sample || $sample['provider'] !== 'stripe') {
            return null;
        }
        Ledger::lockMember((int)$sample['member_id']);
        $order = Ledger::order((int)$sample['id'], true);
        return ($order['ref'] ?? '') === $ref ? $order : null;
    }

    private static function hasCustomer(array $order, mixed $raw): bool
    {
        $candidate = Stripe::id($raw, 'cus_');
        $found = Db::one('SELECT provider_id FROM ' . Db::t('customers') . ' WHERE member_id=? AND mode=?',
            [$order['member_id'], Stripe::mode()]);
        return $candidate !== '' && $found && $candidate === $found['provider_id'];
    }

    private static function completeSession(array $object, string $intent, ?int $fee, int $when): void
    {
        $order = self::linkedOrder($object['metadata']['nxp_ref'] ?? null);
        if (!$order) {
            return;
        }
        $checkout = Stripe::id($object, 'cs_');
        if ($checkout === '' || ($order['checkout'] && $order['checkout'] !== $checkout) ||
            ($object['client_reference_id'] ?? '') !== $order['ref'] || ($object['currency'] ?? '') !== 'jpy' ||
            !self::hasCustomer($order, $object['customer'] ?? null)) {
            throw new RuntimeException('The Checkout Session did not match the placed order.');
        }
        if ($order['kind'] === 'monthly') {
            $sub = Stripe::id($object['subscription'] ?? null, 'sub_');
            if (($object['mode'] ?? '') !== 'subscription' || $sub === '' ||
                ($order['subscription'] && $order['subscription'] !== $sub)) {
                throw new RuntimeException('The Checkout subscription did not match the placed order.');
            }
            Db::run('UPDATE ' . Db::t('orders') . ' SET checkout=?, subscription=?, checkout_url=NULL WHERE id=?',
                [$checkout, $sub, $order['id']]);
            return;
        }
        if (($object['mode'] ?? '') === 'payment' && ($object['payment_status'] ?? '') === 'paid') {
            if (!is_int($object['amount_total'] ?? null)) {
                throw new RuntimeException('Missing paid amount.');
            }
            Db::run('UPDATE ' . Db::t('orders') . ' SET checkout=? WHERE id=?', [$checkout, $order['id']]);
            Ledger::settle($order, $object['amount_total'], $intent ?: null, null, null, $when, null, $fee);
        }
    }

    private static function saveSubscription(array $object): ?array
    {
        $order = self::linkedOrder($object['metadata']['nxp_ref'] ?? null);
        if (!$order) {
            return null;
        }
        $provider = Stripe::id($object, 'sub_');
        if ($provider === '' || $order['kind'] !== 'monthly' ||
            !in_array($order['status'], ['pending','paid','refunded'], true) ||
            ($order['subscription'] && $order['subscription'] !== $provider) ||
            !self::hasCustomer($order, $object['customer'] ?? null)) {
            throw new RuntimeException('The subscription did not match the placed order.');
        }
        $end = (int)($object['current_period_end'] ?? $object['items']['data'][0]['current_period_end'] ?? 0);
        $status = (string)($object['status'] ?? 'incomplete');
        if (!in_array($status, ['active','trialing','past_due','incomplete','incomplete_expired','unpaid','canceled','paused'], true)) {
            throw new RuntimeException('The subscription status is unknown.');
        }
        Db::run('UPDATE ' . Db::t('orders') . ' SET subscription=? WHERE id=?', [$provider, $order['id']]);
        Db::run('INSERT INTO ' . Db::t('subscriptions') . ' (mode,provider_id,initial_order,member_id,product_id,status,current_end,cancel_at_end)
            VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status), current_end=VALUES(current_end), cancel_at_end=VALUES(cancel_at_end)',
            [Stripe::mode(), $provider, $order['id'], $order['member_id'], $order['product_id'],
                $status, $end ?: null, (int)!empty($object['cancel_at_period_end'])]);
        return $order;
    }

    private static function invoice(array $invoice, array $subscription, bool $paid, string $intent, ?int $fee, int $when): void
    {
        $initial = self::saveSubscription($subscription);
        if (!$initial) {
            return;
        }
        $id = Stripe::id($invoice, 'in_');
        $sub = Stripe::id($subscription, 'sub_');
        $reason = $invoice['billing_reason'] ?? '';
        if ($id === '' || ($invoice['currency'] ?? '') !== 'jpy' ||
            !self::hasCustomer($initial, $invoice['customer'] ?? null)) {
            throw new RuntimeException('Invoice does not match the subscription customer.');
        }
        if (!in_array($reason, ['subscription_create','subscription_cycle'], true)) {
            return;
        }
        $orders = Db::t('orders');
        $order = $reason === 'subscription_create' ? $initial :
            Db::one("SELECT * FROM {$orders} WHERE mode=? AND invoice=? FOR UPDATE", [Stripe::mode(), $id]);
        if (!$paid) {
            if ($order) {
                Db::run("UPDATE {$orders} SET failure_at=? WHERE id=? AND status NOT IN ('paid','refunded')", [$when, $order['id']]);
            } else {
                self::renewal($initial, $id, $sub, max(0, (int)($invoice['amount_due'] ?? 0)), 'failed', $when);
            }
            return;
        }
        $amount = $invoice['amount_paid'] ?? null;
        if (!is_int($amount) || $amount < 0 || ($invoice['status'] ?? '') !== 'paid') {
            throw new RuntimeException('Invoice is missing a confirmed payment.');
        }
        if (!$order) {
            $order = self::renewal($initial, $id, $sub, $amount, 'pending', $when);
        } elseif ($order['status'] === 'failed' && $reason === 'subscription_cycle') {
            Db::run("UPDATE {$orders} SET status='pending', gross=?, total=?, reward=? WHERE id=?",
                [$amount, $amount, self::renewalReward($initial, $amount), $order['id']]);
            $order = Ledger::order((int)$order['id'], true);
        }
        $ends = [];
        foreach ($invoice['lines']['data'] ?? [] as $line) {
            if (($line['type'] ?? '') === 'subscription' ||
                ($line['parent']['type'] ?? '') === 'subscription_item_details') {
                $ends[] = (int)($line['period']['end'] ?? 0);
            }
        }
        $end = $ends ? max($ends) : 0;
        if ($end === 0) {
            throw new RuntimeException('The invoice does not include a subscription period.');
        }
        Ledger::settle($order, $amount, $intent ?: null, $id, $sub, $when, $end, $fee);
    }

    private static function renewalReward(array $initial, int $amount): int
    {
        $product = Db::one('SELECT earns_points FROM ' . Db::t('products') . ' WHERE id=?', [$initial['product_id']]);
        return $product && $product['earns_points'] ? intdiv($amount * (int)Db::settings()['points_rate'], 100) : 0;
    }

    private static function renewal(array $initial, string $invoice, string $subscription, int $amount, string $status, int $when): array
    {
        Db::run('INSERT INTO ' . Db::t('orders') . ' (ref,mode,member_id,product_id,kind,title,units,days,gross,total,reward,reward_days,
            status,invoice,subscription,started_at,failure_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [bin2hex(random_bytes(16)), Stripe::mode(), $initial['member_id'], $initial['product_id'], 'monthly', $initial['title'],
                0, 0, $amount, $amount, self::renewalReward($initial, $amount), Db::settings()['points_days'],
                $status, $invoice, $subscription, $when, $status === 'failed' ? $when : null]);
        return Ledger::order(Db::id());
    }

    private static function fee(string $intent): ?int
    {
        try {
            $object = Stripe::request('GET', 'payment_intents/' . $intent, ['expand' => ['latest_charge.balance_transaction']]);
            $transaction = $object['latest_charge']['balance_transaction'] ?? null;
            return is_array($transaction) && ($transaction['currency'] ?? '') === 'jpy' && is_int($transaction['fee'] ?? null)
                ? $transaction['fee'] : null;
        } catch (StripeError $error) {
            error_log('[NexaPress Payments] Fee lookup will need reconciliation.');
            return null;
        }
    }

    private static function payout(array $object): void
    {
        $id = Stripe::id($object, 'po_');
        $status = $object['status'] ?? '';
        if ($id === '' || ($object['currency'] ?? '') !== 'jpy' || !is_int($object['amount'] ?? null) ||
            !in_array($status, ['pending','in_transit','paid','failed','canceled'], true)) {
            return;
        }
        Db::run('INSERT INTO ' . Db::t('payouts') . ' (mode,provider_id,amount,currency,status,arrival_at) VALUES (?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE status=VALUES(status), arrival_at=VALUES(arrival_at)',
            [Stripe::mode(), $id, $object['amount'], 'jpy', $status, (int)($object['arrival_date'] ?? 0)]);
    }

    public static function reconcile(): void
    {
        $payouts = Stripe::request('GET', 'payouts', ['limit' => 50]);
        foreach ($payouts['data'] ?? [] as $payout) {
            if (is_array($payout)) {
                self::payout($payout);
            }
        }
        $orders = Db::t('orders');
        foreach (Db::run("SELECT id,intent FROM {$orders} WHERE mode=? AND provider='stripe' AND paid>0 AND intent IS NOT NULL AND fee IS NULL ORDER BY id DESC LIMIT 30",
            [Stripe::mode()])->fetchAll() as $order) {
            $id = Stripe::id($order['intent'], 'pi_');
            $fee = $id === '' ? null : self::fee($id);
            if ($fee !== null) {
                Db::run("UPDATE {$orders} SET fee=? WHERE id=? AND mode=?", [$fee, $order['id'], Stripe::mode()]);
            }
        }
    }

    public static function refund(int $id, int $amount, string $key): void
    {
        if ($amount < 1 || !preg_match('/\A[a-f0-9]{32}\z/', $key)) {
            throw new DomainException('返金額と対象を確認してください。');
        }
        $refunds = Db::t('refunds');
        $order = Db::transaction(static function () use ($id, $amount, $key, $refunds): array {
            $order = Ledger::order($id, true);
            if (!$order || ($order['provider'] === 'stripe' ? Stripe::id($order['intent'], 'pi_')
                : WalletPayments::raw($order['intent'], $order['provider'])) === '') {
                throw new DomainException('返金する支払いを選んでください。');
            }
            if (!Gateways::configured($order['provider'])) {
                throw new DomainException('対象の決済サービスの接続設定を確認してください。');
            }
            $request = Db::one("SELECT * FROM {$refunds} WHERE mode=? AND request_key=? FOR UPDATE", [Stripe::mode(), $key]);
            if ($request) {
                if ((int)$request['order_id'] !== $id || (int)$request['amount'] !== $amount) {
                    throw new DomainException('同じ返金依頼に異なる金額が指定されています。');
                }
                $retryHours = $order['provider'] === 'stripe' ? 23 : 5;
                if ($request['status'] === 'requested' && (int)$request['created_at'] < time() - $retryHours * 3600) {
                    throw new DomainException('この返金依頼は対象の決済サービスの管理画面で状況を確認してください。');
                }
                return $order + ['refund_already_sent' => $request['status'] !== 'requested'];
            }
            $reserved = Db::one("SELECT COALESCE(SUM(amount),0) AS total FROM {$refunds}
                WHERE order_id=? AND status IN ('requested','pending','requires_action','succeeded')", [$id]);
            if ($amount + (int)$reserved['total'] > (int)$order['paid']) {
                throw new DomainException('返金可能な残額を超えています。');
            }
            Db::run("INSERT INTO {$refunds} (mode,request_key,order_id,amount,status,created_at) VALUES (?,?,?,?,'requested',?)",
                [Stripe::mode(), $key, $id, $amount, time()]);
            return $order;
        });
        if (!empty($order['refund_already_sent'])) {
            return;
        }
        if ($order['provider'] !== 'stripe') {
            try {
                WalletPayments::sendRefund($order, $amount, $key);
            } catch (GatewayError $error) {
                if (in_array($error->reason, ['AMOUNT_LIMIT_EXCEEDED', 'REFUND_AMOUNT_EXCEEDED'], true)) {
                    Db::run("UPDATE {$refunds} SET status='failed' WHERE mode=? AND request_key=? AND status='requested'",
                        [Stripe::mode(), $key]);
                }
                throw $error;
            }
            return;
        }
        try {
            $refund = Stripe::request('POST', 'refunds', ['payment_intent' => $order['intent'], 'amount' => $amount,
                'metadata' => ['nxp_refund' => $key]], 'nxp-refund-' . $key);
        } catch (StripeError $error) {
            if (in_array($error->httpStatus, [400,402,404], true)) {
                Db::run("UPDATE {$refunds} SET status='failed' WHERE mode=? AND request_key=? AND status='requested'",
                    [Stripe::mode(), $key]);
            }
            throw $error;
        }
        Db::transaction(static fn() => Ledger::applyRefund($refund));
    }
}
