<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Domain\Service;

require_once __DIR__ . '/../../CreatesNodes.php';

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Tests\UnitTestCase;
use NEOSidekick\WorkspaceReview\Domain\Service\NodeAccessService;
use NEOSidekick\WorkspaceReview\Domain\Service\PageTreeService;
use NEOSidekick\WorkspaceReview\Tests\Unit\CreatesNodes;
use PHPUnit\Framework\Attributes\Test;

class PageTreeServiceTest extends UnitTestCase
{
    use CreatesNodes;

    /** @var array<string, Node> parent per node aggregate id */
    private array $parents = [];

    /**
     * Changes are listed as their elements follow on the page: by their
     * position among their siblings below the document, a container ahead of
     * the elements inside it, regardless of the order the repository returned
     * them in.
     */
    #[Test]
    public function sortChangesInPageOrderFollowsTheSiblingOrderBelowTheDocument(): void
    {
        $document = $this->createChildNode('page', null);
        $main = $this->createChildNode('main', $document);
        $first = $this->createChildNode('first', $main);
        $container = $this->createChildNode('container', $main);
        $items = $this->createChildNode('items', $container);
        $inner = $this->createChildNode('inner', $items);
        $last = $this->createChildNode('last', $main);
        $changes = [
            'main/last' => ['node' => $last],
            'main/container/items/inner' => ['node' => $inner],
            'main/first' => ['node' => $first],
            'main/container' => ['node' => $container],
        ];

        $sorted = $this->createService()->sortChangesInPageOrder($changes, $document);

        self::assertSame(['main/first', 'main/container', 'main/container/items/inner', 'main/last'], array_keys($sorted));
    }

    /**
     * The sidebar shows the changed pages as a tree: the unchanged "blog" page
     * between the site and its changed post is listed as an ancestor, and a
     * post follows its parent even when a sibling like "blog-archive" sorts
     * between the two as plain strings.
     */
    #[Test]
    public function computePageTreeListsUnchangedAncestorsAndKeepsChildrenBelowTheirParent(): void
    {
        $site = $this->createChildNode('site', null);
        $blog = $this->createChildNode('blog', $site);
        $post = $this->createChildNode('post', $blog);
        $archive = $this->createChildNode('archive', $site);
        $documents = [
            '' => ['documentNode' => $site],
            'blog-archive' => ['documentNode' => $archive],
            'blog/post' => ['documentNode' => $post],
        ];

        $pages = $this->createService()->computePageTree($documents);

        self::assertSame(
            [[$site, 0, true, true], [$blog, 1, false, true], [$post, 2, true, false], [$archive, 1, true, false]],
            array_map(static function (array $entry): array {
                return [$entry['node'], $entry['depth'], $entry['document'] !== null, $entry['hasChildren']];
            }, $pages)
        );
        self::assertSame($documents['blog/post'], $pages[2]['document']);
    }

    private function createService(): PageTreeService
    {
        $nodeAccessService = $this->createMock(NodeAccessService::class);
        $nodeAccessService->method('parent')->willReturnCallback(fn(Node $node): ?Node => $this->parents[$node->aggregateId->value] ?? null);
        $nodeAccessService->method('children')->willReturnCallback(fn(Node $parent): array => array_values(array_filter(
            array_map(fn(string $id): Node => self::createTestNode($id), array_keys($this->parents)),
            fn(Node $child): bool => $this->parents[$child->aggregateId->value]->aggregateId->equals($parent->aggregateId)
        )));

        $service = new PageTreeService();
        $this->inject($service, 'nodeAccessService', $nodeAccessService);
        return $service;
    }

    /**
     * A node that is placed after the children its parent already has.
     */
    private function createChildNode(string $identifier, ?Node $parent): Node
    {
        $node = self::createTestNode($identifier);
        if ($parent !== null) {
            $this->parents[$identifier] = $parent;
        }
        return $node;
    }
}
