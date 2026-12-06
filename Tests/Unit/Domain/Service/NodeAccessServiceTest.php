<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Domain\Service;

require_once __DIR__ . '/../../CreatesNodes.php';

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\Domain\NodeLabel\NodeLabelGeneratorInterface;
use NEOSidekick\WorkspaceReview\Domain\Service\NodeAccessService;
use NEOSidekick\WorkspaceReview\Domain\Service\PropertyLabelService;
use NEOSidekick\WorkspaceReview\Tests\Unit\CreatesNodes;
use PHPUnit\Framework\Attributes\Test;

class NodeAccessServiceTest extends UnitTestCase
{
    use CreatesNodes;

    /**
     * Labels may carry the markup and entities of an inline-edited title,
     * which a reviewer should read as plain text.
     */
    #[Test]
    public function labelReadsAsPlainText(): void
    {
        $nodeLabelGenerator = $this->createMock(NodeLabelGeneratorInterface::class);
        $nodeLabelGenerator->method('getLabel')->willReturn('<b>Kontakt &amp;</b>&nbsp; Anfahrt');
        $service = new NodeAccessService();
        $this->inject($service, 'nodeLabelGenerator', $nodeLabelGenerator);
        $this->inject($service, 'propertyLabelService', new PropertyLabelService());

        self::assertSame('Kontakt & Anfahrt', $service->label(self::createTestNode('page')));
    }

    /**
     * Content nodes have no name in Neos 9, so their aggregate id stands in,
     * and the root node reads "sites" as in the page tree of the review.
     */
    #[Test]
    public function nodePathNamesEveryAncestorUpToTheRoot(): void
    {
        $text = self::createTestNode('b1c2');
        $ancestors = [
            self::createTestNode('main-id', name: 'main'),
            self::createTestNode('page-id', name: 'herbst'),
            self::createTestNode('site-id', name: 'example'),
            self::createTestNode('root-id', isRoot: true),
        ];
        $service = $this->getMockBuilder(NodeAccessService::class)->onlyMethods(['ancestors'])->getMock();
        $service->method('ancestors')->willReturnCallback(static fn(Node $node): array => $node === $text ? $ancestors : []);

        self::assertSame('/sites/example/herbst/main/b1c2', $service->nodePath($text));
    }
}
