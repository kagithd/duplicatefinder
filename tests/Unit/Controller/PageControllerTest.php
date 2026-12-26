<?php

namespace OCA\DuplicateFinder\Tests\Unit\Controller;

use OCA\DuplicateFinder\Controller\PageController;
use OCA\Viewer\Event\LoadViewer;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

class PageControllerTest extends TestCase
{
    private $controller;
    private $request;
    private $eventDispatcher;
    private $session;
    private $groups;

    protected function setUp(): void
    {
        parent::setUp();

        $this->request = $this->createMock(IRequest::class);
        $this->eventDispatcher = $this->createMock(IEventDispatcher::class);
        $this->session = $this->createMock(IUserSession::class);
        $this->groups = $this->createMock(IGroupManager::class);

        $this->controller = new PageController(
            'duplicatefinder',
            $this->request,
            $this->eventDispatcher,
            $this->session,
            $this->groups
        );
    }

    public function testIndex()
    {
        // Configurer le mock du dispatcher d'événements
        $this->eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->with(
                $this->equalTo(LoadViewer::class),
                $this->isInstanceOf(LoadViewer::class)
            );

        // Appeler la méthode index
        $response = $this->controller->index();

        // Vérifier que la réponse est correcte
        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertEquals('App', $response->getTemplateName());
    }

    public function testIndexProvidesProCompanionInstalledTrueWhenAppInstalled(): void
    {
        $appManager = $this->createMock(IAppManager::class);
        $appManager->expects($this->once())
            ->method('isEnabledForUser')
            ->with('duplicatefinder_pro')
            ->willReturn(true);

        $initialState = $this->createMock(IInitialState::class);
        $provided = [];
        $initialState->expects($this->exactly(2))
            ->method('provideInitialState')
            ->willReturnCallback(static function ($key, $value) use (&$provided): void { $provided[$key] = $value; });

        $this->eventDispatcher->expects($this->once())
            ->method('dispatch');

        $controller = new PageController(
            'duplicatefinder',
            $this->request,
            $this->eventDispatcher,
            $this->session,
            $this->groups,
            $appManager,
            $initialState
        );

        $response = $controller->index();
        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertEquals('App', $response->getTemplateName());
        $this->assertSame(['pro_companion_installed' => true, 'admin_review_available' => false], $provided);
    }

    public function testIndexProvidesProCompanionInstalledFalseWhenAppMissing(): void
    {
        $appManager = $this->createMock(IAppManager::class);
        $appManager->expects($this->once())
            ->method('isEnabledForUser')
            ->with('duplicatefinder_pro')
            ->willReturn(false);

        $initialState = $this->createMock(IInitialState::class);
        $provided = [];
        $initialState->expects($this->exactly(2))
            ->method('provideInitialState')
            ->willReturnCallback(static function ($key, $value) use (&$provided): void { $provided[$key] = $value; });

        $this->eventDispatcher->expects($this->once())
            ->method('dispatch');

        $controller = new PageController(
            'duplicatefinder',
            $this->request,
            $this->eventDispatcher,
            $this->session,
            $this->groups,
            $appManager,
            $initialState
        );

        $response = $controller->index();
        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertSame(['pro_companion_installed' => false, 'admin_review_available' => false], $provided);
    }

    public function testIndexProvidesReviewEntryOnlyToAdmin(): void
    {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('review-admin');
        $this->session->method('getUser')->willReturn($user);
        $this->groups->expects($this->once())->method('isAdmin')->with('review-admin')->willReturn(true);
        $provided = [];
        $initialState = $this->createMock(IInitialState::class);
        $initialState->method('provideInitialState')
            ->willReturnCallback(static function ($key, $value) use (&$provided): void { $provided[$key] = $value; });
        $controller = new PageController('duplicatefinder', $this->request, $this->eventDispatcher,
            $this->session, $this->groups, null, $initialState);

        $controller->index();

        $this->assertSame(true, $provided['admin_review_available']);
    }

    public function testIndexHidesReviewEntryFromNormalUser(): void
    {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('review-user');
        $this->session->method('getUser')->willReturn($user);
        $this->groups->expects($this->once())->method('isAdmin')->with('review-user')->willReturn(false);
        $provided = [];
        $initialState = $this->createMock(IInitialState::class);
        $initialState->method('provideInitialState')
            ->willReturnCallback(static function ($key, $value) use (&$provided): void { $provided[$key] = $value; });
        $controller = new PageController('duplicatefinder', $this->request, $this->eventDispatcher,
            $this->session, $this->groups, null, $initialState);

        $controller->index();

        $this->assertSame(false, $provided['admin_review_available']);
    }
}
