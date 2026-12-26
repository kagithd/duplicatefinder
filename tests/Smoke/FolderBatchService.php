<?php
/** Standalone synthetic draft-service probe; database migration remains a lab test. */
require __DIR__ . '/../../lib/Db/FolderBatchMapper.php';
require __DIR__ . '/../../lib/Db/ReviewMapper.php';
require __DIR__ . '/../../lib/Service/ReviewService.php';
require __DIR__ . '/../../lib/Service/FolderBatchPolicy.php';
require __DIR__ . '/../../lib/Service/FolderBatchService.php';

use OCA\DuplicateFinder\Db\FolderBatchMapper;
use OCA\DuplicateFinder\Db\ReviewMapper;
use OCA\DuplicateFinder\Service\ReviewService;
use OCA\DuplicateFinder\Service\FolderBatchPolicy;
use OCA\DuplicateFinder\Service\FolderBatchService;

class MemoryFolders extends FolderBatchMapper {
    public array $records = [];
    public array $heads = [];
    public array $keys = [];
    public function __construct() {}
    public function retry(string $creator, string $key, string $digest): ?array {
        $entry = $this->keys[$creator . ':' . $key] ?? null;
        if ($entry === null) return null;
        if ($entry['digest'] !== $digest) throw new InvalidArgumentException('Conflicting retry');
        return $entry['record'];
    }
    public function save(?string $batchId, int $previous, string $key, string $digest, array $record): array {
        if ($batchId !== null && ($this->heads[$batchId] ?? null) !== $previous) throw new RuntimeException('Stale head');
        $this->heads[$record['batchId']] = $record['revision'];
        $this->records[$record['batchId']][$record['revision']] = $record;
        $this->keys[$record['creator'] . ':' . $key] = ['digest' => $digest, 'record' => $record];
        return $record;
    }
    public function revision(string $batchId, int $revision): ?array { return $this->records[$batchId][$revision] ?? null; }
    public function headRevision(string $batchId): ?int { return $this->heads[$batchId] ?? null; }
    public function listing(int $cursor, int $limit): array { return []; }
}
class MemoryReviews extends ReviewService {
    public function __construct(public array $files) {}
    public function reference(int $appRef): ?array { return $this->files[$appRef] ?? null; }
}
class MemoryNative extends ReviewMapper {
    public function __construct() {}
    public function isNativeHomeReference(int $appRef, string $hash): bool { return true; }
}

function ref(int $id, string $owner, string $path, int $nodeId, string $hash): array {
    return ['id' => $id, 'indexOwner' => $owner, 'owner' => $owner,
        'indexPath' => $path, 'path' => $path, 'nodeId' => $nodeId,
        'candidateHash' => $hash, 'availability' => 'available',
        'etag' => 'e' . $id, 'size' => 42, 'mtime' => 10, 'storageId' => 'home::' . $owner];
}
function verify(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$hash = str_repeat('c', 64);
$files = [
    1 => ref(1, 'alice', '/alice/files/SofortUpload/a.jpg', 10, $hash),
    2 => ref(2, 'bob', '/bob/files/handy/a.jpg', 20, $hash),
];
$mapper = new MemoryFolders();
$review = new MemoryReviews($files);
$service = new FolderBatchService($mapper, new FolderBatchPolicy(), $review, new MemoryNative());
$payload = ['folder' => '/alice/files/SofortUpload', 'preferredFolders' => ['/bob/files/handy'],
    'pairs' => [['sourceRef' => 1, 'keepRef' => 2,
        'expectedSource' => $files[1], 'expectedKeep' => $files[2]]],
    'note' => 'synthetic review', 'idempotencyKey' => 'synthetic-key-001',
    'navigation' => ['nextFileId' => 10, 'filesExamined' => 2,
        'preferredCandidates' => 1, 'withoutPreferredCandidate' => 1,
        'incompleteIndexPages' => 0, 'listingEnd' => false]];
$first = $service->create($payload, 'admin');
verify($first['revision'] === 1 && count($first['pairs']) === 1, 'Initial revision');
verify($first['executable'] === false && $first['completeFolderCoverage'] === false, 'Draft safety');
verify($first['navigation']['nextFileId'] === 10 && in_array('navigation_hint_not_verified', $first['limitations'], true), 'Cursor is an unverified hint');
$review->files[1]['etag'] = 'changed';
verify($service->create($payload, 'admin') === $first, 'Exact retry survives later metadata change');
$review->files[1]['etag'] = $files[1]['etag'];
$secondPayload = $payload;
$secondPayload['expectedPredecessor'] = 1;
$secondPayload['note'] = 'updated review';
$secondPayload['idempotencyKey'] = 'synthetic-key-002';
$second = $service->append($first['batchId'], $secondPayload, 'admin');
verify($second['revision'] === 2, 'New immutable revision');
verify($service->revision($first['batchId'], 1)['note'] === 'synthetic review', 'Old revision retained');
verify($service->revision($first['batchId'], 2)['headRevision'] === 2, 'Current head visible');
$invalidPayload = $payload;
$invalidPayload['idempotencyKey'] = 'synthetic-key-003';
$invalidPayload['navigation']['filesExamined'] = 3;
try { $service->create($invalidPayload, 'admin'); throw new RuntimeException('Inconsistent cursor accepted'); }
catch (InvalidArgumentException $expected) { verify(true, 'Inconsistent navigation counts rejected'); }
$mapper->records[$first['batchId']][2]['note'] = 'tampered';
try { $service->revision($first['batchId'], 2); throw new RuntimeException('Tampered revision accepted'); }
catch (RuntimeException $error) { verify($error->getMessage() === 'Folder draft fingerprint mismatch', 'Fingerprint check'); }
echo "Folder batch service: 9 synthetic assertions passed\n";
