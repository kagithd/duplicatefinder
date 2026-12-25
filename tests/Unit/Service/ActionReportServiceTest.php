<?php
namespace OCA\DuplicateFinder\Tests\Unit\Service;

use OCA\DuplicateFinder\Service\ActionReportService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

class ActionReportServiceTest extends TestCase {
    private string $root;
    private ActionReportService $service;
    private string $id = 'review-20260101T000000Z-aaaaaaaa-r3-abc_defg';

    protected function setUp(): void {
        $this->root = sys_get_temp_dir() . '/df-action-reports-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $config = $this->createMock(IConfig::class);
        $config->method('getSystemValue')->with('duplicatefinder_action_report_root', '')->willReturn($this->root);
        $this->service = new ActionReportService($config);
        mkdir($this->root . '/' . $this->id, 0700);
        file_put_contents($this->root . '/' . $this->id . '/manifest.json', json_encode([
            'schemaVersion' => 1, 'state' => 'review_artifact', 'executable' => false,
            'planId' => str_repeat('a', 32), 'revision' => 3,
            'artifactSha256' => str_repeat('b', 64), 'actions' => [], 'indexActions' => [],
        ], JSON_THROW_ON_ERROR));
    }
    protected function tearDown(): void {
        unlink($this->root . '/' . $this->id . '/manifest.json');
        rmdir($this->root . '/' . $this->id);
        rmdir($this->root);
    }
    public function testListsAndReadsOnlyExactReport(): void {
        $page = $this->service->listing();
        $this->assertSame([['reportId' => $this->id]], $page['items']);
        $this->assertFalse($page['executable']);
        $this->assertSame(3, $this->service->report($this->id)['revision']);
        $this->assertSame([], $this->service->listing($this->id)['items']);
    }
    public function testRejectsTraversalAndMismatchedRevision(): void {
        try { $this->service->report('../manifest.json'); $this->fail('Traversal accepted'); }
        catch (\InvalidArgumentException $expected) {}
        $file = $this->root . '/' . $this->id . '/manifest.json';
        $manifest = json_decode(file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
        $manifest['revision'] = 4;
        file_put_contents($file, json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->expectException(\RuntimeException::class);
        $this->service->report($this->id);
    }
}
