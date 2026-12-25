<?php

namespace OCA\DuplicateFinder\Service;

use OCA\DuplicateFinder\Db\ReviewMapper;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IUserManager;

class ReviewService
{
    private ReviewMapper $mapper;
    private IRootFolder $root;
    private IUserManager $users;

    public function __construct(ReviewMapper $mapper, IRootFolder $root, IUserManager $users)
    {
        $this->mapper = $mapper;
        $this->root = $root;
        $this->users = $users;
    }

    public function reference(int $appRef): ?array
    {
        $row = $this->mapper->reference($appRef);
        return $row === null ? null : $this->observe($row);
    }
    public function groups(string $cursor, int $limit, string $owner = '', string $folder = '', string $storage = 'all'): array
    {
        return $storage === 'native'
            ? $this->mapper->nativeHomeGroups($cursor, $limit, $owner, $folder)
            : $this->mapper->groups($cursor, $limit, $owner, $folder);
    }

    public function missingFindings(int $cursor, int $limit, string $owner = '', string $folder = '', string $mime = ''): array
    {
        $rows = $this->mapper->missingFindings($cursor, $limit + 1, $owner, $folder, $mime);
        $more = count($rows) > $limit;
        $items = array_map(static fn (array $row): array => [
            'id' => (int)$row['id'], 'indexOwner' => $row['owner'], 'indexPath' => $row['path'],
            'indexMime' => $row['mimetype'], 'candidateHash' => $row['file_hash'],
        ], array_slice($rows, 0, $limit));
        return ['items' => $items, 'nextCursor' => $more ? end($items)['id'] : null, 'scope' => 'indexed_candidates_without_reports'];
    }

    public function members(string $hash, int $cursor, int $limit, string $storage = 'all'): array
    {
        $rows = $storage === 'native'
            ? $this->mapper->nativeHomeMembers($hash, $cursor, $limit + 1)
            : $this->mapper->members($hash, $cursor, $limit + 1);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return [
            'items' => array_map(fn (array $row): array => $this->observe($row), $rows),
            'nextCursor' => $more ? (int)end($rows)['id'] : null,
        ];
    }

    private function observe(array $row): array
    {
        $item = [
            'id' => (int)$row['id'], 'candidateHash' => $row['file_hash'] ?? null, 'indexOwner' => $row['owner'], 'indexPath' => $row['path'],
            'owner' => null, 'accessUser' => null, 'path' => null, 'nodeId' => null, 'storageId' => null,
            'etag' => null, 'size' => null, 'mtime' => null,
            'availability' => 'unavailable', 'integrity' => 'not_checked',
            'hashStatus' => 'indexed_unverified',
        ];
        try {
            // Older index rows can retain the original owner while their path
            // names a recipient mount. Resolve the route named by the path,
            // then require Nextcloud to return that exact path. Preserve the
            // stored owner separately for audit and later index decisions.
            if (!preg_match('~\A/([^/]+)/files/(.+)\z~D', $row['path'], $match)) {
                return $item;
            }
            $accessUser = $match[1];
            if (!$this->users->userExists($accessUser)) return $item;
            $folder = $this->root->getUserFolder($accessUser);
            $prefix = rtrim($folder->getPath(), '/') . '/';
            if (!str_starts_with($row['path'], $prefix)) {
                return $item;
            }
            $relative = substr($row['path'], strlen($prefix));
            if (in_array('..', explode('/', $relative), true) || in_array('.', explode('/', $relative), true)) {
                return $item;
            }
            $node = $folder->get($relative);
            if (!$node instanceof File || $node->getPath() !== $row['path']) {
                return $item;
            }
            // Build the metadata response together (not a locked snapshot). A failed lookup leaves the
            // original reference visible without suggesting a current identity.
            $metadata = [
                'owner' => $node->getOwner() ? $node->getOwner()->getUID() : null,
                'accessUser' => $accessUser,
                'path' => $node->getPath(), 'nodeId' => $node->getId(),
                'storageId' => $node->getStorage()->getId(), 'etag' => $node->getEtag(),
                'size' => $node->getSize(), 'mtime' => $node->getMtime(),
                'availability' => 'available',
            ];
            return array_merge($item, $metadata);
        } catch (\Throwable $e) {
            // Review never removes stale index references or reads file content.
            return $item;
        }
    }
}
