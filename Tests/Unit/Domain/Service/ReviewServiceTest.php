<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Domain\Service;

require_once __DIR__ . '/../../CreatesNodes.php';

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceStatus;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\PendingChangesProjection\Change;
use NEOSidekick\WorkspaceReview\Domain\Service\NodeAccessService;
use NEOSidekick\WorkspaceReview\Domain\Service\NodeChangeService;
use NEOSidekick\WorkspaceReview\Domain\Service\ReviewService;
use NEOSidekick\WorkspaceReview\Tests\Unit\CreatesNodes;
use PHPUnit\Framework\Attributes\Test;

class ReviewServiceTest extends UnitTestCase
{
    use CreatesNodes;

    /** @var \WeakMap<Node, string> */
    private \WeakMap $paths;

    /** @var \WeakMap<Node, Node> */
    private \WeakMap $documents;

    /** @var \WeakMap<Node, array{isNew: bool, isMoved: bool}> answers of the base workspace lookup */
    private \WeakMap $flags;

    private Node $site;

    protected function setUp(): void
    {
        $this->paths = new \WeakMap();
        $this->documents = new \WeakMap();
        $this->flags = new \WeakMap();
        $this->site = self::createTestNode('site', nodeTypeName: 'Vendor.Site:Site', name: 'example');
        $this->paths[$this->site] = '/sites/example';
    }

    /**
     * The grouping the whole review rests on: every changed node is filed
     * under its site, the dimension space point hash of its document and that
     * document's path below the site, with its path relative to the document
     * as the key.
     */
    #[Test]
    public function computeSiteChangesGroupsEveryNodeUnderItsSiteDimensionAndDocument(): void
    {
        $page = $this->createNode('page', '/sites/example/herbst');
        $headline = $this->createNode('headline', '/sites/example/herbst/main/headline', $page);

        $siteChanges = $this->createService([[$headline, true], [$page, false], [$this->site, false]])
            ->computeSiteChanges($this->createContentRepository(), $this->createWorkspace(), WorkspaceName::forLive());

        self::assertSame(['example'], array_keys($siteChanges));
        self::assertSame([$page->dimensionSpacePoint->hash], array_keys($siteChanges['example']['documents']));
        $documents = $siteChanges['example']['documents'][$page->dimensionSpacePoint->hash];
        self::assertSame(['', 'herbst'], array_keys($documents));
        self::assertSame(['/main/headline', ''], array_keys($documents['herbst']['changes']));
        self::assertSame($headline, $documents['herbst']['changes']['/main/headline']['node']);
        self::assertTrue($documents['herbst']['changes']['/main/headline']['recordedMove']);
        self::assertFalse($documents['herbst']['changes']['']['recordedMove']);
    }

    /**
     * A node a content collection only carries is no editorial change; the
     * core skips it and so does the review.
     */
    #[Test]
    public function computeSiteChangesSkipsPlainContentCollections(): void
    {
        $page = $this->createNode('page', '/sites/example/herbst');
        $collection = $this->createNode('main', '/sites/example/herbst/main', $page, 'Neos.Neos:ContentCollection');

        self::assertSame([], $this->createService([[$collection, false]])
            ->computeSiteChanges($this->createContentRepository(), $this->createWorkspace(), WorkspaceName::forLive()));
    }

    /**
     * "isNew" and "isMoved" refer to the base workspace, where publishing goes,
     * and are asked for every document and every change on its own. In chained
     * workspaces a page the base workspace already has is not new, while the
     * element it does not know yet is.
     */
    #[Test]
    public function computeSiteChangesFlagsEveryDocumentAndChangeAgainstTheBaseWorkspace(): void
    {
        $page = $this->createNode('page', '/sites/example/herbst', flags: ['isNew' => false, 'isMoved' => true]);
        $edited = $this->createNode('text', '/sites/example/herbst/main/text', $page);
        $added = $this->createNode('teaser', '/sites/example/herbst/main/teaser', $page, flags: ['isNew' => true, 'isMoved' => false]);

        $siteChanges = $this->createService([[$page, false], [$edited, false], [$added, false]])
            ->computeSiteChanges($this->createContentRepository(), $this->createWorkspace(), WorkspaceName::forLive());
        $document = $siteChanges['example']['documents'][$page->dimensionSpacePoint->hash]['herbst'];

        self::assertSame([false, true], [$document['isNew'], $document['isMoved']]);
        self::assertSame([false, false], [$document['changes']['/main/text']['isNew'], $document['changes']['/main/text']['isMoved']]);
        self::assertSame([true, false], [$document['changes']['/main/teaser']['isNew'], $document['changes']['/main/teaser']['isMoved']]);
    }

    /**
     * Each dimension space point is a group of its own, so a new translation
     * is new although its other-language variant exists.
     */
    #[Test]
    public function computeSiteChangesFlagsANewTranslationVariantAsNew(): void
    {
        $german = $this->createNode('page', '/sites/example/herbst');
        $english = $this->createNode('page', '/sites/example/herbst', dimensions: ['language' => 'en'], flags: ['isNew' => true, 'isMoved' => false]);

        $siteChanges = $this->createService([[$german, false], [$english, false]])
            ->computeSiteChanges($this->createContentRepository(), $this->createWorkspace(), WorkspaceName::forLive());

        $flags = [];
        foreach ($siteChanges['example']['documents'] as $dimensionHash => $documents) {
            $flags[$dimensionHash] = $documents['herbst']['isNew'];
        }
        self::assertSame([$german->dimensionSpacePoint->hash => false, $english->dimensionSpacePoint->hash => true], $flags);
    }

    /**
     * @param array<int, array{0: Node, 1: bool}> $changedNodes each node with whether the content repository recorded a move of it
     */
    private function createService(array $changedNodes): ReviewService
    {
        $nodeAccessService = $this->createMock(NodeAccessService::class);
        $nodeAccessService->method('isOfType')->willReturnCallback(
            static fn(Node $node, string $nodeTypeName): bool => $node->nodeTypeName->value === $nodeTypeName
                || ($nodeTypeName === 'Neos.Neos:Site' && $node->nodeTypeName->value === 'Vendor.Site:Site')
        );
        $nodeAccessService->method('closestDocument')->willReturnCallback(fn(Node $node): ?Node => $this->documents[$node] ?? $node);
        $nodeAccessService->method('ancestors')->willReturnCallback(fn(Node $node): array => $node === $this->site ? [] : [$this->site]);
        $nodeAccessService->method('nodePath')->willReturnCallback(fn(Node $node): string => $this->paths[$node]);

        $nodeChangeService = $this->createMock(NodeChangeService::class);
        $nodeChangeService->method('flagsAgainstBaseWorkspace')->willReturnCallback(
            fn(Node $node): array => $this->flags[$node] ?? ['isNew' => false, 'isMoved' => false]
        );

        $changes = array_map(static fn(array $nodeAndMove): array => [
            $nodeAndMove[0],
            new Change(ContentStreamId::fromString('cs'), $nodeAndMove[0]->aggregateId, $nodeAndMove[0]->originDimensionSpacePoint, false, true, $nodeAndMove[1], false),
        ], $changedNodes);
        $service = new class ($changes) extends ReviewService {
            public function __construct(private readonly array $changes)
            {
            }

            protected function findChangedNodesWithChanges(ContentRepository $contentRepository, Workspace $workspace): array
            {
                return $this->changes;
            }
        };
        $this->inject($service, 'nodeAccessService', $nodeAccessService);
        $this->inject($service, 'nodeChangeService', $nodeChangeService);
        return $service;
    }

    /**
     * @param array<string, string> $dimensions
     * @param array{isNew: bool, isMoved: bool}|null $flags
     */
    private function createNode(
        string $identifier,
        string $path,
        ?Node $document = null,
        string $nodeTypeName = 'Vendor.Site:Node',
        array $dimensions = ['language' => 'de'],
        ?array $flags = null
    ): Node {
        $node = self::createTestNode($identifier, nodeTypeName: $nodeTypeName, dimensions: $dimensions);
        $this->paths[$node] = $path;
        if ($document !== null) {
            $this->documents[$node] = $document;
        }
        if ($flags !== null) {
            $this->flags[$node] = $flags;
        }
        return $node;
    }

    /**
     * The changes are handed to the service directly, so the content
     * repository is never asked.
     */
    private function createContentRepository(): ContentRepository
    {
        return self::createTestContentRepository();
    }

    private function createWorkspace(): Workspace
    {
        return Workspace::create(WorkspaceName::fromString('user-admin'), WorkspaceName::forLive(), ContentStreamId::fromString('cs'), WorkspaceStatus::UP_TO_DATE, true);
    }
}
