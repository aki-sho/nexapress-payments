<?php

declare(strict_types=1);

namespace NexaPressPayments;

use app\Core\Database;
use PDOException;
use PDOStatement;
use Throwable;

final class Db
{
    private static bool $ready = false;

    public static function t(string $table): string
    {
        return Database::table('nxp_' . $table);
    }

    public static function run(string $sql, array $values = []): PDOStatement
    {
        $statement = Database::connect()->prepare($sql);
        $statement->execute($values);
        return $statement;
    }

    public static function one(string $sql, array $values = []): ?array
    {
        return self::run($sql, $values)->fetch() ?: null;
    }

    public static function id(): int
    {
        return (int)Database::connect()->lastInsertId();
    }

    public static function transaction(callable $work): mixed
    {
        $pdo = Database::connect();
        for ($attempt = 0; ; $attempt++) {
            $pdo->beginTransaction();
            try {
                $result = $work();
                $pdo->commit();
                return $result;
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($attempt > 0 || !$error instanceof PDOException ||
                    !in_array((int)($error->errorInfo[1] ?? 0), [1205, 1213], true)) {
                    throw $error;
                }
            }
        }
    }

    public static function prepare(): void
    {
        if (self::$ready) {
            return;
        }
        try {
            self::run('SELECT id FROM ' . self::t('settings') . ' LIMIT 0');
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') {
                throw $error;
            }
            self::createTables();
        }
        $orders = self::t('orders');
        try {
            self::run("SELECT provider FROM {$orders} LIMIT 0");
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S22') {
                throw $error;
            }
            try {
                self::run("ALTER TABLE {$orders} ADD COLUMN provider VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT 'stripe'");
            } catch (PDOException $concurrent) {
                if ((int)($concurrent->errorInfo[1] ?? 0) !== 1060) {
                    throw $concurrent;
                }
            }
        }
        self::$ready = true;
    }

    private static function createTables(): void
    {
        $id = 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $stripeId = 'VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin';
        $mode = "VARCHAR(4) CHARACTER SET ascii NOT NULL";
        $time = 'BIGINT UNSIGNED';
        $definitions = [
            'products' => "id {$id}, kind VARCHAR(12) NOT NULL, title VARCHAR(120) NOT NULL, description VARCHAR(1000) NOT NULL,
                price INT UNSIGNED NOT NULL, units INT UNSIGNED NOT NULL, days INT UNSIGNED NOT NULL, active TINYINT NOT NULL,
                earns_points TINYINT NOT NULL DEFAULT 1, accepts_points TINYINT NOT NULL DEFAULT 1",
            'rules' => 'product_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(8) NOT NULL, resource_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (product_id, kind, resource_id), INDEX (kind, resource_id)',
            'coupons' => "id {$id}, code VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE, discount_type VARCHAR(8) NOT NULL,
                discount_value INT UNSIGNED NOT NULL, product_id BIGINT UNSIGNED NULL, expires_at {$time} NULL,
                total_limit INT UNSIGNED NOT NULL, member_limit INT UNSIGNED NOT NULL, first_only TINYINT NOT NULL, active TINYINT NOT NULL",
            'customers' => "member_id BIGINT UNSIGNED NOT NULL, mode {$mode}, provider_id {$stripeId} NOT NULL,
                PRIMARY KEY (member_id, mode), UNIQUE KEY (mode, provider_id)",
            'orders' => "id {$id}, ref CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE, mode {$mode}, member_id BIGINT UNSIGNED NOT NULL,
                provider VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT 'stripe',
                product_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(12) NOT NULL, title VARCHAR(120) NOT NULL, units INT UNSIGNED NOT NULL,
                days INT UNSIGNED NOT NULL, gross INT UNSIGNED NOT NULL, total INT UNSIGNED NOT NULL, coupon_id BIGINT UNSIGNED NULL,
                coupon_discount INT UNSIGNED NOT NULL DEFAULT 0, points INT UNSIGNED NOT NULL DEFAULT 0, reward INT UNSIGNED NOT NULL DEFAULT 0,
                reward_days INT UNSIGNED NOT NULL DEFAULT 365, paid INT UNSIGNED NOT NULL DEFAULT 0,
                refunded INT UNSIGNED NOT NULL DEFAULT 0, fee INT NULL, status VARCHAR(16) NOT NULL, billing_period CHAR(7) NULL,
                checkout {$stripeId} NULL, checkout_url VARCHAR(1200) NULL, intent {$stripeId} NULL, invoice {$stripeId} NULL,
                subscription {$stripeId} NULL, started_at {$time} NOT NULL, paid_at {$time} NULL, expires_at {$time} NULL, failure_at {$time} NULL,
                UNIQUE KEY (mode, checkout), UNIQUE KEY (mode, intent), UNIQUE KEY (mode, invoice),
                UNIQUE KEY (mode, member_id, product_id, billing_period),
                INDEX (mode, member_id, id), INDEX (mode, coupon_id, status), INDEX (mode, paid_at)",
            'subscriptions' => "mode {$mode}, provider_id {$stripeId} NOT NULL, initial_order BIGINT UNSIGNED NOT NULL UNIQUE,
                member_id BIGINT UNSIGNED NOT NULL, product_id BIGINT UNSIGNED NOT NULL, status VARCHAR(24) NOT NULL,
                current_end {$time} NULL, cancel_at_end TINYINT NOT NULL DEFAULT 0, PRIMARY KEY (mode, provider_id), INDEX (mode, member_id)",
            'grants' => "order_id BIGINT UNSIGNED PRIMARY KEY, mode {$mode}, member_id BIGINT UNSIGNED NOT NULL,
                product_id BIGINT UNSIGNED NOT NULL, expires_at {$time} NULL, remaining INT UNSIGNED NULL, revoked TINYINT NOT NULL DEFAULT 0,
                INDEX (mode, member_id, product_id, revoked)",
            'usage' => "id {$id}, mode {$mode}, member_id BIGINT UNSIGNED NOT NULL, product_id BIGINT UNSIGNED NOT NULL,
                reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, qty INT UNSIGNED NOT NULL, unit_price INT UNSIGNED NOT NULL,
                occurred_at {$time} NOT NULL, note VARCHAR(240) NOT NULL, order_id BIGINT UNSIGNED NULL, canceled_at {$time} NULL,
                UNIQUE KEY (mode, member_id, product_id, reference), INDEX (mode, order_id, occurred_at), INDEX (mode, member_id, occurred_at)",
            'ticket_moves' => "id {$id}, order_id BIGINT UNSIGNED NOT NULL,
                reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, qty INT UNSIGNED NOT NULL,
                note VARCHAR(240) NOT NULL, occurred_at {$time} NOT NULL, UNIQUE KEY (order_id, reference)",
            'cycles' => "mode {$mode}, period CHAR(7) NOT NULL, closed_at {$time} NULL, PRIMARY KEY (mode, period)",
            'point_lots' => "id {$id}, mode {$mode}, member_id BIGINT UNSIGNED NOT NULL, source_order BIGINT UNSIGNED NULL UNIQUE,
                grant_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
                initial_points INT UNSIGNED NOT NULL, remaining INT UNSIGNED NOT NULL, retracted INT UNSIGNED NOT NULL DEFAULT 0,
                expires_at {$time} NOT NULL, UNIQUE KEY (mode, grant_key), INDEX (mode, member_id, expires_at)",
            'point_uses' => 'order_id BIGINT UNSIGNED NOT NULL, lot_id BIGINT UNSIGNED NOT NULL, qty INT UNSIGNED NOT NULL,
                PRIMARY KEY (order_id, lot_id)',
            'point_moves' => "id {$id}, mode {$mode}, member_id BIGINT UNSIGNED NOT NULL, order_id BIGINT UNSIGNED NULL,
                kind VARCHAR(16) NOT NULL, delta INT NOT NULL, description VARCHAR(240) NOT NULL, created_at {$time} NOT NULL,
                INDEX (mode, member_id, id)",
            'refunds' => "id {$id}, mode {$mode}, provider_id {$stripeId} NULL, request_key CHAR(32) CHARACTER SET ascii NULL,
                order_id BIGINT UNSIGNED NOT NULL, amount INT UNSIGNED NOT NULL, status VARCHAR(20) NOT NULL,
                created_at {$time} NOT NULL, UNIQUE KEY (mode, provider_id), UNIQUE KEY (mode, request_key), INDEX (order_id, status)",
            'events' => "mode {$mode}, provider_id {$stripeId} NOT NULL, processed_at {$time} NOT NULL, PRIMARY KEY (mode, provider_id)",
            'payouts' => "mode {$mode}, provider_id {$stripeId} NOT NULL, amount INT NOT NULL, currency CHAR(3) NOT NULL,
                status VARCHAR(20) NOT NULL, arrival_at {$time} NOT NULL, PRIMARY KEY (mode, provider_id)",
            // The settings table is also the marker that the preceding tables were created.
            'settings' => 'id INT PRIMARY KEY, site_url VARCHAR(500) NOT NULL, points_rate INT UNSIGNED NOT NULL,
                points_days INT UNSIGNED NOT NULL, coupon_stack TINYINT NOT NULL',
        ];
        foreach ($definitions as $name => $columns) {
            $table = self::t($name);
            Database::connect()->exec("CREATE TABLE IF NOT EXISTS {$table} ({$columns})
                ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
    }

    public static function settings(): array
    {
        self::prepare();
        return self::one('SELECT * FROM ' . self::t('settings') . ' WHERE id = 1')
            ?? ['site_url' => '', 'points_rate' => 0, 'points_days' => 365, 'coupon_stack' => 0];
    }
}
