<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Service;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Doctrine\ORM\EntityNotFoundException;
use Doctrine\Persistence\Proxy as DoctrineProxy;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\ResourceManagement\ResourceManager;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Media\Domain\Model\ImageInterface;
use Neos\Media\Domain\Model\ThumbnailConfiguration;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Media\Domain\Service\AssetService;
use NEOSidekick\WorkspaceReview\Domain\Diff\RichTextDiffer;
use NEOSidekick\WorkspaceReview\Domain\Diff\WordDiffer;

/**
 * Turns one changed node into the review card the client renders: the node's
 * own status plus one entry per effect publishing it would have.
 *
 * This is the type-aware replacement for the core controller's
 * renderContentChanges(). Entries are produced in the shape of the GraphQL
 * SDL, so no mapping layer sits between this service and the API.
 *
 * @Flow\Scope("singleton")
 */
class NodeChangeService
{
    /**
     * The card's media previews are shown side by side, so a bounding box is
     * enough; the full asset stays one click away behind "uri".
     */
    protected const THUMBNAIL_BOX = 400;

    /**
     * @Flow\Inject
     * @var PropertyLabelService
     */
    protected $propertyLabelService;

    /**
     * @Flow\Inject
     * @var PositionService
     */
    protected $positionService;

    /**
     * @Flow\Inject
     * @var NodeAccessService
     */
    protected $nodeAccessService;

    /**
     * @Flow\Inject
     * @var WordDiffer
     */
    protected $wordDiffer;

    /**
     * @Flow\Inject
     * @var RichTextDiffer
     */
    protected $richTextDiffer;

    /**
     * Resolves the "asset://<uuid>" targets of rich-text links to asset names.
     *
     * @Flow\Inject
     * @var AssetRepository
     */
    protected $assetRepository;

    /**
     * @Flow\Inject
     * @var AssetService
     */
    protected $assetService;

    /**
     * @Flow\Inject
     * @var ResourceManager
     */
    protected $resourceManager;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * Builds the whole change entry of one node.
     *
     * @param bool $recordedMove whether the content repository recorded a move of the node in the workspace
     * @param bool $publishable false inside a new page, where the core cannot publish a single node
     * @return array<string, mixed> a NodeChange as the SDL describes it
     */
    public function buildChange(Node $node, WorkspaceName $baseWorkspaceName, bool $isNew, bool $isMoved, bool $recordedMove, bool $publishable): array
    {
        $originalNode = $this->nodeAccessService->findInWorkspace($node, $baseWorkspaceName);
        $properties = $this->renderContentChanges($node, $originalNode, $recordedMove);
        $isRemoved = $this->nodeAccessService->isRemoved($node);
        // A reorder keeps the parent, but is still a move in the rendered page.
        $isReordered = ($properties['_index']['kind'] ?? null) === 'VALUE';
        $lastModified = $node->timestamps->lastModified ?? $node->timestamps->created;

        return [
            'id' => $node->aggregateId->value . '-' . $node->dimensionSpacePoint->hash,
            'identifier' => $node->aggregateId->value,
            'nodeAddress' => NodeAddress::fromNode($node)->toJson(),
            'dimensions' => $node->dimensionSpacePoint->hash,
            'nodePath' => $this->nodeAccessService->nodePath($node),
            'label' => $this->nodeAccessService->label($node),
            'typeLabel' => $this->renderNodeTypeLabel($this->nodeAccessService->nodeType($node), $node->nodeTypeName->value),
            'isNew' => $isNew,
            'isMoved' => $isMoved || (!$isNew && !$isRemoved && $isReordered),
            'isHidden' => $this->nodeAccessService->isHidden($node),
            'isRemoved' => $isRemoved,
            'lastModified' => $lastModified->getTimestamp(),
            'publishable' => $publishable,
            'properties' => array_values($properties),
        ];
    }

    /**
     * A review answers what publishing changes, and publishing goes to the
     * base workspace. So a node is new when the base workspace does not know
     * it in the node's own dimension space point, and moved when it has
     * another parent there.
     *
     * @return array{isNew: bool, isMoved: bool}
     */
    public function flagsAgainstBaseWorkspace(Node $node, WorkspaceName $baseWorkspaceName): array
    {
        $originalNode = $this->nodeAccessService->findInWorkspace($node, $baseWorkspaceName);
        return [
            'isNew' => $originalNode === null,
            'isMoved' => $originalNode !== null && $this->hasOtherParent($originalNode, $node),
        ];
    }

    protected function hasOtherParent(Node $originalNode, Node $changedNode): bool
    {
        $originalParent = $this->nodeAccessService->parent($originalNode);
        $changedParent = $this->nodeAccessService->parent($changedNode);
        if ($originalParent === null || $changedParent === null) {
            return $originalParent !== $changedParent;
        }
        return !$originalParent->aggregateId->equals($changedParent->aggregateId);
    }

    protected function renderNodeTypeLabel(?NodeType $nodeType, string $nodeTypeName): string
    {
        $label = $nodeType === null ? '' : $nodeType->getLabel();
        return $label === '' ? $nodeTypeName : $this->propertyLabelService->translateShorthand($label);
    }

    /**
     * Type-aware replacement for the core property diff rendering. Keys name
     * the property an entry belongs to and are only used to keep the entries
     * of one property together and in order.
     *
     * @return array<string, array<string, mixed>>
     */
    public function renderContentChanges(Node $changedNode, ?Node $originalNode, bool $recordedMove = false): array
    {
        $contentChanges = [];
        $nodeType = $this->nodeAccessService->nodeType($changedNode);
        $changeNodePropertiesDefaults = $nodeType?->getDefaultValuesForProperties() ?? [];
        $isRemoved = $this->nodeAccessService->isRemoved($changedNode);
        $hasScalarDifference = false;

        $propertyNames = $this->serializedPropertyNames($changedNode);
        if ($originalNode !== null) {
            // A property that was removed from the node exists on the published
            // version only, and its removal is a change like any other.
            $propertyNames = array_values(array_unique(array_merge($propertyNames, $this->serializedPropertyNames($originalNode))));
        }

        foreach ($propertyNames as $propertyName) {
            $changedPropertyValue = $this->readProperty($changedNode, $propertyName);
            $isDefaultValue = isset($changeNodePropertiesDefaults[$propertyName])
                && $changedPropertyValue === $changeNodePropertiesDefaults[$propertyName];
            if ($originalNode === null && (empty($changedPropertyValue) || $isDefaultValue)) {
                // A new node carries no review information in properties that
                // are empty or still hold their NodeType default.
                continue;
            }
            if ($isRemoved && $isDefaultValue) {
                // A deleted node is compared against nothing, so listing every
                // untouched default would bury what was actually deleted.
                continue;
            }
            $isStoredEqually = $originalNode !== null
                && $this->serializedValue($changedNode, $propertyName) === $this->serializedValue($originalNode, $propertyName);
            if ($isStoredEqually && !$isRemoved) {
                // On an existing node a property that still holds its default
                // may well be a real change back from a non-default value, so
                // equality with the published value is the only valid skip.
                continue;
            }
            if (!$isStoredEqually) {
                $hasScalarDifference = true;
            }
            $originalPropertyValue = $originalNode === null ? null : $this->readProperty($originalNode, $propertyName);
            foreach ($this->renderPropertyChange($propertyName, $originalPropertyValue, $changedPropertyValue, $changedNode) as $index => $entry) {
                $this->addEntry($contentChanges, $propertyName, $index, $entry);
            }
        }

        foreach ($this->renderReferenceChanges($changedNode, $originalNode, $isRemoved, $hasScalarDifference) as $referenceName => $entry) {
            $contentChanges[$referenceName] = $entry;
        }

        if ($originalNode !== null && $this->nodeAccessService->isHidden($originalNode) !== $this->nodeAccessService->isHidden($changedNode)) {
            $isHidden = $this->nodeAccessService->isHidden($changedNode);
            $contentChanges['_hidden'] = $this->entry('VISIBILITY', '_hidden', $this->translate('visibility.label'), [
                'hidden' => $isHidden,
                'message' => $this->translate($isHidden ? 'visibility.hidden' : 'visibility.shown'),
            ]);
        }

        $isMoved = false;
        if ($originalNode !== null) {
            $isMoved = $this->hasOtherParent($originalNode, $changedNode);
            $contentChanges += $this->renderStructureChanges($originalNode, $changedNode, $isMoved, $recordedMove);
        }

        // Guarantee an explanation: a node that is neither removed, new nor
        // moved but has no renderable property change would otherwise appear
        // in the list without any stated reason. Without a stored difference
        // the node was edited and reverted, which is worth saying out loud.
        $isNew = $originalNode === null;
        if ($contentChanges === [] && !$isRemoved && !$isNew && !$isMoved) {
            $contentChanges['_note'] = $this->entry('NOTE', '_note', '', [
                'message' => $this->translate($hasScalarDifference ? 'change.noVisibleChanges' : 'change.identicalToOriginal'),
            ]);
        }

        return $contentChanges;
    }

    /**
     * @param array<string, array<string, mixed>> $contentChanges
     * @param array<string, mixed> $entry
     */
    protected function addEntry(array &$contentChanges, string $propertyName, int $index, array $entry): void
    {
        // One property can yield several entries (a text diff plus the
        // rich-text findings), so each of them needs its own key.
        $suffix = $entry['kind'] === 'NOTE' ? '#note' : ($index === 0 ? '' : '#rt' . $index);
        if ($index > 0) {
            // All entries describe the same field; repeating its name
            // would read as several changed fields instead of one.
            $entry['label'] = '';
        }
        $contentChanges[$propertyName . $suffix] = $entry;
    }

    /**
     * @return string[]
     */
    protected function serializedPropertyNames(Node $node): array
    {
        return array_map('strval', array_keys(iterator_to_array($node->properties->serialized())));
    }

    /**
     * The stored form of a property value, which compares by content even
     * where the deserialized values are objects rebuilt per request.
     */
    protected function serializedValue(Node $node, string $propertyName): ?string
    {
        $value = $node->properties->serialized()->getProperty($propertyName);
        return $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR);
    }

    /**
     * A property whose stored value cannot be deserialized any more, such as
     * a deleted asset, is shown with the error instead of failing the review.
     */
    protected function readProperty(Node $node, string $propertyName): mixed
    {
        try {
            return $node->getProperty($propertyName);
        } catch (\Throwable $exception) {
            return $exception->getMessage();
        }
    }

    /**
     * Retrieves the given node's corresponding node in the base workspace,
     * that is the one that would be overwritten by publishing.
     */
    public function getOriginalNode(Node $modifiedNode, WorkspaceName $baseWorkspaceName): ?Node
    {
        return $this->nodeAccessService->findInWorkspace($modifiedNode, $baseWorkspaceName);
    }

    /**
     * Every entry carries the full field set of the SDL type, because the
     * GraphQL default field resolver reads array keys and a missing key on a
     * non-null field would fail the whole query.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    protected function entry(string $kind, string $property, string $label, array $values = []): array
    {
        return array_merge([
            'kind' => $kind,
            'property' => $property,
            'label' => $label,
            'detail' => null,
            'diffHtml' => null,
            'diffHtmlFull' => null,
            'changedText' => null,
            'original' => null,
            'changed' => null,
            'originalMedia' => null,
            'changedMedia' => null,
            'hidden' => null,
            'message' => null,
            'help' => null,
        ], $values);
    }

    /**
     * References are stored apart from the properties in Neos 9. Each
     * reference of the node type is compared by the ids of its targets, in
     * their order, and rendered with the targets' labels.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function renderReferenceChanges(Node $changedNode, ?Node $originalNode, bool $isRemoved, bool &$hasScalarDifference): array
    {
        $nodeType = $this->nodeAccessService->nodeType($changedNode);
        if ($nodeType === null) {
            return [];
        }
        $changes = [];
        foreach (array_keys($nodeType->getReferences()) as $referenceName) {
            $referenceName = (string)$referenceName;
            $changedTargets = $this->referenceTargets($changedNode, $referenceName);
            $originalTargets = $originalNode === null ? [] : $this->referenceTargets($originalNode, $referenceName);
            $changedIds = array_map(static fn(Node $target): string => $target->aggregateId->value, $changedTargets);
            $originalIds = array_map(static fn(Node $target): string => $target->aggregateId->value, $originalTargets);
            if ($originalNode === null && $changedIds === []) {
                continue;
            }
            if ($changedIds === $originalIds && !($isRemoved && $changedIds !== [])) {
                continue;
            }
            if ($changedIds !== $originalIds) {
                $hasScalarDifference = true;
            }
            $originalLabel = $this->renderReferenceLabel($originalTargets, false);
            $changedLabel = $isRemoved ? $this->translate('value.empty') : $this->renderReferenceLabel($changedTargets, false);
            if ($originalLabel === $changedLabel) {
                // Other nodes of the same name: the paths tell them apart,
                // so the entry never claims "Contact -> Contact".
                $originalLabel = $this->renderReferenceLabel($originalTargets, true);
                $changedLabel = $this->renderReferenceLabel($changedTargets, true);
            }
            $changes[$referenceName] = $this->entry('VALUE', $referenceName, $this->propertyLabelService->getPropertyLabel($referenceName, $nodeType), [
                'original' => $originalLabel,
                'changed' => $changedLabel,
            ]);
        }
        return $changes;
    }

    /**
     * @return Node[]
     */
    protected function referenceTargets(Node $node, string $referenceName): array
    {
        $targets = [];
        $references = $this->nodeAccessService->subgraphOf($node)->findReferences(
            $node->aggregateId,
            FindReferencesFilter::create(referenceName: $referenceName)
        );
        foreach ($references as $reference) {
            $targets[] = $reference->node;
        }
        return $targets;
    }

    /**
     * @param Node[] $targets
     */
    protected function renderReferenceLabel(array $targets, bool $withPath): string
    {
        if ($targets === []) {
            return $this->translate('value.empty');
        }
        $labels = [];
        foreach ($targets as $target) {
            $label = $this->nodeAccessService->label($target);
            $labels[] = $withPath ? sprintf('%s (%s)', $label, $this->nodeAccessService->nodePath($target)) : $label;
        }
        return implode(', ', $labels);
    }

    /**
     * Compares what Neos 9 keeps outside the properties: the node type, the
     * parent and the place among the siblings.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function renderStructureChanges(Node $originalNode, Node $changedNode, bool $isMoved, bool $recordedMove): array
    {
        $changes = [];
        if (!$originalNode->nodeTypeName->equals($changedNode->nodeTypeName)) {
            $changes['_nodeType'] = $this->entry('VALUE', '_nodeType', $this->translate('system.nodeType'), [
                'original' => $this->renderNodeTypeLabel($this->nodeAccessService->nodeType($originalNode), $originalNode->nodeTypeName->value),
                'changed' => $this->renderNodeTypeLabel($this->nodeAccessService->nodeType($changedNode), $changedNode->nodeTypeName->value),
            ]);
        }
        if ($isMoved) {
            $changes['_path'] = $this->entry('VALUE', '_path', $this->translate('system.path'), [
                'original' => $this->nodeAccessService->nodePath($originalNode),
                'changed' => $this->nodeAccessService->nodePath($changedNode),
            ]);
            return $changes;
        }
        if (!$recordedMove) {
            // Moving a node renumbers its siblings, which the content
            // repository does not count as a move of theirs.
            return $changes;
        }
        $positionChange = $this->positionService->renderPositionChange($originalNode, $changedNode);
        if ($positionChange !== null) {
            // The service answers in SDL vocabulary; only the defaults
            // of an entry are filled in here.
            $changes['_index'] = $this->entry($positionChange['kind'], '_index', $positionChange['label'], $positionChange);
        }
        return $changes;
    }

    /**
     * @param mixed $value
     */
    protected function renderDateTime($value): ?string
    {
        return $value instanceof \DateTimeInterface ? $value->format(\DateTimeInterface::ATOM) : null;
    }

    /**
     * Classifies a single property change and renders it human-readable.
     *
     * Returns a list of change entries, because one rich-text property can
     * carry several independent stories (a text edit plus a changed link).
     * An empty list means the difference is not a real editorial change.
     *
     * @param mixed $originalValue
     * @param mixed $changedValue
     * @return array<int, array<string, mixed>>
     */
    protected function renderPropertyChange(string $propertyName, $originalValue, $changedValue, Node $changedNode): array
    {
        $nodeType = $this->nodeAccessService->nodeType($changedNode);
        $propertyLabel = $this->propertyLabelService->getPropertyLabel($propertyName, $nodeType);
        $isRemoved = $this->nodeAccessService->isRemoved($changedNode);
        if (
            $this->isAssetList($originalValue) && $this->isAssetList($changedValue)
            && (!empty($originalValue) || !empty($changedValue))
        ) {
            $originalAssets = $originalValue ?? [];
            $changedAssets = $isRemoved ? [] : ($changedValue ?? []);
            if ($this->assetIdentifiers($originalAssets) === $this->assetIdentifiers($changedAssets)) {
                return [];
            }
            $originalLabel = $this->renderAssetListLabel($originalAssets);
            $changedLabel = $this->renderAssetListLabel($changedAssets);
            // Equally named files must still expose replacements and reordering.
            if ($originalLabel === $changedLabel) {
                $originalLabel = $this->renderAssetListLabel($originalAssets, true);
                $changedLabel = $this->renderAssetListLabel($changedAssets, true);
            }
            return [$this->entry('VALUE', $propertyName, $propertyLabel, [
                'original' => $originalLabel,
                'changed' => $changedLabel,
            ])];
        }

        if (
            ($originalValue instanceof ImageInterface || $originalValue === null)
            && ($changedValue instanceof ImageInterface || $changedValue === null)
            && ($originalValue !== null || $changedValue !== null)
        ) {
            return [$this->entry('IMAGE', $propertyName, $propertyLabel, [
                'originalMedia' => $this->renderMedia($this->loadAsset($originalValue)),
                'changedMedia' => $isRemoved ? null : $this->renderMedia($this->loadAsset($changedValue)),
            ])];
        }

        if ($originalValue instanceof AssetInterface || $changedValue instanceof AssetInterface) {
            return [$this->entry('ASSET', $propertyName, $propertyLabel, [
                'originalMedia' => $this->renderMedia($this->loadAsset($originalValue)),
                'changedMedia' => $isRemoved ? null : $this->renderMedia($this->loadAsset($changedValue)),
            ])];
        }

        if ($originalValue instanceof \DateTimeInterface || $changedValue instanceof \DateTimeInterface) {
            $bothDates = $originalValue instanceof \DateTimeInterface && $changedValue instanceof \DateTimeInterface;
            if ($bothDates && $originalValue->getTimestamp() === $changedValue->getTimestamp() && !$isRemoved) {
                // Two instances of the same moment: the stored value is
                // unchanged, only the object identity differs.
                return [];
            }
            return [$this->entry('DATETIME', $propertyName, $propertyLabel, [
                'original' => $this->renderDateTime($originalValue),
                'changed' => $isRemoved ? null : $this->renderDateTime($changedValue),
            ])];
        }

        // Values with a select/toggle editor, booleans, arrays (references,
        // multi-selects) and remaining objects render as before/after labels.
        $editorValues = $this->propertyLabelService->getEditorValues($propertyName, $nodeType);
        $isTextual = (is_string($originalValue) || $originalValue === null) && (is_string($changedValue) || $changedValue === null);
        if ($editorValues !== null || !$isTextual) {
            $originalLabel = $this->propertyLabelService->renderValueLabel($originalValue, $propertyName, $nodeType);
            $changedLabel = $isRemoved
                ? $this->translate('value.empty')
                : $this->propertyLabelService->renderValueLabel($changedValue, $propertyName, $nodeType);
            if ($originalLabel === $changedLabel) {
                if ((is_scalar($originalValue) || $originalValue === null) && (is_scalar($changedValue) || $changedValue === null)) {
                    // Scalars compare by value, so equal labels over different
                    // values mean a real but invisible change.
                    return $this->renderTechnicalOnlyNote($propertyName, $propertyLabel, $originalValue, $changedValue, $isRemoved);
                }
                // Objects and arrays are rebuilt per request and differ by
                // identity, so an entry here would be a false positive.
                return [];
            }
            return [$this->entry('VALUE', $propertyName, $propertyLabel, [
                'original' => $originalLabel,
                'changed' => $changedLabel,
            ])];
        }

        $entries = [];
        $originalText = (string)($originalValue ?? '');
        $changedText = $isRemoved ? '' : (string)($changedValue ?? '');
        $diffHtml = $this->wordDiffer->renderDiff($originalText, $changedText);
        if ($diffHtml !== null) {
            $entries[] = $this->entry('TEXT', $propertyName, $propertyLabel, [
                'diffHtml' => $diffHtml,
                // The visual compare shows the diff in place of the text on
                // the rendered page, where nothing may be left out, and finds
                // that place by the plain wording of the new text.
                'diffHtmlFull' => $this->wordDiffer->renderDiff($originalText, $changedText, false),
                'changedText' => implode(' ', $this->wordDiffer->tokenize($changedText)),
            ]);
        }
        if (($originalValue === null || is_string($originalValue)) && is_string($changedValue) && !$isRemoved) {
            // The text diff strips all tags, so link and formatting edits are
            // invisible to it and are compared on the markup level instead.
            foreach ($this->richTextDiffer->compare($originalText, $changedText) as $finding) {
                $entries[] = $this->renderRichTextFinding($finding, $propertyName, $propertyLabel, $changedNode);
            }
        }
        if ($entries === []) {
            return $this->renderTechnicalOnlyNote($propertyName, $propertyLabel, $originalValue, $changedValue, $isRemoved);
        }
        return $entries;
    }

    /** @param mixed $value */
    protected function isAssetList($value): bool
    {
        if ($value === null) {
            return true;
        }
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $asset) {
            if (!$asset instanceof AssetInterface) {
                return false;
            }
        }
        return true;
    }

    /**
     * Persisted identity stays stable across Doctrine instances and includes
     * image variants. Array order is part of a gallery's published content.
     *
     * @param AssetInterface[] $assets
     * @return string[]
     */
    protected function assetIdentifiers(array $assets): array
    {
        return array_values(array_map(
            fn(AssetInterface $asset): string => $this->persistenceManager->getIdentifierByObject($asset) ?? spl_object_hash($asset),
            $assets
        ));
    }

    /** @param AssetInterface[] $assets */
    protected function renderAssetListLabel(array $assets, bool $includeIdentifiers = false): string
    {
        if ($assets === []) {
            return $this->translate('value.empty');
        }
        $identifiers = $includeIdentifiers ? $this->assetIdentifiers($assets) : [];
        $labels = [];
        foreach (array_values($assets) as $index => $asset) {
            $loaded = $this->loadAsset($asset);
            if (is_string($loaded)) {
                $label = $loaded;
            } else {
                $label = $this->propertyLabelService->cleanLabel((string)$loaded->getTitle());
                if ($label === '') {
                    $label = $this->propertyLabelService->cleanLabel((string)$loaded->getResource()?->getFilename());
                }
            }
            $labels[] = $includeIdentifiers ? $label . ' (' . $identifiers[$index] . ')' : $label;
        }
        return implode(', ', $labels);
    }

    /**
     * Names the field of a change that is real on the stored value but has no
     * visible effect, instead of dropping it and leaving the reviewer with an
     * unexplained card.
     *
     * The note claims that a published version exists and reads differently, so
     * it stays silent without a published counterpart - a removed node is
     * compared against nothing, a new node has nothing to be compared to - and
     * whenever both sides read the same once null and "" are treated as the
     * same emptiness.
     *
     * @param mixed $originalValue
     * @param mixed $changedValue
     * @return array<int, array<string, mixed>>
     */
    protected function renderTechnicalOnlyNote(string $propertyName, string $propertyLabel, $originalValue, $changedValue, bool $isRemoved): array
    {
        if ($isRemoved || $originalValue === null) {
            return [];
        }
        if ((string)$originalValue === (string)($changedValue ?? '')) {
            return [];
        }
        return [$this->entry('NOTE', $propertyName, $propertyLabel, [
            'message' => $this->translate('change.technicalOnly'),
            'help' => $this->translate('change.technicalOnlyHelp'),
        ])];
    }

    /**
     * Turns one finding of the rich-text comparison into a review entry, where
     * the detail line names the affected link or passage and the before/after
     * values name what changed about it.
     *
     * @param array<string, mixed> $finding
     * @return array<string, mixed>
     */
    protected function renderRichTextFinding(array $finding, string $propertyName, string $propertyLabel, Node $changedNode): array
    {
        return match ($finding['kind']) {
            'linkTarget' => $this->renderLinkTargetChange($finding, $propertyName, $propertyLabel, $changedNode),
            'linkAttribute' => $this->entry('LINK', $propertyName, $propertyLabel, [
                'detail' => $this->translate('link.detailAttribute', [
                    $finding['linkText'],
                    $this->translate('link.attribute.' . $finding['attribute']),
                ]),
                'original' => $this->renderLinkAttributeValue($finding['attribute'], $finding['original']),
                'changed' => $this->renderLinkAttributeValue($finding['attribute'], $finding['changed']),
            ]),
            'linkAdded' => $this->entry('LINK', $propertyName, $propertyLabel, [
                'detail' => $this->translate('link.detail', [$finding['linkText']]),
                'original' => $this->translate('link.none'),
                'changed' => $this->renderLinkTargetLabel($finding['href'], $changedNode),
            ]),
            'linkRemoved' => $this->entry('LINK', $propertyName, $propertyLabel, [
                'detail' => $this->translate('link.detail', [$finding['linkText']]),
                'original' => $this->renderLinkTargetLabel($finding['href'], $changedNode),
                'changed' => $this->translate('link.none'),
            ]),
            'formatting' => $this->entry('FORMATTING', $propertyName, $propertyLabel, [
                'detail' => $this->translate('formatting.detail', [$finding['text']]),
                'original' => $this->renderMarkList($finding['originalMarks']),
                'changed' => $this->renderMarkList($finding['changedMarks']),
            ]),
        };
    }

    /**
     * Shows both targets of a re-pointed link by name. Two different targets
     * that happen to carry the same title would read as "X → X", so such a pair
     * falls back to the raw hrefs, which do differ.
     *
     * @param array<string, mixed> $finding
     * @return array<string, mixed>
     */
    protected function renderLinkTargetChange(array $finding, string $propertyName, string $propertyLabel, Node $changedNode): array
    {
        $original = $this->renderLinkTargetLabel($finding['original'], $changedNode);
        $changed = $this->renderLinkTargetLabel($finding['changed'], $changedNode);
        if ($original === $changed) {
            $original = $finding['original'];
            $changed = $finding['changed'];
        }
        return $this->entry('LINK', $propertyName, $propertyLabel, [
            'detail' => $this->translate('link.detail', [$finding['linkText']]),
            'original' => $original,
            'changed' => $changed,
        ]);
    }

    /**
     * Neos stores internal links as "node://<uuid>" and "asset://<uuid>", which
     * tells a reviewer nothing, so both are resolved to the title of what they
     * point at. Anything that cannot be resolved keeps its raw href: an opaque
     * target still beats a name we do not have.
     */
    protected function renderLinkTargetLabel(string $href, Node $changedNode): string
    {
        try {
            if (preg_match('#^node://([^/?\#]+)#', $href, $matches) === 1) {
                $node = $this->nodeAccessService->subgraphOf($changedNode)->findNodeById(NodeAggregateId::fromString($matches[1]));
                return $node === null ? $href : $this->orRawHref($this->nodeAccessService->label($node), $href);
            }
            if (preg_match('#^asset://([^/?\#]+)#', $href, $matches) === 1) {
                return $this->renderAssetTargetLabel($matches[1], $href);
            }
        } catch (\Throwable $exception) {
            // Resolving reads from the content repository and the asset
            // storage; a review must render even when they cannot answer.
            return $href;
        }
        return $href;
    }

    protected function renderAssetTargetLabel(string $identifier, string $href): string
    {
        $asset = $this->assetRepository->findByIdentifier($identifier);
        if (!$asset instanceof AssetInterface) {
            return $href;
        }
        $title = $this->propertyLabelService->cleanLabel((string)$asset->getTitle());
        if ($title !== '') {
            return $title;
        }
        // Assets uploaded without a title are known to editors by their file name.
        $resource = $asset->getResource();
        return $resource === null ? $href : $this->orRawHref($this->propertyLabelService->cleanLabel($resource->getFilename()), $href);
    }

    protected function orRawHref(string $label, string $href): string
    {
        return $label === '' ? $href : $label;
    }

    /**
     * Names what a link attribute value means to a reader: the target keyword
     * describes where the link opens, every other attribute shows as stored.
     */
    protected function renderLinkAttributeValue(string $attribute, ?string $value): string
    {
        if ($attribute === 'target') {
            if ($value === null || $value === '') {
                return $this->translate('link.target.sameTab');
            }
            return strtolower($value) === '_blank' ? $this->translate('link.target.newTab') : $value;
        }
        return $value === null || $value === '' ? $this->translate('value.empty') : $value;
    }

    /**
     * Names a set of formatting marks in the reviewer's language.
     *
     * @param string[] $marks
     */
    protected function renderMarkList(array $marks): string
    {
        if ($marks === []) {
            return $this->translate('value.formatNone');
        }
        $labels = array_map(function (string $mark): string {
            // Heading levels share one label with the level as an argument.
            if (preg_match('/^heading(\d)$/', $mark, $matches) === 1) {
                return $this->translate('format.heading', [$matches[1]]);
            }
            return $this->translate('format.' . $mark);
        }, $marks);
        return implode(', ', $labels);
    }

    /**
     * A Doctrine proxy of an asset that no longer exists throws on access, so
     * it is loaded here and its error message travels on as the media label.
     *
     * @return AssetInterface|string|null
     */
    protected function loadAsset(?AssetInterface $assetOrNull)
    {
        if ($assetOrNull instanceof DoctrineProxy) {
            try {
                $assetOrNull->__load();
            } catch (EntityNotFoundException $exception) {
                return $exception->getMessage();
            }
        }
        return $assetOrNull;
    }

    /**
     * @param AssetInterface|string|null $asset
     * @return array<string, mixed>|null a MediaRef as the SDL describes it
     */
    protected function renderMedia($asset): ?array
    {
        if ($asset === null) {
            return null;
        }
        if (is_string($asset)) {
            // The asset is gone; its absence is what the reviewer has to see.
            return ['label' => $asset, 'thumbnailUri' => null, 'uri' => null, 'filename' => null];
        }

        $resource = $asset->getResource();
        $filename = $resource === null ? null : $resource->getFilename();
        $title = $this->propertyLabelService->cleanLabel((string)$asset->getTitle());

        return [
            'label' => $title !== '' ? $title : (string)$filename,
            'thumbnailUri' => $this->renderThumbnailUri($asset),
            'uri' => $this->renderResourceUri($asset),
            'filename' => $filename,
        ];
    }

    protected function renderThumbnailUri(AssetInterface $asset): ?string
    {
        try {
            $configuration = new ThumbnailConfiguration(null, self::THUMBNAIL_BOX, null, self::THUMBNAIL_BOX);
            $thumbnail = $this->assetService->getThumbnailUriAndSizeForAsset($asset, $configuration);
        } catch (\Throwable $exception) {
            // Thumbnail generation touches the image driver and the filesystem;
            // a missing preview must not fail the whole review query.
            return null;
        }
        return $thumbnail['src'] ?? null;
    }

    protected function renderResourceUri(AssetInterface $asset): ?string
    {
        $resource = $asset->getResource();
        if ($resource === null) {
            return null;
        }
        try {
            $uri = $this->resourceManager->getPublicPersistentResourceUri($resource);
        } catch (\Throwable $exception) {
            return null;
        }
        return is_string($uri) ? $uri : null;
    }

    /**
     * @param array<int, string|int> $arguments
     */
    protected function translate(string $id, array $arguments = []): string
    {
        return $this->propertyLabelService->translate($id, $arguments);
    }
}
