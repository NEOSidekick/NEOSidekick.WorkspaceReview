<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Controller;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Service\Context;
use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\Flow\Mvc\ActionResponse;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\ContentContext;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\View\FusionView;
use NEOSidekick\WorkspaceReview\Controller\PreviewController;

class PreviewControllerTest extends UnitTestCase
{
    public static function workspaceAccessCases(): array
    {
        return [
            'public base workspace' => [true, false, false, true],
            'readable workspace' => [false, true, false, true],
            'another owners private workspace with management permission' => [false, false, true, true],
            'another owners workspace without permission' => [false, false, false, false],
        ];
    }

    /**
     * @test
     * @dataProvider workspaceAccessCases
     */
    public function previewRequiresReadOrManagementPermission(
        bool $isPublic,
        bool $canRead,
        bool $canManage,
        bool $allowed
    ): void {
        $workspace = $this->createMock(Workspace::class);
        $workspace->method('getName')->willReturn('private-review');
        $workspace->method('isPublicWorkspace')->willReturn($isPublic);
        $context = $this->createMock(Context::class);
        $context->method('getWorkspace')->willReturn($workspace);
        $node = $this->createMock(NodeInterface::class);
        $node->method('getContext')->willReturn($context);
        $node->method('getPath')->willReturn('/sites/site/about');
        $userService = $this->createMock(UserService::class);
        $userService->method('currentUserCanReadWorkspace')->willReturn($canRead);
        $userService->method('currentUserCanManageWorkspace')->willReturn($canManage);
        $view = $this->createMock(FusionView::class);
        $response = new ActionResponse();
        $view->expects($allowed ? self::once() : self::never())
            ->method('setOption')->with('enableContentCache', false);
        $view->expects($allowed ? self::once() : self::never())
            ->method('assign')->with('value', $node);

        $controller = new PreviewController();
        $this->inject($controller, 'userService', $userService);
        $this->inject($controller, 'view', $view);
        $this->inject($controller, 'response', $response);

        if (!$allowed) {
            $this->expectException(AccessDeniedException::class);
        }
        $controller->showAction($node);
        self::assertSame('no-store', $response->getHttpHeader('Cache-Control'));
    }

    /**
     * @test
     */
    public function previewLoadsANodeOfAnotherNeosSiteInTheContextOfItsSite(): void
    {
        $domain = $this->createMock(Domain::class);
        $siteB = $this->site('site-b');
        $siteB->method('getPrimaryDomain')->willReturn($domain);
        $context = $this->contentContext('site', ['workspaceName' => 'user-admin', 'currentSite' => $this->site('site')]);
        $node = $this->node('/sites/site-b/about', $context);

        $nodeInSiteContext = $this->createMock(NodeInterface::class);
        $siteContext = $this->createMock(ContentContext::class);
        $siteContext->method('getNode')->with('/sites/site-b/about')->willReturn($nodeInSiteContext);
        $siteRepository = $this->createMock(SiteRepository::class);
        $siteRepository->method('findOneByNodeName')->with('site-b')->willReturn($siteB);
        $contextFactory = $this->createMock(ContextFactoryInterface::class);
        $contextFactory->expects(self::once())->method('create')
            ->with(['workspaceName' => 'user-admin', 'currentSite' => $siteB, 'currentDomain' => $domain])
            ->willReturn($siteContext);

        $view = $this->createMock(FusionView::class);
        $view->expects(self::once())->method('assign')->with('value', $nodeInSiteContext);

        $this->showWith($node, $view, $siteRepository, $contextFactory);
    }

    public static function nodesKeptInTheirContextCases(): array
    {
        return [
            'node of the context\'s own Neos site' => ['/sites/site/about', true],
            'context that is not a ContentContext' => ['/sites/site-b/about', false],
        ];
    }

    /**
     * @test
     * @dataProvider nodesKeptInTheirContextCases
     */
    public function previewKeepsTheNodeInItsContext(string $path, bool $isContentContext): void
    {
        $context = $isContentContext
            ? $this->contentContext('site', [])
            : $this->createMock(Context::class);
        $node = $this->node($path, $context);
        $contextFactory = $this->createMock(ContextFactoryInterface::class);
        $contextFactory->expects(self::never())->method('create');

        $view = $this->createMock(FusionView::class);
        $view->expects(self::once())->method('assign')->with('value', $node);

        $this->showWith($node, $view, $this->createMock(SiteRepository::class), $contextFactory);
    }

    private function showWith(NodeInterface $node, FusionView $view, SiteRepository $siteRepository, ContextFactoryInterface $contextFactory): void
    {
        $controller = new PreviewController();
        $this->inject($controller, 'userService', $this->createMock(UserService::class));
        $this->inject($controller, 'siteRepository', $siteRepository);
        $this->inject($controller, 'contextFactory', $contextFactory);
        $this->inject($controller, 'view', $view);
        $this->inject($controller, 'response', new ActionResponse());
        $controller->showAction($node);
    }

    /**
     * @param array<string, mixed> $properties
     * @return ContentContext&\PHPUnit\Framework\MockObject\MockObject
     */
    private function contentContext(string $currentSiteNodeName, array $properties): ContentContext
    {
        $workspace = $this->createMock(Workspace::class);
        $workspace->method('isPublicWorkspace')->willReturn(true);
        $context = $this->createMock(ContentContext::class);
        $context->method('getWorkspace')->willReturn($workspace);
        $context->method('getCurrentSite')->willReturn($this->site($currentSiteNodeName));
        $context->method('getProperties')->willReturn($properties);
        return $context;
    }

    /**
     * @return Site&\PHPUnit\Framework\MockObject\MockObject
     */
    private function site(string $nodeName): Site
    {
        $site = $this->createMock(Site::class);
        $site->method('getNodeName')->willReturn($nodeName);
        return $site;
    }

    private function node(string $path, Context $context): NodeInterface
    {
        $node = $this->createMock(NodeInterface::class);
        $node->method('getPath')->willReturn($path);
        $node->method('getContext')->willReturn($context);
        return $node;
    }
}
