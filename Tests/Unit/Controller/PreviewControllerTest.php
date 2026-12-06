<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Controller;

require_once __DIR__ . '/../CreatesNodes.php';

use Neos\ContentRepository\Core\Feature\Security\AuthProviderInterface;
use Neos\ContentRepository\Core\Feature\Security\Dto\Privilege;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphReadModelInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindClosestNodeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Mvc\ActionResponse;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\View\FusionView;
use NEOSidekick\WorkspaceReview\Controller\PreviewController;
use NEOSidekick\WorkspaceReview\Domain\Service\WorkspaceAccessService;
use NEOSidekick\WorkspaceReview\Tests\Unit\CreatesNodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class PreviewControllerTest extends UnitTestCase
{
    use CreatesNodes;

    public static function workspaceAccessCases(): array
    {
        return [
            'the live workspace' => ['live', false, true],
            'a workspace the user may review' => ['private-review', true, true],
            'a workspace the user may not review' => ['private-review', false, false],
        ];
    }

    #[Test]
    #[DataProvider('workspaceAccessCases')]
    public function previewRendersThePageUncachedOnlyForAWorkspaceTheUserMayReview(string $workspaceName, bool $canReview, bool $allowed): void
    {
        $page = self::createTestNode('page', workspaceName: $workspaceName);
        $site = self::createTestNode('site', workspaceName: $workspaceName);
        $workspaceAccessService = $this->createMock(WorkspaceAccessService::class);
        $workspaceAccessService->method('canReview')->willReturn($canReview);
        $view = $this->createMock(FusionView::class);
        $view->expects($allowed ? self::once() : self::never())
            ->method('setOption')->with('enableContentCache', false);
        $view->expects($allowed ? self::once() : self::never())
            ->method('assignMultiple')->with(['value' => $page, 'site' => $site]);
        $response = new ActionResponse();
        $controller = new PreviewController();
        $this->inject($controller, 'workspaceAccessService', $workspaceAccessService);
        $this->inject($controller, 'contentRepositoryRegistry', $this->createRegistryFinding($page, $site));
        $this->inject($controller, 'view', $view);
        $this->inject($controller, 'response', $response);

        if (!$allowed) {
            $this->expectException(AccessDeniedException::class);
        }
        $controller->showAction(NodeAddress::fromNode($page)->toJson());

        self::assertSame('no-store', $response->getHttpHeader('Cache-Control'));
    }

    /**
     * Neos 9 resolves the Neos site of the preview from the page itself, not
     * from the request's domain, so a page of another Neos site renders with
     * its own site on the backend's domain.
     */
    #[Test]
    public function previewRendersAPageWithTheNeosSiteItBelongsTo(): void
    {
        $page = self::createTestNode('contact', workspaceName: 'live');
        $siteB = self::createTestNode('site-b', nodeTypeName: 'Vendor.Site:Site', workspaceName: 'live', name: 'site-b');
        $subgraph = $this->createMock(ContentSubgraphInterface::class);
        $subgraph->method('findNodeById')->willReturn($page);
        $subgraph->expects(self::once())->method('findClosestNode')
            ->with(
                $page->aggregateId,
                self::callback(static fn(FindClosestNodeFilter $filter): bool => $filter->nodeTypes?->toFilterString() === NodeTypeNameFactory::NAME_SITE)
            )
            ->willReturn($siteB);
        $view = $this->createMock(FusionView::class);
        $view->expects(self::once())->method('assignMultiple')->with(['value' => $page, 'site' => $siteB]);
        $controller = new PreviewController();
        $this->inject($controller, 'workspaceAccessService', $this->createMock(WorkspaceAccessService::class));
        $this->inject($controller, 'contentRepositoryRegistry', $this->createRegistryWith($subgraph));
        $this->inject($controller, 'view', $view);
        $this->inject($controller, 'response', new ActionResponse());

        $controller->showAction(NodeAddress::fromNode($page)->toJson());
    }

    private function createRegistryFinding(Node $page, Node $site): ContentRepositoryRegistry
    {
        $subgraph = $this->createMock(ContentSubgraphInterface::class);
        $subgraph->method('findNodeById')->willReturn($page);
        $subgraph->method('findClosestNode')->willReturn($site);
        return $this->createRegistryWith($subgraph);
    }

    private function createRegistryWith(ContentSubgraphInterface $subgraph): ContentRepositoryRegistry
    {
        $contentGraph = $this->createMock(ContentGraphInterface::class);
        $contentGraph->method('getSubgraph')->willReturn($subgraph);
        $readModel = $this->createMock(ContentGraphReadModelInterface::class);
        $readModel->method('getContentGraph')->willReturn($contentGraph);
        $authProvider = $this->createMock(AuthProviderInterface::class);
        $authProvider->method('canReadNodesFromWorkspace')->willReturn(Privilege::granted(''));

        return self::createTestContentRepositoryRegistry(self::createTestContentRepository([
            'contentGraphReadModel' => $readModel,
            'authProvider' => $authProvider,
        ]));
    }
}
