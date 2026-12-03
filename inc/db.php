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
