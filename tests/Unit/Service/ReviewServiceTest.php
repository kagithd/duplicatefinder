<?php
namespace OCA\DuplicateFinder\Tests\Unit\Service;

use OCA\DuplicateFinder\Db\ReviewMapper;
use OCA\DuplicateFinder\Service\ReviewService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\IStorage;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

class ReviewServiceTest extends TestCase
{
    public function testGroupsUseLookaheadAndNeverResolveFiles(): void
    {
        $mapper = $this->createMock(ReviewMapper::class);
        $mapper->method('groups')->with('', 1)->willReturn([
            'items' => [['hash' => str_repeat('a', 64), 'referenceCount' => 3]],
            'nextCursor' => str_repeat('a', 64),
        ]);
        $root = $this->createMock(IRootFolder::class);
        $root->expects($this->never())->method('getUserFolder');
        $service = new ReviewService($mapper, $root, $this->createMock(IUserManager::class));
        $page = $service->groups('', 1);
        $this->assertCount(1, $page['items']);
        $this->assertSame(3, $page['items'][0]['referenceCount']);
        $this->assertSame(str_repeat('a', 64), $page['nextCursor']);
    }

    public function testEmptyGroupPageCanContinuePastInvalidIndexedHashes(): void
    {
        $mapper = $this->createMock(ReviewMapper::class);
        $mapper->expects($this->once())->method('groups')->with('', 1)
            ->willReturn(['items' => [], 'nextCursor' => '~626164']);
        $root = $this->createMock(IRootFolder::class);
        $root->expects($this->never())->method('getUserFolder');
        $service = new ReviewService($mapper, $root, $this->createMock(IUserManager::class));
        $this->assertSame(['items' => [], 'nextCursor' => '~626164'], $service->groups('', 1));
    }

    public function testUnavailableReferencesRemainVisibleAndPaginationDoesNotResolveLookahead(): void
    {
        $mapper = $this->createMock(ReviewMapper::class);
        $mapper->method('members')->willReturn([
            ['id' => 7, 'owner' => 'gone', 'path' => '/gone/files/folder/a'],
            ['id' => 8, 'owner' => 'other', 'path' => '/other/files/b'],
        ]);
        $users = $this->createMock(IUserManager::class);
        $users->expects($this->once())->method('userExists')->with('gone')->willReturn(false);
        $root = $this->createMock(IRootFolder::class);
        $root->expects($this->never())->method('getUserFolder');
        $page = (new ReviewService($mapper, $root, $users))->members(str_repeat('a', 64), 0, 1);
        $this->assertSame(7, $page['nextCursor']);
        $this->assertSame('/gone/files/folder/a', $page['items'][0]['indexPath']);
        $this->assertSame('gone', $page['items'][0]['indexOwner']);
        $this->assertSame('unavailable', $page['items'][0]['availability']);
        $this->assertSame('not_checked', $page['items'][0]['integrity']);
        $this->assertNull($page['items'][0]['etag']);
    }

    public function testAccessibleReferenceReportsObservedMetadataWithoutReadingContents(): void
    {
        $mapper = $this->createMock(ReviewMapper::class);
        $mapper->method('members')->willReturn([['id' => 7, 'owner' => 'alice', 'path' => '/alice/files/folder/a']]);
        $users = $this->createMock(IUserManager::class);
        $users->method('userExists')->willReturn(true);
        $file = $this->createMock(File::class);
        $file->method('getPath')->willReturn('/alice/files/folder/a');
        $file->method('getId')->willReturn(42);
        $owner = $this->createMock(IUser::class);
        $owner->method('getUID')->willReturn('alice');
        $file->method('getOwner')->willReturn($owner);
        $file->method('getEtag')->willReturn('revision');
        $file->method('getSize')->willReturn(1024);
        $file->method('getMtime')->willReturn(1000);
        $file->expects($this->never())->method('getContent');
        $file->expects($this->never())->method('fopen');
        $storage = $this->createMock(IStorage::class);
        $storage->method('getId')->willReturn('home::alice');
        $file->method('getStorage')->willReturn($storage);
        $folder = $this->createMock(Folder::class);
        $folder->method('getPath')->willReturn('/alice/files');
        $folder->method('get')->with('folder/a')->willReturn($file);
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->with('alice')->willReturn($folder);
        $page = (new ReviewService($mapper, $root, $users))->members(str_repeat('a', 64), 0, 50);
        $this->assertNull($page['nextCursor']);
        $this->assertSame(42, $page['items'][0]['nodeId']);
        $this->assertSame('alice', $page['items'][0]['accessUser']);
        $this->assertSame('home::alice', $page['items'][0]['storageId']);
        $this->assertSame('revision', $page['items'][0]['etag']);
        $this->assertSame('not_checked', $page['items'][0]['integrity']);
    }

    public function testHistoricalIndexOwnerCanDifferFromVerifiedAccessPath(): void
    {
        $mapper = $this->createMock(ReviewMapper::class);
        $mapper->method('members')->willReturn([['id' => 17, 'owner' => 'source', 'path' => '/recipient/files/shared/photo.jpg']]);
        $users = $this->createMock(IUserManager::class);
        $users->expects($this->once())->method('userExists')->with('recipient')->willReturn(true);
        $owner = $this->createMock(IUser::class);
        $owner->method('getUID')->willReturn('source');
        $file = $this->createMock(File::class);
        $file->method('getPath')->willReturn('/recipient/files/shared/photo.jpg');
        $file->method('getOwner')->willReturn($owner);
        $file->method('getId')->willReturn(81);
        $storage = $this->createMock(IStorage::class);
        $storage->method('getId')->willReturn('home::source');
        $file->method('getStorage')->willReturn($storage);
        $file->method('getEtag')->willReturn('revision');
        $file->method('getSize')->willReturn(100);
        $file->method('getMtime')->willReturn(1000);
        $file->expects($this->never())->method('getContent');
        $file->expects($this->never())->method('fopen');
        $folder = $this->createMock(Folder::class);
        $folder->method('getPath')->willReturn('/recipient/files');
        $folder->expects($this->once())->method('get')->with('shared/photo.jpg')->willReturn($file);
        $root = $this->createMock(IRootFolder::class);
        $root->expects($this->once())->method('getUserFolder')->with('recipient')->willReturn($folder);
        $item = (new ReviewService($mapper, $root, $users))->members(str_repeat('a', 64), 0, 50)['items'][0];
        $this->assertSame('available', $item['availability']);
        $this->assertSame('source', $item['indexOwner']);
        $this->assertSame('source', $item['owner']);
        $this->assertSame('recipient', $item['accessUser']);
        $this->assertSame(81, $item['nodeId']);
    }

    public function testMismatchedRouteIsNotReportedAsAvailable(): void
    {
        $mapper = $this->createMock(ReviewMapper::class);
        $mapper->method('members')->willReturn([['id' => 18, 'owner' => 'source', 'path' => '/recipient/files/shared/photo.jpg']]);
        $users = $this->createMock(IUserManager::class);
        $users->method('userExists')->willReturn(true);
        $file = $this->createMock(File::class);
        $file->method('getPath')->willReturn('/recipient/files/other.jpg');
        $folder = $this->createMock(Folder::class);
        $folder->method('getPath')->willReturn('/recipient/files');
        $folder->method('get')->willReturn($file);
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->willReturn($folder);
        $item = (new ReviewService($mapper, $root, $users))->members(str_repeat('a', 64), 0, 50)['items'][0];
        $this->assertSame('unavailable', $item['availability']);
        $this->assertNull($item['nodeId']);
    }

    public function testMissingFindingsAreBoundedIndexOnlyResults(): void
    {
        $mapper=$this->createMock(ReviewMapper::class);
        $mapper->expects($this->once())->method('missingFindings')->with(0,2,'alice','/alice/files/photos','image/png')->willReturn([
            ['id'=>7,'owner'=>'alice','path'=>'/alice/files/photos/a.png','file_hash'=>str_repeat('a',64),'mimetype'=>'image/png'],
            ['id'=>8,'owner'=>'alice','path'=>'/alice/files/photos/b.png','file_hash'=>str_repeat('a',64),'mimetype'=>'image/png'],
        ]);
        $root=$this->createMock(IRootFolder::class);$root->expects($this->never())->method('getUserFolder');
        $users=$this->createMock(IUserManager::class);$users->expects($this->never())->method('userExists');
        $page=(new ReviewService($mapper,$root,$users))->missingFindings(0,1,'alice','/alice/files/photos','image/png');
        $this->assertSame(7,$page['nextCursor']);$this->assertSame('indexed_candidates_without_reports',$page['scope']);
        $this->assertSame([['id'=>7,'indexOwner'=>'alice','indexPath'=>'/alice/files/photos/a.png','indexMime'=>'image/png','candidateHash'=>str_repeat('a',64)]],$page['items']);
    }
}
