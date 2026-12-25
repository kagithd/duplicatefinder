<?php
namespace OCA\DuplicateFinder\Tests\Unit\Service;

use OCA\DuplicateFinder\Exception\EvidenceConflictException;
use OCA\DuplicateFinder\Service\ActionApprovalService;
use PHPUnit\Framework\TestCase;

class ActionApprovalServiceTest extends TestCase {
    private function service(): ActionApprovalService {
        return (new \ReflectionClass(ActionApprovalService::class))->newInstanceWithoutConstructor();
    }

    private function eligible(array $report, array $action): void {
        $method = new \ReflectionMethod(ActionApprovalService::class, 'eligible');
        $method->invoke($this->service(), $report, $action);
    }

    private function action(): array {
        $digest = str_repeat('a', 64);
        return ['kind' => 'proposed_quarantine_move', 'removeRef' => 2, 'keepRef' => 1,
            'source' => ['appRef' => 2, 'owner' => 'alice', 'storageId' => 'home::alice',
                'path' => '/alice/files/remove.bin', 'nodeId' => 22],
            'kept' => ['appRef' => 1, 'owner' => 'bob', 'storageId' => 'home::bob',
                'path' => '/bob/files/keep.bin', 'nodeId' => 11],
            'sourceCurrentMetadata' => ['status' => 'unchanged'],
            'keptCurrentMetadata' => ['status' => 'unchanged'],
            'indexedRoutesComplete' => true, 'destinationStatus' => 'not_checked',
            'blockers' => ['explicit_approval_missing', 'locked_preflight_missing', 'quarantine_destination_not_checked'],
            'byteAudit' => ['bytesMatchedDuringAudit' => true,
                'source' => ['historicalDigest' => $digest, 'current' => ['digest' => $digest]],
                'kept' => ['historicalDigest' => $digest, 'current' => ['digest' => $digest]]]];
    }

    public function testCanonicalDigestMatchesPythonManifestSerialization(): void {
        $value = ['z' => 3, 'a' => ['z' => "ä/\u{2028}", 'a' => [1, true, null]],
            'list' => [['k' => 'x'], 2]];
        $method = new \ReflectionMethod(ActionApprovalService::class, 'sorted');
        $sorted = $method->invoke($this->service(), $value);
        $encoded = json_encode($sorted, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
        $this->assertSame('b07b4807353c4ea5d8414cc5fb4420c7bb7c7f818898867341159fe5c0f63e57',
            hash('sha256', $encoded));
    }

    public function testOnlyQualifiedNativeActionCanBeApproved(): void {
        $report = ['revision' => 3, 'headRevision' => 3, 'indexActions' => []];
        $this->eligible($report, $this->action());
        $changed = $this->action();
        $changed['blockers'][] = 'current_bytes_unverified';
        try { $this->eligible($report, $changed); $this->fail('Extra blocker accepted'); }
        catch (EvidenceConflictException $expected) {}
        $changed = $this->action();
        $changed['kept']['storageId'] = 'smb::archive';
        try { $this->eligible($report, $changed); $this->fail('External storage accepted'); }
        catch (EvidenceConflictException $expected) {}
        $changed = $this->action();
        $changed['byteAudit']['kept']['current']['digest'] = str_repeat('b', 64);
        try { $this->eligible($report, $changed); $this->fail('Different bytes accepted'); }
        catch (EvidenceConflictException $expected) {}
    }
}
