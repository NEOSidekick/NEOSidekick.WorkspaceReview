<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Controller\Module\Management;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Mvc\ActionResponse;
use Neos\Flow\Mvc\Exception\StopActionException;
use Neos\Flow\Mvc\View\ViewInterface;
use Neos\Flow\Property\PropertyMapper;
use Neos\Flow\Property\PropertyMappingConfiguration;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Flow\Package\PackageManager;
use Neos\FluidAdaptor\View\StandaloneView;
use Neos\FluidAdaptor\View\TemplatePaths;
use Neos\FluidAdaptor\View\TemplateView;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Service\PublishingService;
use NEOSidekick\WorkspaceReview\Controller\Module\Management\WorkspacesController;
use NEOSidekick\WorkspaceReview\Domain\Publishing\PublishingDependencies;
use NEOSidekick\WorkspaceReview\Domain\Service\PopupResultStore;
use NEOSidekick\WorkspaceReview\Domain\Service\PublishingDependencyService;
use NEOSidekick\WorkspaceReview\Domain\Service\PublishingErrorStore;

class WorkspacesControllerTest extends UnitTestCase
{
    /**
     * @test
     * @dataProvider visualCompareConfigurations
     */
    public function resolvesVisualCompareFromPackageDetectionUnlessExplicitlyOverridden($configured, bool $zebra, bool $expected): void
    {
        $controller = $this->createController();
        $packageManager = $this->createMock(PackageManager::class);
        $packageManager->method('isPackageAvailable')->with('Networkteam.Neos.Next')->willReturn($zebra);
        $this->inject($controller, 'packageManager', $packageManager);
        $this->inject($controller, 'frontendConfiguration', [
            'NEOSidekick.WorkspaceReview' => ['visualCompare' => $configured, 'otherFeature' => 'preserved'],
        ]);

        self::assertSame([
            'visualCompare' => $expected,
            'otherFeature' => 'preserved',
        ], $controller->getFrontendConfigurationForTest());
    }

    public static function visualCompareConfigurations(): array
    {
        return [
            'automatic Fusion' => [null, false, true],
            'automatic Zebra' => [null, true, false],
            'explicit enable on Zebra' => [true, true, true],
            'explicit disable on Fusion' => [false, false, false],
            'invalid value uses detection' => ['true', true, false],
        ];
    }

    /**
     * @test
     */
    public function collectDocumentsCombinesBothArgumentsWithoutBlanksAndRepetitions(): void
    {
        self::assertSame(
            ['/sites/site/a@user-admin;language=de', '/sites/site/b', '/sites/site/c'],
            $this->createController()->collectDocumentsForTest(
                '/sites/site/a@user-admin;language=de',
                [' /sites/site/b ', '', '/sites/site/a@user-admin;language=de', ['nested'], '/sites/site/c']
            )
        );
        self::assertSame([], $this->createController()->collectDocumentsForTest(null, []));
        self::assertSame(['/sites/site/a'], $this->createController()->collectDocumentsForTest('/sites/site/a', []));
    }

    /**
     * @test
     */
    public function aPartialActionReturnsToTheFilteredReviewInBothPresentations(): void
    {
        $workspace = $this->createMock(Workspace::class);
        foreach ([false, true] as $popup) {
            $controller = $this->createController();
            $controller->prepareForTest($workspace, ['/sites/site/a'], $popup, null);
            $expected = ['workspace' => $workspace, 'documents' => ['/sites/site/a']];
            if ($popup) {
                $expected['presentation'] = 'popup';
            }
            self::assertSame(
                ['show', $expected],
                $controller->redirectToReviewForTest('show', null, ['workspace' => $workspace])
            );
        }
    }

    /**
     * @test
     */
    public function anActionReturnsToTheReviewOfItsSubtree(): void
    {
        $workspace = $this->createMock(Workspace::class);
        $controller = $this->createController();
        $controller->prepareForTest($workspace, ['/sites/site/a'], true, null, '/sites/site-b');
        self::assertSame(
            ['show', ['workspace' => $workspace, 'documents' => ['/sites/site/a'], 'subtree' => '/sites/site-b', 'presentation' => 'popup']],
            $controller->redirectToReviewForTest('show', null, ['workspace' => $workspace])
        );
    }

    /**
     * @test
     */
    public function onlyThePopupReturnsToTheReviewAfterTheWholeWorkspaceWasPublished(): void
    {
        $workspace = $this->createMock(Workspace::class);
        $controller = $this->createController();
        $controller->prepareForTest($workspace, [], false, null);
        self::assertSame(['index', []], $controller->redirectToReviewForTest('index', null, []));

        $controller = $this->createController();
        $controller->prepareForTest($workspace, [], true, null);
        self::assertSame(
            ['show', ['workspace' => $workspace, 'presentation' => 'popup']],
            $controller->redirectToReviewForTest('index', null, [])
        );
    }

    /**
     * @test
     */
    public function thePopupResultIsStoredOnlyWhenTheActionRedirectsAndOnlyOnce(): void
    {
        $workspace = $this->createMock(Workspace::class);
        $store = new PopupResultStore();
        $controller = $this->createController();
        $this->inject($controller, 'popupResultStore', $store);
        $controller->prepareForTest($workspace, [], true, ['resultId' => 'r1']);

        self::assertSame([], $store->takeAll());
        $controller->redirectToReviewForTest('show', null, []);
        $controller->redirectToReviewForTest('show', null, []);
        self::assertSame([['resultId' => 'r1']], $store->takeAll());
        self::assertSame([], $store->takeAll());
    }

    /**
     * @test
     */
    public function redirectsElsewhereAreLeftAlone(): void
    {
        $controller = $this->createController();
        self::assertSame(['index', []], $controller->redirectToReviewForTest('index', null, []));
        $controller->prepareForTest($this->createMock(Workspace::class), [], true, null);
        self::assertSame(['index', []], $controller->redirectToReviewForTest('index', 'Other', []));
    }

    /**
     * The bug this guards against: another package's view configuration won and
     * declared no layout root, so Fluid derived the module layout from this
     * package - which ships none - and the module failed to render.
     *
     * @test
     */
    public function initializeViewGivesTheViewEveryRootPathItNeedsToRender(): void
    {
        $templatePaths = $this->createTemplatePaths(
            ['resource://Flownative.WorkspacePreview/Private/Templates'],
            [],
            []
        );

        $this->createController()->initializeViewForTest($this->createViewWithPaths($templatePaths));

        self::assertContains('resource://Neos.Neos/Private/Layouts', $templatePaths->getLayoutRootPaths());
        self::assertContains('resource://Neos.Neos/Private/Partials', $templatePaths->getPartialRootPaths());
        self::assertContains('resource://Neos.Neos/Private/Templates', $templatePaths->getTemplateRootPaths());
        // The template of the package that won the configuration stays reachable.
        self::assertContains('resource://Flownative.WorkspacePreview/Private/Templates', $templatePaths->getTemplateRootPaths());
    }

    /**
     * @test
     */
    public function initializeViewLetsThisPackageResolveItsOwnTemplatesFirst(): void
    {
        $templatePaths = $this->createTemplatePaths(
            ['resource://Neos.Neos/Private/Templates'],
            ['resource://Neos.Neos/Private/Partials'],
            ['resource://Neos.Neos/Private/Layouts']
        );

        $this->createController()->initializeViewForTest($this->createViewWithPaths($templatePaths));

        // Fluid takes the first match, so this package has to come first.
        self::assertSame('resource://NEOSidekick.WorkspaceReview/Private/Templates', $templatePaths->getTemplateRootPaths()[0]);
        self::assertSame('resource://NEOSidekick.WorkspaceReview/Private/Partials', $templatePaths->getPartialRootPaths()[0]);
    }

    /**
     * A view configuration may name any view class. StandaloneView does not
     * extend TemplateView but carries the same template paths, including the
     * package-derived layout path that fails.
     *
     * @test
     */
    public function initializeViewAlsoCorrectsAViewThatIsNotTheDefaultTemplateView(): void
    {
        $templatePaths = $this->createTemplatePaths([], [], []);
        $view = $this->getMockBuilder(StandaloneView::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTemplatePaths', 'assign'])
            ->getMock();
        $view->method('getTemplatePaths')->willReturn($templatePaths);

        $this->createController()->initializeViewForTest($view);

        self::assertContains('resource://Neos.Neos/Private/Layouts', $templatePaths->getLayoutRootPaths());
    }

    /**
     * A view that is not template based has no root paths to correct.
     *
     * @test
     */
    public function initializeViewLeavesAViewWithoutTemplatePathsAlone(): void
    {
        $view = $this->createMock(ViewInterface::class);
        $view->expects(self::once())->method('assign')->with('moduleConfiguration');

        $this->createController()->initializeViewForTest($view);
    }

    /**
     * @test
     */
    public function completeRootPathsGuaranteesTheNeosLayoutPathWhenNoneWasConfigured(): void
    {
        // The failing case: another package's view configuration won and
        // carries no layout root, so Fluid would look for the module layout
        // inside this package, which ships none.
        self::assertSame(
            ['resource://Neos.Neos/Private/Layouts'],
            $this->createController()->completeRootPathsForTest([], 'Layouts', false)
        );
    }

    /**
     * @test
     */
    public function completeRootPathsKeepsPathsContributedByOtherPackages(): void
    {
        // A package overriding an action this package does not touch must keep
        // its template; this one only claims precedence for its own files.
        self::assertSame(
            [
                'resource://NEOSidekick.WorkspaceReview/Private/Templates',
                'resource://Flownative.WorkspacePreview/Private/Templates',
                'resource://Neos.Neos/Private/Templates',
            ],
            $this->createController()->completeRootPathsForTest(
                [
                    'resource://Flownative.WorkspacePreview/Private/Templates',
                    'resource://Neos.Neos/Private/Templates',
                ],
                'Templates'
            )
        );
    }

    /**
     * @test
     */
    public function completeRootPathsDoesNotRepeatAPathThatIsAlreadyConfigured(): void
    {
        self::assertSame(
            [
                'resource://NEOSidekick.WorkspaceReview/Private/Partials',
                'resource://Neos.Neos/Private/Partials',
            ],
            $this->createController()->completeRootPathsForTest(
                ['resource://NEOSidekick.WorkspaceReview/Private/Partials'],
                'Partials'
            )
        );
    }

    /**
     * @return array<string, array{string, bool, bool, bool, bool}>
     */
    public static function workspaceActionCases(): array
    {
        // action, may read, may manage, may publish to the base workspace, action runs
        return [
            'show without access' => ['show', false, false, true, false],
            'show a readable workspace' => ['show', true, false, false, true],
            'show a managed workspace' => ['show', false, true, false, true],
            'rebase onto a workspace without access' => ['rebaseAndRedirect', false, false, true, false],
            'rebase onto a readable workspace' => ['rebaseAndRedirect', true, false, false, true],

            'edit a workspace that is only readable' => ['edit', true, false, true, false],
            'edit a managed workspace' => ['edit', false, true, false, true],
            'update a workspace that is only readable' => ['update', true, false, true, false],
            'update a managed workspace' => ['update', false, true, false, true],
            'delete a workspace that is only readable' => ['delete', true, false, true, false],
            'delete a managed workspace' => ['delete', false, true, false, true],

            'discard a workspace without access' => ['discardWorkspace', false, false, true, false],
            'discard a readable workspace' => ['discardWorkspace', true, false, false, true],
            'discard a node without access' => ['discardNode', false, false, true, false],
            'discard a node of a readable workspace' => ['discardNode', true, false, false, true],
            'discard nodes without access' => ['discardNodes', false, false, true, false],
            'discard nodes of a readable workspace' => ['discardNodes', true, false, false, true],

            'publish a workspace without access' => ['publishWorkspace', false, false, true, false],
            'publish a workspace without publishing to its base' => ['publishWorkspace', true, false, false, false],
            'publish a readable workspace' => ['publishWorkspace', true, false, true, true],
            'publish a managed workspace' => ['publishWorkspace', false, true, true, true],
            'publish a node without access' => ['publishNode', false, false, true, false],
            'publish a node without publishing to the base' => ['publishNode', true, false, false, false],
            'publish a node of a readable workspace' => ['publishNode', true, false, true, true],
            'publish nodes without access' => ['publishNodes', false, false, true, false],
            'publish nodes without publishing to the base' => ['publishNodes', true, false, false, false],
            'publish nodes of a readable workspace' => ['publishNodes', true, false, true, true],
        ];
    }

    /**
     * @test
     * @dataProvider workspaceActionCases
     */
    public function workspaceActionsRunOnlyWithTheRightsTheModuleOffersThemFor(
        string $action,
        bool $canRead,
        bool $canManage,
        bool $canPublishToBase,
        bool $runs
    ): void {
        $actionRan = new \LogicException('The action ran.');
        $baseWorkspace = $this->createMock(Workspace::class);
        $workspace = $this->createWorkspace($baseWorkspace, $actionRan);
        $node = $this->createMock(NodeInterface::class);
        $node->method('getWorkspace')->willReturn($workspace);
        $controller = $this->createControllerWithRights($actionRan, $node, [
            'read' => $canRead ? [$workspace] : [],
            'manage' => $canManage ? [$workspace] : [],
            'publish' => $canPublishToBase ? [$baseWorkspace] : [],
        ]);

        if ($runs) {
            $this->expectExceptionObject($actionRan);
        } else {
            $this->expectException(AccessDeniedException::class);
        }
        match ($action) {
            'show' => $controller->showAction($workspace),
            'rebaseAndRedirect' => $controller->rebaseAndRedirectAction($node, $workspace),
            'edit' => $controller->editAction($workspace),
            'update' => $controller->updateAction($workspace),
            'delete' => $controller->deleteAction($workspace),
            'discardWorkspace' => $controller->discardWorkspaceAction($workspace),
            'discardNode' => $controller->discardNodeAction($node, $workspace),
            'discardNodes' => $controller->publishOrDiscardNodesAction(['/sites/site@review'], 'discard', $workspace),
            'publishWorkspace' => $controller->publishWorkspaceAction($workspace),
            'publishNode' => $controller->publishNodeAction($node, $workspace),
            'publishNodes' => $controller->publishOrDiscardNodesAction(['/sites/site@review'], 'publish', $workspace),
        };
    }

    /**
     * A new subpage posted without its new parent page is refused as a whole:
     * nothing is published, and the review learns which page is missing.
     *
     * @test
     */
    public function anIncompleteSelectionIsRefusedBeforeAnythingIsPublished(): void
    {
        $actionRan = new \LogicException('The action ran.');
        $baseWorkspace = $this->createMock(Workspace::class);
        $workspace = $this->createWorkspace($baseWorkspace, $actionRan);
        $node = $this->createMock(NodeInterface::class);
        $node->method('getWorkspace')->willReturn($workspace);
        $node->method('getContextPath')->willReturn('child@review');
        $controller = $this->createControllerWithRights($actionRan, $node, [
            'read' => [$workspace],
            'manage' => [],
            'publish' => [$baseWorkspace],
        ]);
        $dependencyService = $this->createMock(PublishingDependencyService::class);
        $dependencyService->method('forWorkspace')->willReturn(new PublishingDependencies([
            ['id' => 'parent', 'label' => 'Parent', 'nodePath' => '/sites/site/parent', 'dimensions' => '', 'isNewOrMoved' => true, 'changes' => [
                ['contextPath' => 'parent@review', 'nodePath' => '/sites/site/parent', 'isNewOrMoved' => true],
            ]],
            ['id' => 'child', 'label' => 'Child', 'nodePath' => '/sites/site/parent/child', 'dimensions' => '', 'isNewOrMoved' => true, 'changes' => [
                ['contextPath' => 'child@review', 'nodePath' => '/sites/site/parent/child', 'isNewOrMoved' => true],
            ]],
        ]));
        $this->inject($controller, 'publishingDependencyService', $dependencyService);
        $errorStore = new PublishingErrorStore();
        $this->inject($controller, 'publishingErrorStore', $errorStore);
        $request = $this->createMock(ActionRequest::class);
        $request->method('hasArgument')->willReturn(false);
        $this->inject($controller, 'request', $request);

        try {
            $controller->publishOrDiscardNodesAction(['child@review'], 'publish', $workspace);
            self::fail('The action did not stop.');
        } catch (StopActionException $exception) {
        }

        self::assertSame(
            ['kind' => 'missingDependencies', 'action' => 'publish', 'pages' => [['id' => 'parent', 'label' => 'Parent']], 'selection' => ['child@review']],
            $errorStore->take()
        );
    }

    /**
     * A moved page posted without the subpage that moved along with it is
     * refused as well: the subpage would stay behind in the workspace.
     *
     * @test
     */
    public function aMovedPageWithoutItsMovedSubpageIsRefusedBeforeAnythingIsPublished(): void
    {
        $actionRan = new \LogicException('The action ran.');
        $baseWorkspace = $this->createMock(Workspace::class);
        $workspace = $this->createWorkspace($baseWorkspace, $actionRan);
        $node = $this->createMock(NodeInterface::class);
        $node->method('getWorkspace')->willReturn($workspace);
        $node->method('getContextPath')->willReturn('parent@review');
        $controller = $this->createControllerWithRights($actionRan, $node, [
            'read' => [$workspace],
            'manage' => [],
            'publish' => [$baseWorkspace],
        ]);
        $dependencyService = $this->createMock(PublishingDependencyService::class);
        $dependencyService->method('forWorkspace')->willReturn(new PublishingDependencies([
            ['id' => 'parent', 'label' => 'Parent', 'nodePath' => '/sites/site/new/parent', 'basePath' => '/sites/site/old/parent', 'dimensions' => '', 'isNewOrMoved' => true, 'changes' => [
                ['contextPath' => 'parent@review', 'nodePath' => '/sites/site/new/parent', 'isNewOrMoved' => true],
            ]],
            ['id' => 'child', 'label' => 'Child', 'nodePath' => '/sites/site/new/parent/child', 'basePath' => '/sites/site/old/parent/child', 'dimensions' => '', 'isNewOrMoved' => true, 'changes' => [
                ['contextPath' => 'child@review', 'nodePath' => '/sites/site/new/parent/child', 'isNewOrMoved' => true],
            ]],
        ]));
        $this->inject($controller, 'publishingDependencyService', $dependencyService);
        $errorStore = new PublishingErrorStore();
        $this->inject($controller, 'publishingErrorStore', $errorStore);
        $request = $this->createMock(ActionRequest::class);
        $request->method('hasArgument')->willReturn(false);
        $this->inject($controller, 'request', $request);

        try {
            $controller->publishOrDiscardNodesAction(['parent@review'], 'publish', $workspace);
            self::fail('The action did not stop.');
        } catch (StopActionException $exception) {
        }

        self::assertSame(
            ['kind' => 'missingDependencies', 'action' => 'publish', 'pages' => [['id' => 'child', 'label' => 'Child']], 'selection' => ['parent@review']],
            $errorStore->take()
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nodeActions(): array
    {
        return [
            'discard nodes' => ['discardNodes'],
            'publish nodes' => ['publishNodes'],
            'discard a node' => ['discardNode'],
            'publish a node' => ['publishNode'],
        ];
    }

    /**
     * @test
     * @dataProvider nodeActions
     */
    public function nodesOfAWorkspaceWithoutAccessCannotBeSmuggledIntoAnAccessibleReview(string $action): void
    {
        $actionRan = new \LogicException('The action ran.');
        $baseWorkspace = $this->createMock(Workspace::class);
        $reviewedWorkspace = $this->createWorkspace($baseWorkspace, $actionRan);
        $foreignWorkspace = $this->createWorkspace($baseWorkspace, $actionRan);
        $foreignNode = $this->createMock(NodeInterface::class);
        $foreignNode->method('getWorkspace')->willReturn($foreignWorkspace);
        $controller = $this->createControllerWithRights($actionRan, $foreignNode, [
            'read' => [$reviewedWorkspace],
            'manage' => [$reviewedWorkspace],
            'publish' => [$baseWorkspace],
        ]);

        $this->expectException(AccessDeniedException::class);
        match ($action) {
            'discardNodes' => $controller->publishOrDiscardNodesAction(['/sites/site@foreign'], 'discard', $reviewedWorkspace),
            'publishNodes' => $controller->publishOrDiscardNodesAction(['/sites/site@foreign'], 'publish', $reviewedWorkspace),
            'discardNode' => $controller->discardNodeAction($foreignNode, $reviewedWorkspace),
            'publishNode' => $controller->publishNodeAction($foreignNode, $reviewedWorkspace),
        };
    }

    /**
     * @return array<string, array{mixed, string|null}>
     */
    public static function reviewLinkWorkspaces(): array
    {
        return [
            'no workspace' => [null, 'missing'],
            'an empty name' => ['', 'missing'],
            'a blank name' => ['  ', 'missing'],
            'an empty identity' => [['__identity' => ''], 'missing'],
            'an identity that is no name' => [['__identity' => ['nested']], 'missing'],
            'properties without identity' => [['name' => 'readable'], 'missing'],
            'a workspace that does not exist' => ['gone', 'notReviewable'],
            'a workspace the user may not read' => ['foreign', 'notReviewable'],
            'the identity of a workspace the user may not read' => [['__identity' => 'foreign'], 'notReviewable'],
            'a readable workspace by name' => ['readable', null],
            'a readable workspace by identity' => [['__identity' => 'readable'], null],
            'a managed workspace' => [['__identity' => 'managed'], null],
        ];
    }

    /**
     * @test
     * @dataProvider reviewLinkWorkspaces
     * @param mixed $argument
     */
    public function aReviewLinkLeadsToTheReviewOnlyWithAWorkspaceTheUserMayReview($argument, ?string $expectedReason): void
    {
        $controller = $this->createControllerForReviewLinks($argument);
        $controller->initializeShowActionForTest();

        self::assertSame(
            $expectedReason === null ? null : ['unavailable', ['reason' => $expectedReason, 'presentation' => 'popup']],
            $controller->forwardedForTest
        );
    }

    /**
     * @test
     */
    public function aWorkspaceAlreadyMappedToAnObjectIsCheckedLikeItsName(): void
    {
        $controller = $this->createControllerForReviewLinks(null);
        self::assertNull($controller->unavailableReasonForTest($controller->workspacesForTest['readable']));
        self::assertSame('notReviewable', $controller->unavailableReasonForTest($controller->workspacesForTest['foreign']));
    }

    /**
     * @return array<string, array{string, string|null, int, string, string}>
     */
    public static function unavailableCases(): array
    {
        return [
            'missing workspace' => ['missing', null, 400, 'missing', ''],
            'missing workspace in a popup' => ['missing', 'popup', 400, 'missing', 'popup'],
            'unreviewable workspace' => ['notReviewable', null, 404, 'notReviewable', ''],
            'unreviewable workspace in a popup' => ['notReviewable', 'popup', 404, 'notReviewable', 'popup'],
            'an unknown reason reads as unreviewable' => ['workspace user-b is private', 'other', 404, 'notReviewable', ''],
        ];
    }

    /**
     * @test
     * @dataProvider unavailableCases
     */
    public function anUnavailableReviewTellsWhyWithoutNamingTheWorkspace(
        string $reason,
        ?string $presentation,
        int $expectedStatus,
        string $expectedReason,
        string $expectedPresentation
    ): void {
        $controller = $this->createControllerForReviewLinks(null);
        $response = new ActionResponse();
        $view = $this->createMock(ViewInterface::class);
        $view->expects(self::once())->method('assignMultiple')->with([
            'reason' => $expectedReason,
            'presentation' => $expectedPresentation,
            'indexUri' => 'uri:index',
        ]);
        $this->inject($controller, 'response', $response);
        $this->inject($controller, 'view', $view);

        $controller->unavailableAction($reason, $presentation);

        self::assertSame($expectedStatus, $response->getStatusCode());
    }

    /**
     * A controller that resolves the workspaces "readable", "managed" and
     * "foreign" (neither readable nor managed) and records where it forwards
     * to instead of forwarding. The request is opened as a popup.
     *
     * @param mixed $workspaceArgument
     */
    private function createControllerForReviewLinks($workspaceArgument): WorkspacesController
    {
        $workspaces = [];
        foreach (['readable', 'managed', 'foreign'] as $name) {
            $workspaces[$name] = $this->createMock(Workspace::class);
            $workspaces[$name]->method('getName')->willReturn($name);
        }
        $workspaceRepository = $this->getMockBuilder(WorkspaceRepository::class)
            ->disableOriginalConstructor()
            ->addMethods(['findOneByName'])
            ->getMock();
        $workspaceRepository->method('findOneByName')
            ->willReturnCallback(static fn (string $name): ?Workspace => $workspaces[$name] ?? null);
        $userService = $this->createMock(UserService::class);
        $userService->method('currentUserCanReadWorkspace')
            ->willReturnCallback(static fn (Workspace $workspace): bool => $workspace === $workspaces['readable']);
        $userService->method('currentUserCanManageWorkspace')
            ->willReturnCallback(static fn (Workspace $workspace): bool => $workspace === $workspaces['managed']);
        $arguments = ['presentation' => 'popup'];
        if ($workspaceArgument !== null) {
            $arguments['workspace'] = $workspaceArgument;
        }
        $request = $this->createMock(ActionRequest::class);
        $request->method('hasArgument')->willReturnCallback(static fn (string $name): bool => array_key_exists($name, $arguments));
        $request->method('getArgument')->willReturnCallback(static fn (string $name) => $arguments[$name]);

        $controller = new class extends WorkspacesController {
            /** @var array{string, array}|null */
            public $forwardedForTest = null;

            /** @var array<string, Workspace> */
            public $workspacesForTest = [];

            public function __construct()
            {
            }

            public function initializeShowActionForTest(): void
            {
                $this->initializeShowAction();
            }

            /**
             * @param mixed $argument
             */
            public function unavailableReasonForTest($argument): ?string
            {
                return $this->unavailableReason($argument);
            }

            protected function forward($actionName, $controllerName = null, $packageKey = null, array $arguments = [])
            {
                $this->forwardedForTest = [$actionName, $arguments];
            }

            protected function buildModuleUri(string $actionName, array $arguments): string
            {
                return 'uri:' . $actionName;
            }
        };
        $controller->workspacesForTest = $workspaces;
        $this->inject($controller, 'workspaceRepository', $workspaceRepository);
        $this->inject($controller, 'userService', $userService);
        $this->inject($controller, 'request', $request);

        return $controller;
    }

    /**
     * A workspace whose own data the controller reads only once an action
     * runs: the access check has to be decided before that.
     */
    private function createWorkspace(Workspace $baseWorkspace, \Throwable $actionRan): Workspace
    {
        $workspace = $this->createMock(Workspace::class);
        $workspace->method('getName')->willReturn('review');
        $workspace->method('getBaseWorkspace')->willReturn($baseWorkspace);
        $workspace->method('getTitle')->willThrowException($actionRan);
        $workspace->method('isPersonalWorkspace')->willThrowException($actionRan);

        return $workspace;
    }

    /**
     * A controller whose collaborators beyond the access check all throw
     * $actionRan, so a test tells "denied" from "the action went ahead".
     *
     * @param array{read: Workspace[], manage: Workspace[], publish: Workspace[]} $rights
     */
    private function createControllerWithRights(\Throwable $actionRan, NodeInterface $postedNode, array $rights): WorkspacesController
    {
        $userService = $this->createMock(UserService::class);
        $userService->method('currentUserCanReadWorkspace')
            ->willReturnCallback(static fn (Workspace $workspace): bool => in_array($workspace, $rights['read'], true));
        $userService->method('currentUserCanManageWorkspace')
            ->willReturnCallback(static fn (Workspace $workspace): bool => in_array($workspace, $rights['manage'], true));
        $userService->method('currentUserCanPublishToWorkspace')
            ->willReturnCallback(static fn (Workspace $workspace): bool => in_array($workspace, $rights['publish'], true));

        $publishingService = $this->createMock(PublishingService::class);
        foreach (['publishNode', 'discardNode', 'discardNodes', 'getUnpublishedNodes', 'getUnpublishedNodesCount'] as $method) {
            $publishingService->method($method)->willThrowException($actionRan);
        }
        $view = $this->createMock(ViewInterface::class);
        $view->method('assign')->willThrowException($actionRan);
        $view->method('assignMultiple')->willThrowException($actionRan);
        $request = $this->createMock(ActionRequest::class);
        $request->method('hasArgument')->willThrowException($actionRan);
        $securityContext = $this->createMock(SecurityContext::class);
        $securityContext->method('getAccount')->willThrowException($actionRan);
        $propertyMapper = $this->createMock(PropertyMapper::class);
        $propertyMapper->method('buildPropertyMappingConfiguration')->willReturn(new PropertyMappingConfiguration());
        $propertyMapper->method('convert')->willReturn($postedNode);

        $controller = $this->createController();
        $this->inject($controller, 'userService', $userService);
        $this->inject($controller, 'publishingService', $publishingService);
        $this->inject($controller, 'view', $view);
        $this->inject($controller, 'request', $request);
        $this->inject($controller, 'securityContext', $securityContext);
        $this->inject($controller, 'propertyMapper', $propertyMapper);
        $dependencyService = $this->createMock(PublishingDependencyService::class);
        $dependencyService->method('forWorkspace')->willReturn(new PublishingDependencies([]));
        $this->inject($controller, 'publishingDependencyService', $dependencyService);

        return $controller;
    }

    /**
     * Records what the controller sets without touching the filesystem: the
     * real TemplatePaths validates each path through the resource:// stream
     * wrapper, which is not registered in a unit test.
     */
    private function createTemplatePaths(array $templates, array $partials, array $layouts): TemplatePaths
    {
        return new class ($templates, $partials, $layouts) extends TemplatePaths {
            private array $templates;
            private array $partials;
            private array $layouts;

            public function __construct(array $templates, array $partials, array $layouts)
            {
                $this->templates = $templates;
                $this->partials = $partials;
                $this->layouts = $layouts;
            }

            public function getTemplateRootPaths()
            {
                return $this->templates;
            }

            public function setTemplateRootPaths(array $templateRootPaths)
            {
                $this->templates = $templateRootPaths;
            }

            public function getPartialRootPaths()
            {
                return $this->partials;
            }

            public function setPartialRootPaths(array $partialRootPaths)
            {
                $this->partials = $partialRootPaths;
            }

            public function getLayoutRootPaths()
            {
                return $this->layouts;
            }

            public function setLayoutRootPaths(array $layoutRootPaths)
            {
                $this->layouts = $layoutRootPaths;
            }
        };
    }

    private function createViewWithPaths(TemplatePaths $templatePaths): TemplateView
    {
        $view = $this->getMockBuilder(TemplateView::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTemplatePaths', 'assign'])
            ->getMock();
        $view->method('getTemplatePaths')->willReturn($templatePaths);

        return $view;
    }

    /**
     * The controller is exercised through an anonymous subclass, because a
     * unit test has neither Flow's dependency injection nor a request.
     */
    private function createController(): WorkspacesController
    {
        return new class extends WorkspacesController {
            public function __construct()
            {
            }

            public function completeRootPathsForTest(array $configuredPaths, string $type, bool $includeOwnPath = true): array
            {
                return $this->completeRootPaths($configuredPaths, $type, $includeOwnPath);
            }

            public function collectDocumentsForTest(?string $document, array $documents): array
            {
                return $this->collectDocuments($document, $documents);
            }

            public function getFrontendConfigurationForTest(): array
            {
                return $this->getFrontendConfiguration();
            }

            public function initializeViewForTest(ViewInterface $view): void
            {
                $this->initializeView($view);
            }

            protected function redirect($actionName, $controllerName = null, $packageKey = null, array $arguments = [], $delay = 0, $statusCode = 303, $format = null)
            {
                throw new StopActionException();
            }

            public function prepareForTest(Workspace $workspace, array $documents, bool $popup, ?array $result, ?string $subtree = null): void
            {
                $this->reviewRedirect = ['workspace' => $workspace, 'documents' => $documents, 'subtree' => $subtree, 'popup' => $popup];
                $this->pendingPopupResult = $result;
            }

            public function redirectToReviewForTest(string $actionName, ?string $controllerName, array $arguments): array
            {
                return $this->redirectToReview($actionName, $controllerName, $arguments);
            }
        };
    }
}
