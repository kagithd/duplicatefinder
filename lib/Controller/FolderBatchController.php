<?php

namespace OCA\DuplicateFinder\Controller;

use OCA\DuplicateFinder\Exception\EvidenceConflictException;
use OCA\DuplicateFinder\Service\FolderBatchService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

/** Administrative draft storage. POST retains framework CSRF protection. */
class FolderBatchController extends Controller
{
    public function __construct(
        string $appName, IRequest $request,
        private IUserSession $session,
        private IGroupManager $groups,
        private FolderBatchService $service,
    ) { parent::__construct($appName, $request); }

    private function respond(callable $operation): DataResponse
    {
        $user = $this->session->getUser();
        if ($user === null || !$this->groups->isAdmin($user->getUID())) return new DataResponse([], 403);
        try {
            $record = $operation($user->getUID());
            return new DataResponse($record ?? [], $record === null ? 404 : 200);
        } catch (EvidenceConflictException $error) {
            return new DataResponse(['error' => $error->getMessage()], 409);
        } catch (\InvalidArgumentException|\JsonException $error) {
            return new DataResponse(['error' => 'Invalid folder draft request'], 400);
        }
    }

    public function create(array $payload): DataResponse
    {
        return $this->respond(fn(string $uid) => $this->service->create($payload, $uid));
    }

    public function append(string $batchId, array $payload): DataResponse
    {
        return $this->respond(fn(string $uid) => $this->service->append($batchId, $payload, $uid));
    }

    public function listing(int $cursor = 0, int $limit = 25): DataResponse
    {
        return $this->respond(fn() => $this->service->listing($cursor, $limit));
    }

    public function revision(string $batchId, int $revision): DataResponse
    {
        return $this->respond(fn() => $this->service->revision($batchId, $revision));
    }
}
