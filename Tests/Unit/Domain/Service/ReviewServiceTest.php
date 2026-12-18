<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Domain\Service;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\NodeType;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Service\PublishingServiceInterface;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\ContentContext;
use NEOSidekick\WorkspaceReview\Domain\Service\NodeChangeService;
use NEOSidekick\WorkspaceReview\Domain\Service\PropertyLabelService;
use NEOSidekick\WorkspaceReview\Domain\Service\PublishingDependencyService;
use NEOSidekick\WorkspaceReview\Domain\Service\ReviewService;

class ReviewServiceTest extends UnitTestCase
{
    /**
     * The grouping the whole review rests on: every unpublished node is filed
     * under its site, the dimension hash of its document and that document's
     * path below the site, with its path relative to the document as the key.
     *
     * @test
     */
    public function computeSiteChangesGroupsEveryNodeUnderItsSiteDimensionAndDocument(): void
    {
        $page = $this->createNode('/sites/example/herbst', ['language' => ['de']]);
        $headline = $this->createNode('/sites/example/herbst/main/headline', ['language' => ['de']]);
        $home = $this->createNode('/sites/example', ['language' => ['de']]);

        $service = $this->createService(
            [$headline, $page, $home],
            [$page, $page, $home],
            static fn(NodeInterface $node): ?NodeInterface => null
        );

        $siteChanges = $service->computeSiteChanges($this->createMock(Workspace::class));

        self::assertSame(['example'], array_keys($siteChanges));
        $dimensionHash = array_key_first($siteChanges['example']['documents']);
        self::assertSame(
            ['', 'herbst'],
            array_keys($siteChanges['example']['documents'][$dimensionHash])
        );
        self::assertSame(
            ['/main/headline', ''],
            array_keys($siteChanges['example']['documents'][$dimensionHash]['herbst']['changes'])
        );
    }

    /**
     * @test
     */
    public function computeSiteChangesGroupsChangesInTwoNeosSitesUnderTheirOwnNeosSite(): void
    {
        $pageA = $this->createNode('/sites/site/about', ['language' => ['de']]);
        $textA = $this->createNode('/sites/site/about/main/text', ['language' => ['de']]);
        $pageB = $this->createNode('/sites/site-b/contact', ['language' => ['de']]);
        $textB = $this->createNode('/sites/site-b/contact/main/text', ['language' => ['de']]);
        $siteA = $this->createMock(Site::class);
        $siteB = $this->createMock(Site::class);
        $siteRepository = $this->createMock(SiteRepository::class);
        $siteRepository->method('findOneByNodeName')->willReturnMap([['site', $siteA], ['site-b', $siteB]]);

        $service = $this->createService(
            [$textB, $textA, $pageB],
            [$pageB, $pageA, $pageB],
            static fn(NodeInterface $node): ?NodeInterface => null,
            $siteRepository
        );

        $siteChanges = $service->computeSiteChanges($this->createMock(Workspace::class));

        self::assertSame(['site', 'site-b'], array_keys($siteChanges));
        self::assertSame($siteA, $siteChanges['site']['siteNode']);
        self::assertSame($siteB, $siteChanges['site-b']['siteNode']);
        $dimensionHash = array_key_first($siteChanges['site']['documents']);
        self::assertSame(['about'], array_keys($siteChanges['site']['documents'][$dimensionHash]));
        self::assertSame(['/main/text'], array_keys($siteChanges['site']['documents'][$dimensionHash]['about']['changes']));
        self::assertSame(['contact'], array_keys($siteChanges['site-b']['documents'][$dimensionHash]));
        self::assertSame(
            ['/main/text', ''],
            array_keys($siteChanges['site-b']['documents'][$dimensionHash]['contact']['changes'])
        );
    }

    /**
     * A node a content collection only carries is no editorial change; the
     * core skips it and so does the port.
     *
     * @test
     */
    public function computeSiteChangesSkipsPlainContentCollections(): void
    {
        $collection = $this->createNode('/sites/example/herbst/main', ['language' => ['de']], true);
        $page = $this->createNode('/sites/example/herbst', ['language' => ['de']]);

        $service = $this->createService([$collection], [$page], static fn(NodeInterface $node): ?NodeInterface => null);

        self::assertSame([], $service->computeSiteChanges($this->createMock(Workspace::class)));
    }

    /**
     * "isNew" and "isMoved" refer to the base workspace, where publishing goes:
     * a document the base workspace knows under another path is moved, not new.
     *
     * @test
     */
    public function computeSiteChangesFlagsDocumentsAgainstTheBaseWorkspace(): void
    {
        $page = $this->createNode('/sites/example/herbst', ['language' => ['de']]);
        $baseNode = $this->createNode('/sites/example/sommer', ['language' => ['de']]);

        $service = $this->createService([$page], [$page], static fn(NodeInterface $node): ?NodeInterface => $baseNode);

        $siteChanges = $service->computeSiteChanges($this->createMock(Workspace::class));
        $dimensionHash = array_key_first($siteChanges['example']['documents']);
        $document = $siteChanges['example']['documents'][$dimensionHash]['herbst'];

        self::assertFalse($document['isNew']);
        self::assertTrue($document['isMoved']);
    }

    /**
     * The path of a document in the base workspace tells the subpages that
     * moved along with a moved page from those created below it, so the moved
     * page cannot be published without them.
     *
     * @test
     */
    public function aMovedPageIsPublishedOnlyWithTheSubpagesThatMovedAlong(): void
    {
        $dimensions = ['language' => ['de']];
        $page = $this->createChangedNode('page', '/sites/example/new/page', $dimensions);
        $subpage = $this->createChangedNode('subpage', '/sites/example/new/page/subpage', $dimensions);
        $created = $this->createChangedNode('created', '/sites/example/new/page/created', $dimensions);
        $basePaths = [
            'page' => '/sites/example/old/page',
            'subpage' => '/sites/example/old/page/subpage',
        ];

        $service = $this->createService(
            [$page, $subpage, $created],
            [$page, $subpage, $created],
            fn(NodeInterface $node): ?NodeInterface => isset($basePaths[$node->getIdentifier()])
                ? $this->createNode($basePaths[$node->getIdentifier()], $dimensions)
                : null
        );

        $siteChanges = $service->computeSiteChanges($this->createMock(Workspace::class));
        $documents = reset($siteChanges['example']['documents']);
        $dependencies = PublishingDependencyService::fromSiteChanges($siteChanges);
        $dimensionHash = (string)array_key_first($siteChanges['example']['documents']);

        self::assertSame('/sites/example/old/page', $documents['new/page']['basePath']);
        self::assertNull($documents['new/page/created']['basePath']);
        self::assertSame(
            ['subpage-' . $dimensionHash],
            array_column($dependencies->missingForPublish(['page@user']), 'id')
        );
    }

    /**
     * A reorder keeps the path, so the reordered page is neither new nor
     * moved, and a subpage moved inside it on its own is not required to
     * publish it.
     *
     * @test
     */
    public function aReorderedPageIsPublishedWithoutTheSubpagesChangedBelowIt(): void
    {
        $dimensions = ['language' => ['de']];
        $page = $this->createChangedNode('page', '/sites/example/page', $dimensions);
        $subpage = $this->createChangedNode('subpage', '/sites/example/page/other/subpage', $dimensions);
        $basePaths = [
            'page' => '/sites/example/page',
            'subpage' => '/sites/example/page/subpage',
        ];

        $service = $this->createService(
            [$page, $subpage],
            [$page, $subpage],
            fn(NodeInterface $node): ?NodeInterface => $this->createNode($basePaths[$node->getIdentifier()], $dimensions)
        );

        $siteChanges = $service->computeSiteChanges($this->createMock(Workspace::class));
        $documents = reset($siteChanges['example']['documents']);
        $dependencies = PublishingDependencyService::fromSiteChanges($siteChanges);

        self::assertFalse($documents['page']['isMoved']);
        self::assertFalse($documents['page']['changes']['']['isMoved']);
        self::assertSame('/sites/example/page', $documents['page']['basePath']);
        self::assertSame([], $dependencies->missingForPublish(['page@user']));
        self::assertSame([], $dependencies->requiredPageIds('page@user'));
    }

    /**
     * Chained workspaces: a page created in the base workspace is not live
     * yet, but publishing an edit of it adds no page - only the element the
     * base workspace does not know is new.
     *
     * @test
     */
    public function computeSiteChangesDoesNotCallAPageNewThatTheBaseWorkspaceAlreadyHas(): void
    {
        $page = $this->createNode('/sites/example/herbst', ['language' => ['de']]);
        $edited = $this->createNode('/sites/example/herbst/main/text', ['language' => ['de']]);
        $added = $this->createNode('/sites/example/herbst/main/teaser', ['language' => ['de']]);

        $service = $this->createService(
            [$page, $edited, $added],
            [$page, $page, $page],
            static fn(NodeInterface $node): ?NodeInterface => $node === $added ? null : $node
        );

        $siteChanges = $service->computeSiteChanges($this->createMock(Workspace::class));
        $dimensionHash = array_key_first($siteChanges['example']['documents']);
        $document = $siteChanges['example']['documents'][$dimensionHash]['herbst'];

        self::assertFalse($document['isNew']);
        self::assertFalse($document['changes']['/main/text']['isNew']);
        self::assertTrue($document['changes']['/main/teaser']['isNew']);
        self::assertFalse($document['changes']['/main/teaser']['isMoved']);
    }

    /**
     * The lookup is made per node, so it carries the node's dimensions: a new
     * translation is new although its other-language variant exists.
     *
     * @test
     */
    public function computeSiteChangesFlagsANewTranslationVariantAsNew(): void
    {
        $german = $this->createNode('/sites/example/herbst', ['language' => ['de']]);
        $english = $this->createNode('/sites/example/herbst', ['language' => ['en']]);

        $service = $this->createService(
            [$german, $english],
            [$german, $english],
            static fn(NodeInterface $node): ?NodeInterface => $node === $german ? $german : null
        );

        $flags = [];
        foreach ($service->computeSiteChanges($this->createMock(Workspace::class))['example']['documents'] as $documents) {
            $flags[] = $documents['herbst']['isNew'];
        }

        self::assertSame([false, true], $flags);
    }

    /**
     * Two sections share the label "FAQ": the path of an entry names the one
     * it sits in by its position among them. The single items collection of a
     * section and the main collection of the page add nothing.
     *
     * @test
     */
    public function buildAncestorsNamesASectionThatSharesItsLabelByItsPosition(): void
    {
        $page = $this->createTreeNode('page', 'Text Hero', 'Neos.Neos:Document');
        $main = $this->createTreeNode('main', 'Main', 'Neos.Neos:ContentCollection', $page);
        $firstFaq = $this->createTreeNode('faq1', 'FAQ', 'Neos.Neos:Content', $main);
        $secondFaq = $this->createTreeNode('faq2', 'FAQ', 'Neos.Neos:Content', $main);
        $items = $this->createTreeNode('items', 'Items', 'Neos.Neos:ContentCollection', $secondFaq);
        $entry = $this->createTreeNode('entry', 'Question', 'Neos.Neos:Content', $items);
        $this->setChildren($page, [$main]);
        $this->setChildren($main, [$firstFaq, $secondFaq]);
        $this->setChildren($secondFaq, [$items]);
        $this->setChildren($items, [$entry]);

        self::assertSame(
            [['label' => 'FAQ', 'isCollection' => false, 'sameLabelPosition' => 2, 'sameLabelCount' => 2]],
            $this->summarize($this->createAncestorService()->buildAncestors($entry))
        );
    }

    /**
     * A form keeps its fields and actions in two collections, so the path names
     * the collection an element sits in. An element directly in the page's
     * collection is top-level and has no path.
     *
     * @test
     */
    public function buildAncestorsNamesACollectionOnlyWhereItsParentHasSeveral(): void
    {
        $page = $this->createTreeNode('page', 'Contact', 'Neos.Neos:Document');
        $main = $this->createTreeNode('main', 'Main', 'Neos.Neos:ContentCollection', $page);
        $form = $this->createTreeNode('form', 'Form', 'Neos.Neos:Content', $main);
        $fields = $this->createTreeNode('fields', 'Fields', 'Neos.Neos:ContentCollection', $form);
        $actions = $this->createTreeNode('actions', 'Actions', 'Neos.Neos:ContentCollection', $form);
        $field = $this->createTreeNode('field', 'E-Mail', 'Neos.Neos:Content', $fields);
        $this->setChildren($page, [$main]);
        $this->setChildren($main, [$form]);
        $this->setChildren($form, [$fields, $actions]);
        $this->setChildren($fields, [$field]);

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
     * Changes in two sections share the sections' parent: its children's
     * labels are rendered once, not again for every change.
     *
     * @test
     */
    public function buildAncestorsRendersTheLabelsOfAParentsChildrenOnce(): void
    {
        $page = $this->createTreeNode('page', 'Home', 'Neos.Neos:Document');
        $main = $this->createTreeNode('main', 'Main', 'Neos.Neos:ContentCollection', $page);
        $first = $this->createTreeNode('section1', 'FAQ', 'Neos.Neos:Content', $main);
        $second = $this->createTreeNode('section2', 'Team', 'Neos.Neos:Content', $main);
        $firstEntry = $this->createTreeNode('entry1', 'Question', 'Neos.Neos:Content', $first);
        $secondEntry = $this->createTreeNode('entry2', 'Member', 'Neos.Neos:Content', $second);
        $this->setChildren($page, [$main]);
        $this->setChildren($main, [$first, $second]);
        $this->setChildren($first, [$firstEntry]);
        $this->setChildren($second, [$secondEntry]);

        $service = $this->createAncestorService();
        $service->buildAncestors($firstEntry);
        $service->buildAncestors($secondEntry);

        // Once for the path of the first entry, once among the siblings.
        self::assertSame(2, $this->labelReads['section1']);
    }

    /**
     * The site node is a changed document whose parent is the sites root,
     * which is no content, so it has no path.
     *
     * @test
     */
    public function buildAncestorsGivesTheSiteNodeNoPath(): void
    {
        $sitesRoot = $this->createTreeNode('sites', 'Neos.Neos:Sites (sites)', 'unstructured', $this->createTreeNode('root', '', 'unstructured'));
        $site = $this->createTreeNode('site', 'Homepage', 'Neos.Neos:Document', $sitesRoot);
        $this->setChildren($sitesRoot, [$site]);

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

    private function createAncestorService(): ReviewService
    {
        return new class (new PropertyLabelService()) extends ReviewService {
            public function __construct(PropertyLabelService $propertyLabelService)
            {
                $this->propertyLabelService = $propertyLabelService;
            }

            public function buildAncestors(NodeInterface $node): array
            {
                return parent::buildAncestors($node);
            }

            protected function buildNodeRef(NodeInterface $node): array
            {
                return ['identifier' => $node->getIdentifier(), 'label' => (string)$node->getLabel()];
            }
        };
    }

    /** @var array<string, NodeInterface[]> */
    private array $children = [];

    /** @var array<string, int> */
    private array $labelReads = [];

    private function createTreeNode(string $identifier, string $label, string $type, ?NodeInterface $parent = null): NodeInterface
    {
        $nodeType = $this->createMock(NodeType::class);
        $nodeType->method('isOfType')->willReturnCallback(
            static fn(string $superType): bool => $superType === $type
        );

        $node = $this->createMock(NodeInterface::class);
        $node->method('getIdentifier')->willReturn($identifier);
        $node->method('getContextPath')->willReturn('/' . $identifier . '@user-admin');
        $node->method('getLabel')->willReturnCallback(function () use ($identifier, $label): string {
            $this->labelReads[$identifier] = ($this->labelReads[$identifier] ?? 0) + 1;
            return $label;
        });
        $node->method('getNodeType')->willReturn($nodeType);
        $node->method('getParent')->willReturn($parent);
        $node->method('getChildNodes')->willReturnCallback(fn(): array => $this->children[$identifier] ?? []);
        return $node;
    }

    /**
     * @param NodeInterface[] $children
     */
    private function setChildren(NodeInterface $node, array $children): void
    {
        $this->children[$node->getIdentifier()] = $children;
    }

    /**
     * @param NodeInterface[] $unpublishedNodes
     * @param NodeInterface[] $documents the closest document per unpublished node, in the same order
     * @param callable $baseLookup answers the base workspace lookup for a node, as NodeChangeService::getOriginalNode() does
     */
    private function createService(array $unpublishedNodes, array $documents, callable $baseLookup, ?SiteRepository $siteRepository = null): ReviewService
    {
        $publishingService = $this->createMock(PublishingServiceInterface::class);
        $publishingService->method('getUnpublishedNodes')->willReturn($unpublishedNodes);

        $nodeChangeService = $this->createMock(NodeChangeService::class);
        $nodeChangeService->method('getOriginalNode')->willReturnCallback($baseLookup);

        if ($siteRepository === null) {
            $siteRepository = $this->createMock(SiteRepository::class);
            $siteRepository->method('findOneByNodeName')->willReturn(null);
        }

        $documentsByNode = new \SplObjectStorage();
        foreach ($unpublishedNodes as $index => $node) {
            $documentsByNode[$node] = $documents[$index] ?? null;
        }

        return new class ($publishingService, $nodeChangeService, $siteRepository, $documentsByNode) extends ReviewService {
            private \SplObjectStorage $documentsByNode;

            public function __construct(
                PublishingServiceInterface $publishingService,
                NodeChangeService $nodeChangeService,
                SiteRepository $siteRepository,
                \SplObjectStorage $documentsByNode
            ) {
                $this->publishingService = $publishingService;
                $this->nodeChangeService = $nodeChangeService;
                $this->siteRepository = $siteRepository;
                $this->documentsByNode = $documentsByNode;
            }

            protected function findClosestDocument(NodeInterface $node): ?NodeInterface
            {
                return $this->documentsByNode[$node] ?? null;
            }
        };
    }

    /**
     * A node with what PublishingDependencyService reads of it; its context
     * path is "<identifier>@user".
     *
     * @param array<string, array<int, string>> $dimensions
     */
    private function createChangedNode(string $identifier, string $path, array $dimensions): NodeInterface
    {
        $node = $this->createNode($path, $dimensions);
        $node->method('getIdentifier')->willReturn($identifier);
        $node->method('getContextPath')->willReturn($identifier . '@user');
        $node->method('getLabel')->willReturn(ucfirst($identifier));
        $node->method('isRemoved')->willReturn(false);
        return $node;
    }

    /**
     * @param array<string, array<int, string>> $dimensions
     */
    private function createNode(string $path, array $dimensions, bool $isPlainCollection = false): NodeInterface
    {
        $nodeType = $this->createMock(NodeType::class);
        $nodeType->method('isOfType')->willReturnCallback(
            static fn(string $superType): bool => $isPlainCollection && $superType === 'Neos.Neos:ContentCollection'
        );

        $node = $this->createMock(NodeInterface::class);
        $node->method('getNodeType')->willReturn($nodeType);
        $node->method('getPath')->willReturn($path);
        $node->method('getDimensions')->willReturn($dimensions);
        return $node;
    }
}
