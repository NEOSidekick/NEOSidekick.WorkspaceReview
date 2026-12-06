<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Service;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Dimension\ContentDimensionId;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindAncestorNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindClosestNodeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\NodeLabel\NodeLabelGeneratorInterface;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;

/**
 * The content repository reads the review shares: every node is read without
 * visibility constraints, because the review has to show hidden and removed
 * nodes alike, and in the workspace and dimension space point it came from.
 *
 * @Flow\Scope("singleton")
 */
class NodeAccessService
{
    /**
     * @Flow\Inject
     * @var ContentRepositoryRegistry
     */
    protected $contentRepositoryRegistry;

    /**
     * @Flow\Inject
     * @var NodeLabelGeneratorInterface
     */
    protected $nodeLabelGenerator;

    /**
     * @Flow\Inject
     * @var PropertyLabelService
     */
    protected $propertyLabelService;

    public function contentRepository(ContentRepositoryId $contentRepositoryId): ContentRepository
    {
        return $this->contentRepositoryRegistry->get($contentRepositoryId);
    }

    public function subgraphOf(Node $node): ContentSubgraphInterface
    {
        return $this->contentRepositoryRegistry->subgraphForNode($node);
    }

    /**
     * The subgraph of another workspace in the node's own dimension space point.
     */
    public function subgraphIn(Node $node, WorkspaceName $workspaceName): ContentSubgraphInterface
    {
        return $this->contentRepository($node->contentRepositoryId)
            ->getContentGraph($workspaceName)
            ->getSubgraph($node->dimensionSpacePoint, VisibilityConstraints::createEmpty());
    }

    /**
     * The same node in another workspace, such as the published version of a
     * changed node in the base workspace, or null if it does not exist there.
     */
    public function findInWorkspace(Node $node, WorkspaceName $workspaceName): ?Node
    {
        return $this->subgraphIn($node, $workspaceName)->findNodeById($node->aggregateId);
    }

    public function nodeType(Node $node): ?NodeType
    {
        return $this->contentRepository($node->contentRepositoryId)
            ->getNodeTypeManager()
            ->getNodeType($node->nodeTypeName);
    }

    public function isOfType(Node $node, string $nodeTypeName): bool
    {
        return $this->nodeType($node)?->isOfType($nodeTypeName) ?? false;
    }

    public function isDocument(Node $node): bool
    {
        return $this->isOfType($node, NodeTypeNameFactory::NAME_DOCUMENT);
    }

    public function label(Node $node): string
    {
        return $this->propertyLabelService->cleanLabel($this->nodeLabelGenerator->getLabel($node));
    }

    /**
     * Hidden by its own "disabled" tag, not by one inherited from an ancestor.
     */
    public function isHidden(Node $node): bool
    {
        return $node->tags->withoutInherited()->contain(NeosSubtreeTag::disabled());
    }

    /**
     * Soft removed, by its own tag or as part of a removed subtree.
     */
    public function isRemoved(Node $node): bool
    {
        return $node->tags->contain(NeosSubtreeTag::removed());
    }

    public function parent(Node $node): ?Node
    {
        return $this->subgraphOf($node)->findParentNode($node->aggregateId);
    }

    public function closestDocument(Node $node): ?Node
    {
        return $this->subgraphOf($node)->findClosestNode(
            $node->aggregateId,
            FindClosestNodeFilter::create(nodeTypes: NodeTypeNameFactory::NAME_DOCUMENT)
        );
    }

    /**
     * @return Node[] the children of the node in their order, limited by a node type filter such as "!Neos.Neos:Document"
     */
    public function children(Node $parent, ?string $nodeTypeFilter = null): array
    {
        return iterator_to_array($this->subgraphOf($parent)->findChildNodes(
            $parent->aggregateId,
            FindChildNodesFilter::create(nodeTypes: $nodeTypeFilter)
        ), false);
    }

    /**
     * The ancestors of the node, the closest first, without the node itself.
     *
     * @return Node[]
     */
    public function ancestors(Node $node): array
    {
        return iterator_to_array($this->subgraphOf($node)->findAncestorNodes(
            $node->aggregateId,
            FindAncestorNodesFilter::create()
        ), false);
    }

    /**
     * An absolute path in the shape of the review's page tree, such as
     * "/sites/site/blog/post/main/text". Nodes without a name - in Neos 9
     * most content nodes - contribute their aggregate id, as in the core
     * workspace module.
     */
    public function nodePath(Node $node): string
    {
        $segments = [];
        foreach (array_merge([$node], $this->ancestors($node)) as $current) {
            if ($current->classification->isRoot()) {
                $segments[] = 'sites';
                break;
            }
            $segments[] = $current->name?->value ?? $current->aggregateId->value;
        }
        return '/' . implode('/', array_reverse($segments));
    }

    /**
     * Names the dimension space point a node lives in by the translated
     * labels of its dimension values. Null without configured dimensions.
     */
    public function dimensionLabel(Node $node): ?string
    {
        $dimensionSource = $this->contentRepository($node->contentRepositoryId)->getContentDimensionSource();
        $labels = [];
        foreach ($node->dimensionSpacePoint->coordinates as $dimensionId => $coordinate) {
            $value = $dimensionSource->getDimension(new ContentDimensionId($dimensionId))?->getValue($coordinate);
            $label = $value === null ? $coordinate : (string)($value->configuration['label'] ?? $coordinate);
            $labels[] = $this->propertyLabelService->translateShorthand($label);
        }
        $label = implode(', ', array_filter($labels, static fn(string $entry): bool => $entry !== ''));
        return $label === '' ? null : $label;
    }
}
