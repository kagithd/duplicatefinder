<?php
namespace OCA\DuplicateFinder\Tests\Unit\Controller;

use OCA\DuplicateFinder\Controller\ActionReportController;
use OCA\DuplicateFinder\Service\ActionReportService;
use OCA\DuplicateFinder\Service\ActionApprovalService;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

class ActionReportControllerTest extends TestCase {
    public function testAnonymousCannotListOrReadReports(): void {
        $service = $this->createMock(ActionReportService::class);
        $service->expects($this->never())->method('listing');
        $service->expects($this->never())->method('report');
        $controller = new ActionReportController('duplicatefinder', $this->createMock(IRequest::class),
            $this->createMock(IUserSession::class), $this->createMock(IGroupManager::class), $service,
            $this->createMock(ActionApprovalService::class));
        $this->assertSame(403, $controller->listing()->getStatus());
        $this->assertSame(403, $controller->report('review-20260101T000000Z-aaaaaaaa-r3-abcdefgh')->getStatus());
    }
    public function testNormalUserCannotReadReports(): void {
        $service = $this->createMock(ActionReportService::class);
        $service->expects($this->never())->method('report');
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('viewer');
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($user);
        $groups = $this->createMock(IGroupManager::class);
        $groups->method('isAdmin')->with('viewer')->willReturn(false);
        $controller = new ActionReportController('duplicatefinder', $this->createMock(IRequest::class),
            $session, $groups, $service, $this->createMock(ActionApprovalService::class));
        $this->assertSame(403, $controller->report('review-20260101T000000Z-aaaaaaaa-r3-abcdefgh')->getStatus());
    }
    public function testApprovalRequiresAdminAndExactPayload(): void {
        $service = $this->createMock(ActionReportService::class);
        $approvals = $this->createMock(ActionApprovalService::class);
        $approvals->expects($this->never())->method('approve');
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('viewer');
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($user);
        $groups = $this->createMock(IGroupManager::class);
        $groups->method('isAdmin')->willReturn(false);
        $controller = new ActionReportController('duplicatefinder', $this->createMock(IRequest::class),
            $session, $groups, $service, $approvals);
        $this->assertSame(403, $controller->approve('review-20260101T000000Z-aaaaaaaa-r3-abcdefgh',
            ['actionRef' => 2, 'artifactSha256' => str_repeat('b', 64), 'acknowledged' => true])->getStatus());

        $groups = $this->createMock(IGroupManager::class);
        $groups->method('isAdmin')->willReturn(true);
        $controller = new ActionReportController('duplicatefinder', $this->createMock(IRequest::class),
            $session, $groups, $service, $approvals);
        $this->assertSame(400, $controller->approve('review-20260101T000000Z-aaaaaaaa-r3-abcdefgh',
            ['actionRef' => 2, 'artifactSha256' => str_repeat('b', 64), 'acknowledged' => false])->getStatus());
    }
    public function testNoAuthenticationOrCsrfExemptions(): void {
        $class = new \ReflectionClass(ActionReportController::class);
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== ActionReportController::class) continue;
            $this->assertDoesNotMatchRegularExpression('/@(NoCSRFRequired|NoAdminRequired|PublicPage)/',
                $method->getDocComment() ?: '');
        }
    }

    public function testExecutionRequestRequiresAdminAndSeparateAcknowledgement(): void {
        $service = $this->createMock(ActionReportService::class);
        $approvals = $this->createMock(ActionApprovalService::class);
        $approvals->expects($this->never())->method('enqueue');
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('viewer');
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($user);
        $groups = $this->createMock(IGroupManager::class);
        $groups->method('isAdmin')->willReturn(false);
        $controller = new ActionReportController('duplicatefinder', $this->createMock(IRequest::class),
            $session, $groups, $service, $approvals);
        $id = 'review-20260101T000000Z-aaaaaaaa-r3-abcdefgh';
        $payload = ['actionRef' => 2, 'artifactSha256' => str_repeat('b', 64), 'acknowledged' => true];
        $this->assertSame(403, $controller->enqueue($id, $payload)->getStatus());
        $groups = $this->createMock(IGroupManager::class);
        $groups->method('isAdmin')->willReturn(true);
        $controller = new ActionReportController('duplicatefinder', $this->createMock(IRequest::class),
            $session, $groups, $service, $approvals);
        $this->assertSame(400, $controller->enqueue($id, array_merge($payload, ['acknowledged' => false]))->getStatus());
    }
}
