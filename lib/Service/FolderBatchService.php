<?php

namespace OCA\DuplicateFinder\Service;

use OCA\DuplicateFinder\Db\FolderBatchMapper;
use OCA\DuplicateFinder\Db\ReviewMapper;

/** Saves explicit cross-group folder choices as non-executable revisions. */
class FolderBatchService
{
    public function __construct(
        private FolderBatchMapper $mapper,
        private FolderBatchPolicy $policy,
        private ReviewService $review,
        private ReviewMapper $index,
    ) {}

    public function create(array $payload, string $creator): array
    {
        return $this->write(null, 0, $payload, $creator);
    }

    public function append(string $batchId, array $payload, string $creator): array
    {
        $this->batchId($batchId);
        if (!is_int($payload['expectedPredecessor'] ?? null) || $payload['expectedPredecessor'] < 1) {
            throw new \InvalidArgumentException('Expected predecessor required');
        }
        return $this->write($batchId, $payload['expectedPredecessor'], $payload, $creator);
    }

    private function write(?string $batchId, int $previous, array $payload, string $creator): array
    {
        $bytes = json_encode($payload, JSON_THROW_ON_ERROR);
        if (strlen($bytes) > 1024 * 1024 || array_diff(array_keys($payload),
            $batchId === null
                ? ['folder', 'preferredFolders', 'pairs', 'note', 'idempotencyKey']
                : ['folder', 'preferredFolders', 'pairs', 'note', 'idempotencyKey', 'expectedPredecessor'])) {
            throw new \InvalidArgumentException('Invalid folder draft request');
        }
        $key = $payload['idempotencyKey'] ?? null;
        if (!is_string($key) || !preg_match('/\A[A-Za-z0-9_-]{8,128}\z/D', $key) ||
            !is_string($payload['folder'] ?? null) ||
            !is_array($payload['preferredFolders'] ?? null) ||
            !is_array($payload['pairs'] ?? null) ||
            !is_string($payload['note'] ?? null) || strlen($payload['note']) > 4096) {
            throw new \InvalidArgumentException('Invalid folder draft fields');
        }
        $digest = hash('sha256', json_encode(['batchId' => $batchId, 'previous' => $previous,
            'payload' => $payload], JSON_THROW_ON_ERROR));
        $retry = $this->mapper->retry($creator, $key, $digest);
        if ($retry !== null) return $retry;
        $selection = $this->policy->build($payload['folder'], $payload['preferredFolders'], $payload['pairs'],
            fn(int $ref) => $this->review->reference($ref),
            fn(int $ref, string $hash): bool => $this->index->isNativeHomeReference($ref, $hash));
        $record = [
            'schemaVersion' => 1, 'kind' => 'folder_batch_draft',
            'batchId' => $batchId ?? bin2hex(random_bytes(16)),
            'revision' => $previous + 1, 'creator' => $creator, 'createdAt' => time(),
            'state' => 'decision_draft', 'note' => $payload['note'],
            ...$selection,
        ];
        $record['recordSha256'] = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
        if (strlen(json_encode($record, JSON_THROW_ON_ERROR)) > 2 * 1024 * 1024) {
            throw new \InvalidArgumentException('Folder draft exceeds saved record limit');
        }
        return $this->mapper->save($batchId, $previous, $key, $digest, $record);
    }

    public function revision(string $batchId, int $revision): ?array
    {
        $this->batchId($batchId);
        if ($revision < 1) throw new \InvalidArgumentException('Invalid revision');
        $record = $this->mapper->revision($batchId, $revision);
        if ($record === null) return null;
        $sha = $record['recordSha256'] ?? null;
        unset($record['recordSha256']);
        if (!is_string($sha) || !hash_equals($sha, hash('sha256', json_encode($record, JSON_THROW_ON_ERROR)))) {
            throw new \RuntimeException('Folder draft fingerprint mismatch');
        }
        $record['recordSha256'] = $sha;
        $record['headRevision'] = $this->mapper->headRevision($batchId);
        return $record;
    }

    public function listing(int $cursor, int $limit): array
    {
        if ($cursor < 0 || $limit < 1 || $limit > 50) throw new \InvalidArgumentException('Invalid folder draft page');
        $rows = $this->mapper->listing($cursor, $limit + 1);
        $more = count($rows) > $limit;
        $items = array_slice($rows, 0, $limit);
        return ['items' => $items, 'nextCursor' => $more ? end($items)['id'] : null];
    }

    private function batchId(string $id): void
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $id)) throw new \InvalidArgumentException('Invalid folder batch ID');
    }
}
