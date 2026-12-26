<?php
/** Standalone regression: an oversized index page must not hide filecache files. */
require __DIR__ . '/../../lib/Db/FolderInventoryMapper.php';
require __DIR__ . '/../../lib/Service/ReviewService.php';
require __DIR__ . '/../../lib/Service/FolderInventoryService.php';

use OCA\DuplicateFinder\Db\FolderInventoryMapper;
use OCA\DuplicateFinder\Service\ReviewService;
use OCA\DuplicateFinder\Service\FolderInventoryService;

class OverflowInventory extends FolderInventoryMapper {
    public function __construct() {}
    public function files(string $owner, string $folder, int $cursor, int $limit): array {
        return [['fileid' => 17, 'path' => 'files/SofortUpload/a.jpg',
            'size' => 42, 'mtime' => 20, 'etag' => 'e1']];
    }
    public function indexedPaths(string $owner, array $paths): array {
        return ['complete' => false, 'items' => []];
    }
}
class NoPeers extends ReviewService {
    public function __construct() {}
    public function members(string $hash, int $cursor, int $limit, string $storage = 'all'): array {
        throw new RuntimeException('Incomplete index must not resolve peers');
    }
}

$page = (new FolderInventoryService(new OverflowInventory(), new NoPeers()))
    ->page('alice', '/alice/files/SofortUpload', 0, 10);
if ($page['indexPageComplete'] !== false || count($page['items']) !== 1 ||
    $page['items'][0]['indexStatus'] !== 'index_page_incomplete' ||
    $page['items'][0]['sourceObserved'] !== null || $page['items'][0]['peers'] !== []) {
    throw new RuntimeException('Index overflow hid a file or selected an unsafe peer');
}
echo "Folder inventory overflow: file visible, no peer selected\n";
