<?php
/**
 * WolfTV Panel — Database layer (PDO / MySQL).
 * Thin wrapper: db() returns a shared PDO; helpers for common patterns.
 */
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $c = cfg('db');
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $c['host'], $c['port'], $c['name'], $c['charset']
    );
    try {
        $pdo = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, 'Database connection failed: ' . $e->getMessage() . PHP_EOL);
            exit(1);
        }
        http_response_code(500);
        exit('Database connection failed. Check config.php / run the installer.');
    }
    return $pdo;
}

/** Run a query with bound params, return the statement. */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

/** First row or null. */
function q1(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

/** Single scalar value or null. */
function qv(string $sql, array $params = [])
{
    $r = q($sql, $params)->fetchColumn();
    return $r === false ? null : $r;
}

/** All rows. */
function qa(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

/** Insert assoc row into table, return last insert id. */
function db_insert(string $table, array $row): string
{
    $cols = array_keys($row);
    $ph   = array_map(fn($c) => ':' . $c, $cols);
    $sql  = sprintf(
        'INSERT INTO `%s` (%s) VALUES (%s)',
        $table,
        implode(',', array_map(fn($c) => "`$c`", $cols)),
        implode(',', $ph)
    );
    q($sql, $row);
    return db()->lastInsertId();
}

/**
 * Schema migrations, applied automatically on the first request after an
 * update (the install/ folder is deleted after setup, so it can't do this).
 * Each step must be idempotent. Index = schema version it brings you to.
 * When adding one: also add it to install/schema.sql (the installer runs
 * schema.sql plus all steps and records db_schema_latest()).
 */
function db_migrations(): array
{
    return [
        // v1: the original schema (install/schema.sql)
        1 => [],
        // v2: login throttling
        2 => [
            "CREATE TABLE IF NOT EXISTS `login_attempts` (
               `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
               `ip`           VARCHAR(45)  NOT NULL,
               `username`     VARCHAR(64)  NOT NULL,
               `attempted_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
               PRIMARY KEY (`id`),
               KEY `idx_ip_time` (`ip`, `attempted_at`)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ],
        // v3: chat bridge -- what public web visitors sent (moderation, 30 days)
        3 => [
            "CREATE TABLE IF NOT EXISTS `chat_web` (
               `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
               `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
               `name`       VARCHAR(32)  NOT NULL,
               `text`       VARCHAR(255) NOT NULL,
               `ip_id`      CHAR(16)     NOT NULL,
               `result`     VARCHAR(64)  NOT NULL DEFAULT 'ok',
               PRIMARY KEY (`id`),
               KEY `idx_created` (`created_at`),
               KEY `idx_ip` (`ip_id`)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ],
    ];
}

/**
 * Fresh install: install/schema.sql plus every (idempotent) migration, so a
 * reused old database ends up complete too. Used by the web installer and by
 * install/docker-init.php.
 */
function db_install_schema(PDO $pdo): void
{
    $sql = (string) file_get_contents(dirname(__DIR__) . '/install/schema.sql');
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        $pdo->exec($stmt);
    }
    foreach (db_migrations() as $stmts) {
        foreach ($stmts as $stmt) {
            $pdo->exec($stmt);
        }
    }
    $pdo->prepare("INSERT INTO settings (k, v) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")
        ->execute([(string) db_schema_latest()]);
}

function db_schema_latest(): int
{
    return max(array_keys(db_migrations()));
}

/** Bring the schema up to date. Cheap when nothing is pending (one SELECT). */
function db_migrate(): void
{
    try {
        $cur = (int) (qv("SELECT v FROM settings WHERE k = 'schema_version'") ?? 1);
    } catch (Throwable $e) {
        return;   // no schema at all yet -- that's the installer's job
    }
    $latest = db_schema_latest();
    if ($cur >= $latest) {
        return;
    }
    foreach (db_migrations() as $ver => $stmts) {
        if ($ver <= $cur) {
            continue;
        }
        foreach ($stmts as $sql) {
            db()->exec($sql);
        }
        q("INSERT INTO settings (k, v) VALUES ('schema_version', ?)
           ON DUPLICATE KEY UPDATE v = VALUES(v)", [(string) $ver]);
        activity("database migrated to schema v$ver");
    }
}

/** Check whether the schema is present (used by installer + bootstrap). */
function db_installed(): bool
{
    try {
        qv('SELECT 1 FROM settings LIMIT 1');
        return true;
    } catch (Throwable $e) {
        return false;
    }
}
