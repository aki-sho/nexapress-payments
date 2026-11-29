<?php

declare(strict_types=1);

namespace NexaPressPayments;

use app\Core\Csrf;
use app\Core\Permission;
use app\Core\Theme;
use DateTimeImmutable;
use DomainException;
use JsonException;
use NexaPressMembers\Members;
use NexaPressMembers\PaidAccess;
use NexaPressMembers\PublicController as Accounts;
use Throwable;

final class Controller
{
    public const ADMIN = 'admin/extensions/nexapress-payments';
    public const TABS = ['sales' => '売上・入金', 'products' => '商品・プラン', 'access' => '購入者限定', 'orders' => '決済・返金',
        'billing' => '従量課金・回数券', 'discounts' => 'クーポン・ポイント', 'settings' => '設定'];

    public static function ready(): bool
    {
        return class_exists(Members::class, false) && class_exists(PaidAccess::class, false);
    }

    public static function url(string $path, array $query = []): string
    {
        return \url($path) . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
    }

    public static function adminUrl(string $tab = 'sales', array $query = []): string
    {
        return self::url(self::ADMIN . '/dashboard', ['tab' => $tab] + $query);
    }

    public static function yen(mixed $amount): string
    {
        return number_format((int)$amount) . '円';
    }

    public static function date(mixed $time, string $format = 'Y-m-d H:i'): string
    {
        return (int)$time > 0 ? date($format, (int)$time) : '—';
    }

    public static function status(string $status): string
    {
        return [
            'pending' => '処理中', 'due' => '未払い', 'paid' => '支払済み', 'refunded' => '全額返金済み',
            'failed' => '失敗', 'canceled' => '取消済み', 'requested' => '送信確認中', 'requires_action' => '追加手続き待ち',
            'succeeded' => '完了', 'active' => '契約中', 'trialing' => '試用中', 'past_due' => '支払期限超過',
            'incomplete' => '初回支払い待ち', 'incomplete_expired' => '申込期限切れ', 'unpaid' => '未払い',
            'paused' => '停止中', 'in_transit' => '振込処理中',
        ][$status] ?? $status;
    }

    public static function css(): void
    {
        echo '<style>';
        readfile(dirname(__DIR__) . '/assets/payments.css');
        echo '</style>';
    }

    public static function dashboard(): array
    {
        Permission::require('extensions.manage');
        $tab = self::field('tab', $_GET);
        $tab = isset(self::TABS[$tab]) ? $tab : 'sales';
        $data = ['ready' => self::ready(), 'tab' => $tab, 'mode' => Stripe::mode(), 'notice' => self::notice()];
        if (!$data['ready']) {
            return $data;
        }
        Db::prepare();
        $data['providers'] = Gateways::options('single', false);
        $data['configured'] = isset($data['providers']['stripe']);
        $data['paypal_status'] = PaypalConnection::status();
        switch ($tab) {
            case 'sales':
                $month = self::reportMonth();
                return $data + ['month' => $month, 'sales' => Report::month($month)];
            case 'products':
                return $data + ['products' => Catalog::products(), 'edit' => Catalog::product(self::id($_GET['edit'] ?? null))];
            case 'access':
                $query = self::field('q', $_GET);
                $query = preg_match('/\A[^\x00-\x1f\x7f]{0,120}\z/u', $query) ? $query : '';
                return $data + ['products' => Catalog::products(), 'resources' => Catalog::resources($query), 'bound' => Catalog::bound(),
                    'query' => $query];
            case 'orders':
                $member = self::id($_GET['member'] ?? null);
                return $data + ['orders' => Report::orders($member, self::pageNumber(), true), 'member' => $member,
                    'refunds' => Report::refunds($member)];
            case 'billing':
                return $data + ['products' => Catalog::products()] + Report::billing();
            case 'discounts':
                $member = self::id($_GET['member'] ?? null);
                return $data + ['products' => Catalog::products(), 'coupons' => Catalog::coupons(),
                    'edit' => self::id($_GET['edit'] ?? null), 'member' => $member,
                    'points' => $member > 0 ? Ledger::points($member) : null, 'moves' => $member > 0 ? Report::moves($member) : []];
            default:
                header('Cache-Control: private, no-store');
                return $data + ['settings' => Db::settings(), 'stripe_checks' => Stripe::configurationChecks(),
                    'paypal_endpoint' => PaypalConnection::endpoint(), 'paypal_secure' => PaypalConnection::secureRequest()];
        }
    }

    public function plans(): void
    {
        $member = $this->enter(false, 'payments/plans');
        self::render('plans', '商品・プラン', $member, [
            'products' => Catalog::products(true), 'providers' => self::publicProviders(),
        ]);
    }

    public function account(): void
    {
        $member = $this->enter(true, 'payments/account');
        $id = (int)$member['id'];
        self::render('account', '購入・契約', $member, ['orders' => Report::orders($id, self::pageNumber()),
            'returned' => self::field('status', $_GET) === 'return', 'providers' => self::publicProviders()] + Report::member($id));
    }

    public function checkout(): void
    {
        $bill = self::id($_POST['bill'] ?? null);
        $this->memberAction($bill ? 'payments/account' : 'payments/plans', static function (array $member) use ($bill): string {
            $code = self::field('coupon');
            if ($code !== '' && !preg_match('/\A[A-Za-z0-9_-]{1,40}\z/', $code)) {
                throw new DomainException('クーポンコードを確認してください。');
            }
            $checkout = Payments::start($member, self::id($_POST['product'] ?? null), $bill, $code,
                self::number('points', 0, Catalog::MAX_CHARGE, 0), self::field('provider') ?: 'stripe');
            if ($checkout !== null) {
                return $checkout;
            }
            self::notice('支払いが完了しました。');
            return self::url('payments/account');
        });
    }

    public function cancel(): void
    {
        $this->memberAction('payments/account', static function (array $member): string {
            Payments::abort((int)$member['id'], self::id($_POST['order'] ?? null));
            self::notice('決済中の申込を取り消しました。');
            return self::url('payments/account');
        });
    }

    public function portal(): void
    {
        $this->memberAction('payments/account', static fn(array $member): string => Payments::portal((int)$member['id']));
    }

    public function confirm(): void
    {
        $this->memberAction('payments/account', static function (array $member): string {
            $order = Ledger::order(self::id($_POST['order'] ?? null));
            if (!$order || (int)$order['member_id'] !== (int)$member['id'] || $order['provider'] === 'stripe') {
                throw new DomainException('確認する支払いを選んでください。');
            }
            self::paymentNotice(WalletPayments::confirm($order));
            return self::url('payments/account');
        });
    }

    public function returnFromPayment(string $provider): void
    {
        $member = $this->enter(false, 'payments/account');
        $ref = self::field('ref', $_GET);
        $token = self::field('token', $_GET);
        $subscription = self::field('subscription_id', $_GET);
        if (!isset(Gateways::VARIABLES[$provider]) || !preg_match('/\A[a-f0-9]{32}\z/', $ref)) {
            self::redirect(self::url('payments/account'));
        }
        if (!$member) {
            $return = self::url('payments/return/' . $provider, array_filter([
                'ref' => $ref, 'token' => Gateways::id($token), 'subscription_id' => Gateways::id($subscription),
            ]));
            Accounts::redirect(self::url('members/login', ['return' => $return]));
        }
        try {
            $order = Ledger::byRef($ref);
            if (!$order || $order['provider'] !== $provider || (int)$order['member_id'] !== (int)$member['id']) {
                throw new DomainException('支払いを確認できませんでした。');
            }
            $expectedId = $order['kind'] === 'monthly' ? $subscription : $token;
            if ($provider === 'paypal' && $order['kind'] !== 'monthly' && Gateways::id($expectedId) === '') {
                throw new DomainException('PayPal の申込番号を確認できませんでした。');
            }
            self::paymentNotice(WalletPayments::confirm($order, $provider === 'paypal' && $expectedId !== '' ? $expectedId : null));
        } catch (DomainException $error) {
            self::notice($error->getMessage(), true);
        } catch (Throwable $error) {
            error_log('[NexaPress Payments] Payment return failed (' . get_class($error) . ').');
            self::notice('決済を確認中です。購入・契約画面で支払い状況をご確認ください。', true);
        }
        self::redirect(self::url('payments/account'));
    }

    public function providerWebhook(string $provider): void
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        if (!isset(Gateways::VARIABLES[$provider])) {
            http_response_code(404);
            return;
        }
        try {
            $body = file_get_contents('php://input', false, null, 0, 1048577);
            if (!is_string($body) || strlen($body) > 1048576) {
                throw new DomainException('Invalid notification body.');
            }
            $event = json_decode($body, true, 128, JSON_THROW_ON_ERROR);
            if (!is_array($event) || !str_starts_with(ltrim($body), '{')) {
                throw new DomainException('Invalid notification body.');
            }
            Db::prepare();
            if (!self::ready() || !Gateways::configured($provider)) {
                http_response_code(503);
                return;
            }
            if ($provider === 'paypal') {
                Gateways::verifyPaypal($body, $_SERVER);
                WalletPayments::notifyPaypal($event);
            } else {
                WalletPayments::notifyPaypay($event);
            }
            echo 'OK';
        } catch (DomainException | JsonException $error) {
            http_response_code(400);
        } catch (Throwable $error) {
            error_log('[NexaPress Payments] ' . Gateways::LABELS[$provider] . ' notification failed (' . get_class($error) . ').');
            http_response_code(503);
        }
    }

    private static function paymentNotice(string $status): void
    {
        self::notice(match ($status) {
            'paid' => '支払いが完了しました。',
            'refunded' => '返金が完了しています。',
            'canceled', 'failed' => '支払いは確定しませんでした。購入履歴をご確認ください。',
            default => '決済を確認中です。購入・契約画面で支払い状況を再確認できます。',
        }, in_array($status, ['canceled', 'failed'], true));
    }

    private static function publicProviders(): array
    {
        $options = Gateways::options('single');
        return ['single' => $options, 'monthly' => array_filter($options,
            static fn(string $provider): bool => Gateways::supports($provider, 'monthly'), ARRAY_FILTER_USE_KEY)];
    }

    public function webhook(): void
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        $body = file_get_contents('php://input', false, null, 0, 1048577);
        try {
            $event = Stripe::verify(is_string($body) ? $body : '', (string)($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''));
        } catch (DomainException | JsonException $error) {
            http_response_code(400);
            return;
        }
        try {
            Db::prepare();
            if (!Stripe::configured()) {
                http_response_code(503);
                return;
            }
            Payments::notify($event);
            echo 'OK';
        } catch (Throwable $error) {
            error_log('[NexaPress Payments] Stripe notification ' . $event['id'] . ' failed (' . get_class($error) . ').');
            http_response_code(503);
        }
    }

    public function manage(string $action): void
    {
        Permission::require('extensions.manage');
        Csrf::requireValid($_POST['_csrf_token'] ?? null);
        $area = $action === 'connect-paypal' ? 'paypal' : '';
        $tab = match ($action) {
            'product' => 'products',
            'bind', 'unbind' => 'access',
            'coupon', 'campaign' => 'discounts',
            'usage', 'void-usage', 'close', 'ticket' => 'billing',
            'refund', 'sync-order' => 'orders',
            'settings', 'connect-paypal' => 'settings',
            default => 'sales',
        };
        try {
            if (!self::ready()) {
                throw new DomainException('NexaPress 会員機能 1.1.0 以降を有効にしてください。');
            }
            Db::prepare();
            $message = match ($action) {
                'product' => $this->product(),
                'coupon' => $this->coupon(),
                'bind', 'unbind' => $this->bind($action === 'unbind'),
                'usage', 'void-usage', 'close', 'ticket' => $this->billing($action),
                'refund' => $this->refund(),
                'sync-order' => $this->syncOrder(),
                'campaign' => $this->campaign(),
                'settings' => $this->settings(),
                'connect-paypal' => $this->connectPaypal(),
                'reconcile' => $this->reconcile(),
                default => throw new DomainException('操作を選択してください。'),
            };
            self::notice($message, false, $area);
        } catch (DomainException $error) {
            self::notice($error->getMessage(), true, $area);
        } catch (Throwable $error) {
            error_log('[NexaPress Payments] Administration action failed (' . get_class($error) . ').');
            self::notice('処理の完了を確認できませんでした。該当の記録を確認してください。', true, $area);
        }
        $target = self::adminUrl($tab, $tab === 'orders' || $tab === 'discounts'
            ? array_filter(['member' => self::id($_POST['member_filter'] ?? null)]) : []);
        self::redirect($target . ($action === 'connect-paypal' ? '#nxp-paypal-title' : ''));
    }

    public function export(): void
    {
        Permission::require('extensions.manage');
        if (!self::ready()) {
            http_response_code(503);
            return;
        }
        Db::prepare();
        $month = self::reportMonth();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="nexapress-sales-' . Stripe::mode() . '-' . $month . '.csv"');
        header('Cache-Control: private, no-store');
        $output = fopen('php://output', 'wb');
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, ['購入番号','会員番号','商品','販売方式','支払日時','明細金額','クーポン割引','使用ポイント','支払額','累計返金額','決済手数料','決済方法'], ',', '"', '');
        foreach (Report::ordersForMonth($month) as $row) {
            $title = $row['title'];
            $row['title'] = preg_match('/\A[\s\x{FEFF}]*[=+\-@＝＋－＠]/u', $title) ? "'" . $title : $title;
            $row['kind'] = Catalog::KINDS[$row['kind']] ?? $row['kind'];
            $row['provider'] = Gateways::LABELS[$row['provider']];
            $row['paid_at'] = self::date($row['paid_at'], 'Y-m-d H:i:s');
            fputcsv($output, array_values($row), ',', '"', '');
        }
        fclose($output);
    }

    private function product(): string
    {
        $kind = self::field('kind');
        if (!isset(Catalog::KINDS[$kind])) {
            throw new DomainException('販売方式を選んでください。');
        }
        Catalog::saveProduct(self::id($_POST['id'] ?? null), [
            'kind' => $kind,
            'title' => self::label('title', 120),
            'description' => self::label('description', 1000, true, true),
            'price' => self::number('price', Catalog::MIN_CHARGE, Catalog::MAX_CHARGE),
            'units' => $kind === 'ticket' ? self::number('units', 1, 1000000) : 0,
            'days' => in_array($kind, ['ticket','pass'], true) ? self::number('days', $kind === 'pass' ? 1 : 0, 36500, 0) : 0,
            'active' => self::checked('active'),
            'earns_points' => self::checked('earns_points'),
            'accepts_points' => self::checked('accepts_points'),
        ]);
        return '商品を保存しました。';
    }

    private function coupon(): string
    {
        $code = strtoupper(self::field('code'));
        $type = self::field('discount_type');
        $date = self::field('expires');
        if (!preg_match('/\A[A-Z0-9_-]{1,40}\z/', $code) || !in_array($type, ['fixed','percent'], true)) {
            throw new DomainException('クーポンコードと割引方法を確認してください。');
        }
        Catalog::saveCoupon(self::id($_POST['id'] ?? null), [
            'code' => $code,
            'discount_type' => $type,
            'discount_value' => self::number('discount_value', 1, $type === 'percent' ? 100 : Catalog::MAX_CHARGE),
            'product_id' => self::id($_POST['product'] ?? null) ?: null,
            'expires_at' => $date === '' ? null : self::inputDate($date)->modify('+1 day')->getTimestamp(),
            'total_limit' => self::number('total_limit', 0, 100000000, 0),
            'member_limit' => self::number('member_limit', 0, 100000000, 0),
            'first_only' => self::checked('first_only'),
            'active' => self::checked('active'),
        ]);
        return 'クーポンを保存しました。';
    }

    private function bind(bool $remove): string
    {
        $selection = explode(':', self::field('resource'), 2);
        Catalog::bind(self::id($_POST['product'] ?? null), $selection[0], self::id($selection[1] ?? null), $remove);
        return $remove ? '購入条件を解除しました。公開範囲は会員・コミュニティ管理で変更できます。' : '購入者限定の閲覧条件を保存しました。';
    }

    private function billing(string $action): string
    {
        switch ($action) {
            case 'usage':
                Billing::record(self::id($_POST['member'] ?? null), self::id($_POST['product'] ?? null), self::field('reference'),
                    self::number('qty', 1, 1000000), self::inputDate(self::field('day'))->getTimestamp(), self::field('note'));
                return '利用量を記録しました。';
            case 'void-usage':
                Billing::voidUsage(self::id($_POST['id'] ?? null));
                return '利用記録を取り消しました。';
            case 'close':
                $count = Billing::close(self::field('period'));
                return '月次の利用量を締めました。新規請求は ' . $count . ' 件です。';
            default:
                Billing::consumeTicket(self::id($_POST['order'] ?? null), self::field('reference'), self::number('qty', 1, 1000000), self::field('note'));
                return '回数券の利用を記録しました。';
        }
    }

    private function refund(): string
    {
        Payments::refund(self::id($_POST['order'] ?? null), self::number('amount', 1, Catalog::MAX_CHARGE), self::requestKey());
        return '返金の依頼を送信しました。最新の状況は返金履歴で確認できます。';
    }

    private function syncOrder(): string
    {
        $order = Ledger::order(self::id($_POST['order'] ?? null));
        if (!$order || !isset(Gateways::VARIABLES[$order['provider']]) || !Gateways::configured($order['provider'])) {
            throw new DomainException('確認する支払いを選んでください。');
        }
        WalletPayments::syncOrder($order);
        return '決済・返金の状況を同期しました。';
    }

    private function campaign(): string
    {
        Ledger::campaign(self::id($_POST['member'] ?? null), self::number('amount', 1, Catalog::MAX_CHARGE),
            self::number('days', 1, 36500), self::label('reason', 240), self::requestKey());
        return '特典ポイントを付与しました。';
    }

    private function settings(): string
    {
        Catalog::saveSettings(self::field('site_url'), self::number('rate', 0, 100), self::number('days', 1, 36500),
            (bool)self::checked('coupon_stack'));
        return '設定を保存しました。';
    }

    private function connectPaypal(): string
    {
        PaypalConnection::connect(self::field('paypal_client_id'), self::field('paypal_secret'), self::field('paypal_mode'));
        return 'PayPalに接続し、決済通知先を確認しました。';
    }

    private function reconcile(): string
    {
        Payments::reconcile();
        return 'Stripe の決済手数料と入金情報を同期しました。';
    }

    private function enter(bool $requireLogin, string $return): ?array
    {
        if (!self::ready()) {
            header('Cache-Control: private, no-store');
            self::render('unavailable', '収益・決済管理', null, [], 503);
            exit;
        }
        Members::noCache();
        $member = Members::current();
        if ($requireLogin && $member === null) {
            Accounts::redirect(self::url('members/login', ['return' => self::url($return)]));
        }
        Db::prepare();
        return $member;
    }

    private function memberAction(string $back, callable $action): void
    {
        $member = $this->enter(true, $back);
        Csrf::requireValid($_POST['_csrf_token'] ?? null);
        try {
            self::redirect($action($member));
        } catch (DomainException $error) {
            self::notice($error->getMessage(), true);
        } catch (Throwable $error) {
            error_log('[NexaPress Payments] Member action failed (' . get_class($error) . ').');
            self::notice('決済の状態を確認できませんでした。購入・契約の画面で状態をご確認ください。', true);
        }
        self::redirect(self::url($back));
    }

    private static function render(string $screen, string $title, ?array $member, array $data, int $status = 200): void
    {
        $notice = self::notice();
        $pageDesign = null;
        http_response_code($status);
        \add_action('nx_head', [self::class, 'css']);
        ob_start();
        require dirname(__DIR__) . '/views/public.php';
        $content = ob_get_clean();
        require (Theme::template('layout') ?? BASE_PATH . '/app/Views/layout.php');
    }

    private static function redirect(string $destination): void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('Location: ' . $destination, true, 303);
        exit;
    }

    private static function notice(?string $value = null, bool $failed = false, string $area = ''): ?array
    {
        if ($value !== null) {
            $_SESSION['nxp_notice'] = ['message' => $value, 'error' => $failed, 'area' => $area];
            return null;
        }
        $notice = $_SESSION['nxp_notice'] ?? null;
        unset($_SESSION['nxp_notice']);
        return $notice;
    }

    private static function reportMonth(): string
    {
        $month = self::field('month', $_GET);
        try {
            Catalog::month($month);
            return $month;
        } catch (DomainException $error) {
            return date('Y-m');
        }
    }

    private static function inputDate(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value || !preg_match('/\A20\d\d-/', $value)) {
            throw new DomainException('日付を確認してください。');
        }
        return $date;
    }

    private static function pageNumber(): int
    {
        return max(1, self::id($_GET['p'] ?? null));
    }

    private static function field(string $key, ?array $input = null): string
    {
        $value = ($input ?? $_POST)[$key] ?? '';
        return is_string($value) ? trim($value) : '';
    }

    private static function id(mixed $value): int
    {
        return is_string($value) && preg_match('/\A\d{1,15}\z/', $value) ? (int)$value : 0;
    }

    private static function checked(string $key): int
    {
        return (int)(self::field($key) === '1');
    }

    private static function number(string $key, int $min, int $max, ?int $default = null): int
    {
        $value = self::field($key);
        if ($value === '' && $default !== null) {
            $value = (string)$default;
        }
        if (!preg_match('/\A[0-9]{1,10}\z/', $value) || (float)$value < $min || (float)$value > $max) {
            throw new DomainException('金額、数量、有効期間の入力範囲を確認してください。');
        }
        return (int)$value;
    }

    private static function label(string $key, int $max, bool $optional = false, bool $multiline = false): string
    {
        $value = self::field($key);
        $invalid = $multiline ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/';
        if (($value === '' && !$optional) || preg_match($invalid, $value) ||
            !preg_match('/\A.{0,' . $max . '}\z/us', $value)) {
            throw new DomainException('名称・説明・理由の長さを確認してください。');
        }
        return $value;
    }

    private static function requestKey(): string
    {
        $key = self::field('request_key');
        if (!preg_match('/\A[a-f0-9]{32}\z/', $key)) {
            throw new DomainException('画面を開き直して操作してください。');
        }
        return $key;
    }
}
