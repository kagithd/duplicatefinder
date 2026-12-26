<?php

namespace OCA\DuplicateFinder\Service;

use OCA\DuplicateFinder\Db\FolderInventoryMapper;

/** Indexed candidates only. This never approves, queues or changes a file. */
class FolderInventoryService
{
    public function __construct(
        private FolderInventoryMapper $inventory,
        private ReviewService $review,
    ) {}

    public function page(string $owner, string $folder, int $cursor, int $limit): array
    {
        $rows = $this->inventory->files($owner, $folder, $cursor, $limit + 1);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $paths = array_map(static fn (array $row): string => '/' . $owner . '/' . $row['path'], $rows);
        $indexPage = $this->inventory->indexedPaths($owner, $paths);
        $indexRows = [];
        if ($indexPage['complete']) {
            foreach ($indexPage['items'] as $row) $indexRows[$row['path']][] = $row;
        }
        $peerCache = [];
        $items = [];
        foreach ($rows as $row) {
            $path = '/' . $owner . '/' . $row['path'];
            $references = $indexRows[$path] ?? [];
            $item = [
                'fileId' => (int)$row['fileid'], 'owner' => $owner, 'path' => $path,
                'size' => (int)$row['size'], 'mtime' => (int)$row['mtime'], 'etag' => $row['etag'],
                'indexStatus' => $indexPage['complete'] ? 'missing' : 'index_page_incomplete',
                'appRef' => null, 'sourceObserved' => null, 'peers' => [],
                'peerStatus' => 'not_checked',
            ];
            if (count($references) > 1) $item['indexStatus'] = 'multiple_index_rows';
            elseif ($references !== []) {
                $ref = $references[0];
                $hash = $ref['file_hash'];
                $item['appRef'] = (int)$ref['id'];
                if ((bool)$ref['ignored']) $item['indexStatus'] = 'ignored';
                elseif (!is_string($hash) || !preg_match('/\A[a-f0-9]{64}\z/D', $hash)) $item['indexStatus'] = 'invalid_hash';
                else {
                    $item['indexStatus'] = 'indexed';
                    if (!isset($peerCache[$hash])) {
                        $peerCache[$hash] = $this->review->members($hash, 0, 100, 'native');
                    }
                    $item['peerStatus'] = $peerCache[$hash]['nextCursor'] === null ? 'indexed_page_complete' : 'too_many_index_references';
                    foreach ($peerCache[$hash]['items'] as $peer) {
                        if ((int)$peer['id'] === $item['appRef']) {
                            if (($peer['availability'] ?? null) === 'available' && (int)($peer['nodeId'] ?? 0) === $item['fileId'] && ($peer['indexPath'] ?? null) === $path) {
                                $item['sourceObserved'] = $peer;
                            } else {
                                $item['indexStatus'] = 'source_identity_unavailable';
                            }
                            continue;
                        }
                        $peer['sameFileId'] = $peer['nodeId'] !== null && (int)$peer['nodeId'] === $item['fileId'];
                        $item['peers'][] = $peer;
                    }
                    if ($item['sourceObserved'] === null) $item['indexStatus'] = 'source_identity_unavailable';
                }
            }
            $items[] = $item;
        }
        return [
            'scope' => 'nextcloud_native_home_filecache_and_stored_hashes',
            'completeFilesystemInventory' => false,
            'indexPageComplete' => $indexPage['complete'],
            'items' => $items,
            'nextCursor' => $more && $rows !== [] ? (int)end($rows)['fileid'] : null,
        ];
    }
}
