<?php
namespace OCA\DuplicateFinder\Controller;

use OCA\DuplicateFinder\Service\ActionReportService;
use OCA\DuplicateFinder\Service\ActionApprovalService;
use OCA\DuplicateFinder\Exception\EvidenceConflictException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

/** Admin-only reports, exact approvals, and bounded execution requests. */
class ActionReportController extends Controller {
    private IUserSession $session;
    private IGroupManager $groups;
    private ActionReportService $service;
    private ActionApprovalService $approvals;
    public function __construct(string $appName, IRequest $request, IUserSession $session,
                                IGroupManager $groups, ActionReportService $service,
                                ActionApprovalService $approvals) {
        parent::__construct($appName, $request);
        $this->session = $session;
        $this->groups = $groups;
        $this->service = $service;
        $this->approvals = $approvals;
    }
    private function respond(callable $read): DataResponse {
        $user = $this->session->getUser();
        if ($user === null || !$this->groups->isAdmin($user->getUID())) return new DataResponse([], 403);
        try { return new DataResponse($read()); }
        catch (\InvalidArgumentException $error) { return new DataResponse(['error' => 'invalid_report_request'], 400); }
        catch (\OutOfBoundsException $error) { return new DataResponse([], 404); }
        catch (EvidenceConflictException $error) { return new DataResponse(['error' => 'review_changed_or_blocked'], 409); }
        catch (\JsonException $error) { return new DataResponse(['error' => 'reports_unavailable'], 503); }
        catch (\RuntimeException $error) { return new DataResponse(['error' => 'reports_unavailable'], 503); }
    }
    public function listing(string $cursor = '', int $pageSize = 25): DataResponse {
        return $this->respond(fn() => $this->service->listing($cursor, $pageSize));
    }
    public function report(string $reportId): DataResponse {
        return $this->respond(fn() => $this->service->report($reportId));
    }
    public function approval(string $reportId, int $actionRef): DataResponse {
        return $this->respond(fn() => $this->approvals->status($reportId, $actionRef));
    }
    public function approve(string $reportId, array $payload): DataResponse {
        $user = $this->session->getUser();
        if ($user === null || !$this->groups->isAdmin($user->getUID())) return new DataResponse([], 403);
        if (array_diff(array_keys($payload), ['actionRef', 'artifactSha256', 'acknowledged'])
            || !is_int($payload['actionRef'] ?? null)
            || !is_string($payload['artifactSha256'] ?? null)
            || ($payload['acknowledged'] ?? null) !== true) {
            return new DataResponse(['error' => 'invalid_approval_request'], 400);
        }
        return $this->respond(fn() => $this->approvals->approve($reportId, $payload['actionRef'],
            $payload['artifactSha256'], true, $user->getUID()));
    }

    public function enqueue(string $reportId, array $payload): DataResponse {
        $user = $this->session->getUser();
        if ($user === null || !$this->groups->isAdmin($user->getUID())) return new DataResponse([], 403);
        if (array_diff(array_keys($payload), ['actionRef', 'artifactSha256', 'acknowledged'])
            || !is_int($payload['actionRef'] ?? null)
            || !is_string($payload['artifactSha256'] ?? null)
            || ($payload['acknowledged'] ?? null) !== true) {
            return new DataResponse(['error' => 'invalid_execution_request'], 400);
        }
        return $this->respond(fn() => $this->approvals->enqueue($reportId, $payload['actionRef'],
            $payload['artifactSha256'], true, $user->getUID()));
    }
}
