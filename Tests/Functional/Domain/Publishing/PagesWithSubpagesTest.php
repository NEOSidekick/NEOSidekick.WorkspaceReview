<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Functional\Domain\Publishing;

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeMove\Command\MoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeMove\Dto\RelationDistributionStrategy;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Command\CreateRootNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Feature\WorkspaceCreation\Command\CreateRootWorkspace;
use Neos\ContentRepository\Core\Feature\WorkspaceCreation\Command\CreateWorkspace;
use Neos\ContentRepository\Core\Feature\WorkspacePublication\Command\PublishIndividualNodesFromWorkspace;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\NodePath;
use Neos\ContentRepository\Core\Service\ContentRepositoryMaintainerFactory;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateIds;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Neos\Domain\Service\WorkspacePublishingService;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;
use Neos\Neos\Domain\SubtreeTagging\NeosVisibilityConstraints;
use Neos\Neos\Domain\SubtreeTagging\SoftRemoval\SoftRemovalGarbageCollector;
use NEOSidekick\WorkspaceReview\Domain\Service\PublishingDependencyService;
use NEOSidekick\WorkspaceReview\Domain\Service\ReviewService;
use PHPUnit\Framework\Attributes\Test;

/**
 * A page with subpages that is moved or deleted in a user workspace, read and
 * published the way the review does it, against a real content repository.
 *
 * In Neos 8 every subpage of a moved or deleted page is a change of its own,
 * which the review has to keep together with the page. In Neos 9 the pending
 * changes hold only the moved or deleted page; its subpages follow it in the
 * content graph. These tests keep that true.
 *
 * Site tree in live: site/parent/child/grandchild and site/target.
 */
final class PagesWithSubpagesTest extends FunctionalTestCase
{
    protected static $testablePersistenceEnabled = true;

    private const SITE_NODE_NAME = 'workspace-review-testing';

    private ContentRepository $contentRepository;
    private WorkspaceName $userWorkspaceName;
    private DimensionSpacePoint $dimensionSpacePoint;
    private NodeAggregateId $siteId;
    private NodeAggregateId $parentId;
    private NodeAggregateId $childId;
    private NodeAggregateId $grandchildId;
    private NodeAggregateId $targetId;

    public function setUp(): void
    {
        parent::setUp();
        $contentRepositoryId = ContentRepositoryId::fromString('default');
        $registry = $this->objectManager->get(ContentRepositoryRegistry::class);
        $maintainer = $registry->buildService($contentRepositoryId, new ContentRepositoryMaintainerFactory());
        self::assertNull($maintainer->setUp());
        self::assertNull($maintainer->prune());
        $this->contentRepository = $registry->get($contentRepositoryId);
        $this->createSoftRemovalConflictTable();

        $rootGeneralizations = $this->contentRepository->getVariationGraph()->getRootGeneralizations();
        $this->dimensionSpacePoint = reset($rootGeneralizations) ?: DimensionSpacePoint::createWithoutDimensions();

        $this->contentRepository->handle(CreateRootWorkspace::create(WorkspaceName::forLive(), ContentStreamId::create()));
        $sitesId = NodeAggregateId::create();
        $this->contentRepository->handle(CreateRootNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            $sitesId,
            NodeTypeName::fromString('Neos.Neos:Sites')
        ));
        $this->siteId = $this->createDocument($sitesId, self::SITE_NODE_NAME, 'NEOSidekick.WorkspaceReview.Testing:Site');
        $this->parentId = $this->createDocument($this->siteId, 'parent');
        $this->childId = $this->createDocument($this->parentId, 'child');
        $this->grandchildId = $this->createDocument($this->childId, 'grandchild');
        $this->targetId = $this->createDocument($this->siteId, 'target');

        $this->userWorkspaceName = WorkspaceName::fromString('user-review-testing');
        $this->contentRepository->handle(CreateWorkspace::create(
            $this->userWorkspaceName,
            WorkspaceName::forLive(),
            ContentStreamId::create()
        ));
    }

    #[Test]
    public function aMovedPageIsTheOnlyChangeOfTheMoveAndItsSubpagesArePublishedWithIt(): void
    {
        $this->contentRepository->handle(MoveNodeAggregate::create(
            $this->userWorkspaceName,
            $this->dimensionSpacePoint,
            $this->parentId,
            RelationDistributionStrategy::STRATEGY_GATHER_ALL,
            $this->targetId
        ));

        $changes = $this->listedChanges();
        self::assertNotEmpty($changes);
        foreach ($changes as $change) {
            self::assertSame($this->parentId->value, $change['aggregateId'], 'Only the moved page is a change of the move.');
            self::assertSame($this->parentId->value, $change['documentId']);
            self::assertTrue($change['isMoved']);
        }
        self::assertSame(count($changes), $this->countChangesInScopeOf($this->parentId), 'A review narrowed to the moved page shows the whole move.');

        $this->publishLikeTheReview($this->changesOfPage($this->parentId));

        self::assertSame(0, $this->countPendingChanges());
        self::assertSame(0, $this->countChangesInScopeOf($this->parentId));
        self::assertSame($this->grandchildId->value, $this->findLiveNode('target/parent/child/grandchild')?->aggregateId->value);
        self::assertSame($this->childId->value, $this->findLiveNode('target/parent/child')?->aggregateId->value);
        self::assertNull($this->findLiveNode('parent'));
    }

    #[Test]
    public function aDeletedPageIsTheOnlyChangeOfTheDeletionAndItsSubpagesAreRemovedWithIt(): void
    {
        // The Neos UI removes softly, by tagging the subtree.
        $this->contentRepository->handle(TagSubtree::create(
            $this->userWorkspaceName,
            $this->parentId,
            $this->dimensionSpacePoint,
            NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS,
            NeosSubtreeTag::removed()
        ));

        $changes = $this->listedChanges();
        self::assertNotEmpty($changes);
        foreach ($changes as $change) {
            self::assertSame($this->parentId->value, $change['aggregateId'], 'Only the deleted page is a change of the deletion.');
            self::assertSame($this->parentId->value, $change['documentId']);
        }
        self::assertSame(count($changes), $this->countChangesInScopeOf($this->parentId), 'A review narrowed to the deleted page shows the whole deletion.');

        $this->publishLikeTheReview($this->changesOfPage($this->parentId));

        self::assertSame(0, $this->countPendingChanges());
        self::assertSame(0, $this->countChangesInScopeOf($this->parentId));
        self::assertNull($this->findLiveNode('parent'));
        self::assertNull($this->findLiveNode('parent/child'));
        self::assertNull($this->findLiveNode('parent/child/grandchild'));
        self::assertNotNull($this->findLiveNode('target'));
    }

    /**
     * An edit on a subpage is a change of its own in Neos 9: it is not part
     * of the move, so the moved page can be published without it, and the
     * subpage is at the new place in live all the same.
     */
    #[Test]
    public function anEditedSubpageOfAMovedPageStaysAChangeOfItsOwn(): void
    {
        $this->contentRepository->handle(SetNodeProperties::create(
            $this->userWorkspaceName,
            $this->childId,
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint),
            PropertyValuesToWrite::fromArray(['title' => 'Edited child'])
        ));
        $this->contentRepository->handle(MoveNodeAggregate::create(
            $this->userWorkspaceName,
            $this->dimensionSpacePoint,
            $this->parentId,
            RelationDistributionStrategy::STRATEGY_GATHER_ALL,
            $this->targetId
        ));

        $editOfChild = $this->changesOfPage($this->childId);
        self::assertCount(1, $editOfChild);
        self::assertFalse($this->listedChanges()[$editOfChild[0]]['isMoved']);

        $this->publishLikeTheReview($this->changesOfPage($this->parentId));

        self::assertSame($editOfChild, array_keys($this->listedChanges()));
        self::assertSame($this->grandchildId->value, $this->findLiveNode('target/parent/child/grandchild')?->aggregateId->value);
    }

    /**
     * The garbage collector the review runs after publishing reads this
     * table, which Neos creates by a Doctrine migration that the testable
     * persistence does not run; the definition is that of the migration
     * Version20250224180749 of Neos.Neos.
     */
    private function createSoftRemovalConflictTable(): void
    {
        $this->objectManager->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            'CREATE TABLE IF NOT EXISTS neos_neos_impending_hard_removal_conflict (content_repository_id VARCHAR(16) NOT NULL, '
            . 'workspace_name VARCHAR(255) NOT NULL, node_aggregate_id VARCHAR(64) NOT NULL, dimension_space_points JSON NOT NULL, '
            . 'PRIMARY KEY(content_repository_id, workspace_name, node_aggregate_id))'
        );
    }

    private function createDocument(NodeAggregateId $parentId, string $name, string $nodeTypeName = 'NEOSidekick.WorkspaceReview.Testing:Page'): NodeAggregateId
    {
        $id = NodeAggregateId::create();
        $this->contentRepository->handle(CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            $id,
            NodeTypeName::fromString($nodeTypeName),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint),
            $parentId,
            initialPropertyValues: PropertyValuesToWrite::fromArray(['title' => $name, 'uriPathSegment' => $name])
        )->withNodeName(NodeName::fromString($name)));
        return $id;
    }

    private function userWorkspace(): Workspace
    {
        $workspace = $this->contentRepository->findWorkspaceByName($this->userWorkspaceName);
        self::assertNotNull($workspace);
        return $workspace;
    }

    /**
     * The changes the review lists, by their node address, in every
     * dimension space point.
     *
     * @return array<string, array{aggregateId: string, documentId: string, isMoved: bool}>
     */
    private function listedChanges(): array
    {
        $siteChanges = $this->objectManager->get(ReviewService::class)
            ->computeSiteChanges($this->contentRepository, $this->userWorkspace(), WorkspaceName::forLive());
        $changes = [];
        foreach ($siteChanges as $site) {
            foreach ($site['documents'] as $documents) {
                foreach ($documents as $document) {
                    foreach ($document['changes'] as $change) {
                        /** @var Node $node */
                        $node = $change['node'];
                        $changes[NodeAddress::fromNode($node)->toJson()] = [
                            'aggregateId' => $node->aggregateId->value,
                            'documentId' => $document['documentNode']->aggregateId->value,
                            'isMoved' => $change['isMoved'],
                        ];
                    }
                }
            }
        }
        return $changes;
    }

    /**
     * @return string[] the node addresses of the changes listed on a page
     */
    private function changesOfPage(NodeAggregateId $documentId): array
    {
        return array_keys(array_filter(
            $this->listedChanges(),
            static fn(array $change): bool => $change['documentId'] === $documentId->value
        ));
    }

    /**
     * What a review narrowed to one document counts in "x of y" and in
     * "remainingInScope": the distinct changes of the pages of that node
     * aggregate in every dimension space point, see matchesDocument() and
     * countChangedNodes() in the client.
     */
    private function countChangesInScopeOf(NodeAggregateId $documentId): int
    {
        return count($this->changesOfPage($documentId));
    }

    /**
     * Checks the selection as publishOrDiscardNodesAction() does, then
     * publishes it with the same command.
     *
     * @param string[] $nodeAddresses
     */
    private function publishLikeTheReview(array $nodeAddresses): void
    {
        $aggregateIds = [];
        foreach ($nodeAddresses as $nodeAddress) {
            $aggregateId = NodeAddress::fromJsonString($nodeAddress)->aggregateId;
            $aggregateIds[$aggregateId->value] = $aggregateId;
        }
        $dependencies = $this->objectManager->get(PublishingDependencyService::class)
            ->forWorkspace($this->contentRepository, $this->userWorkspace());
        self::assertSame([], $dependencies->missingForPublish($dependencies->changesOfAggregates(array_keys($aggregateIds))));

        $this->contentRepository->handle(PublishIndividualNodesFromWorkspace::create(
            $this->userWorkspaceName,
            NodeAggregateIds::fromArray(array_values($aggregateIds))
        ));
        $this->objectManager->get(SoftRemovalGarbageCollector::class)->run($this->contentRepository->id);
    }

    private function countPendingChanges(): int
    {
        return $this->objectManager->get(WorkspacePublishingService::class)
            ->countPendingWorkspaceChanges($this->contentRepository->id, $this->userWorkspaceName);
    }

    private function findLiveNode(string $pathBelowSite): ?Node
    {
        return $this->contentRepository->getContentGraph(WorkspaceName::forLive())
            ->getSubgraph($this->dimensionSpacePoint, NeosVisibilityConstraints::excludeRemoved())
            ->findNodeByPath(NodePath::fromString($pathBelowSite), $this->siteId);
    }
}
