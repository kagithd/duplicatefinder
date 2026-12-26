<?php

namespace OCA\DuplicateFinder\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Bounded, read-only view of Nextcloud's native home filecache. */
class FolderInventoryMapper
{
    public function __construct(private IDBConnection $db) {}

    public function files(string $owner, string $folder, int $cursor, int $limit): array
    {
        $relative = substr($folder, strlen('/' . $owner . '/'));
        $prefix = rtrim($relative, '/') . '/';
        $qb = $this->db->getQueryBuilder();
        $qb->select('fc.fileid', 'fc.path', 'fc.size', 'fc.mtime', 'fc.etag')
            ->from('filecache', 'fc')
            ->innerJoin('fc', 'storages', 's', $qb->expr()->eq('fc.storage', 's.numeric_id'))
            ->leftJoin('fc', 'mimetypes', 'mt', $qb->expr()->eq('fc.mimetype', 'mt.id'))
            ->where($qb->expr()->eq('s.id', $qb->createNamedParameter('home::' . $owner)))
            ->andWhere($qb->expr()->gt('fc.fileid', $qb->createNamedParameter($cursor, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq($qb->createFunction('SUBSTR(fc.path, 1, '
                . $qb->createNamedParameter(mb_strlen($prefix, 'UTF-8'), IQueryBuilder::PARAM_INT) . ')'),
                $qb->createNamedParameter($prefix)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('mt.mimetype'),
                $qb->expr()->neq('mt.mimetype', $qb->createNamedParameter('httpd/unix-directory'))))
            ->orderBy('fc.fileid', 'ASC')->setMaxResults($limit);
        $result = $qb->executeQuery();
        try { return $result->fetchAll(); }
        finally { $result->closeCursor(); }
    }

    public function indexedPaths(string $owner, array $paths): array
    {
        if ($paths === []) return ['items' => [], 'complete' => true];
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'owner', 'path', 'file_hash', 'ignored')
            ->from('duplicatefinder_finfo')
            ->where($qb->expr()->eq('owner', $qb->createNamedParameter($owner)))
            ->andWhere($qb->expr()->in('path', $qb->createNamedParameter($paths, IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('id', 'ASC')->setMaxResults(101);
        $result = $qb->executeQuery();
        try {
            $rows = $result->fetchAll();
            return ['items' => array_slice($rows, 0, 100), 'complete' => count($rows) <= 100];
        }
        finally { $result->closeCursor(); }
    }
}
