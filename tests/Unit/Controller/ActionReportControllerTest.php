<?php
namespace OCA\DuplicateFinder\Tests\Unit\Controller;

use OCA\DuplicateFinder\Controller\ActionReportController;
use OCA\DuplicateFinder\Service\ActionReportService;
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
            $this->createMock(IUserSession::class), $this->createMock(IGroupManager::class), $service);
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
            $session, $groups, $service);
        $this->assertSame(403, $controller->report('review-20260101T000000Z-aaaaaaaa-r3-abcdefgh')->getStatus());
    }
    public function testNoAuthenticationOrCsrfExemptions(): void {
        $class = new \ReflectionClass(ActionReportController::class);
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== ActionReportController::class) continue;
            $this->assertDoesNotMatchRegularExpression('/@(NoCSRFRequired|NoAdminRequired|PublicPage)/',
                $method->getDocComment() ?: '');
        }
    }
}
