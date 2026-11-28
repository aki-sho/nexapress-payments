<?php

declare(strict_types=1);

namespace NexaPressPayments;

use DomainException;
use RuntimeException;

final class StripeError extends RuntimeException
{
    public function __construct(public int $httpStatus)
    {
        parent::__construct('Stripe の処理を確認できませんでした。');
    }
}

final class Stripe
{
    public const VERSION = '2025-01-27.acacia';
    private static $fixtureTransport = null;

    public static function useFixtureTransport(callable $transport): void
    {
        if (!defined('NXP_TEST_FIXTURE') || NXP_TEST_FIXTURE !== true || self::mode() !== 'test') {
            throw new RuntimeException('The test transport is unavailable.');
        }
        self::$fixtureTransport = $transport;
    }

    public static function mode(): string
    {
        return getenv('NEXAPRESS_PAYMENTS_MODE') === 'live' ? 'live' : 'test';
    }

    public static function configured(): bool
    {
        return !in_array(false, self::configurationChecks(), true);
    }

    public static function configurationChecks(): array
    {
        $site = Db::settings()['site_url'];
        $mode = self::mode();
        return [
            'site_url' => $site !== '' && ($mode !== 'live' || str_starts_with($site, 'https://')),
            'api_key' => preg_match('/\A(?:sk|rk)_' . $mode . '_[A-Za-z0-9_]+\z/', (string)getenv('NEXAPRESS_PAYMENTS_STRIPE_KEY')) === 1,
            'webhook_secret' => str_starts_with((string)getenv('NEXAPRESS_PAYMENTS_WEBHOOK_SECRET'), 'whsec_'),
            'curl' => function_exists('curl_init'),
        ];
    }

    public static function request(string $method, string $path, array $data = [], ?string $key = null): array
    {
        if (!self::configured()) {
            throw new DomainException('収益・決済管理の Stripe 接続設定を確認してください。');
        }
        if (self::$fixtureTransport !== null) {
            return (self::$fixtureTransport)($method, $path, $data, $key);
        }
        $encoded = http_build_query($data, '', '&', PHP_QUERY_RFC3986);
        $endpoint = 'https://api.stripe.com/v1/' . ltrim($path, '/');
        if ($method === 'GET' && $encoded !== '') {
            $endpoint .= '?' . $encoded;
        }
        $headers = ['Stripe-Version: ' . self::VERSION, 'Content-Type: application/x-www-form-urlencoded'];
        if ($key !== null) {
            $headers[] = 'Idempotency-Key: ' . $key;
        }
        $curl = curl_init($endpoint);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 7,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => (string)getenv('NEXAPRESS_PAYMENTS_STRIPE_KEY') . ':',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, $encoded);
        }
        $body = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if (!is_string($body) || $status < 200 || $status >= 300) {
            throw new StripeError($status);
        }
        $decoded = json_decode($body, true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new StripeError($status);
        }
        return $decoded;
    }

    public static function id(mixed $value, string $prefix): string
    {
        if (is_array($value)) {
            $value = $value['id'] ?? null;
        }
        return is_string($value) && preg_match('/\A' . preg_quote($prefix, '/') . '[A-Za-z0-9_]{1,160}\z/', $value) ? $value : '';
    }

    public static function redirectUrl(mixed $value, string $host): string
    {
        $parts = is_string($value) ? parse_url($value) : false;
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== $host ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) ||
            preg_match('/[\x00-\x20\x7f\\\\]/', $value)) {
            throw new RuntimeException('Stripe の遷移 URL を確認できませんでした。');
        }
        return $value;
    }

    public static function verify(string $body, string $header): array
    {
        $secret = (string)getenv('NEXAPRESS_PAYMENTS_WEBHOOK_SECRET');
        $parts = [];
        foreach (explode(',', $header) as $field) {
            [$key, $value] = array_pad(explode('=', trim($field), 2), 2, '');
            $parts[$key][] = $value;
        }
        $timestamp = $parts['t'][0] ?? '';
        if (!str_starts_with($secret, 'whsec_') || strlen($body) > 1048576 ||
            !preg_match('/\A[0-9]{1,12}\z/', $timestamp) || abs(time() - (int)$timestamp) > 300) {
            throw new DomainException('決済通知を検証できません。');
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        foreach ($parts['v1'] ?? [] as $provided) {
            if (hash_equals($expected, $provided)) {
                $data = json_decode($body, true, 128, JSON_THROW_ON_ERROR);
                if (is_array($data) && self::id($data['id'] ?? null, 'evt_') !== '' &&
                    ($data['livemode'] ?? null) === (self::mode() === 'live') && is_string($data['type'] ?? null)) {
                    return $data;
                }
            }
        }
        throw new DomainException('決済通知を検証できません。');
    }
}
