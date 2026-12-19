<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Domain\Publishing;

use Neos\Flow\Tests\UnitTestCase;
use NEOSidekick\WorkspaceReview\Domain\Publishing\PublishingDependencies;

class PublishingDependenciesTest extends UnitTestCase
{
    /**
     * A new or moved change requires every new or moved page of its own
     * dimensions it lives in, its own page included. A plain edit, a page of
     * another dimension and a page whose path only shares a prefix are no
     * dependency.
     *
     * @test
     */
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
    }

    /**
     * A new subpage cannot be published without the new or moved changes of
     * its new parent page; the plain edits of a moved parent are not needed.
     *
     * @test
     */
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
     *
     * @test
     */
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

    /**
     * In Neos 8 a move changes the path of every node below the page, so each
     * subpage is a moved change of its own. Publishing the moved page alone
     * left them in the workspace (issue #38).
     *
     * @test
     */
    public function aMovedPageCannotBePublishedWithoutTheSubpagesThatMovedAlong(): void
    {
        $dependencies = $this->movedParentWithSubpages();

        $parentOnly = $dependencies->missingForPublish(['parent@de', 'parent-text@de']);
        $withSubpages = $dependencies->missingForPublish([
            'parent@de', 'parent-text@de', 'child@de', 'child-text@de', 'grandchild@de',
        ]);

        self::assertSame(['child-de', 'grandchild-de'], array_column($parentOnly, 'id'));
        self::assertSame(['child@de', 'child-text@de'], $parentOnly[0]['changes']);
        self::assertSame([], $withSubpages);
    }

    /**
     * The moved page's own elements moved with it and are required by the
     * page as before: its document node alone is not enough.
     *
     * @test
     */
    public function aMovedPageCannotBePublishedWithoutItsOwnMovedElements(): void
    {
        $missing = $this->movedParentWithSubpages()->missingForPublish([
            'parent@de', 'child@de', 'child-text@de', 'grandchild@de',
        ]);

        self::assertSame(['parent-de'], array_column($missing, 'id'));
    }

    /**
     * Only pages that were below the moved page in the base workspace move
     * along with it. A new subpage and a page moved in from elsewhere need the
     * moved page, but the moved page does not need them.
     *
     * @test
     */
    public function aMovedPageDoesNotRequireNewSubpagesOrPagesMovedInFromElsewhere(): void
    {
        $dependencies = $this->movedParentWithSubpages();

        self::assertSame(['parent-de', 'child-de', 'grandchild-de'], $dependencies->requiredPageIds('parent@de'));
        self::assertSame(['parent-de', 'child-de', 'grandchild-de', 'fresh-de'], $dependencies->requiredPageIds('fresh@de'));
        self::assertSame(['parent-de', 'child-de', 'grandchild-de', 'guest-de'], $dependencies->requiredPageIds('guest@de'));
        self::assertSame([], $dependencies->requiredPageIds('sibling@de'));
    }

    /**
     * The moved page and the subpages that moved along are one unit: a single
     * subpage cannot be published or discarded without the others, and
     * discarding a subpage takes the moved page with everything that needs it.
     *
     * @test
     */
    public function aSubpageThatMovedAlongIsPublishedAndDiscardedOnlyWithTheWholeMove(): void
    {
        $dependencies = $this->movedParentWithSubpages();

        $publishChild = $dependencies->missingForPublish(['child@de', 'child-text@de']);
        $discardChild = $dependencies->missingForDiscard(['child@de', 'child-text@de']);
        $discardParent = $dependencies->missingForDiscard(['parent@de']);

        self::assertSame(['parent-de', 'grandchild-de'], array_column($publishChild, 'id'));
        self::assertSame(['parent-de', 'grandchild-de', 'fresh-de', 'guest-de'], array_column($discardChild, 'id'));
        self::assertSame(['parent-de', 'child-de', 'grandchild-de', 'fresh-de', 'guest-de'], array_column($discardParent, 'id'));
    }

    /**
     * Every dimension variant is a page of its own: the German page requires
     * its German subpages only.
     *
     * @test
     */
    public function aMovedPageRequiresTheSubpagesOfItsOwnDimensionsOnly(): void
    {
        $dependencies = new PublishingDependencies([
            $this->movedPage('parent-de', '/sites/site/new/parent', '/sites/site/old/parent', 'de', [['parent@de', '/sites/site/new/parent']]),
            $this->movedPage('parent-en', '/sites/site/new/parent', '/sites/site/old/parent', 'en', [['parent@en', '/sites/site/new/parent']]),
            $this->movedPage('child-de', '/sites/site/new/parent/child', '/sites/site/old/parent/child', 'de', [['child@de', '/sites/site/new/parent/child']]),
            $this->movedPage('child-en', '/sites/site/new/parent/child', '/sites/site/old/parent/child', 'en', [['child@en', '/sites/site/new/parent/child']]),
        ]);

        self::assertSame(['parent-de', 'child-de'], $dependencies->requiredPageIds('parent@de'));
        self::assertSame(['child-en'], array_column($dependencies->missingForPublish(['parent@en']), 'id'));
    }

    /**
     * Neos 8 removes every node below a deleted page as a change of its own.
     * Publishing the removal of the page alone would leave its elements and
     * subpages in the base workspace without a parent.
     *
     * @test
     */
    public function aDeletedPageCannotBePublishedWithoutItsDeletedElementsAndSubpages(): void
    {
        $dependencies = $this->deletedParentWithSubpage();

        $parentOnly = $dependencies->missingForPublish(['parent@de']);
        $parentWithElements = $dependencies->missingForPublish(['parent@de', 'parent-text@de']);
        $everything = $dependencies->missingForPublish(['parent@de', 'parent-text@de', 'child@de', 'child-text@de']);

        self::assertSame(['parent-de', 'child-de'], array_column($parentOnly, 'id'));
        self::assertSame(['child-de'], array_column($parentWithElements, 'id'));
        self::assertSame([], $everything);
    }

    /**
     * The deleted page and its deleted subpages are one unit as well: a
     * subpage cannot be published or restored on its own, and restoring the
     * page restores the subpages.
     *
     * @test
     */
    public function aDeletedSubpageIsPublishedAndRestoredOnlyWithItsDeletedPage(): void
    {
        $dependencies = $this->deletedParentWithSubpage();

        self::assertSame(['parent-de'], array_column($dependencies->missingForPublish(['child@de', 'child-text@de']), 'id'));
        self::assertSame(['parent-de'], array_column($dependencies->missingForDiscard(['child@de', 'child-text@de']), 'id'));
        self::assertSame(['child-de'], array_column($dependencies->missingForDiscard(['parent@de', 'parent-text@de']), 'id'));
        self::assertSame([], $dependencies->requiredPageIds('elsewhere-text@de'));
    }

    /**
     * A page only reordered among its siblings keeps its path and carries
     * nothing: a subpage deleted or moved inside it on its own is not needed
     * to publish the reorder. Also when a caller flags the reorder as a move.
     *
     * @test
     */
    public function aReorderedPageCarriesNoSubpages(): void
    {
        foreach ([false, true] as $reorderFlaggedAsMove) {
            $dependencies = new PublishingDependencies([
                ['basePath' => '/sites/site/parent'] + $this->page('parent-de', '/sites/site/parent', 'de', $reorderFlaggedAsMove, [
                    ['parent@de', '/sites/site/parent', $reorderFlaggedAsMove],
                ]),
                $this->deletedPage('deleted-de', '/sites/site/parent/deleted', [['deleted@de', '/sites/site/parent/deleted']]),
                $this->movedPage('inside-de', '/sites/site/parent/other/inside', '/sites/site/parent/inside', 'de', [
                    ['inside@de', '/sites/site/parent/other/inside'],
                ]),
            ]);

            self::assertSame([], $dependencies->missingForPublish(['parent@de']));
            self::assertNotContains('deleted-de', $dependencies->requiredPageIds('parent@de'));
            self::assertNotContains('inside-de', $dependencies->requiredPageIds('parent@de'));
        }
    }

    /**
     * A moved page at /sites/site/new/parent with the subpages that moved
     * along with it, a new subpage, a page moved in from elsewhere and a page
     * that only shares a prefix of its path.
     */
    private function movedParentWithSubpages(): PublishingDependencies
    {
        return new PublishingDependencies([
            $this->movedPage('parent-de', '/sites/site/new/parent', '/sites/site/old/parent', 'de', [
                ['parent@de', '/sites/site/new/parent'],
                ['parent-text@de', '/sites/site/new/parent/main/text'],
            ]),
            $this->movedPage('child-de', '/sites/site/new/parent/child', '/sites/site/old/parent/child', 'de', [
                ['child@de', '/sites/site/new/parent/child'],
                ['child-text@de', '/sites/site/new/parent/child/main/text'],
            ]),
            $this->movedPage('grandchild-de', '/sites/site/new/parent/child/grandchild', '/sites/site/old/parent/child/grandchild', 'de', [
                ['grandchild@de', '/sites/site/new/parent/child/grandchild'],
            ]),
            $this->page('fresh-de', '/sites/site/new/parent/fresh', 'de', true, [['fresh@de', '/sites/site/new/parent/fresh', true]]),
            $this->movedPage('guest-de', '/sites/site/new/parent/guest', '/sites/site/elsewhere/guest', 'de', [
                ['guest@de', '/sites/site/new/parent/guest'],
            ]),
            $this->page('sibling-de', '/sites/site/new/parentx', 'de', false, [['sibling@de', '/sites/site/new/parentx/main/text', false]]),
        ]);
    }

    /**
     * A deleted page with a deleted subpage, next to a deleted element on a
     * page that stays.
     */
    private function deletedParentWithSubpage(): PublishingDependencies
    {
        return new PublishingDependencies([
            $this->deletedPage('parent-de', '/sites/site/parent', [
                ['parent@de', '/sites/site/parent'],
                ['parent-text@de', '/sites/site/parent/main/text'],
            ]),
            $this->deletedPage('child-de', '/sites/site/parent/child', [
                ['child@de', '/sites/site/parent/child'],
                ['child-text@de', '/sites/site/parent/child/main/text'],
            ]),
            $this->page('elsewhere-de', '/sites/site/elsewhere', 'de', false, [
                ['elsewhere-text@de', '/sites/site/elsewhere/main/text', false],
            ], ['elsewhere-text@de']),
        ]);
    }

    /**
     * A page that moved from $basePath, with changes that all moved along.
     *
     * @param array<int, array{0: string, 1: string}> $changes context path, node path
     * @return array<string, mixed>
     */
    private function movedPage(string $id, string $nodePath, string $basePath, string $dimensions, array $changes): array
    {
        return ['basePath' => $basePath] + $this->page(
            $id,
            $nodePath,
            $dimensions,
            true,
            array_map(static fn (array $change): array => [$change[0], $change[1], true], $changes)
        );
    }

    /**
     * A page deleted in the workspace, with every change on it a removal.
     *
     * @param array<int, array{0: string, 1: string}> $changes context path, node path
     * @return array<string, mixed>
     */
    private function deletedPage(string $id, string $nodePath, array $changes): array
    {
        return ['isRemoved' => true, 'basePath' => $nodePath] + $this->page(
            $id,
            $nodePath,
            'de',
            false,
            array_map(static fn (array $change): array => [$change[0], $change[1], false], $changes),
            array_column($changes, 0)
        );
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
     * @param array<int, array{0: string, 1: string, 2: bool}> $changes context path, node path, new or moved
     * @param string[] $removed the context paths of the changes that remove their node
     * @return array{id: string, label: string, nodePath: string, dimensions: string, isNewOrMoved: bool, changes: array<int, array{contextPath: string, nodePath: string, isNewOrMoved: bool, isRemoved?: bool}>}
     */
    private function page(string $id, string $nodePath, string $dimensions, bool $isNewOrMoved, array $changes, array $removed = []): array
    {
        return [
            'id' => $id,
            'label' => ucfirst(basename($nodePath)),
            'nodePath' => $nodePath,
            'dimensions' => $dimensions,
            'isNewOrMoved' => $isNewOrMoved,
            'changes' => array_map(
                static fn (array $change): array => ['contextPath' => $change[0], 'nodePath' => $change[1], 'isNewOrMoved' => $change[2]]
                    + ($removed === [] ? [] : ['isRemoved' => in_array($change[0], $removed, true)]),
                $changes
            ),
        ];
    }
}
