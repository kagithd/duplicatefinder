<?php

namespace OCA\DuplicateFinder\Tests\Integration;

use OCA\DuplicateFinder\Db\ReviewMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class ReviewNativeHomeFilterTest extends TestCase
{
    public function testOnlyDistinctOwnerHomeFilesFormAGroup(): void
    {
        if (getenv('DUPLICATEFINDER_MUTATING_TEST_DB') !== '1') {
            $this->markTestSkipped('Requires an isolated disposable Nextcloud test database');
        }
        $db = \OC::$server->get(IDBConnection::class);
        $tag = bin2hex(random_bytes(6));
        $a = 'native-test-a-' . $tag;
        $b = 'native-test-b-' . $tag;
        $hash = str_repeat('1', 63) . '2';
        $otherHash = str_repeat('2', 64);
        $db->beginTransaction();
        try {
            $homeA = $this->storage($db, 'home::' . $a);
            $homeB = $this->storage($db, 'home::' . $b);
            $smb = $this->storage($db, 'smb::native-test-' . $tag);
            $groupFolder = $this->storage($db, 'local::/native-test-' . $tag . '/');
            $this->candidate($db, $a, '/' . $a . '/files/a.jpg', $homeA, 'files/a.jpg', $hash);
            $this->candidate($db, $b, '/' . $b . '/files/b.jpg', $homeB, 'files/b.jpg', $hash);
            $this->candidate($db, $a, '/' . $a . '/files/remote.jpg', $smb, 'files/remote.jpg', $hash);
            $this->candidate($db, $a, '/' . $b . '/files/shared.jpg', $homeB, 'files/shared.jpg', $hash);
            $this->candidate($db, $a, '/' . $a . '/files/group/photo.jpg', $groupFolder, 'photo.jpg', $hash);
            $this->index($db, $b, '/' . $b . '/files/group/photo.jpg', $hash);
            $this->candidate($db, $a, '/' . $a . '/files/only-local.jpg', $homeA, 'files/only-local.jpg', $otherHash);
            $this->candidate($db, $a, '/' . $a . '/files/remote-only.jpg', $smb, 'files/remote-only.jpg', $otherHash);

            $mapper = new ReviewMapper($db);
            $page = $mapper->nativeHomeGroups(str_repeat('1', 63) . '1', 10, $a);
            $group = array_values(array_filter($page['items'], static fn (array $item): bool => $item['hash'] === $hash));
            $this->assertCount(1, $group);
            $this->assertSame(2, $group[0]['referenceCount']);
            $this->assertSame(2, $group[0]['fileIdentities']['distinct']);
            $this->assertNotContains($otherHash, array_column($page['items'], 'hash'));
            $scoped = $mapper->nativeHomeGroups(str_repeat('1', 63) . '1', 10, $a, '/' . $a . '/files');
            $this->assertSame([$hash], array_column($scoped['items'], 'hash'));
            $members = $mapper->nativeHomeMembers($hash, 0, 10);
            $this->assertSame([$a, $b], array_column($members, 'owner'));
        } finally {
            $db->rollBack();
        }
    }

    private function storage(IDBConnection $db, string $id): int
    {
        $q = $db->getQueryBuilder();
        $q->insert('storages')->values(['id' => $q->createNamedParameter($id)])->executeStatement();
        return (int)$q->getLastInsertId();
    }

    private function candidate(IDBConnection $db, string $owner, string $path, int $storage, string $relative, string $hash): void
    {
        $q = $db->getQueryBuilder();
        $q->insert('filecache')->values([
            'storage' => $q->createNamedParameter($storage, IQueryBuilder::PARAM_INT),
            'path' => $q->createNamedParameter($relative),
            'path_hash' => $q->createNamedParameter(md5($relative)),
        ])->executeStatement();
        $this->index($db, $owner, $path, $hash);
    }

    private function index(IDBConnection $db, string $owner, string $path, string $hash): void
    {
        $q = $db->getQueryBuilder();
        $q->insert('duplicatefinder_finfo')->values([
            'owner' => $q->createNamedParameter($owner),
            'path' => $q->createNamedParameter($path),
            'path_hash' => $q->createNamedParameter(sha1($path)),
            'file_hash' => $q->createNamedParameter($hash),
            'ignored' => $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
        ])->executeStatement();
    }
}
