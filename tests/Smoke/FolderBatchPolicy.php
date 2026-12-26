<?php
/** Standalone synthetic policy probe; run with php tests/Smoke/FolderBatchPolicy.php. */
require __DIR__ . '/../../lib/Service/FolderBatchPolicy.php';

use OCA\DuplicateFinder\Service\FolderBatchPolicy;

function fileRef(int $id, string $owner, string $path, int $nodeId, string $hash): array {
    return ['id' => $id, 'indexOwner' => $owner, 'owner' => $owner,
        'indexPath' => $path, 'path' => $path, 'nodeId' => $nodeId,
        'candidateHash' => $hash, 'availability' => 'available',
        'etag' => 'e' . $id, 'size' => 42, 'mtime' => 10, 'storageId' => 'home::' . $owner];
}
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function rejected(callable $run): void {
    try { $run(); }
    catch (InvalidArgumentException $expected) { return; }
    throw new RuntimeException('Unsafe selection was accepted');
}

$hashA = str_repeat('a', 64);
$hashB = str_repeat('b', 64);
$refs = [
    1 => fileRef(1, 'alice', '/alice/files/SofortUpload/a.jpg', 10, $hashA),
    2 => fileRef(2, 'bob', '/bob/files/handy/a.jpg', 20, $hashA),
    3 => fileRef(3, 'alice', '/alice/files/SofortUpload/b.jpg', 30, $hashB),
    4 => fileRef(4, 'bob', '/bob/files/handy/b.jpg', 40, $hashB),
];
$pair = static fn(int $source, int $keep): array => [
    'sourceRef' => $source, 'keepRef' => $keep,
    'expectedSource' => $refs[$source], 'expectedKeep' => $refs[$keep],
];
$lookup = static fn(int $id): ?array => $refs[$id] ?? null;
$native = static fn(int $id, string $hash): bool => isset($refs[$id]) && $refs[$id]['candidateHash'] === $hash;
$policy = new FolderBatchPolicy();
$record = $policy->build('/alice/files/SofortUpload', ['/bob/files/handy'],
    [$pair(1, 2), $pair(3, 4)], $lookup, $native);
check(count($record['pairs']) === 2, 'Cross-group pair count');
check($record['executable'] === false && $record['completeFolderCoverage'] === false, 'Draft cannot execute');
check($record['pairs'][0]['source']['indexPath'] === '/alice/files/SofortUpload/a.jpg', 'Full source path');
check($record['pairs'][1]['kept']['indexOwner'] === 'bob', 'Cross-user kept file');

rejected(fn() => $policy->build('/alice/files/SofortUpload', ['/bob/files/handy'],
    [$pair(1, 2), $pair(1, 2)], $lookup, $native));
rejected(fn() => $policy->build('/alice/files/SofortUpload2', ['/bob/files/handy'],
    [$pair(1, 2)], $lookup, $native));
$alias = $refs;
$alias[2]['nodeId'] = 10;
rejected(fn() => $policy->build('/alice/files/SofortUpload', ['/bob/files/handy'],
    [['sourceRef' => 1, 'keepRef' => 2, 'expectedSource' => $alias[1], 'expectedKeep' => $alias[2]]],
    static fn(int $id): ?array => $alias[$id] ?? null,
    static fn(): bool => true));
$calls = 0;
rejected(fn() => $policy->build('/alice/files/SofortUpload', ['/bob/files/handy'],
    [$pair(1, 2)], static function (int $id) use (&$calls, $refs): ?array {
        $calls++;
        $record = $refs[$id] ?? null;
        if ($calls > 2 && $id === 1) $record['etag'] = 'changed';
        return $record;
    }, $native));
rejected(fn() => $policy->build('/alice/files/SofortUpload', ['/bob/files/handy'],
    [$pair(1, 2)], $lookup, static fn(int $id): bool => $id !== 2));
echo "Folder batch policy: 6 synthetic cases passed\n";
