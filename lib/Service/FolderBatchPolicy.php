<?php

namespace OCA\DuplicateFinder\Service;

/** Pure validation of explicit cross-group folder choices; no file operation. */
class FolderBatchPolicy
{
    public function build(string $folder, array $preferredFolders, array $pairs,
                          callable $reference, callable $nativeReference): array
    {
        $sourceOwner = $this->homeFolder($folder);
        if (!array_is_list($preferredFolders) || count($preferredFolders) > 10) {
            throw new \InvalidArgumentException('Invalid preferred folders');
        }
        foreach ($preferredFolders as $preferred) {
            if (!is_string($preferred)) throw new \InvalidArgumentException('Invalid preferred folder');
            $this->homeFolder($preferred);
        }
        if (count(array_unique($preferredFolders)) !== count($preferredFolders)) {
            throw new \InvalidArgumentException('Repeated preferred folder');
        }
        if (!array_is_list($pairs) || count($pairs) < 1 || count($pairs) > 100) {
            throw new \InvalidArgumentException('Select 1 to 100 folder pairs');
        }
        $result = [];
        $usedSources = [];
        foreach ($pairs as $pair) {
            if (!is_array($pair) || array_diff(array_keys($pair), ['sourceRef', 'keepRef', 'expectedSource', 'expectedKeep']) ||
                !is_int($pair['sourceRef'] ?? null) || !is_int($pair['keepRef'] ?? null) ||
                $pair['sourceRef'] < 1 || $pair['keepRef'] < 1 || $pair['sourceRef'] === $pair['keepRef'] ||
                !is_array($pair['expectedSource'] ?? null) || !is_array($pair['expectedKeep'] ?? null)) {
                throw new \InvalidArgumentException('Invalid folder pair');
            }
            $source = $reference($pair['sourceRef']);
            $keep = $reference($pair['keepRef']);
            if (!is_array($source) || !is_array($keep) ||
                $this->canonical($source) !== $this->canonical($pair['expectedSource']) ||
                $this->canonical($keep) !== $this->canonical($pair['expectedKeep'])) {
                throw new \InvalidArgumentException('Selected file metadata changed');
            }
            foreach ([[$source, $pair['sourceRef']], [$keep, $pair['keepRef']]] as [$file, $ref]) {
                if (($file['id'] ?? null) !== $ref || ($file['availability'] ?? null) !== 'available' ||
                    !is_int($file['nodeId'] ?? null) || $file['nodeId'] < 1 ||
                    !is_string($file['candidateHash'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $file['candidateHash']) ||
                    !is_string($file['indexPath'] ?? null) || ($file['indexPath'] ?? null) !== ($file['path'] ?? null) ||
                    !is_string($file['indexOwner'] ?? null) || ($file['indexOwner'] ?? null) !== ($file['owner'] ?? null) ||
                    !$nativeReference($ref, $file['candidateHash'])) {
                    throw new \InvalidArgumentException('Folder pair must name current independent native files');
                }
                $this->homeFile($file['indexPath'], $file['indexOwner']);
            }
            $preferredMatch = $preferredFolders === [];
            foreach ($preferredFolders as $preferred) {
                if ($this->inside($keep['indexPath'], $preferred)) $preferredMatch = true;
            }
            if ($source['indexOwner'] !== $sourceOwner || !$this->inside($source['indexPath'], $folder) ||
                $this->inside($keep['indexPath'], $folder) ||
                $source['nodeId'] === $keep['nodeId'] ||
                !hash_equals($source['candidateHash'], $keep['candidateHash']) ||
                !$preferredMatch) {
                throw new \InvalidArgumentException('Folder pair does not fit the selected source and kept folders');
            }
            if (isset($usedSources[$source['nodeId']])) {
                throw new \InvalidArgumentException('Repeated source file identity');
            }
            $usedSources[$source['nodeId']] = true;
            $result[] = [
                'sourceRef' => $source['id'], 'keepRef' => $keep['id'],
                'source' => $source, 'kept' => $keep,
                'candidateHash' => $source['candidateHash'],
                'contentStatus' => 'not_checked', 'action' => 'propose_quarantine',
            ];
        }
        // A saved draft is not a lock. Reject a change even during this request.
        foreach ($result as $pair) {
            foreach ([[$pair['sourceRef'], $pair['source']], [$pair['keepRef'], $pair['kept']]] as [$ref, $snapshot]) {
                if ($this->canonical($reference($ref)) !== $this->canonical($snapshot) ||
                    !$nativeReference($ref, $pair['candidateHash'])) {
                    throw new \InvalidArgumentException('Folder pair changed while preparing draft');
                }
            }
        }
        return [
            'folder' => $folder, 'preferredFolders' => $preferredFolders,
            'pairs' => $result, 'executable' => false,
            'completeFolderCoverage' => false,
            'limitations' => ['stored_hash_not_rechecked', 'current_bytes_not_rechecked',
                'image_content_not_assessed', 'folder_inventory_not_bound',
                'sharing_consequences_not_complete', 'no_execution_authorization'],
        ];
    }

    private function homeFolder(string $folder): string
    {
        if (strlen($folder) > 4096 || !preg_match('~\A/([^/]+)/files(?:/.*)?\z~D', $folder, $match) ||
            str_ends_with($folder, '/') || in_array('.', explode('/', $folder), true) ||
            in_array('..', explode('/', $folder), true) || str_contains($folder, "\0") ||
            str_contains($folder, '//')) {
            throw new \InvalidArgumentException('Invalid native folder');
        }
        return $match[1];
    }

    private function homeFile(string $path, string $owner): void
    {
        if (!str_starts_with($path, '/' . $owner . '/files/') ||
            in_array('.', explode('/', $path), true) || in_array('..', explode('/', $path), true) ||
            str_contains($path, '//')) {
            throw new \InvalidArgumentException('Invalid native file path');
        }
    }

    private function inside(string $path, string $folder): bool
    {
        return str_starts_with($path, $folder . '/');
    }

    private function canonical($value): string
    {
        if (is_array($value)) {
            if (!array_is_list($value)) ksort($value);
            foreach ($value as &$item) $item = $this->canonicalValue($item);
            unset($item);
        }
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    private function canonicalValue($value)
    {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value);
        foreach ($value as &$item) $item = $this->canonicalValue($item);
        unset($item);
        return $value;
    }
}
