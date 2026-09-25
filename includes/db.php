<?php
declare(strict_types=1);

/**
 * PDO singleton with small query helpers. Every value goes through a
 * prepared statement; table/column names are checked by ident().
 */
final class DB
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
            try {
                self::$pdo = new PDO($dsn, DB_USER, DB_PASS, [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]);
            } catch (PDOException $e) {
                // Re-throw without the constructor args (which include the password) in the trace.
                throw new RuntimeException('Database connection failed: ' . $e->getMessage());
            }
            // Keep NOW() / CURRENT_TIMESTAMP in the same timezone as PHP.
            self::$pdo->exec("SET time_zone = '" . (new DateTimeImmutable())->format('P') . "'");
        }
        return self::$pdo;
    }

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : ':' . ltrim($key, ':');
            if (is_bool($value)) {
                $value = (int) $value;
            }
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                $value === null => PDO::PARAM_NULL,
                default         => PDO::PARAM_STR,
            };
            $stmt->bindValue($name, $value, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $value = self::run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    public static function insert(string $table, array $data): int
    {
        $columns = implode(', ', array_map([self::class, 'ident'], array_keys($data)));
        $marks = implode(', ', array_fill(0, count($data), '?'));
        self::run(sprintf('INSERT INTO %s (%s) VALUES (%s)', self::ident($table), $columns, $marks), array_values($data));
        return (int) self::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $where column => value, joined with AND */
    public static function update(string $table, array $data, array $where): int
    {
        $set = implode(', ', array_map(fn ($c) => self::ident($c) . ' = ?', array_keys($data)));
        $sql = sprintf('UPDATE %s SET %s WHERE %s', self::ident($table), $set, self::whereClause($where));
        return self::run($sql, [...array_values($data), ...array_values($where)])->rowCount();
    }

    public static function delete(string $table, array $where): int
    {
        $sql = sprintf('DELETE FROM %s WHERE %s', self::ident($table), self::whereClause($where));
        return self::run($sql, array_values($where))->rowCount();
    }

    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function ident(string $name): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new InvalidArgumentException("Invalid SQL identifier: {$name}");
        }
        return "`{$name}`";
    }

    private static function whereClause(array $where): string
    {
        if (!$where) {
            throw new InvalidArgumentException('Refusing to run UPDATE/DELETE without a WHERE clause.');
        }
        return implode(' AND ', array_map(fn ($c) => self::ident($c) . ' = ?', array_keys($where)));
    }
}
