<?php
namespace OCA\DuplicateFinder\Service;

use OCA\DuplicateFinder\Db\PlanMapper;
use OCA\DuplicateFinder\Exception\EvidenceConflictException;
use OCP\IConfig;

/** Record one reviewed quarantine decision and queue a separate bounded action request. */
class ActionApprovalService {
    private ActionReportService $reports;
    private PlanService $plans;
    private PlanMapper $mapper;
    private IConfig $config;

    public function __construct(ActionReportService $reports, PlanService $plans, PlanMapper $mapper, IConfig $config) {
        $this->reports = $reports;
        $this->plans = $plans;
        $this->mapper = $mapper;
        $this->config = $config;
    }

    private function privateDirectory(string $path): void {
        if (is_link($path) || !is_dir($path) || realpath($path) !== $path
            || fileowner($path) !== posix_geteuid() || (fileperms($path) & 0077) !== 0) {
            throw new \RuntimeException('Private report directory required');
        }
    }

    private function directory(string $reportId): string {
        if (!preg_match('/\Areview-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{8}-r[1-9][0-9]*-[a-z0-9_]{8}\z/', $reportId)) {
            throw new \InvalidArgumentException('Invalid report ID');
        }
        $root = $this->config->getSystemValue('duplicatefinder_action_report_root', '');
        if (!is_string($root) || $root === '' || $root[0] !== '/') throw new \RuntimeException('Report root unavailable');
        $this->privateDirectory($root);
        $directory = $root . '/' . $reportId;
        if (!is_dir($directory)) throw new \OutOfBoundsException('Report not found');
        $this->privateDirectory($directory);
        $manifest = $directory . '/manifest.json';
        if (is_link($manifest) || !is_file($manifest) || fileowner($manifest) !== posix_geteuid()
            || (fileperms($manifest) & 0077) !== 0) throw new \RuntimeException('Private report required');
        return $directory;
    }

    private function sorted($value) {
        if (!is_array($value)) return $value;
        if (array_is_list($value)) return array_map(fn($item) => $this->sorted($item), $value);
        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) $value[$key] = $this->sorted($item);
        return $value;
    }

    private function validatedReport(string $reportId): array {
        $directory = $this->directory($reportId);
        $report = $this->reports->report($reportId);
        $digest = $report['artifactSha256'];
        unset($report['artifactSha256']);
        $canonical = json_encode($this->sorted($report), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
        if (!hash_equals($digest, hash('sha256', $canonical))) {
            throw new EvidenceConflictException('Saved report digest differs');
        }
        $report['artifactSha256'] = $digest;
        return [$report, $directory];
    }

    private function selectedAction(array $report, int $ref): array {
        foreach ($report['actions'] as $action) {
            if (($action['removeRef'] ?? null) === $ref) return $action;
        }
        throw new \OutOfBoundsException('Action not found');
    }

    private function eligible(array $report, array $action): void {
        $source = $action['source'] ?? [];
        $kept = $action['kept'] ?? [];
        $audit = $action['byteAudit'] ?? [];
        $blockers = $action['blockers'] ?? null;
        if (!is_array($blockers)) throw new EvidenceConflictException('Action blockers unavailable');
        sort($blockers, SORT_STRING);
        if (($report['headRevision'] ?? null) !== $report['revision']
            || ($report['indexActions'] ?? null) !== []
            || ($action['kind'] ?? null) !== 'proposed_quarantine_move'
            || $blockers !== ['explicit_approval_missing', 'locked_preflight_missing', 'quarantine_destination_not_checked']
            || ($action['indexedRoutesComplete'] ?? null) !== true
            || ($action['destinationStatus'] ?? null) !== 'not_checked'
            || ($audit['bytesMatchedDuringAudit'] ?? null) !== true
            || ($source['appRef'] ?? null) !== $action['removeRef']
            || ($kept['appRef'] ?? null) !== ($action['keepRef'] ?? null)
            || !is_int($source['nodeId'] ?? null) || !is_int($kept['nodeId'] ?? null)
            || $source['nodeId'] === $kept['nodeId']
            || ($action['sourceCurrentMetadata']['status'] ?? null) !== 'unchanged'
            || ($action['keptCurrentMetadata']['status'] ?? null) !== 'unchanged') {
            throw new EvidenceConflictException('Action is not ready for approval');
        }
        $digest = $audit['source']['current']['digest'] ?? null;
        if (!is_string($digest) || !preg_match('/\A[a-f0-9]{64}\z/', $digest)
            || $digest !== ($audit['kept']['current']['digest'] ?? null)
            || $digest !== ($audit['source']['historicalDigest'] ?? null)
            || $digest !== ($audit['kept']['historicalDigest'] ?? null)) {
            throw new EvidenceConflictException('Byte evidence differs');
        }
        foreach (['source' => $source, 'kept' => $kept] as $role => $entry) {
            $owner = $entry['owner'] ?? null;
            if (!is_string($owner) || $owner === '' || ($entry['storageId'] ?? null) !== 'home::' . $owner
                || !is_string($entry['path'] ?? null) || !str_starts_with($entry['path'], '/' . $owner . '/files/')) {
                throw new EvidenceConflictException('Only native owner-home files may be approved');
            }
            $extension = strtolower(pathinfo($entry['path'], PATHINFO_EXTENSION));
            if (in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'tif', 'tiff', 'bmp', 'heic', 'heif', 'avif'], true)) {
                $passed = false;
                foreach ($entry['imageChecks'] ?? [] as $check) {
                    if (($check['decodeStatus'] ?? null) === 'passed' && ($check['framesDecoded'] ?? 0) > 0) $passed = true;
                }
                if (!$passed || ($role === 'kept' && ($entry['manualAssessment']['status'] ?? null) !== 'content_visible')) {
                    throw new EvidenceConflictException('Image content review incomplete');
                }
            }
        }
    }

    public function approve(string $reportId, int $ref, string $digest, bool $acknowledged, string $admin): array {
        if ($ref < 1 || !$acknowledged || !preg_match('/\A[a-f0-9]{64}\z/', $digest)) {
            throw new \InvalidArgumentException('Exact reviewed action required');
        }
        [$report, $directory] = $this->validatedReport($reportId);
        if (!hash_equals($report['artifactSha256'], $digest)) throw new EvidenceConflictException('Reviewed report changed');
        $action = $this->selectedAction($report, $ref);
        $this->eligible($report, $action);
        $record = $this->plans->revision($report['planId'], $report['revision']);
        if ($record === null || $this->mapper->headRevision($report['planId']) !== $report['revision']
            || ($record['indexActions'] ?? null) !== []
            || ($record['hash'] ?? null) !== ($action['byteAudit']['source']['current']['digest'] ?? null)) {
            throw new EvidenceConflictException('Saved plan changed');
        }
        $members = [];
        foreach ($record['members'] ?? [] as $member) $members[$member['appRef']] = $member;
        if (($members[$ref]['action'] ?? null) !== 'remove'
            || ($members[$ref]['keepRef'] ?? null) !== $action['keepRef']
            || ($members[$action['keepRef']]['action'] ?? null) !== 'keep') {
            throw new EvidenceConflictException('Selected action changed');
        }
        foreach (['source' => $ref, 'kept' => $action['keepRef']] as $role => $selectedRef) {
            foreach (['owner', 'path', 'storageId', 'nodeId', 'etag', 'size'] as $field) {
                if (($action[$role][$field] ?? null) !== ($members[$selectedRef]['observed'][$field] ?? null)) {
                    throw new EvidenceConflictException('Reviewed file identity differs from saved plan');
                }
            }
        }
        $current = [];
        for ($cursor = 0; $cursor < 100; $cursor += 20) {
            $status = $this->plans->currentStatus($report['planId'], $report['revision'], $cursor);
            if ($status === null || !$status['isHead']) throw new EvidenceConflictException('Saved plan changed');
            foreach ($status['items'] as $item) {
                if (in_array($item['appRef'], [$ref, $action['keepRef']], true)) $current[$item['appRef']] = $item;
            }
            if (count($current) === 2 || $status['nextCursor'] === null) break;
        }
        foreach ([$ref, $action['keepRef']] as $selectedRef) {
            if (($current[$selectedRef]['status'] ?? null) !== 'unchanged'
                || ($current[$selectedRef]['candidateHashMatches'] ?? null) !== true) {
                throw new EvidenceConflictException('Selected file metadata changed');
            }
        }
        $approval = ['schemaVersion' => 1, 'kind' => 'quarantine_approval',
            'planId' => $report['planId'], 'revision' => $report['revision'],
            'artifactSha256' => $digest, 'actionRefs' => [$ref],
            'approvedBy' => $admin, 'approvedAt' => time()];
        $path = $directory . '/approval-' . $ref . '.json';
        $previous = umask(0077);
        try { $stream = fopen($path, 'x'); }
        finally { umask($previous); }
        if ($stream === false) throw new EvidenceConflictException('Action already approved');
        try {
            $bytes = json_encode($approval, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            if (fwrite($stream, $bytes) !== strlen($bytes) || !fflush($stream) || !fsync($stream)) {
                throw new \RuntimeException('Approval record could not be saved');
            }
        } catch (\Throwable $error) {
            fclose($stream);
            unlink($path);
            throw $error;
        }
        fclose($stream);
        return ['approved' => true, 'actionRef' => $ref, 'approvedBy' => $admin,
            'approvedAt' => $approval['approvedAt'], 'planId' => $report['planId'],
            'revision' => $report['revision'], 'artifactSha256' => $digest,
            'executionStatus' => 'not_requested', 'maintenanceRecoveryNeeded' => false];
    }

    public function status(string $reportId, int $ref): array {
        if ($ref < 1) throw new \InvalidArgumentException('Invalid action reference');
        [$report, $directory] = $this->validatedReport($reportId);
        $this->selectedAction($report, $ref);
        $path = $directory . '/approval-' . $ref . '.json';
        if (!file_exists($path)) return ['actionRef' => $ref, 'approved' => false, 'executionStatus' => 'unknown'];
        if (is_link($path) || !is_file($path) || fileowner($path) !== posix_geteuid()
            || (fileperms($path) & 0077) !== 0 || filesize($path) > 65536) {
            throw new \RuntimeException('Approval record unavailable');
        }
        $approval = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($approval) || ($approval['schemaVersion'] ?? null) !== 1
            || ($approval['kind'] ?? null) !== 'quarantine_approval'
            || ($approval['planId'] ?? null) !== $report['planId']
            || ($approval['revision'] ?? null) !== $report['revision']
            || ($approval['artifactSha256'] ?? null) !== $report['artifactSha256']
            || ($approval['actionRefs'] ?? null) !== [$ref]
            || !is_string($approval['approvedBy'] ?? null)
            || !is_int($approval['approvedAt'] ?? null)) {
            throw new \RuntimeException('Approval record does not match report');
        }
        $execution = $this->executionStatus($directory, $report, $ref);
        return ['actionRef' => $ref, 'approved' => true, 'approvedBy' => $approval['approvedBy'],
            'approvedAt' => $approval['approvedAt'], 'executionStatus' => $execution['status'],
            'maintenanceRecoveryNeeded' => $execution['maintenanceRecoveryNeeded']];
    }

    private function executionStatus(string $directory, array $report, int $ref): array {
        $path = $directory . '/execution-status-' . $ref . '.json';
        if (!file_exists($path) && !is_link($path)) {
            return ['status' => file_exists($directory . '/execution-request-' . $ref . '.json') ? 'queued' : 'not_requested',
                'maintenanceRecoveryNeeded' => false];
        }
        if (is_link($path) || !is_file($path) || fileowner($path) !== posix_geteuid()
            || (fileperms($path) & 0077) !== 0 || filesize($path) > 65536) {
            throw new \RuntimeException('Execution status unavailable');
        }
        $record = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($record) || ($record['schemaVersion'] ?? null) !== 1
            || ($record['planId'] ?? null) !== $report['planId']
            || ($record['revision'] ?? null) !== $report['revision']
            || ($record['actionRef'] ?? null) !== $ref
            || ($record['artifactSha256'] ?? null) !== $report['artifactSha256']
            || !in_array($record['status'] ?? null, ['queued', 'running', 'quarantined', 'restored', 'blocked'], true)) {
            throw new \RuntimeException('Execution status does not match report');
        }
        return ['status' => $record['status'],
            'maintenanceRecoveryNeeded' => ($record['maintenanceRecoveryNeeded'] ?? false) === true];
    }

    public function enqueue(string $reportId, int $ref, string $digest, bool $acknowledged, string $admin): array {
        if ($ref < 1 || !$acknowledged || !preg_match('/\A[a-f0-9]{64}\z/', $digest)) {
            throw new \InvalidArgumentException('Exact action request required');
        }
        [$report, $directory] = $this->validatedReport($reportId);
        if (!hash_equals($report['artifactSha256'], $digest)) throw new EvidenceConflictException('Reviewed report changed');
        $this->selectedAction($report, $ref);
        $approval = $this->status($reportId, $ref);
        if ($approval['approved'] !== true || $approval['executionStatus'] !== 'not_requested'
            || $this->mapper->headRevision($report['planId']) !== $report['revision']) {
            throw new EvidenceConflictException('Approval or current plan is unavailable');
        }
        $request = ['schemaVersion' => 1, 'kind' => 'quarantine_execution_request',
            'reportId' => $reportId, 'planId' => $report['planId'], 'revision' => $report['revision'],
            'actionRef' => $ref, 'artifactSha256' => $digest, 'requestedBy' => $admin, 'requestedAt' => time()];
        $path = $directory . '/execution-request-' . $ref . '.json';
        $previous = umask(0077);
        try { $stream = fopen($path, 'x'); }
        finally { umask($previous); }
        if ($stream === false) throw new EvidenceConflictException('Execution already requested');
        try {
            $bytes = json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            if (fwrite($stream, $bytes) !== strlen($bytes) || !fflush($stream) || !fsync($stream)) {
                throw new \RuntimeException('Execution request could not be saved');
            }
        } catch (\Throwable $error) {
            fclose($stream);
            unlink($path);
            throw $error;
        }
        fclose($stream);
        return ['actionRef' => $ref, 'approved' => true, 'executionStatus' => 'queued',
            'maintenanceRecoveryNeeded' => false];
    }
}
