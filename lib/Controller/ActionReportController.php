<?php
namespace OCA\DuplicateFinder\Controller;

use OCA\DuplicateFinder\Service\ActionReportService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

/** Admin-only reports; no approval or execution endpoint. */
class ActionReportController extends Controller {
    private IUserSession $session;
    private IGroupManager $groups;
    private ActionReportService $service;
    public function __construct(string $appName, IRequest $request, IUserSession $session,
                                IGroupManager $groups, ActionReportService $service) {
        parent::__construct($appName, $request);
        $this->session = $session;
        $this->groups = $groups;
        $this->service = $service;
    }
    private function respond(callable $read): DataResponse {
        $user = $this->session->getUser();
        if ($user === null || !$this->groups->isAdmin($user->getUID())) return new DataResponse([], 403);
        try { return new DataResponse($read()); }
        catch (\InvalidArgumentException $error) { return new DataResponse(['error' => 'invalid_report_request'], 400); }
        catch (\OutOfBoundsException $error) { return new DataResponse([], 404); }
        catch (\RuntimeException $error) { return new DataResponse(['error' => 'reports_unavailable'], 503); }
    }
    public function listing(string $cursor = '', int $pageSize = 25): DataResponse {
        return $this->respond(fn() => $this->service->listing($cursor, $pageSize));
    }
    public function report(string $reportId): DataResponse {
        return $this->respond(fn() => $this->service->report($reportId));
    }
}
