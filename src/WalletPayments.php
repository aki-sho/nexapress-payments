<?php

declare(strict_types=1);

namespace NexaPressPayments;

use DomainException;
use RuntimeException;

final class WalletPayments
{
    public const PAYPAL_EVENTS = [
        'CHECKOUT.ORDER.APPROVED', 'PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.REFUNDED',
        'PAYMENT.SALE.COMPLETED', 'PAYMENT.SALE.REFUNDED', 'BILLING.SUBSCRIPTION.ACTIVATED',
        'BILLING.SUBSCRIPTION.CANCELLED', 'BILLING.SUBSCRIPTION.SUSPENDED', 'BILLING.SUBSCRIPTION.EXPIRED',
        'BILLING.SUBSCRIPTION.PAYMENT.FAILED',
    ];

    public static function start(array $order): ?string
    {
        return self::locked($order, static function (array $current): ?string {
            if ($current['status'] === 'paid') {
                return null;
            }
            if ($current['status'] !== 'pending') {
                throw new DomainException('商品の申込をやり直してください。');
            }
            if ($current['kind'] !== 'monthly' && (int)$current['total'] === 0) {
                self::settle($current, null, time());
                return null;
            }
            if ($current['checkout']) {
                if ($current['checkout_url'] && (int)$current['expires_at'] > time()) {
                    return Gateways::checkoutUrl($current['provider'], $current['checkout_url']);
                }
                $status = self::refresh($current);
                if ($status === 'paid') {
                    return null;
                }
                if (in_array($status, ['canceled', 'failed'], true)) {
                    throw new DomainException('前回の支払いは終了しました。改めてお申し込みください。');
                }
                throw new DomainException('前回の支払いを購入・契約画面でご確認ください。');
            }
            $ref = $current['ref'];
            $provider = $current['provider'];
            $site = Db::settings()['site_url'];
            $return = $site . '/payments/return/' . $provider . '?ref=' . $ref;
            $expiry = (int)$current['expires_at'];
            if ($provider === 'paypay') {
                $checkout = Gateways::paypay('POST', '/v2/codes', [
                    'merchantPaymentId' => $ref, 'codeType' => 'ORDER_QR', 'isAuthorization' => false,
                    'amount' => ['amount' => (int)$current['total'], 'currency' => 'JPY'],
                    'orderDescription' => $current['title'], 'redirectUrl' => $return, 'redirectType' => 'WEB_LINK',
                ]);
                $id = Gateways::id($checkout['codeId'] ?? null);
                $url = Gateways::checkoutUrl($provider, $checkout['url'] ?? null);
                $expiry = Gateways::timestamp($checkout['expiryDate'] ?? null) ?? $expiry;
            } elseif ($current['kind'] === 'monthly') {
                [$id, $url] = PaypalSubscriptions::create($current, $return, $site . '/payments/account');
            } else {
                $checkout = Gateways::paypal('POST', '/v2/checkout/orders', [
                    'intent' => 'CAPTURE',
                    'purchase_units' => [[
                        'reference_id' => $ref, 'custom_id' => $ref, 'description' => $current['title'],
                        'amount' => ['currency_code' => 'JPY', 'value' => (string)$current['total']],
                    ]],
                    'payment_source' => ['paypal' => ['experience_context' => [
                        'return_url' => $return, 'cancel_url' => $site . '/payments/account',
                        'shipping_preference' => 'NO_SHIPPING', 'user_action' => 'PAY_NOW',
                    ]]],
                ], 'order-' . $ref);
                $id = Gateways::id($checkout['id'] ?? null);
                $url = self::approvalUrl($checkout);
            }
            if ($id === '') {
                throw new RuntimeException('The gateway did not return its checkout ID.');
            }
            Db::run('UPDATE ' . Db::t('orders') . ' SET checkout=?,checkout_url=?,expires_at=? WHERE id=? AND ref=?',
                [self::stored($provider, $id), $url, $expiry, $current['id'], $ref]);
            return $url;
        });
    }

    public static function approvalUrl(array $object): string
    {
        foreach ($object['links'] ?? [] as $link) {
            if (in_array($link['rel'] ?? '', ['payer-action', 'approve'], true)) {
                return Gateways::checkoutUrl('paypal', $link['href'] ?? null);
            }
        }
        throw new RuntimeException('PayPal did not provide an approval URL.');
    }

    public static function confirm(array $order, ?string $paypalToken = null): string
    {
        return self::locked($order, static function (array $current) use ($paypalToken): string {
            if ($paypalToken !== null && self::stored('paypal', $paypalToken) !== $current['checkout']) {
                throw new DomainException('PayPal の申込番号を確認できませんでした。');
            }
            return self::refresh($current);
        });
    }

    public static function abort(array $order): void
    {
        self::locked($order, static function (array $current): void {
            if ($current['status'] !== 'pending') {
                throw new DomainException('購入・契約画面で最新の支払い状況をご確認ください。');
            }
            if ($current['provider'] === 'paypay') {
                $checkout = self::raw($current['checkout'], 'paypay');
                if ($checkout === '') {
                    throw new DomainException('PayPay の支払い状況を確認してからお取り消しください。');
                }
                $state = self::paypayStatus($current, true);
                if (in_array($state, ['canceled', 'failed'], true)) {
                    return;
                }
                if ($state === 'pending') {
                    $deleted = Gateways::paypay('DELETE', '/v2/codes/' . $checkout);
                    if (($deleted['qrStatus'] ?? '') !== 'DELETED') {
                        throw new RuntimeException('The PayPay code could not be cancelled.');
                    }
                    $state = self::paypayStatus($current, true);
                    if ($state === 'pending') {
                        self::release($current, 'canceled');
                        return;
                    }
                    if (in_array($state, ['canceled', 'failed'], true)) {
                        return;
                    }
                }
            } elseif ($current['kind'] === 'monthly') {
                if (PaypalSubscriptions::cancelPending($current)) {
                    self::release($current, 'canceled');
                    return;
                }
            } else {
                $checkout = self::raw($current['checkout'], 'paypal');
                if ($checkout === '') {
                    self::release($current, 'canceled');
                    return;
                }
                $details = Gateways::paypal('GET', '/v2/checkout/orders/' . $checkout);
                $unit = self::paypalUnit($current, $checkout, $details);
                if ($current['checkout_url'] && empty($unit['payments']['captures']) &&
                    in_array($details['status'] ?? '', ['CREATED', 'SAVED', 'APPROVED', 'PAYER_ACTION_REQUIRED', 'VOIDED'], true)) {
                    // Capturing an approved PayPal order is done only by this extension while it is still pending.
                    self::release($current, 'canceled');
                    return;
                }
                if (self::paypalStatus($current, $details, false) === 'failed') {
                    return;
                }
            }
            throw new DomainException('決済の処理が進んでいます。購入・契約画面で状況をご確認ください。');
        });
    }

    public static function notifyPaypay(array $event): void
    {
        if (($event['notification_type'] ?? '') !== 'Transaction' ||
            ($event['merchant_id'] ?? '') !== Gateways::paypayMerchant() ||
            !in_array($event['state'] ?? '', ['COMPLETED', 'CANCELED', 'EXPIRED', 'FAILED'], true)) {
            return;
        }
        $ref = $event['merchant_order_id'] ?? null;
        $order = is_string($ref) ? Ledger::byRef($ref) : null;
        if ($order && $order['provider'] === 'paypay' && $order['status'] === 'pending') {
            self::confirm($order);
        }
    }

    public static function notifyPaypal(array $event): void
    {
        $resource = $event['resource'] ?? [];
        switch ($event['event_type'] ?? '') {
            case 'CHECKOUT.ORDER.APPROVED':
                $checkout = Gateways::id($resource['id'] ?? null);
                break;
            case 'PAYMENT.CAPTURE.COMPLETED':
            case 'PAYMENT.CAPTURE.DENIED':
                $checkout = Gateways::id($resource['supplementary_data']['related_ids']['order_id'] ?? null);
                break;
            case 'PAYMENT.CAPTURE.REFUNDED':
                $id = Gateways::id($resource['id'] ?? null);
                if ($id !== '') {
                    self::paypalRefundNotice($id);
                }
                return;
            default:
                PaypalSubscriptions::notify((string)($event['event_type'] ?? ''), $resource);
                return;
        }
        if ($checkout !== '' && ($order = self::byCheckout('paypal', $checkout))) {
            self::confirm($order);
        }
    }

    public static function byCheckout(string $provider, string $id): ?array
    {
        return Db::one('SELECT * FROM ' . Db::t('orders') . ' WHERE mode=? AND provider=? AND checkout=?',
            [Stripe::mode(), $provider, self::stored($provider, $id)]);
    }

    public static function syncOrder(array $order): void
    {
        self::locked($order, static function (array $current): void {
            if ($current['provider'] === 'paypal' && $current['kind'] === 'monthly' && $current['checkout']) {
                PaypalSubscriptions::sync($current);
            } else {
                self::refresh($current);
            }
            $refunds = Db::t('refunds');
            $pending = Db::run("SELECT * FROM {$refunds} WHERE order_id=? AND provider_id IS NOT NULL
                AND status IN ('pending','requires_action') ORDER BY id LIMIT 20", [$current['id']])->fetchAll();
            foreach ($pending as $refund) {
                if ($current['provider'] === 'paypay') {
                    $id = self::raw($refund['provider_id'], 'paypay');
                    $payment = self::raw($current['intent'], 'paypay');
                    $info = Gateways::paypay('GET', '/v2/refunds/' . $id . '?paymentId=' . rawurlencode($payment));
                    self::paypayRefundRecord($current, $info);
                } elseif ($current['kind'] === 'monthly') {
                    PaypalSubscriptions::refundNotice(self::raw($refund['provider_id'], 'paypal-sale'));
                } else {
                    self::paypalRefundNotice(self::raw($refund['provider_id'], 'paypal'));
                }
            }
        });
    }

    public static function sendRefund(array $order, int $amount, string $key): void
    {
        $provider = $order['provider'];
        $payment = self::raw($order['intent'], $provider);
        if ($payment === '') {
            throw new DomainException('返金する支払いを選んでください。');
        }
        if ($provider === 'paypay') {
            $result = Gateways::paypay('POST', '/v2/refunds', [
                'merchantRefundId' => $key, 'paymentId' => $payment, 'amount' => ['amount' => $amount, 'currency' => 'JPY'],
                'requestedAt' => (int)Db::one('SELECT created_at FROM ' . Db::t('refunds') . ' WHERE mode=? AND request_key=?',
                    [Stripe::mode(), $key])['created_at'],
            ]);
            if (($result['merchantRefundId'] ?? '') !== $key) {
                throw new RuntimeException('PayPay did not confirm the refund request.');
            }
            self::paypayRefundRecord($order, $result);
            return;
        }
        if ($order['kind'] === 'monthly') {
            PaypalSubscriptions::refund($order, $payment, $amount, $key);
            return;
        }
        $result = Gateways::paypal('POST', '/v2/payments/captures/' . $payment . '/refund', [
            'amount' => ['value' => (string)$amount, 'currency_code' => 'JPY'], 'custom_id' => $key,
        ], 'ref-' . $key);
        self::paypalRefundRecord($result, $payment, $key);
    }

    public static function locked(array $order, callable $work): mixed
    {
        $ref = $order['ref'];
        $name = hash('sha256', Db::t('orders') . ':' . $ref);
        if ((int)Db::run('SELECT GET_LOCK(?, 5)', [$name])->fetchColumn() !== 1) {
            throw new DomainException('決済の状態を確認中です。少し時間を置いてからお試しください。');
        }
        try {
            $current = Ledger::byRef($ref);
            if (!$current || $current['provider'] !== $order['provider']) {
                throw new DomainException('支払いの状態が更新されました。購入・契約画面をご確認ください。');
            }
            return $work($current);
        } finally {
            Db::run('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    public static function stored(string $provider, string $id): string
    {
        return $provider . ':' . $id;
    }

    public static function raw(mixed $stored, string $provider): string
    {
        $prefix = $provider . ':';
        return is_string($stored) && str_starts_with($stored, $prefix) ? Gateways::id(substr($stored, strlen($prefix))) : '';
    }

    private static function refresh(array $order): string
    {
        if ($order['status'] !== 'pending') {
            return $order['status'];
        }
        if ($order['provider'] === 'paypay') {
            return self::paypayStatus($order);
        }
        if (!$order['checkout']) {
            return 'pending';
        }
        if ($order['kind'] === 'monthly') {
            return PaypalSubscriptions::sync($order);
        }
        $remote = Gateways::paypal('GET', '/v2/checkout/orders/' . self::raw($order['checkout'], 'paypal'));
        return self::paypalStatus($order, $remote, true);
    }

    private static function paypayStatus(array $order, bool $allowMissing = false): string
    {
        try {
            $remote = Gateways::paypay('GET', '/v2/codes/payments/' . $order['ref']);
        } catch (GatewayError $error) {
            if ($error->httpStatus === 404 && $error->reason === 'DYNAMIC_QR_PAYMENT_NOT_FOUND') {
                return 'pending';
            }
            throw $error;
        }
        $status = $remote['status'] ?? '';
        if (($remote['merchantPaymentId'] ?? '') !== $order['ref'] ||
            Gateways::yen($remote['amount'] ?? null) !== (int)$order['total']) {
            throw new RuntimeException('The PayPay payment did not match the order.');
        }
        if (in_array($status, ['COMPLETED', 'REFUNDED'], true)) {
            $id = Gateways::id($remote['paymentId'] ?? null);
            if ($id === '') {
                throw new RuntimeException('Missing PayPay payment ID.');
            }
            $paidAt = Gateways::timestamp($remote['acceptedAt'] ?? null) ?? time();
            if ($status === 'REFUNDED') {
                self::applyPaypayRefundedPayment($order, $remote, $id, $paidAt);
                return 'refunded';
            }
            self::settle($order, $id, $paidAt);
            return 'paid';
        }
        if (in_array($status, ['CANCELED', 'EXPIRED', 'FAILED'], true)) {
            $state = $status === 'FAILED' ? 'failed' : 'canceled';
            self::release($order, $state);
            return $state;
        }
        if ($allowMissing && $status !== 'CREATED') {
            throw new RuntimeException('The PayPay payment cannot be cancelled safely.');
        }
        return 'pending';
    }

    private static function paypalUnit(array $order, string $checkout, array $details): array
    {
        $units = $details['purchase_units'] ?? [];
        $unit = $units[0] ?? [];
        if (($details['id'] ?? '') !== $checkout || count($units) !== 1 ||
            ($unit['reference_id'] ?? $unit['custom_id'] ?? '') !== $order['ref'] ||
            (isset($unit['custom_id']) && $unit['custom_id'] !== $order['ref'])) {
            throw new RuntimeException('The PayPal checkout did not match the order.');
        }
        return $unit;
    }

    private static function paypalStatus(array $order, array $details, bool $capture): string
    {
        $checkout = self::raw($order['checkout'], 'paypal');
        $unit = self::paypalUnit($order, $checkout, $details);
        $status = $details['status'] ?? '';
        if ($status === 'VOIDED') {
            self::release($order, 'canceled');
            return 'canceled';
        }
        if ($status === 'APPROVED' && $capture) {
            if (Gateways::yen($unit['amount'] ?? null) !== (int)$order['total']) {
                throw new RuntimeException('The PayPal checkout amount did not match the order.');
            }
            // Persist the fact that capture may succeed even if its response is lost.
            Db::run('UPDATE ' . Db::t('orders') . ' SET checkout_url=NULL WHERE id=?', [$order['id']]);
            try {
                $details = Gateways::paypal('POST', '/v2/checkout/orders/' . $checkout . '/capture', '{}', 'cap-' . $order['ref']);
            } catch (GatewayError $error) {
                if ($error->reason !== 'INSTRUMENT_DECLINED') {
                    throw $error;
                }
                self::release($order, 'failed');
                return 'failed';
            }
            $unit = self::paypalUnit($order, $checkout, $details);
        }
        $captures = $unit['payments']['captures'] ?? [];
        if (count($captures) === 1) {
            $payment = $captures[0];
            $state = $payment['status'] ?? '';
            if (in_array($state, ['DECLINED', 'DENIED', 'FAILED'], true)) {
                self::release($order, 'failed');
                return 'failed';
            }
            if (in_array($state, ['COMPLETED', 'REFUNDED', 'PARTIALLY_REFUNDED'], true)) {
                $id = Gateways::id($payment['id'] ?? null);
                if ($id === '' || Gateways::yen($payment['amount'] ?? null) !== (int)$order['total']) {
                    throw new RuntimeException('The PayPal capture did not match the order.');
                }
                $paidAt = Gateways::timestamp($payment['create_time'] ?? null) ?? time();
                if ($state !== 'COMPLETED') {
                    $refunds = [];
                    foreach ($unit['payments']['refunds'] ?? [] as $refund) {
                        $refundId = Gateways::id($refund['id'] ?? null);
                        if ($refundId !== '') {
                            $refunds[] = Gateways::paypal('GET', '/v2/payments/refunds/' . $refundId);
                        }
                    }
                    self::applyPaypalRefundedPayment($order, $id, $paidAt, $state, $refunds);
                    return $state === 'REFUNDED' ? 'refunded' : 'paid';
                }
                self::settle($order, $id, $paidAt);
                return 'paid';
            }
        }
        return 'pending';
    }

    private static function settle(array $order, ?string $id, int $when): void
    {
        Db::transaction(static function () use ($order, $id, $when): void {
            Ledger::lockMember((int)$order['member_id']);
            $current = Ledger::order((int)$order['id'], true);
            if ($current && $current['ref'] === $order['ref']) {
                Ledger::settle($current, (int)$order['total'], $id === null ? null : self::stored($order['provider'], $id),
                    null, null, $when, null, $id === null ? 0 : null);
            }
        });
    }

    private static function release(array $order, string $status): void
    {
        Db::transaction(static function () use ($order, $status): void {
            Ledger::lockMember((int)$order['member_id']);
            $current = Ledger::order((int)$order['id'], true);
            if ($current && $current['ref'] === $order['ref']) {
                Ledger::release($current, $status);
            }
        });
    }

    private static function applyPaypayRefundedPayment(array $order, array $remote, string $payment, int $when): void
    {
        Db::transaction(static function () use ($order, $remote, $payment, $when): void {
            Ledger::lockMember((int)$order['member_id']);
            $current = Ledger::order((int)$order['id'], true);
            $intent = self::stored('paypay', $payment);
            Ledger::settle($current, (int)$order['total'], $intent, null, null, $when, null, null);
            foreach ($remote['refunds']['data'] ?? [] as $refund) {
                $data = self::paypayRefundData($refund, $payment);
                Ledger::recordRefund(...$data);
            }
            if (Ledger::order((int)$order['id'], true)['status'] !== 'refunded') {
                throw new RuntimeException('The PayPay refund total could not be confirmed.');
            }
        });
    }

    private static function applyPaypalRefundedPayment(array $order, string $payment, int $when, string $state, array $refunds): void
    {
        Db::transaction(static function () use ($order, $payment, $when, $state, $refunds): void {
            Ledger::lockMember((int)$order['member_id']);
            $current = Ledger::order((int)$order['id'], true);
            Ledger::settle($current, (int)$order['total'], self::stored('paypal', $payment), null, null, $when, null, null);
            foreach ($refunds as $refund) {
                if (self::refundCapture($refund) === $payment) {
                    Ledger::recordRefund(...self::paypalRefundData($refund, $payment, $refund['custom_id'] ?? null));
                }
            }
            $saved = Ledger::order((int)$order['id'], true);
            if ((int)$saved['refunded'] < 1 || ($state === 'REFUNDED' && $saved['status'] !== 'refunded')) {
                throw new RuntimeException('The PayPal refund total could not be confirmed.');
            }
        });
    }

    private static function paypayRefundRecord(array $order, array $result): void
    {
        $data = self::paypayRefundData($result, self::raw($order['intent'], 'paypay'));
        Db::transaction(static fn() => Ledger::recordRefund(...$data));
    }

    private static function paypayRefundData(array $result, string $payment): array
    {
        $id = Gateways::id($result['merchantRefundId'] ?? null);
        if ($id === '' || ($result['paymentId'] ?? '') !== $payment) {
            throw new RuntimeException('The PayPay refund could not be verified.');
        }
        $status = match ($result['status'] ?? '') {
            'COMPLETED', 'REFUNDED', 'SUCCESS' => 'succeeded',
            'FAILED' => 'failed',
            'CANCELED', 'CANCELLED' => 'canceled',
            'CREATED', 'PENDING' => 'pending',
            default => throw new RuntimeException('Unknown PayPay refund status.'),
        };
        return ['paypay', self::stored('paypay', $payment), self::stored('paypay', $id), 'jpy',
            Gateways::yen($result['amount'] ?? null), $status, $id, Gateways::timestamp($result['acceptedAt'] ?? null) ?? time()];
    }

    private static function paypalRefundNotice(string $id): void
    {
        $result = Gateways::paypal('GET', '/v2/payments/refunds/' . $id);
        if (($result['id'] ?? '') !== $id || ($payment = self::refundCapture($result)) === '') {
            throw new RuntimeException('The PayPal refund could not be linked to its capture.');
        }
        self::paypalRefundRecord($result, $payment, $result['custom_id'] ?? null);
    }

    private static function refundCapture(array $result): string
    {
        foreach ($result['links'] ?? [] as $link) {
            $path = ($link['rel'] ?? '') === 'up' ? parse_url((string)($link['href'] ?? ''), PHP_URL_PATH) : null;
            if (is_string($path) && preg_match('~\A/v2/payments/captures/([A-Za-z0-9_-]{1,140})\z~', $path, $parts)) {
                return $parts[1];
            }
        }
        return '';
    }

    private static function paypalRefundRecord(array $result, string $payment, mixed $key): void
    {
        $data = self::paypalRefundData($result, $payment, $key);
        Db::transaction(static fn() => Ledger::recordRefund(...$data));
    }

    private static function paypalRefundData(array $result, string $payment, mixed $key): array
    {
        $id = Gateways::id($result['id'] ?? null);
        if ($id === '' || self::refundCapture($result) !== $payment) {
            throw new RuntimeException('The PayPal refund could not be verified.');
        }
        $status = match ($result['status'] ?? '') {
            'COMPLETED' => 'succeeded',
            'FAILED' => 'failed',
            'CANCELLED', 'CANCELED' => 'canceled',
            'PENDING' => 'pending',
            default => throw new RuntimeException('Unknown PayPal refund status.'),
        };
        return ['paypal', self::stored('paypal', $payment), self::stored('paypal', $id), 'jpy',
            Gateways::yen($result['amount'] ?? null), $status, $key, Gateways::timestamp($result['create_time'] ?? null) ?? time()];
    }
}
