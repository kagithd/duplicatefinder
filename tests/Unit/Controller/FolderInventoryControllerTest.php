<?php

namespace OCA\DuplicateFinder\Tests\Unit\Controller;

use OCA\DuplicateFinder\Controller\FolderInventoryController;
use OCA\DuplicateFinder\Service\FolderInventoryService;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

class FolderInventoryControllerTest extends TestCase
{
    private function controller(bool $admin, FolderInventoryService $service): FolderInventoryController
    {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('operator');
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($user);
        $groups = $this->createMock(IGroupManager::class);
        $groups->method('isAdmin')->willReturn($admin);
        return new FolderInventoryController('duplicatefinder', $this->createMock(IRequest::class), $session, $groups, $service);
    }

    public function testAdminBoundaryAndExactNativeFolderScope(): void
    {
        $service = $this->createMock(FolderInventoryService::class);
        $service->expects($this->once())->method('page')->with('alice', '/alice/files/Photos', 7, 10)
            ->willReturn(['items' => [], 'nextCursor' => null]);
        $this->assertSame(403, $this->controller(false, $service)->page('alice', '/alice/files/Photos')->getStatus());
        $admin = $this->controller(true, $service);
        foreach (['/alice/files2/Photos', '/bob/files/Photos', '/alice/files/../other', 'alice/files/Photos'] as $folder) {
            $this->assertSame(400, $admin->page('alice', $folder)->getStatus());
        }
        $this->assertSame(400, $admin->page('alice', '/alice/files/Photos', 0, 11)->getStatus());
        $this->assertSame(200, $admin->page('alice', '/alice/files/Photos', 7)->getStatus());
    }
}
