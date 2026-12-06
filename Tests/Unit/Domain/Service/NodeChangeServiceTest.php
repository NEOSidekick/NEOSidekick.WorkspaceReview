<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Domain\Service;

require_once __DIR__ . '/../../CreatesNodes.php';

use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\Reference;
use Neos\ContentRepository\Core\Projection\ContentGraph\References;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\ReferenceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\ResourceManagement\PersistentResource;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Media\Domain\Model\Image;
use NEOSidekick\WorkspaceReview\Domain\Diff\RichTextDiffer;
use NEOSidekick\WorkspaceReview\Domain\Diff\WordDiffer;
use NEOSidekick\WorkspaceReview\Domain\Service\NodeAccessService;
use NEOSidekick\WorkspaceReview\Domain\Service\NodeChangeService;
use NEOSidekick\WorkspaceReview\Domain\Service\PositionService;
use NEOSidekick\WorkspaceReview\Domain\Service\PropertyLabelService;
use NEOSidekick\WorkspaceReview\Tests\Unit\CreatesNodes;
use NEOSidekick\WorkspaceReview\Tests\Unit\StoredValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class NodeChangeServiceTest extends UnitTestCase
{
    use CreatesNodes;

    /** @var array<string, NodeType> */
    private array $nodeTypes = [];

    /** @var \WeakMap<Node, Node> */
    private \WeakMap $parents;

    /** @var \WeakMap<Node, string> */
    private \WeakMap $paths;

    /** @var \WeakMap<Node, array<string, Node[]>> children per parent, keyed by "documents" or "content" */
    private \WeakMap $children;

    /** @var array<string, string> labels per node aggregate id */
    private array $labels = [];

    /** @var \WeakMap<Node, array<string, Node[]>> */
    private \WeakMap $references;

    /** @var array<string, Node> nodes a link can point at, per node aggregate id */
    private array $linkTargets = [];

    protected function setUp(): void
    {
        $this->parents = new \WeakMap();
        $this->paths = new \WeakMap();
        $this->references = new \WeakMap();
        $this->children = new \WeakMap();
        $this->createNodeType('Vendor.Site:Text');
    }

    #[Test]
    public function renderContentChangesIncludesEveryChangedSystemField(): void
    {
        $this->createNodeType('Vendor.Site:Original');
        $this->createNodeType('Vendor.Site:Changed');
        $originalNode = $this->createNode([], 'Vendor.Site:Original', parent: $this->createParent('example', ['moved']));
        $changedNode = $this->createNode([], 'Vendor.Site:Changed', hidden: true, parent: $this->createParent('other', ['moved']), path: '/sites/example/other/moved');

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        self::assertSame(['_hidden', '_nodeType', '_path'], array_keys($changes));
        self::assertSame('VISIBILITY', $changes['_hidden']['kind']);
        self::assertTrue($changes['_hidden']['hidden']);
        self::assertSame('visibility.hidden', $changes['_hidden']['message']);
        self::assertSame(['VALUE', '_nodeType', 'system.nodeType', 'Vendor.Site:Original', 'Vendor.Site:Changed'], $this->summarize($changes['_nodeType']));
        self::assertSame(['VALUE', '_path', 'system.path', '/sites/example/moved', '/sites/example/other/moved'], $this->summarize($changes['_path']));
    }

    #[Test]
    public function renderContentChangesReportsAPropertyChangedBackToItsNodeTypeDefault(): void
    {
        $this->createNodeType('Vendor.Site:Element', ['properties' => ['spaceBelow' => [
            'defaultValue' => 'normal',
            'ui' => [
                'label' => 'Space below',
                'inspector' => ['editorOptions' => ['values' => [
                    'normal' => ['label' => 'Normal'],
                    'big' => ['label' => 'Big'],
                ]]],
            ],
        ]]]);
        $originalNode = $this->createNode(['spaceBelow' => 'big'], 'Vendor.Site:Element');
        $changedNode = $this->createNode(['spaceBelow' => 'normal'], 'Vendor.Site:Element');

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        self::assertSame(
            ['VALUE', 'spaceBelow', 'Space below', 'Big', 'Normal'],
            $this->summarize($changes['spaceBelow'] ?? [])
        );
    }

    #[Test]
    public function renderContentChangesSkipsDefaultAndEmptyPropertiesOfANewNode(): void
    {
        $this->createNodeType('Vendor.Site:Element', ['properties' => ['spaceBelow' => ['defaultValue' => 'normal']]]);
        $changedNode = $this->createNode(['spaceBelow' => 'normal', 'title' => ''], 'Vendor.Site:Element');

        self::assertSame([], $this->createService(null)->renderContentChanges($changedNode, null));
    }

    /**
     * The visual compare puts the diff in place of the text on the rendered
     * page, so it gets the complete wording while the card stays collapsed.
     */
    #[Test]
    public function renderContentChangesKeepsAnUncollapsedDiffForTheVisualCompare(): void
    {
        $words = implode(' ', array_map(static fn(int $i): string => 'Wort' . $i, range(1, 40)));
        $originalNode = $this->createNode(['text' => '<p>Alt ' . $words . '</p>']);
        $changedNode = $this->createNode(['text' => '<p>Neu ' . $words . '</p>']);

        $change = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode)['text'];

        self::assertSame('TEXT', $change['kind']);
        self::assertStringContainsString(WordDiffer::ELLIPSIS_CLASS, $change['diffHtml']);
        self::assertStringNotContainsString(WordDiffer::ELLIPSIS_CLASS, $change['diffHtmlFull']);
        self::assertStringContainsString('Wort40', $change['diffHtmlFull']);
        self::assertSame('Neu ' . $words, $change['changedText']);
    }

    #[Test]
    public function renderContentChangesReportsALinkTargetTheTextDiffCannotSee(): void
    {
        $originalNode = $this->createNode(['text' => '<p>Mehr auf <a href="http://neos.eu">neos.eu</a></p>']);
        $changedNode = $this->createNode(['text' => '<p>Mehr auf <a href="https://neos.eu">neos.eu</a></p>']);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        self::assertSame(
            ['LINK', 'text', 'Text', 'http://neos.eu', 'https://neos.eu'],
            $this->summarize($changes['text'] ?? [])
        );
        self::assertSame('link.detail(neos.eu)', $changes['text']['detail']);
    }

    #[Test]
    public function renderContentChangesKeepsTheTextDiffNextToItsRichTextFindings(): void
    {
        $originalNode = $this->createNode(['text' => '<p>Mehr auf <a href="http://neos.eu">neos.eu</a> lesen</p>']);
        $changedNode = $this->createNode(['text' => '<p>Mehr auf <a href="https://neos.eu">neos.eu</a> nachlesen</p>']);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        self::assertSame(['text', 'text#rt1'], array_keys($changes));
        self::assertSame('TEXT', $changes['text']['kind']);
        self::assertSame('LINK', $changes['text#rt1']['kind']);
        // Both entries describe the same field, so its name is stated once,
        // while the property they belong to stays on each of them.
        self::assertSame('Text', $changes['text']['label']);
        self::assertSame('', $changes['text#rt1']['label']);
        self::assertSame('text', $changes['text#rt1']['property']);
    }

    #[Test]
    public function renderContentChangesNamesWhereALinkOpensInsteadOfTheRawKeyword(): void
    {
        $originalNode = $this->createNode(['text' => '<p>Mehr auf <a href="https://neos.eu">neos.eu</a></p>']);
        $changedNode = $this->createNode(['text' => '<p>Mehr auf <a href="https://neos.eu" target="_blank">neos.eu</a></p>']);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        self::assertSame(
            ['LINK', 'text', 'Text', 'link.target.sameTab', 'link.target.newTab'],
            $this->summarize($changes['text'] ?? [])
        );
        self::assertSame('link.detailAttribute(neos.eu, link.attribute.target)', $changes['text']['detail']);
    }

    #[Test]
    public function renderContentChangesResolvesAnInternalLinkTargetToThePageTitle(): void
    {
        $this->linkTargets['c0ffee'] = $this->createLabelledNode('c0ffee', 'Kontakt & Anfahrt');
        $originalNode = $this->createNode(['text' => '<p><a href="node://deadbeef">Mehr</a></p>']);
        $changedNode = $this->createNode(['text' => '<p><a href="node://c0ffee">Mehr</a></p>']);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        // A target the subgraph cannot find keeps its raw href.
        self::assertSame('node://deadbeef', $changes['text']['original'] ?? null);
        self::assertSame('Kontakt & Anfahrt', $changes['text']['changed'] ?? null);
    }

    #[Test]
    public function renderContentChangesShowsTheRawTargetsOfTwoPagesWithTheSameTitle(): void
    {
        $this->linkTargets['deadbeef'] = $this->createLabelledNode('deadbeef', 'Kontakt');
        $this->linkTargets['c0ffee'] = $this->createLabelledNode('c0ffee', 'Kontakt');
        $originalNode = $this->createNode(['text' => '<p><a href="node://deadbeef">Mehr</a></p>']);
        $changedNode = $this->createNode(['text' => '<p><a href="node://c0ffee">Mehr</a></p>']);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        // Two equal labels would read as "Kontakt → Kontakt" and hide that the
        // link points at a different page now.
        self::assertSame('node://deadbeef', $changes['text']['original'] ?? null);
        self::assertSame('node://c0ffee', $changes['text']['changed'] ?? null);
    }

    #[Test]
    public function renderContentChangesKeepsALinkTargetItCannotResolve(): void
    {
        $originalNode = $this->createNode(['text' => '<p><a href="asset://deadbeef">Prospekt</a></p>']);
        $changedNode = $this->createNode(['text' => '<p><a href="asset://c0ffee">Prospekt</a></p>']);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        // Without an asset repository the lookup fails; the review must still
        // answer, showing the raw targets.
        self::assertSame('asset://deadbeef', $changes['text']['original'] ?? null);
        self::assertSame('asset://c0ffee', $changes['text']['changed'] ?? null);
    }

    #[Test]
    public function renderContentChangesNamesTheFieldOfAnInvisibleTextChange(): void
    {
        $originalNode = $this->createNode(['text' => '<p>Hallo</p>']);
        $changedNode = $this->createNode(['text' => '<p >Hallo</p>']);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        self::assertSame('NOTE', $changes['text#note']['kind'] ?? null);
        self::assertSame('Text', $changes['text#note']['label'] ?? null);
        self::assertSame('change.technicalOnly', $changes['text#note']['message'] ?? null);
        self::assertSame('change.technicalOnlyHelp', $changes['text#note']['help'] ?? null);
    }

    #[Test]
    public function renderContentChangesStatesThatAnEditedNodeMatchesTheOriginalAgain(): void
    {
        $originalNode = $this->createNode(['text' => '<p>Hallo Welt</p>']);
        $changedNode = $this->createNode(['text' => '<p>Hallo Welt</p>']);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        self::assertSame(['_note'], array_keys($changes));
        self::assertSame('change.identicalToOriginal', $changes['_note']['message']);
        self::assertSame('', $changes['_note']['label']);
    }

    #[Test]
    public function renderContentChangesTreatsARebuiltDateTimeAsNoChangeAtAll(): void
    {
        $originalNode = $this->createNode(['publishDate' => new \DateTimeImmutable('2026-09-01 08:00:00')]);
        $changedNode = $this->createNode(['publishDate' => new \DateTimeImmutable('2026-09-01 08:00:00')]);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        // The two instances differ by identity only, which is no reason to
        // claim the node was changed and reverted.
        self::assertSame(['_note'], array_keys($changes));
        self::assertSame('change.identicalToOriginal', $changes['_note']['message']);
    }

    #[Test]
    public function renderContentChangesShowsAChangedDateTimeAsBeforeAndAfter(): void
    {
        $originalNode = $this->createNode(['publishDate' => new \DateTimeImmutable('2026-09-01 08:00:00')]);
        $changedNode = $this->createNode(['publishDate' => new \DateTimeImmutable('2026-09-20 08:00:00')]);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        self::assertSame(
            [
                'DATETIME', 'publishDate', 'Publish date',
                (new \DateTimeImmutable('2026-09-01 08:00:00'))->format(\DateTimeInterface::ATOM),
                (new \DateTimeImmutable('2026-09-20 08:00:00'))->format(\DateTimeInterface::ATOM),
            ],
            $this->summarize($changes['publishDate'] ?? [])
        );
    }

    #[Test]
    public function renderContentChangesShowsAReplacedImageAsMediaOnBothSides(): void
    {
        $originalNode = $this->createNode(['image' => $this->createImage('a', 'old.jpg', 'Altes Bild')]);
        $changedNode = $this->createNode(['image' => $this->createImage('b', 'new.jpg', '')]);

        $change = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode)['image'];

        self::assertSame('IMAGE', $change['kind']);
        self::assertSame(['Altes Bild', 'old.jpg'], [$change['originalMedia']['label'], $change['originalMedia']['filename']]);
        // An image without a title is known to editors by its file name.
        self::assertSame(['new.jpg', 'new.jpg'], [$change['changedMedia']['label'], $change['changedMedia']['filename']]);
    }

    #[Test]
    public function renderContentChangesShowsAMovedNodeAsAPositionAmongItsSiblings(): void
    {
        $originalNode = $this->createNode([], parent: $this->createParent('example', ['first', 'moved', 'third']));
        $changedNode = $this->createNode([], parent: $this->createParent('example', ['moved', 'first', 'third']));

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode, true);

        self::assertSame(
            ['VALUE', '_index', 'system.position', 'position.ordinalOfTotal(2, 3)', 'position.ordinalOfTotal(1, 3)'],
            $this->summarize($changes['_index'] ?? [])
        );
    }

    #[Test]
    public function renderContentChangesIgnoresASiblingThatMovedAboveTheNode(): void
    {
        $originalNode = $this->createNode([], parent: $this->createParent('example', ['moved', 'other', 'third']));
        $changedNode = $this->createNode([], parent: $this->createParent('example', ['other', 'moved', 'third']));

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode, false);

        self::assertArrayNotHasKey('_index', $changes);
    }

    #[Test]
    public function renderContentChangesCallsARecordedMoveThatKeptThePlaceAnInternalChange(): void
    {
        $originalNode = $this->createNode([], parent: $this->createParent('example', ['first', 'moved', 'third']));
        $changedNode = $this->createNode([], parent: $this->createParent('example', ['first', 'moved', 'third']));

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode, true);

        self::assertSame('NOTE', $changes['_index']['kind'] ?? null);
        self::assertSame('system.position', $changes['_index']['label'] ?? null);
        self::assertSame('position.internalOnly', $changes['_index']['message'] ?? null);
    }

    #[Test]
    public function renderContentChangesLeavesThePositionOutWhenTheNodeChangedItsParent(): void
    {
        $originalNode = $this->createNode([], parent: $this->createParent('example', ['first', 'moved']));
        $changedNode = $this->createNode([], parent: $this->createParent('other', ['moved']), path: '/sites/example/other/moved');

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode, true);

        // An ordinal within another list would suggest a reordering that never
        // happened; the changed path already states the move.
        self::assertSame(['_path'], array_keys($changes));
    }

    #[Test]
    public function renderContentChangesNamesTheFormattingOfAReformattedPassage(): void
    {
        $originalNode = $this->createNode([
            'text' => '<p>Hallo schöne Welt</p>',
            'heading' => '<p>Titel</p>',
        ]);
        $changedNode = $this->createNode([
            'text' => '<p>Hallo <strong>schöne</strong> Welt</p>',
            'heading' => '<h2>Titel</h2>',
        ]);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        self::assertSame(
            ['FORMATTING', 'text', 'Text', 'value.formatNone', 'format.bold'],
            $this->summarize($changes['text'] ?? [])
        );
        self::assertSame('formatting.detail(schöne)', $changes['text']['detail']);
        self::assertSame(
            ['FORMATTING', 'heading', 'Heading', 'value.formatNone', 'format.heading(2)'],
            $this->summarize($changes['heading'] ?? [])
        );
    }

    #[Test]
    public function renderContentChangesReportsOnlyTheFormattingWhenAWordBeforeACommaBecameBold(): void
    {
        $originalNode = $this->createNode([
            'text' => '<p>Der Einlass beginnt jeweils um 18 Uhr, der Eintritt ist frei.</p>',
        ]);
        $changedNode = $this->createNode([
            'text' => '<p>Der Einlass beginnt jeweils um <strong>18 Uhr</strong>, der Eintritt ist frei.</p>',
        ]);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        // Removing the inline tag must not leave a space behind, which would
        // let the word diff claim "Uhr," was rewritten as "Uhr ,".
        self::assertSame(['text'], array_keys($changes));
        self::assertSame('formatting.detail(18 Uhr,)', $changes['text']['detail']);
    }

    #[Test]
    public function renderContentChangesShowsTheTextOfARemovedNodeAsDeleted(): void
    {
        $originalNode = $this->createNode(['text' => '<p>Wird gelöscht</p>']);
        $changedNode = $this->createNode(['text' => '<p>Wird gelöscht</p>'], removed: true);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        self::assertSame(['text'], array_keys($changes));
        self::assertSame('TEXT', $changes['text']['kind']);
        self::assertStringContainsString(
            '<del><span class="' . WordDiffer::SCREEN_READER_CLASS . '">diff.deleted </span>Wird gelöscht</del>',
            $changes['text']['diffHtml']
        );
    }

    #[Test]
    public function renderContentChangesLabelsEveryEditedRunForScreenReaders(): void
    {
        $originalNode = $this->createNode(['text' => '<p>Der Vorverkauf startet am 15. September.</p>']);
        $changedNode = $this->createNode(['text' => '<p>Der Vorverkauf startet am 1. September.</p>']);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        // The markers carry no visible text of their own: the hidden label is
        // what tells a screen reader user which run was removed and which one
        // was added.
        self::assertSame(
            'Der Vorverkauf startet am'
            . ' <del><span class="' . WordDiffer::SCREEN_READER_CLASS . '">diff.deleted </span>15.</del>'
            . ' <ins><span class="' . WordDiffer::SCREEN_READER_CLASS . '">diff.added </span>1.</ins>'
            . ' September.',
            $changes['text']['diffHtml']
        );
    }

    #[Test]
    public function renderContentChangesSaysNothingTechnicalAboutANodeCreatedAndDeletedAtOnce(): void
    {
        $changedNode = $this->createNode(['text' => '<p>Wird gelöscht</p>'], removed: true);

        // There is no published version this content could differ from; the
        // "deleted" badge is the whole story.
        self::assertSame([], $this->createService(null)->renderContentChanges($changedNode, null));
    }

    #[Test]
    public function renderContentChangesSkipsUntouchedDefaultsOfARemovedNode(): void
    {
        $this->createNodeType('Vendor.Site:Element', ['properties' => ['spaceBelow' => ['defaultValue' => 'normal']]]);
        $originalNode = $this->createNode(['spaceBelow' => 'normal'], 'Vendor.Site:Element');
        $changedNode = $this->createNode(['spaceBelow' => 'normal'], 'Vendor.Site:Element', removed: true);

        self::assertSame([], $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode));
    }

    #[Test]
    public function renderContentChangesSaysNothingAboutAValueThatWasNeverSet(): void
    {
        $originalNode = $this->createNode(['title' => null, 'text' => '<p>Hallo</p>']);
        $changedNode = $this->createNode(['title' => '', 'text' => '<p>Hallo Welt</p>']);

        // "not set" and "empty" describe the same state, so the empty title is
        // no change a reviewer needs to read about.
        self::assertSame(['text'], array_keys($this->createService($originalNode)->renderContentChanges($changedNode, $originalNode)));
    }

    #[Test]
    public function renderContentChangesSaysNothingTechnicalAboutAnEmptyParagraphOfANewNode(): void
    {
        $changedNode = $this->createNode(['text' => '<p>&nbsp;</p>']);

        self::assertSame([], $this->createService(null)->renderContentChanges($changedNode, null));
    }

    #[Test]
    public function renderContentChangesReportsAPropertyThatWasRemovedFromTheNode(): void
    {
        $originalNode = $this->createNode(['text' => '<p>Hallo</p>', 'title' => 'Titel']);
        $changedNode = $this->createNode(['text' => '<p>Hallo</p>']);

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        self::assertSame(['title'], array_keys($changes));
        self::assertSame('TEXT', $changes['title']['kind']);
        self::assertStringContainsString('<del>', $changes['title']['diffHtml']);
        self::assertStringNotContainsString('<ins>', $changes['title']['diffHtml']);
    }

    #[Test]
    public function renderContentChangesReportsAReferenceToAnotherNodeOfTheSameName(): void
    {
        $this->createNodeType('Vendor.Site:Element', ['references' => ['related' => ['ui' => ['label' => 'Related pages']]]]);
        $originalNode = $this->createNode([], 'Vendor.Site:Element');
        $changedNode = $this->createNode([], 'Vendor.Site:Element');
        $this->references[$originalNode] = ['related' => [$this->createLabelledNode('contact-a', 'Kontakt', '/sites/example/kontakt')]];
        $this->references[$changedNode] = ['related' => [$this->createLabelledNode('contact-b', 'Kontakt', '/sites/example/service/kontakt')]];

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        self::assertSame(['related'], array_keys($changes));
        self::assertSame(
            ['VALUE', 'related', 'Related pages', 'Kontakt (/sites/example/kontakt)', 'Kontakt (/sites/example/service/kontakt)'],
            $this->summarize($changes['related'])
        );
    }

    #[Test]
    public function renderContentChangesCallsAReferenceToTheSameTargetsIdenticalToTheOriginal(): void
    {
        $this->createNodeType('Vendor.Site:Element', ['references' => ['related' => []]]);
        $originalNode = $this->createNode([], 'Vendor.Site:Element');
        $changedNode = $this->createNode([], 'Vendor.Site:Element');
        $this->references[$originalNode] = ['related' => [$this->createLabelledNode('contact', 'Kontakt')]];
        $this->references[$changedNode] = ['related' => [$this->createLabelledNode('contact', 'Kontakt')]];

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode);

        // References compare by the ids of their targets, not by the node
        // instances the subgraph returns.
        self::assertSame(['_note'], array_keys($changes));
        self::assertSame('change.identicalToOriginal', $changes['_note']['message']);
    }

    #[Test]
    public function renderContentChangesCallsAnElementInsertedAboveAnInternalChange(): void
    {
        $originalNode = $this->createNode([], parent: $this->createParent('example', ['first', 'moved']));
        $changedNode = $this->createNode([], parent: $this->createParent('example', ['first', 'neu', 'moved']));

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode, true);

        // The element still follows "first"; only the new sibling in between
        // would shift a plain ordinal.
        self::assertSame(['_index'], array_keys($changes));
        self::assertSame('position.internalOnly', $changes['_index']['message']);
    }

    #[Test]
    public function renderContentChangesCountsOnlyPagesWhenRankingAPage(): void
    {
        $this->createNodeType('Vendor.Site:Page', [], [self::createTestNodeType('Neos.Neos:Document')]);
        $originalNode = $this->createNode([], 'Vendor.Site:Page', parent: $this->createParent('example', ['main'], ['first', 'moved', 'third']));
        $changedNode = $this->createNode([], 'Vendor.Site:Page', parent: $this->createParent('example', ['main'], ['moved', 'first', 'third']));

        $changes = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode, true);

        // The page's own content collection is no sibling in the page order.
        self::assertSame(
            ['VALUE', '_index', 'system.position', 'position.ordinalOfTotal(2, 3)', 'position.ordinalOfTotal(1, 3)'],
            $this->summarize($changes['_index'] ?? [])
        );
    }

    /**
     * Every entry carries the full field set of the SDL type, so a missing key
     * cannot fail the query on a non-null field.
     */
    #[Test]
    public function everyPropertyChangeCarriesEveryFieldOfTheSchema(): void
    {
        $originalNode = $this->createNode(['text' => '<p>Alt</p>']);
        $changedNode = $this->createNode(['text' => '<p>Neu</p>']);

        $change = $this->createService($originalNode)->renderContentChanges($changedNode, $originalNode)['text'];

        self::assertSame(
            [
                'kind', 'property', 'label', 'detail', 'diffHtml', 'diffHtmlFull', 'changedText',
                'original', 'changed', 'originalMedia', 'changedMedia', 'hidden', 'message', 'help',
            ],
            array_keys($change)
        );
    }

    /**
     * The same for the change itself. `identifier` is its own field because the
     * visual compare matches it against the marker attribute, which carries the
     * node aggregate id alone.
     */
    #[Test]
    public function everyChangeCarriesEveryFieldOfTheSchema(): void
    {
        $node = $this->createNode([]);

        $change = $this->createService(null)->buildChange($node, WorkspaceName::forLive(), true, false, false, true);

        self::assertSame(
            [
                'id', 'identifier', 'nodeAddress', 'dimensions', 'nodePath', 'label', 'typeLabel',
                'isNew', 'isMoved', 'isHidden', 'isRemoved', 'lastModified', 'publishable', 'properties',
            ],
            array_keys($change)
        );
        self::assertSame('moved', $change['identifier']);
        self::assertSame('moved-' . $node->dimensionSpacePoint->hash, $change['id']);
        self::assertSame('Vendor.Site:Text', $change['typeLabel']);
    }

    #[Test]
    public function reorderedContentHasAMovedBadgeButARecordedMoveToTheSamePlaceDoesNot(): void
    {
        $original = $this->createNode([], parent: $this->createParent('example', ['first', 'moved', 'third']));
        foreach ([['moved', 'first', 'third'], ['first', 'moved', 'third']] as $order) {
            $changed = $this->createNode([], parent: $this->createParent('example', $order));

            $change = $this->createService($original)->buildChange($changed, WorkspaceName::forLive(), false, false, true, true);

            self::assertSame($order[0] === 'moved', $change['isMoved']);
        }
    }

    #[Test]
    public function linksInNewTextAreListedAlongsideTheTextDiff(): void
    {
        $changed = $this->createNode(['text' => '<p><a href="https://example.com/?q=1&amp;x=2#section">New link</a></p>']);
        foreach ([null, $this->createNode(['text' => '<p>Old text</p>'])] as $original) {
            $changes = $this->createService($original)->renderContentChanges($changed, $original);

            $links = array_values(array_filter($changes, static fn(array $change): bool => $change['kind'] === 'LINK'));
            self::assertCount(1, $links);
            self::assertSame('https://example.com/?q=1&x=2#section', $links[0]['changed']);
        }
    }

    /**
     * Publishing goes to the base workspace, so a node is new when the base
     * workspace does not know it in the node's own dimension space point, and
     * moved when it has another parent there.
     */
    #[Test]
    public function flagsAgainstBaseWorkspaceComparesWithTheNodeInTheBaseWorkspace(): void
    {
        $changed = $this->createNode([], parent: $this->createParent('herbst', ['moved']));
        $samePlace = $this->createNode([], parent: $this->createParent('herbst', ['moved']));
        $otherPlace = $this->createNode([], parent: $this->createParent('sommer', ['moved']));

        self::assertSame(['isNew' => true, 'isMoved' => false], $this->createService(null)->flagsAgainstBaseWorkspace($changed, WorkspaceName::forLive()));
        self::assertSame(['isNew' => false, 'isMoved' => false], $this->createService($samePlace)->flagsAgainstBaseWorkspace($changed, WorkspaceName::forLive()));
        self::assertSame(['isNew' => false, 'isMoved' => true], $this->createService($otherPlace)->flagsAgainstBaseWorkspace($changed, WorkspaceName::forLive()));
    }

    /**
     * @param array<int, string>|null $before asset identifiers, null for an unset property
     * @param array<int, string>|null $after
     */
    #[Test]
    #[DataProvider('assetListChanges')]
    public function comparesGalleryAssetsByIdentityAndOrder(?array $before, ?array $after, bool $removed = false): void
    {
        $identifiers = new \WeakMap();
        $assets = function (?array $ids) use ($identifiers): ?StoredValue {
            if ($ids === null) {
                return null;
            }
            return new StoredValue($ids, array_map(function (string $id) use ($identifiers): Image {
                $asset = $this->createImage($id, 'image.jpg', '');
                $identifiers[$asset] = $id;
                return $asset;
            }, $ids));
        };
        $original = $this->createNode(['images' => $assets($before)]);
        $changed = $this->createNode(['images' => $assets($after)], removed: $removed);
        $persistenceManager = $this->createMock(PersistenceManagerInterface::class);
        $persistenceManager->method('getIdentifierByObject')->willReturnCallback(
            static fn($asset) => $identifiers[$asset]
        );

        $changes = $this->createService($original, $persistenceManager)->renderContentChanges($changed, $original);

        if ($before === $after && !$removed) {
            self::assertSame(['_note'], array_keys($changes));
            self::assertSame('change.identicalToOriginal', $changes['_note']['message']);
            return;
        }
        self::assertSame(['images'], array_keys($changes));
        self::assertSame('VALUE', $changes['images']['kind']);
        self::assertNotSame($changes['images']['original'], $changes['images']['changed']);
        if (!empty($before) && !empty($after) && count($before) === count($after) && !$removed) {
            self::assertSame(implode(', ', array_map(static fn($id) => 'image.jpg (' . $id . ')', $before)), $changes['images']['original']);
            self::assertSame(implode(', ', array_map(static fn($id) => 'image.jpg (' . $id . ')', $after)), $changes['images']['changed']);
        }
        if (empty($after) || $removed) {
            self::assertSame('value.empty', $changes['images']['changed']);
        }
    }

    public static function assetListChanges(): array
    {
        return [
            'replace equally named images' => [['a'], ['b']],
            'reorder equally named images' => [['a', 'b'], ['b', 'a']],
            'add an image' => [['a'], ['a', 'b']],
            'remove an image' => [['a', 'b'], ['a']],
            'clear the gallery' => [['a'], []],
            'unset the gallery' => [['a'], null],
            'fill an empty gallery' => [[], ['a']],
            'set the gallery for the first time' => [null, ['a']],
            'same assets in different instances' => [['a', 'b'], ['a', 'b']],
            'delete the gallery' => [['a'], ['a'], true],
        ];
    }

    /**
     * The five fields every assertion here is about, in one line.
     *
     * @param array<string, mixed> $entry
     * @return array<int, mixed>
     */
    private function summarize(array $entry): array
    {
        return [
            $entry['kind'] ?? null,
            $entry['property'] ?? null,
            $entry['label'] ?? null,
            $entry['original'] ?? null,
            $entry['changed'] ?? null,
        ];
    }

    /**
     * The content repository is answered from the maps of this test. Whether
     * a node is hidden or removed, and of which type, is read from the node
     * itself as in production. The translator stand-in answers with the label
     * id, so assertions can name the label they expect.
     */
    private function createService(?Node $originalNode, ?PersistenceManagerInterface $persistenceManager = null): NodeChangeService
    {
        $nodeAccessService = $this->getMockBuilder(NodeAccessService::class)
            ->onlyMethods(['nodeType', 'label', 'nodePath', 'parent', 'children', 'findInWorkspace', 'subgraphOf'])
            ->getMock();
        $nodeAccessService->method('nodeType')->willReturnCallback(fn(Node $node): ?NodeType => $this->nodeTypes[$node->nodeTypeName->value] ?? null);
        $nodeAccessService->method('label')->willReturnCallback(fn(Node $node): string => $this->labels[$node->aggregateId->value] ?? $node->aggregateId->value);
        $nodeAccessService->method('nodePath')->willReturnCallback(fn(Node $node): string => $this->paths[$node] ?? '/sites/example/' . $node->aggregateId->value);
        $nodeAccessService->method('parent')->willReturnCallback(fn(Node $node): ?Node => $this->parents[$node] ?? null);
        $nodeAccessService->method('children')->willReturnCallback(
            fn(Node $parent, ?string $filter = null): array => $this->children[$parent][$filter === 'Neos.Neos:Document' ? 'documents' : 'content'] ?? []
        );
        $nodeAccessService->method('findInWorkspace')->willReturn($originalNode);
        $nodeAccessService->method('subgraphOf')->willReturnCallback(fn(Node $node): ContentSubgraphInterface => $this->createSubgraph($node));

        $propertyLabelService = new class extends PropertyLabelService {
            public function translate(string $id, array $arguments = [], ?int $quantity = null): string
            {
                return $arguments === [] ? $id : $id . '(' . implode(', ', $arguments) . ')';
            }
        };
        $wordDiffer = new WordDiffer();
        $this->inject($wordDiffer, 'propertyLabelService', $propertyLabelService);
        $positionService = new PositionService();
        $this->inject($positionService, 'propertyLabelService', $propertyLabelService);
        $this->inject($positionService, 'nodeAccessService', $nodeAccessService);

        $service = new NodeChangeService();
        $this->inject($service, 'nodeAccessService', $nodeAccessService);
        $this->inject($service, 'propertyLabelService', $propertyLabelService);
        $this->inject($service, 'wordDiffer', $wordDiffer);
        $this->inject($service, 'positionService', $positionService);
        $this->inject($service, 'richTextDiffer', new RichTextDiffer());
        if ($persistenceManager !== null) {
            $this->inject($service, 'persistenceManager', $persistenceManager);
        }
        return $service;
    }

    private function createSubgraph(Node $node): ContentSubgraphInterface
    {
        $subgraph = $this->createMock(ContentSubgraphInterface::class);
        $subgraph->method('findReferences')->willReturnCallback(
            fn(NodeAggregateId $id, FindReferencesFilter $filter): References => References::fromArray(array_map(
                static fn(Node $target): Reference => new Reference($target, $filter->referenceName, null),
                $this->references[$node][$filter->referenceName->value] ?? []
            ))
        );
        $subgraph->method('findNodeById')->willReturnCallback(fn(NodeAggregateId $id): ?Node => $this->linkTargets[$id->value] ?? null);
        return $subgraph;
    }

    /**
     * @param array<string, mixed> $configuration
     * @param NodeType[] $superTypes
     */
    private function createNodeType(string $name, array $configuration = [], array $superTypes = []): void
    {
        $this->nodeTypes[$name] = self::createTestNodeType($name, $configuration, $superTypes);
    }

    /**
     * The node under review, always "moved", so only the given properties,
     * type, visibility and parent can produce change entries.
     *
     * @param array<string, mixed> $properties
     */
    private function createNode(
        array $properties,
        string $nodeTypeName = 'Vendor.Site:Text',
        bool $hidden = false,
        bool $removed = false,
        ?Node $parent = null,
        ?string $path = null
    ): Node {
        $node = self::createTestNode('moved', $properties, $nodeTypeName, hidden: $hidden, removed: $removed);
        if ($parent !== null) {
            $this->parents[$node] = $parent;
        }
        if ($path !== null) {
            $this->paths[$node] = $path;
        }
        return $node;
    }

    /**
     * A node that only has to answer with a label and a path, as a link
     * target or as the target of a reference.
     */
    private function createLabelledNode(string $identifier, string $label, ?string $path = null): Node
    {
        $node = self::createTestNode($identifier);
        $this->labels[$identifier] = $label;
        if ($path !== null) {
            $this->paths[$node] = $path;
        }
        return $node;
    }

    /**
     * The children are answered per node type filter, mirroring the content
     * repository: a page lists its sub pages, a collection its elements.
     *
     * @param string[] $contentChildIdentifiers children of "!Neos.Neos:Document"
     * @param string[] $documentChildIdentifiers children of "Neos.Neos:Document"
     */
    private function createParent(string $identifier, array $contentChildIdentifiers, array $documentChildIdentifiers = []): Node
    {
        $parent = self::createTestNode($identifier);
        $this->children[$parent] = [
            'content' => array_map(static fn(string $id): Node => self::createTestNode($id), $contentChildIdentifiers),
            'documents' => array_map(static fn(string $id): Node => self::createTestNode($id), $documentChildIdentifiers),
        ];
        return $parent;
    }

    private function createImage(string $identifier, string $filename, string $title): Image
    {
        $resource = $this->createMock(PersistentResource::class);
        $resource->method('getFilename')->willReturn($filename);
        $image = $this->createMock(Image::class);
        $image->method('getResource')->willReturn($resource);
        $image->method('getTitle')->willReturn($title);
        return $image;
    }
}
