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
use NEOSidekick\WorkspaceReview\Domain\Service\PropertyLabelService;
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

    /** @var \WeakMap<Node, Node> the Neos site of a node other than the default one */
    private \WeakMap $sites;

    protected function setUp(): void
    {
        $this->paths = new \WeakMap();
        $this->documents = new \WeakMap();
        $this->flags = new \WeakMap();
        $this->sites = new \WeakMap();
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
     * In a website with several Neos sites, every change is filed under the
     * Neos site its page belongs to, with the page path relative to that site.
     */
    #[Test]
    public function computeSiteChangesGroupsChangesInTwoNeosSitesUnderTheirOwnNeosSite(): void
    {
        $siteB = self::createTestNode('site-b', nodeTypeName: 'Vendor.Site:Site', name: 'site-b');
        $this->paths[$siteB] = '/sites/site-b';
        $pageA = $this->createNode('about', '/sites/example/about');
        $textA = $this->createNode('text-a', '/sites/example/about/main/text', $pageA);
        $pageB = $this->createNode('contact', '/sites/site-b/contact');
        $textB = $this->createNode('text-b', '/sites/site-b/contact/main/text', $pageB);
        $this->sites[$pageB] = $siteB;

        $siteChanges = $this->createService([[$textB, false], [$textA, false], [$pageB, false]])
            ->computeSiteChanges($this->createContentRepository(), $this->createWorkspace(), WorkspaceName::forLive());

        self::assertSame(['example', 'site-b'], array_keys($siteChanges));
        $dimensionHash = $pageA->dimensionSpacePoint->hash;
        self::assertSame(['about'], array_keys($siteChanges['example']['documents'][$dimensionHash]));
        self::assertSame(['/main/text'], array_keys($siteChanges['example']['documents'][$dimensionHash]['about']['changes']));
        self::assertSame(['contact'], array_keys($siteChanges['site-b']['documents'][$dimensionHash]));
        self::assertSame(['/main/text', ''], array_keys($siteChanges['site-b']['documents'][$dimensionHash]['contact']['changes']));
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
     * Two sections share the label "FAQ": the path of an entry names the one
     * it sits in by its position among them. The single items collection of a
     * section and the main collection of the page add nothing.
     */
    #[Test]
    public function buildAncestorsNamesASectionThatSharesItsLabelByItsPosition(): void
    {
        $page = $this->createTreeNode('page', 'Text Hero', 'Neos.Neos:Document');
        $main = $this->createTreeNode('main', 'Main', 'Neos.Neos:ContentCollection', $page);
        $firstFaq = $this->createTreeNode('faq1', 'FAQ', 'Neos.Neos:Content', $main);
        $secondFaq = $this->createTreeNode('faq2', 'FAQ', 'Neos.Neos:Content', $main);
        $items = $this->createTreeNode('items', 'Items', 'Neos.Neos:ContentCollection', $secondFaq);
        $entry = $this->createTreeNode('entry', 'Question', 'Neos.Neos:Content', $items);

        self::assertSame(
            [['label' => 'FAQ', 'isCollection' => false, 'sameLabelPosition' => 2, 'sameLabelCount' => 2]],
            $this->summarize($this->createAncestorService()->buildAncestors($entry))
        );
    }

    /**
     * Changes in many sibling sections share their parent: its children and
     * their labels are read once, not once per change.
     */
    #[Test]
    public function buildAncestorsReadsTheSiblingsOfAParentOnce(): void
    {
        $page = $this->createTreeNode('page', 'Page', 'Neos.Neos:Document');
        $main = $this->createTreeNode('main', 'Main', 'Neos.Neos:ContentCollection', $page);
        $entries = [];
        foreach (range(1, 5) as $index) {
            $section = $this->createTreeNode('section' . $index, 'Section', 'Neos.Neos:Content', $main);
            $entries[] = $this->createTreeNode('entry' . $index, 'Entry', 'Neos.Neos:Content', $section);
        }
        $service = $this->createAncestorService();

        foreach ($entries as $entry) {
            $service->buildAncestors($entry);
        }

        self::assertSame(1, $this->childReads['main']);
        // Once for the labels of main's children, once for the path of its own entry.
        self::assertSame(2, $this->labelReads['section1']);
    }

    /**
     * A form keeps its fields and actions in two collections, so the path names
     * the collection an element sits in. An element directly in the page's
     * collection is top-level and has no path.
     */
    #[Test]
    public function buildAncestorsNamesACollectionOnlyWhereItsParentHasSeveral(): void
    {
        $page = $this->createTreeNode('page', 'Contact', 'Neos.Neos:Document');
        $main = $this->createTreeNode('main', 'Main', 'Neos.Neos:ContentCollection', $page);
        $form = $this->createTreeNode('form', 'Form', 'Neos.Neos:Content', $main);
        $fields = $this->createTreeNode('fields', 'Fields', 'Neos.Neos:ContentCollection', $form);
        $this->createTreeNode('actions', 'Actions', 'Neos.Neos:ContentCollection', $form);
        $field = $this->createTreeNode('field', 'E-Mail', 'Neos.Neos:Content', $fields);

        $service = $this->createAncestorService();

        self::assertSame(
            [
                ['label' => 'Form', 'isCollection' => false, 'sameLabelPosition' => null, 'sameLabelCount' => 1],
                ['label' => 'Fields', 'isCollection' => true, 'sameLabelPosition' => null, 'sameLabelCount' => 1],
            ],
            $this->summarize($service->buildAncestors($field))
        );
        self::assertSame([], $service->buildAncestors($form));
    }

    /**
     * The site node is a changed document whose parent is the sites root,
     * which is no content, so it has no path.
     */
    #[Test]
    public function buildAncestorsGivesTheSiteNodeNoPath(): void
    {
        $sitesRoot = $this->createTreeNode('sites', 'Neos.Neos:Sites (sites)', 'Neos.Neos:Sites');
        $site = $this->createTreeNode('homepage', 'Homepage', 'Neos.Neos:Document', $sitesRoot);

        self::assertSame([], $this->createAncestorService()->buildAncestors($site));
    }

    /**
     * @param array<int, array<string, mixed>> $ancestors
     * @return array<int, array<string, mixed>>
     */
    private function summarize(array $ancestors): array
    {
        return array_map(static fn(array $ancestor): array => [
            'label' => $ancestor['node']['label'],
            'isCollection' => $ancestor['isCollection'],
            'sameLabelPosition' => $ancestor['sameLabelPosition'],
            'sameLabelCount' => $ancestor['sameLabelCount'],
        ], $ancestors);
    }

    /** @var array<string, array{node: Node, label: string, type: string, parent: ?string}> */
    private array $tree = [];

    /** @var array<string, int> */
    private array $childReads = [];

    /** @var array<string, int> */
    private array $labelReads = [];

    private function createTreeNode(string $identifier, string $label, string $type, ?Node $parent = null): Node
    {
        $node = self::createTestNode($identifier, nodeTypeName: $type);
        $this->tree[$identifier] = ['node' => $node, 'label' => $label, 'type' => $type, 'parent' => $parent?->aggregateId->value];
        return $node;
    }

    private function countChildRead(Node $parent): array
    {
        $this->childReads[$parent->aggregateId->value] = ($this->childReads[$parent->aggregateId->value] ?? 0) + 1;
        return [];
    }

    private function createAncestorService(): ReviewService
    {
        $entry = fn(Node $node): array => $this->tree[$node->aggregateId->value];
        $nodeAccessService = $this->createMock(NodeAccessService::class);
        $nodeAccessService->method('isOfType')->willReturnCallback(
            static fn(Node $node, string $type): bool => $node->nodeTypeName->value === $type
        );
        $nodeAccessService->method('isDocument')->willReturnCallback(
            static fn(Node $node): bool => $node->nodeTypeName->value === 'Neos.Neos:Document'
        );
        $nodeAccessService->method('label')->willReturnCallback(function (Node $node) use ($entry): string {
            $this->labelReads[$node->aggregateId->value] = ($this->labelReads[$node->aggregateId->value] ?? 0) + 1;
            return $entry($node)['label'];
        });
        $nodeAccessService->method('children')->willReturnCallback(fn(Node $parent): array => $this->countChildRead($parent) + array_values(array_map(
            static fn(array $child): Node => $child['node'],
            array_filter($this->tree, static fn(array $child): bool => $child['parent'] === $parent->aggregateId->value)
        )));
        $nodeAccessService->method('ancestors')->willReturnCallback(function (Node $node) use ($entry): array {
            $ancestors = [];
            for ($parentId = $entry($node)['parent']; $parentId !== null; $parentId = $this->tree[$parentId]['parent']) {
                $ancestors[] = $this->tree[$parentId]['node'];
            }
            return $ancestors;
        });

        $service = new class extends ReviewService {
            public function __construct()
            {
            }

            public function buildAncestors(Node $node): array
            {
                return parent::buildAncestors($node);
            }

            protected function buildNodeRef(Node $node): array
            {
                return ['identifier' => $node->aggregateId->value, 'label' => $this->nodeAccessService->label($node)];
            }
        };
        $this->inject($service, 'nodeAccessService', $nodeAccessService);
        return $service;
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
        $nodeAccessService->method('ancestors')->willReturnCallback(
            fn(Node $node): array => $node->nodeTypeName->value === 'Vendor.Site:Site' ? [] : [$this->sites[$node] ?? $this->site]
        );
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
