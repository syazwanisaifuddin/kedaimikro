<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Database;

use PDO;

/**
 * Builds a PDO connection from a DATABASE_URL.
 *
 *   sqlite:var/products.sqlite         (local, relative to the service root)
 *   sqlite::memory:                    (tests)
 *   pgsql://user:pass@host:5432/dbname (docker-compose)
 *   mysql://user:pass@host:3306/dbname
 */
final class ConnectionFactory
{
    public static function fromUrl(string $url): PDO
    {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        if (str_starts_with($url, 'sqlite:')) {
            $path = substr($url, strlen('sqlite:'));
            if ($path !== ':memory:' && !is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            $pdo = new PDO($url, null, null, $options);
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('PRAGMA foreign_keys = ON');

            return $pdo;
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'], $parts['path'])) {
            throw new \InvalidArgumentException('Invalid DATABASE_URL.');
        }
        $driver = match ($parts['scheme']) {
            'pgsql', 'postgres', 'postgresql' => 'pgsql',
            'mysql', 'mariadb' => 'mysql',
            default => throw new \InvalidArgumentException("Unsupported database scheme '{$parts['scheme']}'."),
        };
        $dsn = sprintf('%s:host=%s;port=%d;dbname=%s', $driver, $parts['host'], $parts['port'] ?? ($driver === 'pgsql' ? 5432 : 3306), ltrim($parts['path'], '/'));
        if ($driver === 'mysql') {
            $dsn .= ';charset=utf8mb4';
        }

        return new PDO($dsn, urldecode($parts['user'] ?? ''), urldecode($parts['pass'] ?? ''), $options);
    }

    /** Retry while the database container is still starting up. */
    public static function fromUrlWithRetry(string $url, int $attempts = 30, int $delayMs = 1000): PDO
    {
        for ($i = 1; ; $i++) {
            try {
                return self::fromUrl($url);
            } catch (\PDOException $e) {
                if ($i >= $attempts) {
                    throw $e;
                }
                usleep($delayMs * 1000);
            }
        }
    }
}
