<?php
declare(strict_types=1);
defined('WF_API') || exit;

/** PDO for the API app's own database. Prepared statements only. */
final class ApiDb
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', config('db_host'), (int) config('db_port'), config('db_name'));
            try {
                self::$pdo = new PDO($dsn, (string) config('db_user'), (string) config('db_pass'), [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]);
            } catch (PDOException $e) {
                throw new RuntimeException('Database connection failed.'); // never the DSN or the password
            }
        }
        return self::$pdo;
    }

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute(array_values($params));
        return $stmt;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }
}

/** The submission that belongs to one onboarding link. */
final class Submission
{
    public static function find(string $tokenId): ?array
    {
        $row = ApiDb::one('SELECT * FROM submissions WHERE token_id = ?', [$tokenId]);
        if ($row) {
            $row['data'] = json_decode((string) ($row['data_json'] ?? ''), true) ?: [];
            $row['files'] = json_decode((string) ($row['files_json'] ?? ''), true) ?: [];
        }
        return $row;
    }

    /** The row for this link, made on first use. */
    public static function open(string $tokenId): array
    {
        ApiDb::run('INSERT IGNORE INTO submissions (token_id, ip) VALUES (?, ?)', [$tokenId, client_ip()]);
        return self::find($tokenId) ?? throw new RuntimeException('Could not open the submission.');
    }

    /** Only while it is a draft: a submitted form is locked. @return bool saved */
    public static function saveData(string $tokenId, array $data): bool
    {
        return ApiDb::run(
            "UPDATE submissions SET data_json = ? WHERE token_id = ? AND status = 'draft'",
            [json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $tokenId]
        )->rowCount() >= 0 && self::isDraft($tokenId);
    }

    public static function saveFiles(string $tokenId, array $files): bool
    {
        ApiDb::run(
            "UPDATE submissions SET files_json = ? WHERE token_id = ? AND status = 'draft'",
            [json_encode(array_values($files), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $tokenId]
        );
        return self::isDraft($tokenId);
    }

    public static function submit(string $tokenId): bool
    {
        return ApiDb::run("UPDATE submissions SET status = 'submitted', submitted_at = NOW() WHERE token_id = ? AND status = 'draft'", [$tokenId])->rowCount() === 1;
    }

    public static function isDraft(string $tokenId): bool
    {
        return (ApiDb::one('SELECT status FROM submissions WHERE token_id = ?', [$tokenId])['status'] ?? '') === 'draft';
    }
}
