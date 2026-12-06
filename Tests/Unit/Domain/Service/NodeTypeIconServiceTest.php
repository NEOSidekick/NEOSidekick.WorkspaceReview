<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Domain\Service;

use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\Flow\Tests\UnitTestCase;
use NEOSidekick\WorkspaceReview\Domain\Service\NodeTypeIconService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class NodeTypeIconServiceTest extends UnitTestCase
{
    #[Test]
    #[DataProvider('icons')]
    public function normalizeMapsEveryIconNotationToFontAwesomeClasses(?string $icon, string $expected): void
    {
        self::assertSame($expected, (new NodeTypeIconService())->normalize($icon));
    }

    public static function icons(): array
    {
        return [
            'plain name' => ['globe', 'fas fa-globe'],
            'legacy prefix' => ['icon-tags', 'fas fa-tags'],
            'font awesome name' => ['fa-newspaper', 'fas fa-newspaper'],
            'complete classes' => ['far fa-file-alt', 'far fa-file-alt'],
            'missing' => [null, 'fas fa-file'],
            'empty' => ['', 'fas fa-file'],
        ];
    }

    /**
     * NodeType has no "ui" accessor, so the icon has to be read from the
     * configuration, including the one inherited from a super type.
     */
    #[Test]
    public function forNodeTypeReadsTheIconFromTheFullNodeTypeConfiguration(): void
    {
        $superType = new NodeType(NodeTypeName::fromString('Vendor.Site:Mixin'), [], ['ui' => ['icon' => 'icon-globe']]);
        $nodeType = new NodeType(NodeTypeName::fromString('Vendor.Site:Page'), ['Vendor.Site:Mixin' => $superType], []);

        self::assertSame('fas fa-globe', (new NodeTypeIconService())->forNodeType($nodeType));
    }

    #[Test]
    public function forNodeTypeFallsBackWhenTheNodeTypeIsUnknownOrConfiguresNoIcon(): void
    {
        $service = new NodeTypeIconService();

        self::assertSame('fas fa-file', $service->forNodeType(new NodeType(NodeTypeName::fromString('Vendor.Site:Page'), [], [])));
        self::assertSame('fas fa-file', $service->forNodeType(null));
    }
}
