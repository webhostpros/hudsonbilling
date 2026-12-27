<?php
declare(strict_types=1);

function hudson_database(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = hudson_local_config()['database'] ?? [];
    $host = (string) ($config['host'] ?? 'localhost');
    $name = (string) ($config['name'] ?? '');
    $charset = (string) ($config['charset'] ?? 'utf8mb4');
    $dsn = "mysql:host={$host};dbname={$name};charset={$charset}";

    $pdo = new PDO($dsn, (string) ($config['username'] ?? ''), (string) ($config['password'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    // The same rules on every server, whatever its own defaults are.
    $pdo->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    return $pdo;
}

function hudson_database_error(Throwable $exception): string
{
    error_log('HudsonBilling database error: ' . $exception->getMessage());
    return 'The account system is temporarily unavailable. Please try again shortly.';
}
