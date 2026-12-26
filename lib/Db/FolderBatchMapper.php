<?php

namespace OCA\DuplicateFinder\Db;

use OCA\DuplicateFinder\Exception\EvidenceConflictException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Immutable folder-batch revisions with transactional head compare-and-swap. */
class FolderBatchMapper
{
    public function __construct(private IDBConnection $db) {}

    private function row(string $table, array $criteria): ?array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($table);
        foreach ($criteria as $field => $value) {
            $qb->andWhere($qb->expr()->eq($field, $qb->createNamedParameter($value,
                is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)));
        }
        $result = $qb->setMaxResults(1)->executeQuery();
        try { $row = $result->fetch(); return $row === false ? null : $row; }
        finally { $result->closeCursor(); }
    }

    public function retry(string $creator, string $key, string $digest): ?array
    {
        $row = $this->row('df_folder_batch_revs', ['creator' => $creator, 'request_key' => $key]);
        if ($row === null) return null;
        if (!hash_equals($row['request_digest'], $digest)) {
            throw new EvidenceConflictException('Folder idempotency key reused with different content');
        }
        return json_decode($row['record_json'], true, 512, JSON_THROW_ON_ERROR);
    }

    public function save(?string $batchId, int $previous, string $key, string $digest, array $record): array
    {
        $creator = $record['creator'];
        $retry = $this->retry($creator, $key, $digest);
        if ($retry !== null) return $retry;
        $this->db->beginTransaction();
        try {
            $qb = $this->db->getQueryBuilder();
            if ($batchId === null) {
                $qb->insert('df_folder_batches')->values([
                    'batch_id' => $qb->createNamedParameter($record['batchId']),
                    'head_revision' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
                    'created_at' => $qb->createNamedParameter($record['createdAt'], IQueryBuilder::PARAM_INT),
                    'creator' => $qb->createNamedParameter($creator),
                ])->executeStatement();
            } else {
                $qb->update('df_folder_batches')
                    ->set('head_revision', $qb->createNamedParameter($previous + 1, IQueryBuilder::PARAM_INT))
                    ->where($qb->expr()->eq('batch_id', $qb->createNamedParameter($batchId)))
                    ->andWhere($qb->expr()->eq('head_revision', $qb->createNamedParameter($previous, IQueryBuilder::PARAM_INT)));
                if ($qb->executeStatement() !== 1) throw new EvidenceConflictException('Folder draft predecessor changed');
            }
            $qb = $this->db->getQueryBuilder();
            $values = [];
            foreach ([
                'batch_id' => $record['batchId'], 'revision' => $record['revision'],
                'creator' => $creator, 'created_at' => $record['createdAt'],
                'request_key' => $key, 'request_digest' => $digest,
                'record_json' => json_encode($record, JSON_THROW_ON_ERROR),
            ] as $field => $value) {
                $values[$field] = $qb->createNamedParameter($value,
                    is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
            }
            $qb->insert('df_folder_batch_revs')->values($values)->executeStatement();
            $this->db->commit();
            return $record;
        } catch (\Throwable $error) {
            $this->db->rollBack();
            $retry = $this->retry($creator, $key, $digest);
            if ($retry !== null) return $retry;
            if ($error instanceof EvidenceConflictException) throw $error;
            if ($error instanceof \OCP\DB\Exception &&
                $error->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new EvidenceConflictException('Concurrent folder draft conflict', 0, $error);
            }
            throw $error;
        }
    }

    public function revision(string $batchId, int $revision): ?array
    {
        $row = $this->row('df_folder_batch_revs', ['batch_id' => $batchId, 'revision' => $revision]);
        return $row === null ? null : json_decode($row['record_json'], true, 512, JSON_THROW_ON_ERROR);
    }

    public function headRevision(string $batchId): ?int
    {
        $row = $this->row('df_folder_batches', ['batch_id' => $batchId]);
        return $row === null ? null : (int)$row['head_revision'];
    }

    public function listing(int $cursor, int $limit): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'batch_id', 'head_revision', 'creator', 'created_at')
            ->from('df_folder_batches')
            ->where($qb->expr()->gt('id', $qb->createNamedParameter($cursor, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults($limit);
        $result = $qb->executeQuery();
        try {
            return array_map(static fn(array $row): array => [
                'id' => (int)$row['id'], 'batchId' => $row['batch_id'],
                'revision' => (int)$row['head_revision'], 'creator' => $row['creator'],
                'createdAt' => (int)$row['created_at'], 'executable' => false,
            ], $result->fetchAll());
        } finally { $result->closeCursor(); }
    }
}
