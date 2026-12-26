<?php

namespace OCA\DuplicateFinder\Tests\Unit\Service;

use OCA\DuplicateFinder\Db\FolderInventoryMapper;
use OCA\DuplicateFinder\Service\FolderInventoryService;
use OCA\DuplicateFinder\Service\ReviewService;
use PHPUnit\Framework\TestCase;

class FolderInventoryServiceTest extends TestCase
{
    public function testListsIndexedAndUnindexedFilesAndIndependentPeerWithoutChangingAnything(): void
    {
        $hash = str_repeat('a', 64);
        $inventory = $this->createMock(FolderInventoryMapper::class);
        $inventory->expects($this->once())->method('files')->with('alice', '/alice/files/SofortUpload', 0, 3)->willReturn([
            ['fileid' => 17, 'path' => 'files/SofortUpload/a.jpg', 'size' => 42, 'mtime' => 20, 'etag' => 'e1'],
            ['fileid' => 18, 'path' => 'files/SofortUpload/unique.jpg', 'size' => 17, 'mtime' => 21, 'etag' => 'e2'],
            ['fileid' => 19, 'path' => 'files/SofortUpload/next.jpg', 'size' => 9, 'mtime' => 22, 'etag' => 'e3'],
        ]);
        $inventory->expects($this->once())->method('indexedPaths')->with('alice', [
            '/alice/files/SofortUpload/a.jpg', '/alice/files/SofortUpload/unique.jpg',
        ])->willReturn(['complete' => true, 'items' => [
            ['id' => 4, 'owner' => 'alice', 'path' => '/alice/files/SofortUpload/a.jpg', 'file_hash' => $hash, 'ignored' => false],
        ]]);
        $review = $this->createMock(ReviewService::class);
        $review->expects($this->once())->method('members')->with($hash, 0, 100, 'native')->willReturn([
            'items' => [
                ['id' => 4, 'nodeId' => 17, 'indexPath' => '/alice/files/SofortUpload/a.jpg', 'availability' => 'available'],
                ['id' => 5, 'indexOwner' => 'bob', 'indexPath' => '/bob/files/handy/a.jpg', 'nodeId' => 70, 'availability' => 'available'],
                ['id' => 6, 'indexOwner' => 'alice', 'indexPath' => '/alice/files/share/a.jpg', 'nodeId' => 17, 'availability' => 'available'],
            ], 'nextCursor' => null,
        ]);
        $page = (new FolderInventoryService($inventory, $review))->page('alice', '/alice/files/SofortUpload', 0, 2);
        $this->assertSame(18, $page['nextCursor']);
        $this->assertFalse($page['completeFilesystemInventory']);
        $this->assertTrue($page['indexPageComplete']);
        $this->assertSame('indexed', $page['items'][0]['indexStatus']);
        $this->assertSame(17, $page['items'][0]['sourceObserved']['nodeId']);
        $this->assertSame('indexed_page_complete', $page['items'][0]['peerStatus']);
        $this->assertSame([false, true], array_column($page['items'][0]['peers'], 'sameFileId'));
        $this->assertSame('missing', $page['items'][1]['indexStatus']);
        $this->assertSame([], $page['items'][1]['peers']);
    }

    public function testIndexOverflowKeepsFilecacheRowsVisibleWithoutSelectingPeers(): void
    {
        $inventory = $this->createMock(FolderInventoryMapper::class);
        $inventory->method('files')->willReturn([
            ['fileid' => 17, 'path' => 'files/SofortUpload/a.jpg', 'size' => 42, 'mtime' => 20, 'etag' => 'e1'],
        ]);
        $inventory->method('indexedPaths')->willReturn(['complete' => false, 'items' => []]);
        $review = $this->createMock(ReviewService::class);
        $review->expects($this->never())->method('members');
        $page = (new FolderInventoryService($inventory, $review))->page('alice', '/alice/files/SofortUpload', 0, 10);
        $this->assertFalse($page['indexPageComplete']);
        $this->assertSame('index_page_incomplete', $page['items'][0]['indexStatus']);
        $this->assertNull($page['items'][0]['sourceObserved']);
        $this->assertSame([], $page['items'][0]['peers']);
    }
}
