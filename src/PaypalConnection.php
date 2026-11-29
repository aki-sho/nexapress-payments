<?php

declare(strict_types=1);

namespace NexaPressPayments;

use DomainException;
use PDOException;
use RuntimeException;

final class PaypalConnection
{
    private const WEBHOOKS = '/v1/notifications/webhooks';
    private const KEY_HEADER = "<?php http_response_code(404); exit; ?>\n";
    private static bool $loaded = false;
    private static ?array $row = null;

    public static function environment(): ?array
    {
        $prefix = 'NEXAPRESS_PAYMENTS_' . strtoupper(Stripe::mode()) . '_PAYPAL_';
        $values = [
            'client_id' => (string)getenv($prefix . 'CLIENT_ID'),
            'secret' => (string)getenv($prefix . 'CLIENT_SECRET'),
            'webhook_id' => (string)getenv($prefix . 'WEBHOOK_ID'),
        ];
        return self::valid($values) ? $values : null;
    }

    public static function credentials(): ?array
    {
        return self::environment() ?? self::stored();
    }

    public static function status(): string
    {
        if (self::environment() !== null) {
            return 'environment';
        }
        $row = self::row();
        if (!$row) {
            return 'empty';
        }
        if (self::stored() === null) {
            return 'unavailable';
        }
        return $row['endpoint'] === self::endpoint() ? 'connected' : 'changed';
    }

    public static function checkoutReady(): bool
    {
        return in_array(self::status(), ['environment', 'connected'], true);
    }

    public static function secureRequest(): bool
    {
        if (defined('NXP_TEST_FIXTURE') && NXP_TEST_FIXTURE === true && Stripe::mode() === 'test') {
            return true;
        }
        $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
        return !in_array($https, ['', 'off', '0'], true) || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
    }

    public static function endpoint(): string
    {
        $site = Db::settings()['site_url'];
        $parts = parse_url($site);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) ||
            ($parts['port'] ?? 443) !== 443) {
            return '';
        }
        return $site . '/payments/webhook/paypal';
    }

    public static function connect(string $clientId, string $secret, string $expectedMode): void
    {
        $mode = Stripe::mode();
        if ($mode !== $expectedMode) {
            throw new DomainException('決済モードが変わりました。設定画面を読み直してから保存してください。');
        }
        if (!self::secureRequest()) {
            throw new DomainException('管理画面をHTTPSで開いてからPayPalの接続情報を入力してください。');
        }
        if (self::environment() !== null) {
            throw new DomainException('PayPalは現在、サーバーの環境変数で設定されています。');
        }
        if (!function_exists('curl_init') || !function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')) {
            throw new DomainException('CMSから接続するには、サーバーでPHPのcURLとOpenSSLを有効にしてください。');
        }
        $endpoint = self::endpoint();
        if ($endpoint === '') {
            throw new DomainException('この画面の「決済後に戻るサイトのURL」に公開サイトのHTTPS URLを入力し、先に保存してください。');
        }
        $table = Db::t('paypal_connections');
        $lock = hash('sha256', BASE_PATH . ':' . $table);
        if ((int)Db::run('SELECT GET_LOCK(?, 5)', [$lock])->fetchColumn() !== 1) {
            throw new DomainException('PayPalの設定を別の画面で確認中です。少し時間を置いてお試しください。');
        }
        try {
            $prior = self::stored();
            if ($clientId === '' && $secret === '' && $prior !== null) {
                $clientId = $prior['client_id'];
                $secret = $prior['secret'];
            }
            $input = ['client_id' => $clientId, 'secret' => $secret];
            if (!self::valid($input)) {
                throw new DomainException('同じPayPalアプリからコピーしたClient IDとSecretを、両方の欄に入力してください。');
            }
            if (self::row() !== null && ($prior === null || $prior['client_id'] !== $clientId)) {
                $orders = Db::t('orders');
                if (Db::one("SELECT id FROM {$orders} WHERE mode=? AND provider='paypal' AND checkout IS NOT NULL LIMIT 1", [$mode])) {
                    throw new DomainException('既存のPayPalの注文を処理するため、接続済みのアプリのClient IDを使用してください。');
                }
            }
            Db::run("CREATE TABLE IF NOT EXISTS {$table} (
                mode CHAR(4) CHARACTER SET ascii NOT NULL PRIMARY KEY, endpoint VARCHAR(800) NOT NULL, credentials TEXT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $key = self::key(true);
            if ($key === null) {
                throw new DomainException('PayPalの接続情報を保存できません。CMSのstorageフォルダーにPHPから書き込めるかご確認ください。');
            }
            $input['webhook_id'] = self::register($endpoint, $input);
            $nonce = random_bytes(12);
            $data = openssl_encrypt(json_encode($input, JSON_THROW_ON_ERROR), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
                $nonce, $tag, self::associatedData($mode, $endpoint));
            if ($data === false) {
                throw new RuntimeException('PayPal credentials could not be encrypted.');
            }
            $encoded = base64_encode($nonce . $tag . $data);
            Db::run("INSERT INTO {$table} (mode,endpoint,credentials) VALUES (?,?,?)
                ON DUPLICATE KEY UPDATE endpoint=VALUES(endpoint),credentials=VALUES(credentials)", [$mode, $endpoint, $encoded]);
            self::$row = ['endpoint' => $endpoint, 'credentials' => $encoded];
        } finally {
            Db::run('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private static function register(string $endpoint, array $input): string
    {
        try {
            $response = Gateways::paypalRequest($input, 'GET', self::WEBHOOKS);
            $match = null;
            foreach ($response['webhooks'] ?? [] as $hook) {
                if (($hook['url'] ?? '') === $endpoint) {
                    $match = $hook;
                    break;
                }
            }
            if ($match === null) {
                $match = Gateways::paypalRequest($input, 'POST', self::WEBHOOKS, [
                    'url' => $endpoint, 'event_types' => self::events(WalletPayments::PAYPAL_EVENTS),
                ]);
            }
            $id = Gateways::id($match['id'] ?? null);
            if ($id === '' || ($match['url'] ?? '') !== $endpoint) {
                throw new DomainException('PayPalが返した決済通知のURLを確認できません。PayPalのアプリ詳細にあるWebhooksをご確認ください。');
            }
            if (!isset($match['event_types'])) {
                $match = Gateways::paypalRequest($input, 'GET', self::WEBHOOKS . '/' . $id);
            }
            $names = array_column($match['event_types'] ?? [], 'name');
            if (!self::hasEvents($names)) {
                Gateways::paypalRequest($input, 'PATCH', self::WEBHOOKS . '/' . $id, [[
                    'op' => 'replace', 'path' => '/event_types',
                    'value' => self::events(array_unique([...$names, ...WalletPayments::PAYPAL_EVENTS])),
                ]]);
                $match = Gateways::paypalRequest($input, 'GET', self::WEBHOOKS . '/' . $id);
            }
            if (($match['url'] ?? '') !== $endpoint || ($match['id'] ?? '') !== $id ||
                !self::hasEvents(array_column($match['event_types'] ?? [], 'name'))) {
                throw new DomainException('PayPalで必要な決済通知の登録を確認できません。アプリ詳細のWebhooksをご確認ください。');
            }
            return $id;
        } catch (GatewayError $error) {
            $app = Stripe::mode() === 'test' ? 'Sandbox' : 'Live';
            throw new DomainException(match (true) {
                $error->httpStatus === 401 || $error->reason === 'invalid_client' =>
                    'PayPalが認証情報を受け付けませんでした。同じ' . $app . 'アプリのClient IDとSecretをコピーし直してください。',
                $error->httpStatus === 403 => 'PayPalが決済通知の設定を許可しませんでした。' . $app . 'のアプリ詳細で利用できる機能をご確認ください。',
                in_array($error->httpStatus, [400, 409, 422], true) =>
                    'PayPalで決済通知を登録できません。アプリ詳細のWebhooksと、この画面の通知先URLをご確認ください。',
                default => 'サーバーからPayPalへの接続を確認できませんでした。時間を置いて再度お試しください。',
            });
        }
    }

    private static function hasEvents(array $names): bool
    {
        return in_array('*', $names, true) || !array_diff(WalletPayments::PAYPAL_EVENTS, $names);
    }

    private static function events(array $names): array
    {
        return array_values(array_map(static fn(string $name): array => ['name' => $name], $names));
    }

    private static function row(): ?array
    {
        if (!self::$loaded) {
            try {
                self::$row = Db::one('SELECT endpoint,credentials FROM ' . Db::t('paypal_connections') . ' WHERE mode=?',
                    [Stripe::mode()]);
            } catch (PDOException $error) {
                if ($error->getCode() !== '42S02') {
                    throw $error;
                }
            }
            self::$loaded = true;
        }
        return self::$row;
    }

    private static function stored(): ?array
    {
        $row = self::row();
        if (!$row || !function_exists('openssl_decrypt') || ($key = self::key(false)) === null) {
            return null;
        }
        $payload = base64_decode($row['credentials'], true);
        if (!is_string($payload) || strlen($payload) <= 28) {
            return null;
        }
        $data = openssl_decrypt(substr($payload, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($payload, 0, 12),
            substr($payload, 12, 16), self::associatedData(Stripe::mode(), $row['endpoint']));
        $values = is_string($data) ? json_decode($data, true) : null;
        return is_array($values) && isset($values['client_id'], $values['secret'], $values['webhook_id']) &&
            self::valid($values) ? $values : null;
    }

    private static function valid(array $values): bool
    {
        foreach ($values as $value) {
            if (!is_string($value) || !preg_match('/\A[A-Za-z0-9_.+=\/~-]{1,256}\z/', $value)) {
                return false;
            }
        }
        return true;
    }

    private static function associatedData(string $mode, string $endpoint): string
    {
        return 'nexapress-paypal-v1|' . $mode . '|' . $endpoint;
    }

    private static function key(bool $create): ?string
    {
        $path = BASE_PATH . '/storage/nexapress-paypal-key.php';
        if (!is_file($path) && $create && !is_link($path)) {
            $data = self::KEY_HEADER . bin2hex(random_bytes(32));
            $handle = @fopen($path, 'xb');
            if ($handle !== false) {
                @chmod($path, 0600);
                $written = fwrite($handle, $data);
                fclose($handle);
                if ($written !== strlen($data)) {
                    @unlink($path);
                    return null;
                }
            }
        }
        $contents = is_file($path) && !is_link($path) ? @file_get_contents($path, false, null, 0, 256) : false;
        $encoded = is_string($contents) && str_starts_with($contents, self::KEY_HEADER)
            ? substr($contents, strlen(self::KEY_HEADER)) : '';
        return preg_match('/\A[a-f0-9]{64}\z/', $encoded) ? hex2bin($encoded) : null;
    }
}
