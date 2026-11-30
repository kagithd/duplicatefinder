<?php

namespace OCA\DuplicateFinder\Tests\Integration;

use OCA\DuplicateFinder\Db\ReviewMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class ReviewGroupPaginationTest extends TestCase
{
    public function testScopedPagesSkipMalformedHashesAndKeepCrossUserCounts(): void
    {
        if (getenv('DUPLICATEFINDER_MUTATING_TEST_DB') !== '1') {
            $this->markTestSkipped('Requires an isolated disposable Nextcloud test database');
        }
        $db = \OC::$server->get(IDBConnection::class);
        $owner = 'review-test-' . bin2hex(random_bytes(6));
        $peer = $owner . '-peer';
        $hashes = ['0bad', str_repeat('1', 64), str_repeat('2', 64)];
        $db->beginTransaction();
        try {
            foreach ($hashes as $number => $hash) {
                foreach ([$owner, $peer] as $user) {
                    $path = '/' . $user . '/files/review/' . $number;
                    $qb = $db->getQueryBuilder();
                    $qb->insert('duplicatefinder_finfo')->values([
                        'owner' => $qb->createNamedParameter($user),
                        'path' => $qb->createNamedParameter($path),
                        'path_hash' => $qb->createNamedParameter(sha1($path)),
                        'file_hash' => $qb->createNamedParameter($hash),
                        'ignored' => $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
                    ])->executeStatement();
                }
            }
            $mapper = new ReviewMapper($db);
            $page = $mapper->groups('', 1, $owner);
            $this->assertSame([], $page['items']);
            $this->assertSame('~30626164', $page['nextCursor']);

            $page = $mapper->groups('0bad', 1, $owner);
            $this->assertSame($hashes[1], $page['items'][0]['hash']);
            $this->assertSame(2, $page['items'][0]['referenceCount']);
            $this->assertSame($hashes[1], $page['nextCursor']);

            $page = $mapper->groups($hashes[1], 1, $owner);
            $this->assertSame($hashes[2], $page['items'][0]['hash']);
            $this->assertNull($page['nextCursor']);
        } finally {
            $db->rollBack();
        }
    }
}
