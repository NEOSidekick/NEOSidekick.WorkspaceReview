<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Service;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;

/**
 * States where a node sits among its siblings ("2 of 5"). The content
 * repository stores no position of its own, only the order of the siblings.
 *
 * @Flow\Scope("singleton")
 */
class PositionService
{
    /**
     * @Flow\Inject
     * @var PropertyLabelService
     */
    protected $propertyLabelService;

    /**
     * @Flow\Inject
     * @var NodeAccessService
     */
    protected $nodeAccessService;

    /**
     * Describes a change of the node's place among its siblings. The answer is
     * already a PropertyChange of the SDL, so no mapping sits between this
     * service and the API. Returns null when the position did not change or
     * cannot be stated honestly.
     *
     * @param bool $isMoved whether the content repository recorded a move of the node
     * @return array<string, mixed>|null
     */
    public function renderPositionChange(Node $originalNode, Node $changedNode, bool $isMoved): ?array
    {
        $originalParent = $this->nodeAccessService->parent($originalNode);
        $changedParent = $this->nodeAccessService->parent($changedNode);
        if ($originalParent === null || $changedParent === null) {
            return null;
        }
        if (!$originalParent->aggregateId->equals($changedParent->aggregateId)) {
            // Ordinals of two different sibling lists are not comparable; the
            // path entry and the "moved" badge already tell that story.
            return null;
        }

        $nodeTypeFilter = $this->nodeAccessService->isDocument($changedNode)
            ? 'Neos.Neos:Document'
            : '!Neos.Neos:Document';
        $originalSiblings = $this->collectSiblingIdentifiers($originalParent, $nodeTypeFilter);
        $changedSiblings = $this->collectSiblingIdentifiers($changedParent, $nodeTypeFilter);
        // Siblings that exist on one side only - created or deleted in this
        // workspace - would shift the ordinal without anything having moved, so
        // both sides are ranked among the siblings they share.
        $sharedSiblings = array_intersect($originalSiblings, $changedSiblings);

        $originalPosition = $this->findSiblingPosition($originalSiblings, $sharedSiblings, $originalNode->aggregateId->value);
        $changedPosition = $this->findSiblingPosition($changedSiblings, $sharedSiblings, $changedNode->aggregateId->value);
        if ($originalPosition === null || $changedPosition === null) {
            return null;
        }

        $propertyLabel = $this->propertyLabelService->translate('system.position');
        if ($originalPosition['ordinal'] === $changedPosition['ordinal']) {
            if (!$isMoved) {
                return null;
            }
            // Moved and moved back, or moved relative to a sibling that was
            // created or deleted in this workspace: the place among the
            // elements that already existed stays the same.
            return [
                'kind' => 'NOTE',
                'label' => $propertyLabel,
                'message' => $this->propertyLabelService->translate('position.internalOnly'),
            ];
        }
        return [
            'kind' => 'VALUE',
            'label' => $propertyLabel,
            'original' => $this->propertyLabelService->translate('position.ordinalOfTotal', [$originalPosition['ordinal'], $originalPosition['total']]),
            'changed' => $this->propertyLabelService->translate('position.ordinalOfTotal', [$changedPosition['ordinal'], $changedPosition['total']]),
        ];
    }

    /**
     * Reads the identifiers of the parent's children in document order, limited
     * to the node's own kind: a page is ordered among pages, a content element
     * among the elements of its collection. The list is read without
     * visibility constraints, which shows hidden and removed nodes alike, so
     * the ordinals of the base and the user workspace stay comparable.
     *
     * @return string[]
     */
    protected function collectSiblingIdentifiers(Node $parent, string $nodeTypeFilter): array
    {
        return array_map(
            static fn(Node $sibling): string => $sibling->aggregateId->value,
            $this->nodeAccessService->children($parent, $nodeTypeFilter)
        );
    }

    /**
     * Ranks a node among the siblings both workspaces know about.
     *
     * @param string[] $identifiers sibling identifiers in document order
     * @param string[] $sharedIdentifiers identifiers present on both sides
     * @return array{ordinal: int, total: int}|null null if the node is not among the shared siblings
     */
    protected function findSiblingPosition(array $identifiers, array $sharedIdentifiers, string $identifier): ?array
    {
        $ordinal = null;
        $total = 0;
        foreach ($identifiers as $siblingIdentifier) {
            if (!in_array($siblingIdentifier, $sharedIdentifiers, true)) {
                continue;
            }
            $total++;
            if ($siblingIdentifier === $identifier) {
                $ordinal = $total;
            }
        }
        return $ordinal === null ? null : ['ordinal' => $ordinal, 'total' => $total];
    }
}
