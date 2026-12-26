<?php

namespace OCA\DuplicateFinder\Controller;

use OCA\DuplicateFinder\Service\FolderInventoryService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

/** Administrative, read-only view of native home folder candidates. */
class FolderInventoryController extends Controller
{
    public function __construct(
        string $appName, IRequest $request,
        private IUserSession $session,
        private IGroupManager $groups,
        private FolderInventoryService $inventory,
    ) { parent::__construct($appName, $request); }

    /** @NoCSRFRequired */
    public function page(string $owner = '', string $folder = '', int $cursor = 0, int $pageSize = 10): DataResponse
    {
        $user = $this->session->getUser();
        if ($user === null || !$this->groups->isAdmin($user->getUID())) return new DataResponse([], 403);
        if ($owner === '' || strlen($owner) > 255 || strpbrk($owner, "/\0") !== false ||
            $folder === '' || strlen($folder) > 4096 || strpos($folder, "\0") !== false ||
            !str_starts_with($folder, '/' . $owner . '/files') ||
            !in_array(substr($folder, strlen('/' . $owner . '/files'), 1), ['', '/'], true) ||
            in_array('..', explode('/', $folder), true) || in_array('.', explode('/', $folder), true) ||
            $cursor < 0 || $pageSize < 1 || $pageSize > 10) {
            return new DataResponse(['error' => 'Invalid folder inventory scope'], 400);
        }
        return new DataResponse($this->inventory->page($owner, rtrim($folder, '/'), $cursor, $pageSize));
    }
}
