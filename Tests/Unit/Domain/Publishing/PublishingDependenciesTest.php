<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Domain\Publishing;

use Neos\Flow\Tests\UnitTestCase;
use NEOSidekick\WorkspaceReview\Domain\Publishing\PublishingDependencies;
use PHPUnit\Framework\Attributes\Test;

class PublishingDependenciesTest extends UnitTestCase
{
    /**
     * The content repository acts on a node aggregate in all its dimension
     * space points, so a change selected in one of them stands for all.
     *
     * A new or moved change requires every new or moved page of its own
     * dimensions it lives in, its own page included. A plain edit, a page of
     * another dimension and a page whose path only shares a prefix are no
     * dependency.
     */
    #[Test]
    public function requiredPageIdsAreTheNewOrMovedPagesAChangeLivesIn(): void
    {
        $dependencies = new PublishingDependencies([
            $this->page('news-de', '/sites/site/news', 'de', true, [['news@de', '/sites/site/news', true]]),
            $this->page('news-en', '/sites/site/news', 'en', true, [['news@en', '/sites/site/news', true]]),
            $this->page('newsletter-de', '/sites/site/newsletter', 'de', true, [['newsletter@de', '/sites/site/newsletter', true]]),
            $this->page('post-de', '/sites/site/news/post', 'de', false, [
                ['text@de', '/sites/site/news/post/main/text', true],
                ['edit@de', '/sites/site/news/post/main/edit', false],
            ]),
        ]);

        self::assertSame(['news-de'], $dependencies->requiredPageIds('text@de'));
        self::assertSame([], $dependencies->requiredPageIds('edit@de'));
        self::assertSame(['newsletter-de'], $dependencies->requiredPageIds('newsletter@de'));
        self::assertSame([], $dependencies->requiredPageIds('unknown'));
        self::assertSame(['news@de', 'news@en'], $dependencies->changesOfAggregates(['news']));
    }

    /**
     * A new subpage cannot be published without the new or moved changes of
     * its new parent page; the plain edits of a moved parent are not needed.
     */
    #[Test]
    public function missingForPublishNamesTheRequiredPagesTheSelectionLacks(): void
    {
        $dependencies = $this->parentWithSubpage();

        $withoutParent = $dependencies->missingForPublish(['child@de']);
        $withParentDocumentOnly = $dependencies->missingForPublish(['child@de', 'parent@de']);
        $withParent = $dependencies->missingForPublish(['child@de', 'parent@de', 'parent-text@de']);

        self::assertSame(['parent-de'], array_column($withoutParent, 'id'));
        self::assertSame('Parent', $withoutParent[0]['label']);
        self::assertSame(['parent@de', 'parent-text@de', 'parent-edit@de'], $withoutParent[0]['changes']);
        self::assertSame(['parent-de'], array_column($withParentDocumentOnly, 'id'));
        self::assertSame([], $withParent);
    }

    /**
     * Discarding the document node of a new page takes every change that
     * requires it, on the page itself and on its subpages. Discarding only an
     * element of that page leaves the subpages untouched.
     */
    #[Test]
    public function missingForDiscardNamesThePagesThatRequireADiscardedPage(): void
    {
        $dependencies = $this->parentWithSubpage();

        $parentOnly = $dependencies->missingForDiscard(['parent@de']);
        $withSubpage = $dependencies->missingForDiscard(['parent@de', 'parent-text@de', 'child@de']);
        $elementOnly = $dependencies->missingForDiscard(['parent-text@de']);

        self::assertSame(['parent-de', 'child-de'], array_column($parentOnly, 'id'));
        self::assertSame([], $withSubpage);
        self::assertSame([], $elementOnly);
    }

    private function parentWithSubpage(): PublishingDependencies
    {
        return new PublishingDependencies([
            $this->page('parent-de', '/sites/site/parent', 'de', true, [
                ['parent@de', '/sites/site/parent', true],
                ['parent-text@de', '/sites/site/parent/main/text', true],
                ['parent-edit@de', '/sites/site/parent/main/edit', false],
            ]),
            $this->page('child-de', '/sites/site/parent/child', 'de', true, [
                ['child@de', '/sites/site/parent/child', true],
            ]),
        ]);
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: bool}> $changes node address, node path, new or moved
     * @return array{id: string, label: string, nodePath: string, dimensions: string, isNewOrMoved: bool, changes: array<int, array{nodeAddress: string, aggregateId: string, nodePath: string, isNewOrMoved: bool}>}
     */
    private function page(string $id, string $nodePath, string $dimensions, bool $isNewOrMoved, array $changes): array
    {
        return [
            'id' => $id,
            'label' => ucfirst(basename($nodePath)),
            'nodePath' => $nodePath,
            'dimensions' => $dimensions,
            'isNewOrMoved' => $isNewOrMoved,
            'changes' => array_map(
                static fn (array $change): array => ['nodeAddress' => $change[0], 'aggregateId' => strstr($change[0], '@', true), 'nodePath' => $change[1], 'isNewOrMoved' => $change[2]],
                $changes
            ),
        ];
    }
}
