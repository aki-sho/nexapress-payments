<?php

declare(strict_types=1);

namespace NexaPressPayments;

use app\Core\Database;
use DateTimeImmutable;
use DomainException;
use NexaPressCommunity\Store as Forum;
use NexaPressMembers\Content;
use PDOException;

final class Catalog
{
    public const KINDS = ['monthly' => '月額会員', 'single' => '単品', 'usage' => '従量課金', 'ticket' => '回数券', 'pass' => '期間パス'];
    public const RESOURCES = ['post' => '投稿', 'page' => '固定ページ', 'category' => 'コミュニティカテゴリ'];
    public const MIN_CHARGE = 50;
    public const MAX_CHARGE = 99999999;

    public static function products(bool $active = false): array
    {
        return Db::run('SELECT * FROM ' . Db::t('products') . ($active ? ' WHERE active=1' : '') . ' ORDER BY id DESC')->fetchAll();
    }

    public static function product(int $id, bool $lock = false): ?array
    {
        return Db::one('SELECT * FROM ' . Db::t('products') . ' WHERE id=?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
    }

    public static function saveProduct(int $id, array $product): void
    {
        $table = Db::t('products');
        Db::transaction(static function () use ($id, $product, $table): void {
            $values = array_values($product);
            $fields = 'kind,title,description,price,units,days,active,earns_points,accepts_points';
            if ($id === 0) {
                Db::run("INSERT INTO {$table} ({$fields}) VALUES (?,?,?,?,?,?,?,?,?)", $values);
                return;
            }
            $current = self::product($id, true);
            if (!$current || $current['kind'] !== $product['kind']) {
                throw new DomainException('登録済みの商品では販売方式を変更できません。');
            }
            Db::run("UPDATE {$table} SET kind=?,title=?,description=?,price=?,units=?,days=?,active=?,earns_points=?,accepts_points=? WHERE id=?",
                [...$values, $id]);
        });
    }

    public static function coupons(): array
    {
        return Db::run('SELECT * FROM ' . Db::t('coupons') . ' ORDER BY id DESC')->fetchAll();
    }

    public static function saveCoupon(int $id, array $coupon): void
    {
        $table = Db::t('coupons');
        if ($coupon['product_id'] !== null && !self::product($coupon['product_id'])) {
            throw new DomainException('対象の商品を選んでください。');
        }
        $values = array_values($coupon);
        try {
            if ($id === 0) {
                Db::run("INSERT INTO {$table} (code,discount_type,discount_value,product_id,expires_at,total_limit,member_limit,first_only,active)
                    VALUES (?,?,?,?,?,?,?,?,?)", $values);
                return;
            }
            Db::run("UPDATE {$table} SET code=?,discount_type=?,discount_value=?,product_id=?,expires_at=?,total_limit=?,member_limit=?,
                first_only=?,active=? WHERE id=?", [...$values, $id]);
        } catch (PDOException $error) {
            if ((int)($error->errorInfo[1] ?? 0) !== 1062) {
                throw $error;
            }
            throw new DomainException('同じクーポンコードが既に登録されています。');
        }
    }

    public static function saveSettings(string $site, int $rate, int $days, bool $stack): void
    {
        $site = rtrim($site, '/');
        $parts = strlen($site) <= 500 && !preg_match('/[\x00-\x20\x7f\\\\]/', $site) ? parse_url($site) : false;
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        $loopback = Stripe::mode() === 'test' && $scheme === 'http' && in_array($host, ['localhost','127.0.0.1','[::1]'], true);
        if (!$parts || $host === '' || ($scheme !== 'https' && !$loopback) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || filter_var($site, FILTER_VALIDATE_URL) === false) {
            throw new DomainException('決済後に戻るサイトの HTTPS URL を入力してください。');
        }
        Db::run('INSERT INTO ' . Db::t('settings') . ' (id,site_url,points_rate,points_days,coupon_stack) VALUES (1,?,?,?,?)
            ON DUPLICATE KEY UPDATE site_url=VALUES(site_url),points_rate=VALUES(points_rate),
            points_days=VALUES(points_days),coupon_stack=VALUES(coupon_stack)', [$site, $rate, $days, (int)$stack]);
    }

    public static function forumReady(): bool
    {
        return class_exists(Forum::class, false) && defined(Forum::class . '::PURCHASE_ACCESS') && Forum::PURCHASE_ACCESS;
    }

    public static function bound(): array
    {
        $rules = Db::t('rules');
        $products = Db::t('products');
        return Db::run("SELECT r.*,p.title FROM {$rules} r JOIN {$products} p ON p.id=r.product_id ORDER BY r.kind,r.resource_id,r.product_id")->fetchAll();
    }

    public static function resources(string $query): array
    {
        $posts = Database::table('posts');
        $pages = Database::table('pages');
        $filter = $query === '' ? '' : " AND (title LIKE ? ESCAPE '!' OR id=?)";
        $values = $query === '' ? [] : ['%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%',
            preg_match('/\A[0-9]{1,15}\z/', $query) ? (int)$query : 0];
        $choices = [
            'post' => Db::run("SELECT id,title FROM {$posts} WHERE deleted_at IS NULL{$filter} ORDER BY id DESC LIMIT 200", $values)->fetchAll(),
            'page' => Db::run("SELECT id,title FROM {$pages} WHERE deleted_at IS NULL{$filter} ORDER BY id DESC LIMIT 200", $values)->fetchAll(),
            'category' => [],
        ];
        if (self::forumReady()) {
            Forum::prepare();
            $categories = Database::table('nxc_categories');
            $categoryFilter = str_replace('title', 'name', $filter);
            $choices['category'] = Db::run("SELECT id,name AS title FROM {$categories} WHERE 1=1{$categoryFilter} ORDER BY sort_order,id LIMIT 200", $values)->fetchAll();
        }
        return $choices;
    }

    public static function bind(int $productId, string $kind, int $resource, bool $remove): void
    {
        $product = self::product($productId);
        if (!$product || $product['kind'] === 'usage' || $resource === 0 || !isset(self::RESOURCES[$kind])) {
            throw new DomainException('閲覧権を付ける商品と対象を確認してください。');
        }
        $rules = Db::t('rules');
        $values = [$productId, $kind, $resource];
        if ($remove) {
            Db::run("DELETE FROM {$rules} WHERE product_id=? AND kind=? AND resource_id=?", $values);
            return;
        }
        $insert = static fn() => Db::run("INSERT INTO {$rules} (product_id,kind,resource_id) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE product_id=VALUES(product_id)", $values);
        if ($kind !== 'category') {
            Content::setVisibility($kind, $resource, 'members', $insert);
            return;
        }
        if (!self::forumReady()) {
            throw new DomainException('コミュニティ拡張を有効にしてください。');
        }
        Forum::prepare();
        $categories = Database::table('nxc_categories');
        Db::transaction(static function () use ($categories, $resource, $insert): void {
            if (!Db::one("SELECT id FROM {$categories} WHERE id=? FOR UPDATE", [$resource])) {
                throw new DomainException('コミュニティのカテゴリが見つかりません。');
            }
            $insert();
            Db::run("UPDATE {$categories} SET visibility='members' WHERE id=?", [$resource]);
        });
    }

    public static function month(string $period): array
    {
        if (!preg_match('/\A20\d\d-(0[1-9]|1[0-2])\z/', $period)) {
            throw new DomainException('年・月を確認してください。');
        }
        $start = new DateTimeImmutable($period . '-01 00:00:00');
        return [$start->getTimestamp(), $start->modify('+1 month')->getTimestamp()];
    }
}
