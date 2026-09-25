<?php
declare(strict_types=1);

final class ClientRepository
{
    /** Columns editable from the client form. */
    public const FIELDS = ['name', 'business_name', 'phone', 'alt_phone', 'email', 'city', 'address', 'gst_no', 'notes'];

    /** Linked financial records (per client row "c"). Any > 0 blocks delete. */
    private const FINANCE_COUNT_SQL = '((SELECT COUNT(*) FROM payments p WHERE p.client_id = c.id)
        + (SELECT COUNT(*) FROM invoices i WHERE i.client_id = c.id)
        + (SELECT COUNT(*) FROM quotations q WHERE q.client_id = c.id))';

    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM clients WHERE id = ?', [$id]);
    }

    /**
     * @param array{q?:string, city?:string, archived?:string} $filters archived = active | archived | all
     */
    public static function search(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = self::where($filters);
        return DB::all(
            'SELECT c.*,
                    (SELECT COUNT(*) FROM sites s WHERE s.client_id = c.id) AS site_count,
                    ' . self::FINANCE_COUNT_SQL . " AS finance_count
               FROM clients c {$where}
              ORDER BY c.created_at DESC, c.id DESC
              LIMIT ? OFFSET ?",
            [...$params, $limit, $offset]
        );
    }

    public static function count(array $filters): int
    {
        [$where, $params] = self::where($filters);
        return (int) DB::value("SELECT COUNT(*) FROM clients c {$where}", $params);
    }

    /** Distinct cities for the filter dropdown. */
    public static function cities(): array
    {
        return array_column(
            DB::all("SELECT DISTINCT city FROM clients WHERE city IS NOT NULL AND city <> '' ORDER BY city"),
            'city'
        );
    }

    /** Clients for a <select>: active ones, plus $includeId even if archived. */
    public static function forSelect(int $includeId = 0): array
    {
        $rows = DB::all(
            'SELECT id, name, business_name FROM clients WHERE archived_at IS NULL OR id = ? ORDER BY name',
            [$includeId]
        );
        $options = [];
        foreach ($rows as $r) {
            $options[$r['id']] = $r['name'] . ($r['business_name'] ? ' — ' . $r['business_name'] : '');
        }
        return $options;
    }

    public static function create(array $data): int
    {
        return DB::insert('clients', self::normalize($data));
    }

    public static function update(int $id, array $data): void
    {
        DB::update('clients', self::normalize($data), ['id' => $id]);
    }

    /** Reasons this client can't be deleted (empty = safe to delete). */
    public static function deleteBlockers(int $id): array
    {
        $row = DB::one(
            'SELECT (SELECT COUNT(*) FROM sites s WHERE s.client_id = c.id) AS site_count,
                    ' . self::FINANCE_COUNT_SQL . ' AS finance_count
               FROM clients c WHERE c.id = ?',
            [$id]
        );
        return self::blockersFromCounts((int) ($row['site_count'] ?? 0), (int) ($row['finance_count'] ?? 0));
    }

    /** Same as deleteBlockers() but from counts already loaded by search(). */
    public static function blockersFromRow(array $row): array
    {
        return self::blockersFromCounts((int) $row['site_count'], (int) $row['finance_count']);
    }

    public static function delete(int $id): void
    {
        DB::delete('clients', ['id' => $id]);
    }

    public static function setArchived(int $id, bool $archived): void
    {
        DB::update('clients', ['archived_at' => $archived ? date('Y-m-d H:i:s') : null], ['id' => $id]);
    }

    private static function blockersFromCounts(int $sites, int $finance): array
    {
        $reasons = [];
        if ($sites > 0) {
            $reasons[] = "{$sites} site(s) linked";
        }
        if ($finance > 0) {
            $reasons[] = "{$finance} payment/invoice/quotation record(s)";
        }
        return $reasons;
    }

    private static function normalize(array $data): array
    {
        $data = array_intersect_key($data, array_flip(self::FIELDS));
        if (isset($data['email'])) {
            $data['email'] = mb_strtolower($data['email']);
        }
        if (isset($data['gst_no'])) {
            $data['gst_no'] = strtoupper($data['gst_no']);
        }
        return nullify($data);
    }

    private static function where(array $filters): array
    {
        $where = [];
        $params = [];

        $archived = $filters['archived'] ?? 'active';
        if ($archived === 'archived') {
            $where[] = 'c.archived_at IS NOT NULL';
        } elseif ($archived !== 'all') {
            $where[] = 'c.archived_at IS NULL';
        }

        if (($filters['q'] ?? '') !== '') {
            $like = '%' . like_escape($filters['q']) . '%';
            $where[] = '(c.name LIKE ? OR c.business_name LIKE ? OR c.phone LIKE ? OR c.alt_phone LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }

        if (($filters['city'] ?? '') !== '') {
            $where[] = 'c.city = ?';
            $params[] = $filters['city'];
        }

        return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
    }
}
