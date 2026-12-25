<?php
namespace OCA\DuplicateFinder\Service;

use OCP\IConfig;

/** Read-only access to trusted, server-generated review artifacts. */
class ActionReportService {
    private IConfig $config;
    public function __construct(IConfig $config) { $this->config = $config; }

    private function root(): string {
        $configured = $this->config->getSystemValue('duplicatefinder_action_report_root', '');
        if (!is_string($configured) || $configured === '' || $configured[0] !== '/') {
            throw new \RuntimeException('Reports are not configured');
        }
        $root = realpath($configured);
        if ($root === false || !is_dir($root)) throw new \RuntimeException('Reports are unavailable');
        return $root;
    }

    private function validId(string $id): bool {
        return (bool)preg_match('/\Areview-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{8}-r[1-9][0-9]*-[a-z0-9_]{8}\z/', $id);
    }

    public function listing(string $cursor = '', int $limit = 25): array {
        if ($limit < 1 || $limit > 50 || ($cursor !== '' && !$this->validId($cursor))) {
            throw new \InvalidArgumentException('Invalid report page');
        }
        $root = $this->root();
        $names = scandir($root, SCANDIR_SORT_DESCENDING);
        if ($names === false || count($names) > 10000) throw new \RuntimeException('Report directory unavailable');
        $items = [];
        $more = false;
        foreach ($names as $name) {
            if (!$this->validId($name) || ($cursor !== '' && strcmp($name, $cursor) >= 0)
                || is_link($root . '/' . $name) || !is_dir($root . '/' . $name)) continue;
            if (count($items) === $limit) { $more = true; break; }
            $items[] = ['reportId' => $name];
        }
        return ['items' => $items, 'nextCursor' => $more ? end($items)['reportId'] : null,
                'scope' => 'trusted_saved_reports_only', 'executable' => false];
    }

    public function report(string $reportId): array {
        if (!$this->validId($reportId)) throw new \InvalidArgumentException('Invalid report ID');
        $root = $this->root();
        $directory = $root . '/' . $reportId;
        $file = $directory . '/manifest.json';
        if (is_link($directory) || !is_dir($directory) || is_link($file) || !is_file($file)) {
            throw new \OutOfBoundsException('Report not found');
        }
        $stream = fopen($file, 'rb');
        if ($stream === false) throw new \OutOfBoundsException('Report unavailable');
        try { $bytes = stream_get_contents($stream, 2 * 1024 * 1024 + 1); }
        finally { fclose($stream); }
        if ($bytes === false || strlen($bytes) > 2 * 1024 * 1024) {
            throw new \RuntimeException('Report exceeds limit');
        }
        try { $data = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR); }
        catch (\JsonException $error) { throw new \RuntimeException('Invalid report'); }
        if (!is_array($data) || ($data['schemaVersion'] ?? null) !== 1
            || ($data['state'] ?? null) !== 'review_artifact'
            || ($data['executable'] ?? null) !== false || ($data['indexActions'] ?? null) !== []
            || !is_array($data['actions'] ?? null)
            || !is_string($data['planId'] ?? null)
            || !preg_match('/\A[a-f0-9]{32}\z/', $data['planId'])
            || !is_int($data['revision'] ?? null)
            || !is_string($data['artifactSha256'] ?? null)
            || !preg_match('/\A[a-f0-9]{64}\z/', $data['artifactSha256'])
            || substr($data['planId'], 0, 8) !== substr($reportId, 24, 8)
            || !str_contains($reportId, '-r' . $data['revision'] . '-')) {
            throw new \RuntimeException('Report identity mismatch');
        }
        return $data;
    }
}
