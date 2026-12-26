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
        $identities = $this->identitySummaries($items);
        foreach ($items as &$item) {
            $item['fileIdentities'] = $identities[$item['hash']] ?? [
                'status' => 'unknown', 'distinct' => 0, 'resolved' => 0,
            ];
        }
        unset($item);
        return ['items' => $items, 'nextCursor' => $nextCursor];
    }

    /**
     * Only physical files in their owner's home storage. Shared mount aliases,
     * SMB and group folders do not count as additional local copies. The
     * existing filecache is used; no second hash index or content read.
     */
    public function nativeHomeGroups(string $cursor, int $limit, string $owner = '', string $folder = ''): array
    {
        $qb = $this->nativeHomeQuery();
        $qb->select('f.file_hash')
            ->selectAlias($qb->createFunction('COUNT(DISTINCT fc.fileid)'), 'native_file_ids')
            ->selectAlias($qb->createFunction('COUNT(*)'), 'native_references')
            ->selectAlias($qb->createFunction('MIN(f.path)'), 'sample_path')
            ->andWhere($qb->expr()->gt('f.file_hash', $qb->createNamedParameter($cursor)))
            ->groupBy('f.file_hash')
            ->having($qb->expr()->gte($qb->createFunction('COUNT(DISTINCT fc.fileid)'),
                $qb->createNamedParameter(2, IQueryBuilder::PARAM_INT)));
        $this->nativeScopeHaving($qb, $owner, $folder);
        $qb->orderBy('f.file_hash', 'ASC')->setMaxResults($limit + 1);
        $result = $qb->executeQuery();
        try { $raw = $result->fetchAll(); }
        finally { $result->closeCursor(); }
        $hasMore = count($raw) > $limit;
        $raw = array_slice($raw, 0, $limit);
        $last = $raw ? end($raw)['file_hash'] : null;
        $nextCursor = $hasMore && $last !== null
            ? (preg_match('/\A[0-9a-f]{64}\z/D', $last) ? $last : '~' . bin2hex($last)) : null;
        $hashes = [];
        foreach ($raw as $row) {
            if (preg_match('/\A[0-9a-f]{64}\z/D', $row['file_hash'])) $hashes[$row['file_hash']] = true;
        }
        if (!$hashes) return ['items' => [], 'nextCursor' => $nextCursor, 'scope' => 'native_home'];

        // Verify lowercase canonical hashes on this bounded page. A
        // case-insensitive database collation must not create false groups.
        $checked = $this->nativeHomeQuery();
        $checked->select('f.file_hash')
            ->selectAlias($checked->createFunction('COUNT(DISTINCT fc.fileid)'), 'native_file_ids')
            ->selectAlias($checked->createFunction('COUNT(*)'), 'native_references')
            ->selectAlias($checked->createFunction('MIN(f.path)'), 'sample_path')
            ->andWhere($checked->expr()->in('f.file_hash', $checked->createNamedParameter(array_keys($hashes), IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($checked->expr()->eq($checked->createFunction('LENGTH(f.file_hash)'), $checked->createNamedParameter(64, IQueryBuilder::PARAM_INT)))
            ->andWhere($checked->expr()->eq($checked->createFunction(self::remainingHashCharacters('f.file_hash')), $checked->createNamedParameter('')))
            ->groupBy('f.file_hash')
            ->having($checked->expr()->gte($checked->createFunction('COUNT(DISTINCT fc.fileid)'),
                $checked->createNamedParameter(2, IQueryBuilder::PARAM_INT)));
        $this->nativeScopeHaving($checked, $owner, $folder);
        $result = $checked->executeQuery();
        try {
            $details = [];
            foreach ($result->fetchAll() as $row) $details[$row['file_hash']] = $row;
        } finally { $result->closeCursor(); }
        $items = [];
        foreach ($raw as $row) {
            $hash = $row['file_hash'];
            if (!isset($details[$hash])) continue;
            $detail = $details[$hash];
            $items[] = ['hash' => $hash,
                'referenceCount' => (int)$detail['native_references'],
                'samplePath' => $detail['sample_path'],
                'fileIdentities' => ['status' => 'multiple',
                    'distinct' => (int)$detail['native_file_ids'],
                    'resolved' => (int)$detail['native_references']]];
        }
        return ['items' => $items, 'nextCursor' => $nextCursor, 'scope' => 'native_home'];
    }

    private function nativeHomeQuery(): IQueryBuilder
    {
        $qb = $this->db->getQueryBuilder();
        $relative = $qb->func()->substring('f.path',
            $qb->func()->add($qb->createFunction('LENGTH(f.owner)'),
                $qb->createNamedParameter(3, IQueryBuilder::PARAM_INT)));
        $homeId = $qb->func()->concat($qb->createNamedParameter('home::'), 'f.owner');
        $prefix = $qb->func()->substring('f.path', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
            $qb->func()->add($qb->createFunction('LENGTH(f.owner)'),
                $qb->createNamedParameter(8, IQueryBuilder::PARAM_INT)));
        $expectedPrefix = $qb->func()->concat($qb->createNamedParameter('/'), 'f.owner',
            $qb->createNamedParameter('/files/'));
        return $qb->from('duplicatefinder_finfo', 'f')
            ->innerJoin('f', 'storages', 's', $qb->expr()->eq('s.id', $homeId))
            ->innerJoin('f', 'filecache', 'fc', $qb->expr()->andX(
                $qb->expr()->eq('fc.storage', 's.numeric_id'),
                $qb->expr()->eq('fc.path_hash', $qb->func()->md5($relative)),
                $qb->expr()->eq('fc.path', $relative)))
            ->where($qb->expr()->eq('f.ignored', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($qb->expr()->eq($prefix, $expectedPrefix));
    }

    private function nativeScopeHaving(IQueryBuilder $qb, string $owner, string $folder): void
    {
        $conditions = [];
        if ($owner !== '') $conditions[] = 'f.owner = ' . $qb->createNamedParameter($owner);
        if ($folder !== '') {
            $prefix = rtrim($folder, '/') . '/';
            $conditions[] = 'SUBSTR(f.path, 1, '
                . $qb->createNamedParameter(mb_strlen($prefix, 'UTF-8'), IQueryBuilder::PARAM_INT)
                . ') = ' . $qb->createNamedParameter($prefix);
        }
        if ($conditions) {
            $qb->andHaving($qb->expr()->gt($qb->createFunction('SUM(CASE WHEN '
                . implode(' AND ', $conditions) . ' THEN 1 ELSE 0 END)'),
                $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
        }
    }

    /**
     * Resolve only metadata on the current group page. A filecache ID is a
     * physical identity hint, not proof that the bytes still match the index.
     * The cap keeps one pathological group from making navigation unbounded.
     *
     * @return array<string, array{status:string,distinct:int,resolved:int}>
     */
    private function identitySummaries(array $groups): array
    {
        if (!$groups) return [];
        $hashes = array_column($groups, 'hash');
        $expected = array_column($groups, 'referenceCount', 'hash');
        $rows = $this->db->getQueryBuilder();
        $rows->select('id', 'owner', 'path', 'file_hash')->from('duplicatefinder_finfo')
            ->where($rows->expr()->eq('ignored', $rows->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($rows->expr()->in('file_hash', $rows->createNamedParameter($hashes, IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('file_hash', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults(5001);
        $result = $rows->executeQuery();
        try { $refs = $result->fetchAll(); }
        finally { $result->closeCursor(); }
        $refs = array_values(array_filter($refs, static fn (array $ref): bool => isset($expected[$ref['file_hash']])));

        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'mount_point', 'storage_id', 'root_id')->from('mounts');
        $result = $qb->executeQuery();
        try { $mountRows = $result->fetchAll(); }
        finally { $result->closeCursor(); }
        $mounts = [];
        $rootIds = [];
        foreach ($mountRows as $mount) {
            $mounts[$mount['user_id']][] = $mount;
            $rootIds[(int)$mount['root_id']] = true;
        }
        foreach ($mounts as &$userMounts) {
            usort($userMounts, static fn (array $a, array $b): int => strlen($b['mount_point']) <=> strlen($a['mount_point']));
        }
        unset($userMounts);

        $roots = [];
        foreach (array_chunk(array_keys($rootIds), 500) as $ids) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('fileid', 'storage', 'path')->from('filecache')
                ->where($qb->expr()->in('fileid', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            try {
                foreach ($result->fetchAll() as $root) $roots[(int)$root['fileid']] = $root;
            } finally { $result->closeCursor(); }
        }

        $paths = [];
        $seen = [];
        foreach ($refs as $ref) {
            $hash = $ref['file_hash'];
            $seen[$hash] = ($seen[$hash] ?? 0) + 1;
            foreach ($mounts[$ref['owner']] ?? [] as $mount) {
                if (!str_starts_with($ref['path'], $mount['mount_point'])) continue;
                $root = $roots[(int)$mount['root_id']] ?? null;
                if ($root !== null && (int)$root['storage'] === (int)$mount['storage_id']) {
                    $suffix = substr($ref['path'], strlen($mount['mount_point']));
                    $path = $root['path'] === '' ? $suffix : rtrim($root['path'], '/') . '/' . $suffix;
                    $paths[(int)$mount['storage_id']][md5($path)] = $path;
                    $refPaths[$hash][] = [(int)$mount['storage_id'], md5($path), $path];
                }
                break;
            }
        }

        $fileIds = [];
        foreach ($paths as $storage => $byHash) {
            foreach (array_chunk(array_keys($byHash), 500) as $chunk) {
                $qb = $this->db->getQueryBuilder();
                $qb->select('fileid', 'path_hash', 'path')->from('filecache')
                    ->where($qb->expr()->eq('storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)))
                    ->andWhere($qb->expr()->in('path_hash', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
                $result = $qb->executeQuery();
                try {
                    foreach ($result->fetchAll() as $file) {
                        $fileIds[$storage][$file['path_hash']][$file['path']] = (int)$file['fileid'];
                    }
                } finally { $result->closeCursor(); }
            }
        }

        $summaries = [];
        foreach ($groups as $group) {
            $hash = $group['hash'];
            $ids = [];
            $resolved = 0;
            foreach ($refPaths[$hash] ?? [] as [$storage, $pathHash, $path]) {
                $id = $fileIds[$storage][$pathHash][$path] ?? null;
                if ($id === null) continue;
                $ids[$id] = true;
                $resolved++;
            }
            $distinct = count($ids);
            $complete = ($seen[$hash] ?? 0) === $expected[$hash] && $resolved === $expected[$hash];
            $summaries[$hash] = [
                'status' => $distinct >= 2 ? 'multiple' : ($complete && $distinct === 1 ? 'same' : 'unknown'),
                'distinct' => $distinct, 'resolved' => $resolved,
            ];
        }
        return $summaries;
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

    public function nativeHomeMembers(string $hash, int $cursor, int $limit): array
    {
        $qb = $this->nativeHomeQuery();
        $qb->select('f.id', 'f.owner', 'f.path', 'f.file_hash', 'f.ignored')
            ->andWhere($qb->expr()->eq('f.file_hash', $qb->createNamedParameter($hash)))
            ->andWhere($qb->expr()->gt('f.id', $qb->createNamedParameter($cursor, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq($qb->createFunction('LENGTH(f.file_hash)'), $qb->createNamedParameter(64, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq($qb->createFunction(self::remainingHashCharacters('f.file_hash')), $qb->createNamedParameter('')))
            ->orderBy('f.id', 'ASC')->setMaxResults($limit);
        $result = $qb->executeQuery();
        try { return $result->fetchAll(); }
        finally { $result->closeCursor(); }
    }

    /** Re-resolve one reference against its owner's native home filecache. */
    public function isNativeHomeReference(int $appRef, string $hash): bool
    {
        $qb = $this->nativeHomeQuery();
        $qb->select('f.id')
            ->andWhere($qb->expr()->eq('f.id', $qb->createNamedParameter($appRef, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('f.file_hash', $qb->createNamedParameter($hash)))
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        try { return $result->fetch() !== false; }
        finally { $result->closeCursor(); }
    }
}
