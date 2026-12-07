<?php
namespace App\Core;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

/**
 * Thin PDO wrapper. Single shared connection, prepared statements only.
 */
class Database
{
    private static ?Database $instance = null;
    private PDO $pdo;

    private function __construct(array $config)
    {
        // Fall back to sensible values so a partially-filled config.php cannot
        // take the whole site down with an obscure driver error.
        $host     = $config['host']     ?? '127.0.0.1';
        $port     = (int) ($config['port'] ?? 3306) ?: 3306;
        $database = $config['database'] ?? '';
        $charset  = $config['charset']  ?? 'utf8mb4';
        $username = $config['username'] ?? '';
        $password = $config['password'] ?? '';

        if ($database === '') {
            throw new RuntimeException(
                'No database name is configured. Set db.database in config/config.php '
                . '(or config/config.local.php).'
            );
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $database, $charset);

        try {
            $this->pdo = new PDO($dsn, $username, $password, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
            ]);
        } catch (PDOException $e) {
            throw new RuntimeException(
                'Database connection failed. Check config/config.php and confirm MySQL is running. (' . $e->getMessage() . ')',
                (int) $e->getCode(),
                $e
            );
        }

        $this->alignClock();
    }

    /**
     * Put the connection on PHP's clock.
     *
     * This matters for the columns MySQL fills in by itself — the
     * `created_at DEFAULT CURRENT_TIMESTAMP` on nearly every table. Without
     * it, a server running UTC stamps every new order and enquiry three
     * hours behind the time the shop is actually open.
     *
     * A numeric offset is used rather than a zone name because named zones
     * need MySQL's timezone tables loaded, which many shared hosts skip.
     *
     * Note what this is *not* for. It used to be the only thing standing
     * between a freshly published article and three hours of invisibility,
     * because the site asked MySQL whether a PHP-written date had arrived.
     * That was too much to rest on one `SET time_zone` that a host is free
     * to refuse — and it is refused, silently, below. Those decisions now
     * bind the moment from PHP instead; see Model::now(). This is a
     * convenience for the database's own defaults, nothing more.
     */
    private function alignClock(): void
    {
        $offset = (new \DateTimeImmutable())->format('P');   // e.g. +03:00

        if (preg_match('/^[+-]\d{2}:\d{2}$/', $offset) !== 1) {
            return;
        }

        try {
            $this->pdo->exec("SET time_zone = '{$offset}'");
        } catch (PDOException) {
            // Not fatal: the site works, dates are merely judged by the
            // server's clock rather than PHP's.
        }
    }

    public static function instance(?array $config = null): Database
    {
        if (self::$instance === null) {
            if ($config === null) {
                throw new RuntimeException('Database has not been initialised.');
            }
            self::$instance = new self($config);
        }
        return self::$instance;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** Scalar value from the first column of the first row. */
    public function value(string $sql, array $params = [])
    {
        $val = $this->run($sql, $params)->fetchColumn();
        return $val === false ? null : $val;
    }

    public function insert(string $table, array $data): int
    {
        $columns      = array_keys($data);
        $placeholders = array_map(static fn ($c) => ':' . $c, $columns);

        $sql = sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`, `', $columns),
            implode(', ', $placeholders)
        );

        $this->run($sql, $data);
        return (int) $this->pdo->lastInsertId();
    }

    public function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $assignments = [];
        foreach (array_keys($data) as $column) {
            $assignments[] = sprintf('`%s` = :%s', $column, $column);
        }

        $sql = sprintf('UPDATE `%s` SET %s WHERE %s', $table, implode(', ', $assignments), $where);

        return $this->run($sql, array_merge($data, $whereParams))->rowCount();
    }

    public function delete(string $table, string $where, array $params = []): int
    {
        return $this->run(sprintf('DELETE FROM `%s` WHERE %s', $table, $where), $params)->rowCount();
    }

    public function beginTransaction(): void
    {
        $this->pdo->beginTransaction();
    }

    public function commit(): void
    {
        $this->pdo->commit();
    }

    public function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }
}
