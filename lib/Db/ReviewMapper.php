<?php

namespace OCA\DuplicateFinder\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Read-only queries against the existing hash index; no separate index. */
class ReviewMapper
{
    private IDBConnection $db;

    public function __construct(IDBConnection $db)
    {
        $this->db = $db;
    }

    public function reference(int $appRef): ?array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'owner', 'path', 'file_hash', 'ignored')->from('duplicatefinder_finfo')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($appRef, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        try {
            $row = $result->fetch();
            return $row === false ? null : $row;
        } finally {
            $result->closeCursor();
        }
    }
    public function candidateHash(int $appRef): ?string
    {
        $row = $this->reference($appRef);
        return $row !== null && !(bool)$row['ignored'] ? $row['file_hash'] : null;
    }
    public function groups(string $cursor, int $limit, string $owner = '', string $folder = ''): array
    {
        // Keep the scan covered by (ignored, file_hash). Validation and path
        // aggregation across the whole index make the first page slow on MySQL.
        $qb = $this->db->getQueryBuilder();
        $qb->select('file_hash')
            ->from('duplicatefinder_finfo')
            ->where($qb->expr()->eq('ignored', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($qb->expr()->gt('file_hash', $qb->createNamedParameter($cursor)))
            ->groupBy('file_hash')
            ->having($qb->expr()->gte($qb->createFunction('COUNT(*)'), $qb->createNamedParameter(2, IQueryBuilder::PARAM_INT)));
        // The scope selects candidate hashes; all their copies remain visible.
        if ($owner !== '' || $folder !== '') {
            $globalSql = $qb->getSQL();
            $scope = $this->db->getQueryBuilder();
            $scope->select('scope.id')->from('duplicatefinder_finfo', 'scope')
                ->where($scope->expr()->eq('scope.ignored', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
                ->andWhere($scope->expr()->eq('scope.file_hash', 'candidate.file_hash'));
            if ($owner !== '') $scope->andWhere($scope->expr()->eq('scope.owner', $qb->createNamedParameter($owner)));
            if ($folder !== '') {
                $prefix = rtrim($folder, '/') . '/';
                $scope->andWhere($scope->expr()->eq(
                    $scope->createFunction('SUBSTR(scope.path, 1, ' . $qb->createNamedParameter(mb_strlen($prefix, 'UTF-8'), IQueryBuilder::PARAM_INT) . ')'),
                    $qb->createNamedParameter($prefix)));
            }
            $qb->resetQueryPart('select')->resetQueryPart('from')->resetQueryPart('where')
                ->resetQueryPart('groupBy')->resetQueryPart('having');
            $qb->select('candidate.file_hash')
                ->from($qb->createFunction('(' . $globalSql . ')'), 'candidate')
                ->where($qb->createFunction('EXISTS (' . $scope->getSQL() . ')'));
        }
        $qb->orderBy(($owner !== '' || $folder !== '') ? 'candidate.file_hash' : 'file_hash', 'ASC')
            ->setMaxResults($limit + 1);
        $result = $qb->executeQuery();
        try {
            $raw = $result->fetchAll();
        } finally {
            $result->closeCursor();
        }
        $hasMore = count($raw) > $limit;
        $raw = array_slice($raw, 0, $limit);
        $last = $raw ? end($raw)['file_hash'] : null;
        $nextCursor = $hasMore && $last !== null
            ? (preg_match('/\A[0-9a-f]{64}\z/D', $last) ? $last : '~' . bin2hex($last))
            : null;
        $hashes = [];
        foreach ($raw as $row) {
            $hash = $row['file_hash'];
            if (preg_match('/\A[0-9a-fA-F]{64}\z/D', $hash)) {
                $hashes[strtolower($hash)] = true;
            }
        }
        if (!$hashes) return ['items' => [], 'nextCursor' => $nextCursor];

        // Validate canonical rows and get example paths only for this small page.
        // This also excludes a false group formed by case-insensitive collation.
        $checked = $this->db->getQueryBuilder();
        $checked->select('file_hash')
            ->selectAlias($checked->createFunction('COUNT(*)'), 'reference_count')
            ->selectAlias($checked->createFunction('MIN(path)'), 'sample_path')
            ->from('duplicatefinder_finfo')
            ->where($checked->expr()->eq('ignored', $checked->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($checked->expr()->in('file_hash', $checked->createNamedParameter(array_keys($hashes), IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($checked->expr()->eq($checked->createFunction('LENGTH(file_hash)'), $checked->createNamedParameter(64, IQueryBuilder::PARAM_INT)))
            ->andWhere($checked->expr()->eq($checked->createFunction(self::remainingHashCharacters('file_hash')), $checked->createNamedParameter('')))
            ->groupBy('file_hash')
            ->having($checked->expr()->gte($checked->createFunction('COUNT(*)'), $checked->createNamedParameter(2, IQueryBuilder::PARAM_INT)));
        $result = $checked->executeQuery();
        try {
            $details = [];
            foreach ($result->fetchAll() as $row) $details[$row['file_hash']] = $row;
        } finally {
            $result->closeCursor();
        }

        $allowed = $this->scopedHashes(array_keys($details), $owner, $folder);
        $items = [];
        foreach ($raw as $row) {
            $hash = strtolower($row['file_hash']);
            if (!isset($details[$hash], $allowed[$hash])) continue;
            $detail = $details[$hash];
            $items[] = [
                'hash' => $hash,
                'referenceCount' => (int)$detail['reference_count'],
                'samplePath' => $detail['sample_path'],
            ];
            unset($details[$hash]);
        }
        return ['items' => $items, 'nextCursor' => $nextCursor];
    }

    private static function remainingHashCharacters(string $column): string
    {
        foreach (str_split('0123456789abcdef') as $digit) {
            $column = "REPLACE($column, '$digit', '')";
        }
        return $column;
    }

    /** @return array<string, bool> */
    private function scopedHashes(array $hashes, string $owner, string $folder): array
    {
        if (!$hashes) return [];
        if ($owner === '' && $folder === '') return array_fill_keys($hashes, true);
        $qb = $this->db->getQueryBuilder();
        $qb->select('file_hash')->from('duplicatefinder_finfo')
            ->where($qb->expr()->eq('ignored', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($qb->expr()->in('file_hash', $qb->createNamedParameter($hashes, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->eq($qb->createFunction('LENGTH(file_hash)'), $qb->createNamedParameter(64, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq($qb->createFunction(self::remainingHashCharacters('file_hash')), $qb->createNamedParameter('')));
        if ($owner !== '') $qb->andWhere($qb->expr()->eq('owner', $qb->createNamedParameter($owner)));
        if ($folder !== '') {
            $prefix = rtrim($folder, '/') . '/';
            $qb->andWhere($qb->expr()->eq(
                $qb->createFunction('SUBSTR(path, 1, ' . $qb->createNamedParameter(mb_strlen($prefix, 'UTF-8'), IQueryBuilder::PARAM_INT) . ')'),
                $qb->createNamedParameter($prefix)));
        }
        $qb->groupBy('file_hash');
        $result = $qb->executeQuery();
        try {
            return array_fill_keys(array_column($result->fetchAll(), 'file_hash'), true);
        } finally {
            $result->closeCursor();
        }
    }

    /** Indexed duplicate candidates with no report at all; not a freshness classification. */
    public function missingFindings(int $cursor, int $limit, string $owner = '', string $folder = '', string $mime = ''): array
    {
        if ($cursor < 0 || $limit < 1 || $limit > 101) throw new \InvalidArgumentException('Invalid page');
        $qb = $this->db->getQueryBuilder();
        $qb->select('f.id', 'f.owner', 'f.path', 'f.file_hash', 'f.mimetype', 'f.ignored')
            ->from('duplicatefinder_finfo', 'f')
            ->where($qb->expr()->gt('f.id', $qb->createNamedParameter($cursor, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('f.ignored', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)));
        if ($owner !== '') $qb->andWhere($qb->expr()->eq('f.owner', $qb->createNamedParameter($owner)));
        if ($mime !== '') $qb->andWhere($qb->expr()->eq('f.mimetype', $qb->createNamedParameter($mime)));
        if ($folder !== '') {
            $prefix = rtrim($folder, '/') . '/';
            $qb->andWhere($qb->expr()->eq($qb->createFunction('SUBSTR(f.path, 1, ' . $qb->createNamedParameter(mb_strlen($prefix, 'UTF-8'), IQueryBuilder::PARAM_INT) . ')'), $qb->createNamedParameter($prefix)));
        }
        $evidence = $this->db->getQueryBuilder();
        $evidence->select('e.id')->from('df_review_evidence', 'e')->where($evidence->expr()->eq('e.app_ref', 'f.id'));
        $remaining = 'f.file_hash';
        foreach (str_split('0123456789abcdef') as $digit) $remaining = "REPLACE($remaining, '$digit', '')";
        $peer = $this->db->getQueryBuilder();
        $peer->select('p.id')->from('duplicatefinder_finfo', 'p')
            ->where($peer->expr()->eq('p.file_hash', 'f.file_hash'))
            ->andWhere($peer->expr()->neq('p.id', 'f.id'))
            ->andWhere($peer->expr()->eq('p.ignored', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)));
        // Guard expensive validation: already reported references cannot match.
        // A plain AND allows SQLite to validate every hash before its subquery.
        $qb->andWhere($qb->createFunction('CASE WHEN EXISTS (' . $evidence->getSQL() . ') THEN 0 '
            . 'WHEN LENGTH(f.file_hash) = 64 AND ' . $remaining . " = '' AND EXISTS (" . $peer->getSQL()
            . ') THEN 1 ELSE 0 END = 1'));
        $qb->orderBy('f.id', 'ASC')->setMaxResults($limit);
        $result = $qb->executeQuery();
        try { return $result->fetchAll(); }
        finally { $result->closeCursor(); }
    }

    public function members(string $hash, int $cursor, int $limit): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'owner', 'path', 'file_hash', 'ignored')
            ->from('duplicatefinder_finfo')
            ->where($qb->expr()->eq('file_hash', $qb->createNamedParameter($hash)))
            ->andWhere($qb->expr()->eq('ignored', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($cursor, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')
            ->setMaxResults($limit);
        $result = $qb->executeQuery();
        try {
            return $result->fetchAll();
        } finally {
            $result->closeCursor();
        }
    }
}
