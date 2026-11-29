<?php

declare(strict_types=1);

namespace NexaPressPayments;

use DomainException;
use RuntimeException;

final class GatewayError extends RuntimeException
{
    public function __construct(public int $httpStatus, public string $reason = '')
    {
        parent::__construct('決済サービスの応答を確認できませんでした。');
    }
}

final class Gateways
{
    public const LABELS = ['stripe' => 'Stripe', 'paypay' => 'PayPay', 'paypal' => 'PayPal'];
    public const VARIABLES = [
        'paypay' => ['PAYPAY_API_KEY', 'PAYPAY_API_SECRET', 'PAYPAY_MERCHANT_ID'],
        'paypal' => ['PAYPAL_CLIENT_ID', 'PAYPAL_CLIENT_SECRET', 'PAYPAL_WEBHOOK_ID'],
    ];

    private static $fixture = null;
    private static array $paypalTokens = [];

    public static function useFixtureTransport(callable $transport): void
    {
        if (!defined('NXP_TEST_FIXTURE') || NXP_TEST_FIXTURE !== true || Stripe::mode() !== 'test') {
            throw new RuntimeException('The test transport is unavailable.');
        }
        self::$fixture = $transport;
    }

    public static function options(string $kind, bool $forCheckout = true): array
    {
        return array_filter(self::LABELS, static fn(string $provider): bool =>
            self::supports($provider, $kind) && self::configured($provider) &&
            (!$forCheckout || $provider !== 'paypal' || PaypalConnection::checkoutReady()), ARRAY_FILTER_USE_KEY);
    }

    public static function supports(string $provider, string $kind): bool
    {
        return isset(self::LABELS[$provider]) && ($provider !== 'paypay' || $kind !== 'monthly');
    }

    public static function configured(string $provider): bool
    {
        if ($provider === 'stripe') {
            return Stripe::configured();
        }
        $site = Db::settings()['site_url'];
        if (!isset(self::VARIABLES[$provider]) || !function_exists('curl_init') ||
            $site === '' || (Stripe::mode() === 'live' && !str_starts_with($site, 'https://'))) {
            return false;
        }
        if ($provider === 'paypal') {
            return PaypalConnection::credentials() !== null;
        }
        foreach (self::VARIABLES[$provider] as $name) {
            if (!self::setting($name)) {
                return false;
            }
        }
        return true;
    }

    private static function setting(string $name): string
    {
        $value = (string)getenv('NEXAPRESS_PAYMENTS_' . strtoupper(Stripe::mode()) . '_' . $name);
        return preg_match('/\A[A-Za-z0-9_.+=\/~-]{1,256}\z/', $value) ? $value : '';
    }

    public static function paypal(string $method, string $path, array|string|null $data = null, ?string $key = null): array
    {
        self::requireConfigured('paypal');
        return self::paypalRequest(PaypalConnection::credentials(), $method, $path, $data, $key);
    }

    public static function paypalRequest(array $credentials, string $method, string $path, array|string|null $data = null,
        ?string $key = null): array
    {
        if (self::$fixture !== null) {
            return (self::$fixture)('paypal', $method, $path,
                is_string($data) ? json_decode($data, true, 128, JSON_THROW_ON_ERROR) : $data, $key, $credentials);
        }
        $base = Stripe::mode() === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
        $basic = base64_encode($credentials['client_id'] . ':' . $credentials['secret']);
        $cacheKey = hash('sha256', $base . ':' . $basic);
        if (!isset(self::$paypalTokens[$cacheKey])) {
            $token = self::http($base . '/v1/oauth2/token', 'POST',
                ['Authorization: Basic ' . $basic, 'Content-Type: application/x-www-form-urlencoded'], 'grant_type=client_credentials', 15);
            $value = $token['access_token'] ?? '';
            if (!is_string($value) || !preg_match('/\A[A-Za-z0-9_.+=\/~-]{1,4096}\z/', $value)) {
                throw new RuntimeException('PayPal did not issue an access token.');
            }
            self::$paypalTokens[$cacheKey] = $value;
        }
        $headers = ['Authorization: Bearer ' . self::$paypalTokens[$cacheKey], 'Content-Type: application/json',
            'Prefer: return=representation'];
        if ($key !== null) {
            $headers[] = 'PayPal-Request-Id: ' . $key;
        }
        return self::http($base . $path, $method, $headers, is_array($data) ? self::json($data) : $data, 20);
    }

    public static function verifyPaypal(string $body, array $headers): void
    {
        $payload = ['webhook_id' => PaypalConnection::credentials()['webhook_id'] ?? ''];
        foreach (['auth_algo', 'cert_url', 'transmission_id', 'transmission_sig', 'transmission_time'] as $field) {
            $value = $headers['HTTP_PAYPAL_' . strtoupper($field)] ?? null;
            if (!is_string($value) || strlen($value) > 2048 || !preg_match('/\A[\x21-\x7e]+\z/', $value)) {
                throw new DomainException('PayPal の決済通知を検証できません。');
            }
            $payload[$field] = $value;
        }
        $domain = Stripe::mode() === 'live' ? 'paypal\.com' : 'sandbox\.paypal\.com';
        if (!preg_match('~\Ahttps://api(?:-m)?\.' . $domain . '/v1/notifications/certs/[A-Za-z0-9_-]+\z~', $payload['cert_url'])) {
            throw new DomainException('PayPal の決済通知を検証できません。');
        }
        $document = substr(self::json($payload), 0, -1) . ',"webhook_event":' . $body . '}';
        if ((self::paypal('POST', '/v1/notifications/verify-webhook-signature', $document)['verification_status'] ?? '') !== 'SUCCESS') {
            throw new DomainException('PayPal の決済通知を検証できません。');
        }
    }

    public static function paypay(string $method, string $path, ?array $data = null): array
    {
        self::requireConfigured('paypay');
        if (self::$fixture !== null) {
            return (self::$fixture)('paypay', $method, $path, $data, null);
        }
        $base = Stripe::mode() === 'live' ? 'https://apigw.paypay.ne.jp' : 'https://apigw.sandbox.paypay.ne.jp';
        $body = $data === null ? null : self::json($data);
        $contentType = 'application/json;charset=UTF-8';
        $auth = self::paypayAuthorization($method, explode('?', $path, 2)[0], self::setting('PAYPAY_API_KEY'),
            self::setting('PAYPAY_API_SECRET'), bin2hex(random_bytes(8)), (string)time(), $contentType, $body);
        $response = self::http($base . $path, $method, ['Authorization: ' . $auth, 'Content-Type: ' . $contentType,
            'X-ASSUME-MERCHANT: ' . self::setting('PAYPAY_MERCHANT_ID')], $body, $method === 'POST' ? 30 : 15);
        if (!in_array($response['resultInfo']['code'] ?? '', ['SUCCESS', 'REQUEST_ACCEPTED'], true)) {
            throw new GatewayError(200, (string)($response['resultInfo']['code'] ?? ''));
        }
        return is_array($response['data'] ?? null) ? $response['data'] : [];
    }

    public static function paypayAuthorization(string $method, string $path, string $key, string $secret, string $nonce,
        string $time, string $type, ?string $body): string
    {
        $hash = $body === null ? 'empty' : base64_encode(md5($type . $body, true));
        $padded = implode("\n", [$path, $method, $nonce, $time, $body === null ? 'empty' : $type, $hash]);
        $signature = base64_encode(hash_hmac('sha256', $padded, $secret, true));
        return 'hmac OPA-Auth:' . implode(':', [$key, $signature, $nonce, $time, $hash]);
    }

    public static function paypayMerchant(): string
    {
        return self::setting('PAYPAY_MERCHANT_ID');
    }

    public static function checkoutUrl(string $provider, mixed $url): string
    {
        $parts = is_string($url) ? parse_url($url) : false;
        $host = is_string($parts['host'] ?? null) ? strtolower($parts['host']) : '';
        $allowed = $provider === 'paypal'
            ? $host === (Stripe::mode() === 'live' ? 'www.paypal.com' : 'www.sandbox.paypal.com')
            : preg_match('/\A(?:[a-z0-9-]+\.)*paypay\.ne\.jp\z/', $host);
        if (!$allowed || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['port']) || strlen($url) > 1200 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new RuntimeException('The gateway checkout URL could not be confirmed.');
        }
        return $url;
    }

    public static function id(mixed $value): string
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-]{1,140}\z/', $value) ? $value : '';
    }

    public static function yen(mixed $money): ?int
    {
        if (!is_array($money)) {
            return null;
        }
        $amount = $money['value'] ?? $money['amount'] ?? null;
        if (!in_array($money['currency_code'] ?? $money['currency'] ?? null, ['JPY'], true) ||
            (!is_string($amount) && !is_int($amount)) || !preg_match('/\A[0-9]{1,9}(?:\.0{1,2})?\z/', (string)$amount)) {
            return null;
        }
        return (int)$amount;
    }

    public static function timestamp(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}T/', $value)) {
            return null;
        }
        return strtotime($value) ?: null;
    }

    private static function requireConfigured(string $provider): void
    {
        if (!self::configured($provider)) {
            throw new DomainException('収益・決済管理の ' . self::LABELS[$provider] . ' 接続設定を確認してください。');
        }
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function http(string $url, string $method, array $headers, ?string $data, int $timeout): array
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [...$headers, 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 7,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        if ($data !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $data);
        }
        $body = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        $response = is_string($body) && $body !== '' ? json_decode($body, true, 128) : null;
        if ($status < 200 || $status >= 300 || !is_string($body)) {
            throw new GatewayError($status, (string)($response['resultInfo']['code'] ?? $response['details'][0]['issue']
                ?? $response['name'] ?? $response['error'] ?? ''));
        }
        if (!is_array($response) && $body !== '') {
            throw new GatewayError($status);
        }
        return $response ?? [];
    }
}
