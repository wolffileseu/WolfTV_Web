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
        // v4: statistics (one sample a minute, kills, highlights) and viewer votes
        4 => [
            "CREATE TABLE IF NOT EXISTS `stats_samples` (
               `ts`          DATETIME     NOT NULL,
               `on_air`      TINYINT(1)   NOT NULL DEFAULT 0,
               `twitch_live` TINYINT(1)   NULL,
               `viewers`     INT UNSIGNED NULL,
               `server_addr` VARCHAR(120) NOT NULL DEFAULT '',
               `hostname`    VARCHAR(160) NOT NULL DEFAULT '',
               `map`         VARCHAR(64)  NOT NULL DEFAULT '',
               `players`     SMALLINT UNSIGNED NULL,
               `following`   VARCHAR(64)  NOT NULL DEFAULT '',
               PRIMARY KEY (`ts`)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `stats_kills` (
               `day`    DATE         NOT NULL,
               `player` VARCHAR(64)  NOT NULL,
               `kills`  INT UNSIGNED NOT NULL DEFAULT 0,
               PRIMARY KEY (`day`, `player`)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `stats_highlights` (
               `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
               `at`          DATETIME     NOT NULL,
               `recv`        BIGINT       NOT NULL,
               `kind`        VARCHAR(24)  NOT NULL,
               `player`      VARCHAR(64)  NOT NULL DEFAULT '',
               `score`       SMALLINT     NOT NULL DEFAULT 0,
               `label`       VARCHAR(160) NOT NULL DEFAULT '',
               `map`         VARCHAR(64)  NOT NULL DEFAULT '',
               `server_addr` VARCHAR(120) NOT NULL DEFAULT '',
               PRIMARY KEY (`id`),
               UNIQUE KEY `uq_hl` (`recv`, `kind`, `player`),
               KEY `idx_at` (`at`)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `votes` (
               `id`           BIGINT       NOT NULL,
               `started_at`   DATETIME     NOT NULL,
               `title`        VARCHAR(120) NOT NULL DEFAULT '',
               `options`      TEXT         NULL,
               `total`        INT UNSIGNED NOT NULL DEFAULT 0,
               `winner_label` VARCHAR(160) NOT NULL DEFAULT '',
               `winner_addr`  VARCHAR(120) NOT NULL DEFAULT '',
               `result`       VARCHAR(64)  NOT NULL DEFAULT '',
               PRIMARY KEY (`id`),
               KEY `idx_started` (`started_at`)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ],
        // v5: several cameras (agents) in one panel; per-camera rows
        5 => [
            "CREATE TABLE IF NOT EXISTS `cameras` (
               `id`             SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
               `name`           VARCHAR(40)  NOT NULL,
               `agent_url`      VARCHAR(255) NOT NULL,
               `agent_token`    VARCHAR(255) NOT NULL,
               `twitch_channel` VARCHAR(64)  NOT NULL DEFAULT '',
               `enabled`        TINYINT(1)   NOT NULL DEFAULT 1,
               `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
               PRIMARY KEY (`id`)
             ) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4",
            'db_v5_camera_columns',
        ],
        // v6: the per-name sign-in limit without a full table scan
        6 => ['db_v6_login_index'],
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
            is_callable($stmt) ? $stmt($pdo) : $pdo->exec($stmt);
        }
    }
    $pdo->prepare("INSERT INTO settings (k, v) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")
        ->execute([(string) db_schema_latest()]);
}

/** v5 migration: the camera column and keys on the per-broadcast tables (idempotent). */
function db_v5_camera_columns(PDO $pdo): void
{
    $has = function (string $t, string $c) use ($pdo): bool {
        return (bool) $pdo->query("SHOW COLUMNS FROM `$t` LIKE " . $pdo->quote($c))->fetch();
    };
    $alter = [
        'events'           => 'ADD COLUMN `camera` SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER `id`, ADD KEY `idx_camera` (`camera`, `starts_at`)',
        'stats_samples'    => 'ADD COLUMN `camera` SMALLINT UNSIGNED NOT NULL DEFAULT 1 FIRST, DROP PRIMARY KEY, ADD PRIMARY KEY (`camera`, `ts`)',
        'stats_kills'      => 'ADD COLUMN `camera` SMALLINT UNSIGNED NOT NULL DEFAULT 1 FIRST, DROP PRIMARY KEY, ADD PRIMARY KEY (`camera`, `day`, `player`)',
        'stats_highlights' => 'ADD COLUMN `camera` SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER `id`, DROP INDEX `uq_hl`, ADD UNIQUE KEY `uq_hl` (`camera`, `recv`, `kind`, `player`)',
        'votes'            => 'ADD COLUMN `camera` SMALLINT UNSIGNED NOT NULL DEFAULT 1 FIRST, DROP PRIMARY KEY, ADD PRIMARY KEY (`camera`, `id`)',
        'chat_web'         => 'ADD COLUMN `camera` SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER `id`, ADD KEY `idx_camera` (`camera`, `created_at`)',
    ];
    foreach ($alter as $t => $sql) {
        if (!$has($t, 'camera')) {
            $pdo->exec("ALTER TABLE `$t` $sql");
        }
    }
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
    // one process migrates; the others (overlay polls, tick, pages arriving
    // together after an update) wait for it and then see the new version
    $locked = false;
    $lockable = true;
    try {
        $locked = (int) qv("SELECT GET_LOCK('wolftv_migrate', 30)") === 1;
        $cur = (int) (qv("SELECT v FROM settings WHERE k = 'schema_version'") ?? 1);
    } catch (Throwable $e) {
        $lockable = false;   // the database has no named locks (some clusters/proxies): migrate as before
    }
    if (!$locked && $lockable) {
        return;   // another process is still migrating: the next request looks again
    }
    try {
        if ($cur < $latest) {   // otherwise the other process finished it while we waited
            db_migrate_from($cur);
        }
    } finally {
        if ($locked) {
            try {
                qv("SELECT RELEASE_LOCK('wolftv_migrate')");
            } catch (Throwable $e) {
            }
        }
    }
}

function db_migrate_from(int $cur): void
{
    foreach (db_migrations() as $ver => $stmts) {
        if ($ver <= $cur) {
            continue;
        }
        foreach ($stmts as $sql) {
            is_callable($sql) ? $sql(db()) : db()->exec($sql);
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

/** v6 migration: index for the per-name sign-in limit (idempotent). */
function db_v6_login_index(PDO $pdo): void
{
    if (!$pdo->query("SHOW INDEX FROM `login_attempts` WHERE Key_name = 'idx_user_time'")->fetch()) {
        $pdo->exec('ALTER TABLE `login_attempts` ADD KEY `idx_user_time` (`username`, `attempted_at`)');
    }
}
