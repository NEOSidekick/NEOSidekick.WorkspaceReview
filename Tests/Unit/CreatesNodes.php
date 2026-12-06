<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit;

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Factory\ContentRepositoryFactory;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\SerializedPropertyValue;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\SerializedPropertyValues;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTags;
use Neos\ContentRepository\Core\Infrastructure\Property\PropertyConverter;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\NodeTags;
use Neos\ContentRepository\Core\Projection\ContentGraph\PropertyCollection;
use Neos\ContentRepository\Core\Projection\ContentGraph\Timestamps;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateClassification;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Serializer;

/**
 * Builds real Neos 9 nodes, which are final and cannot be mocked. Property
 * values are stored the way the content repository stores them, so the
 * services compare their serialized form and read them deserialized.
 */
trait CreatesNodes
{
    /**
     * @param array<string, mixed> $properties null values are left unset, as in the content repository
     * @param array<string, string> $dimensions
     */
    private static function createTestNode(
        string $id,
        array $properties = [],
        string $nodeTypeName = 'Vendor.Site:Text',
        string $workspaceName = 'user-admin',
        array $dimensions = ['language' => 'de'],
        bool $hidden = false,
        bool $removed = false,
        ?string $name = null,
        bool $isRoot = false,
    ): Node {
        $ownTags = array_filter([$hidden ? NeosSubtreeTag::disabled() : null, $removed ? NeosSubtreeTag::removed() : null]);
        $timestamp = new \DateTimeImmutable('2026-09-01 08:00:00', new \DateTimeZone('UTC'));

        return Node::create(
            ContentRepositoryId::fromString('default'),
            WorkspaceName::fromString($workspaceName),
            DimensionSpacePoint::fromArray($dimensions),
            NodeAggregateId::fromString($id),
            OriginDimensionSpacePoint::fromArray($dimensions),
            $isRoot ? NodeAggregateClassification::CLASSIFICATION_ROOT : NodeAggregateClassification::CLASSIFICATION_REGULAR,
            NodeTypeName::fromString($nodeTypeName),
            new PropertyCollection(self::serializeProperties($properties), new PropertyConverter(new Serializer([TestPropertyDenormalizer::instance()]))),
            $name === null ? null : NodeName::fromString($name),
            NodeTags::create(SubtreeTags::fromArray(array_values($ownTags)), SubtreeTags::createEmpty()),
            Timestamps::create($timestamp, $timestamp, null, null),
            VisibilityConstraints::createEmpty(),
        );
    }

    /**
     * @param array<string, mixed> $configuration
     * @param NodeType[] $superTypes
     */
    private static function createTestNodeType(string $name, array $configuration = [], array $superTypes = []): NodeType
    {
        $declaredSuperTypes = [];
        foreach ($superTypes as $superType) {
            $declaredSuperTypes[$superType->name->value] = $superType;
        }
        return new NodeType(NodeTypeName::fromString($name), $declaredSuperTypes, $configuration);
    }

    /**
     * The content repository is final and built from a dozen collaborators;
     * a test sets only those its code path reads, such as
     * "contentGraphReadModel" or "authProvider".
     *
     * @param array<string, object> $collaborators
     */
    private static function createTestContentRepository(array $collaborators = []): ContentRepository
    {
        $contentRepository = (new \ReflectionClass(ContentRepository::class))->newInstanceWithoutConstructor();
        (function () use ($collaborators): void {
            $this->id = ContentRepositoryId::fromString('default');
            foreach ($collaborators as $name => $collaborator) {
                $this->{$name} = $collaborator;
            }
        })->call($contentRepository);
        return $contentRepository;
    }

    /**
     * A registry that answers every request for "default" with the given
     * content repository.
     */
    private static function createTestContentRepositoryRegistry(ContentRepository $contentRepository): ContentRepositoryRegistry
    {
        $factory = (new \ReflectionClass(ContentRepositoryFactory::class))->newInstanceWithoutConstructor();
        (function () use ($contentRepository): void {
            $this->contentRepositoryRuntimeCache = $contentRepository;
        })->call($factory);
        $registry = (new \ReflectionClass(ContentRepositoryRegistry::class))->newInstanceWithoutConstructor();
        (function () use ($factory): void {
            $this->factoryInstances = ['default' => $factory];
        })->call($registry);
        return $registry;
    }

    /**
     * @param array<string, mixed> $properties
     */
    private static function serializeProperties(array $properties): SerializedPropertyValues
    {
        $values = [];
        foreach ($properties as $propertyName => $value) {
            if ($value === null) {
                continue;
            }
            if (!$value instanceof StoredValue) {
                $value = match (true) {
                    $value instanceof \DateTimeInterface => new StoredValue($value->format(\DateTimeInterface::ATOM), $value),
                    is_scalar($value) => new StoredValue($value, $value),
                    default => new StoredValue('object:' . md5(serialize(self::objectIdentities($value))), $value),
                };
            }
            $values[$propertyName] = TestPropertyDenormalizer::instance()->store($value);
        }
        return SerializedPropertyValues::fromArray($values);
    }

    private static function objectIdentities(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(static fn($entry) => self::objectIdentities($entry), $value);
        }
        return is_object($value) ? spl_object_hash($value) : $value;
    }
}

/**
 * A property value as stored and as read back, for values whose stored form
 * a test has to control, such as assets that are equal by their identifier.
 */
final class StoredValue
{
    public function __construct(
        public readonly int|float|string|bool|array $serialized,
        public readonly mixed $deserialized,
    ) {
    }
}

final class TestPropertyDenormalizer implements DenormalizerInterface
{
    private static ?self $instance = null;

    /** @var array<string, mixed> */
    private array $values = [];

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function store(StoredValue $value): SerializedPropertyValue
    {
        $key = json_encode($value->serialized, JSON_THROW_ON_ERROR);
        $this->values[$key] = $value->deserialized;
        return SerializedPropertyValue::create($value->serialized, 'test');
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        $value = $this->values[json_encode($data, JSON_THROW_ON_ERROR)] ?? null;
        // Every read of a date builds a new instance, as the content repository does.
        return $value instanceof \DateTimeImmutable ? new \DateTimeImmutable($value->format(\DateTimeInterface::ATOM)) : $value;
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return $type === 'test';
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['test' => true];
    }
}
