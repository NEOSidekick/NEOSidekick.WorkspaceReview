<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Controller\Module\Management;

require_once __DIR__ . '/../../../CreatesNodes.php';

use GuzzleHttp\Psr7\ServerRequest;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Feature\Security\AuthProviderInterface;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\ConflictingEvents;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\Exception\PartialWorkspaceRebaseFailed;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphReadModelInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceStatus;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Mvc\ActionResponse;
use Neos\Flow\Mvc\Exception\StopActionException;
use Neos\Flow\Mvc\Routing\UriBuilder;
use Neos\Flow\Mvc\View\ViewInterface;
use Neos\Flow\Package\PackageManager;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\Domain\Model\SiteNodeName;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\FrontendRouting\SiteDetection\SiteDetectionResult;
use NEOSidekick\WorkspaceReview\Controller\Module\Management\WorkspaceReviewController;
use NEOSidekick\WorkspaceReview\Domain\Service\NodeAccessService;
use NEOSidekick\WorkspaceReview\Domain\Publishing\PublishingDependencies;
use NEOSidekick\WorkspaceReview\Domain\Service\PopupResultStore;
use NEOSidekick\WorkspaceReview\Domain\Service\PublishingDependencyService;
use NEOSidekick\WorkspaceReview\Domain\Service\PublishingErrorStore;
use NEOSidekick\WorkspaceReview\Domain\Service\WorkspaceAccessService;
use NEOSidekick\WorkspaceReview\Tests\Unit\CreatesNodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class WorkspaceReviewControllerTest extends UnitTestCase
{
    use CreatesNodes;

    #[Test]
    #[DataProvider('visualCompareConfigurations')]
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

    #[Test]
    public function collectDocumentsCombinesBothArgumentsWithoutBlanksAndRepetitions(): void
    {
        $address = NodeAddress::fromNode(self::createTestNode('a'))->toJson();
        $controller = $this->createController();

        self::assertSame(
            [$address, 'b', 'c'],
            $controller->collectDocumentsForTest($address, [' b ', '', $address, ['nested'], 'c'])
        );
        self::assertSame([], $controller->collectDocumentsForTest(null, []));
        self::assertSame(['a'], $controller->collectDocumentsForTest('a', []));
    }

    /**
     * A node address narrows the review to the page in one dimension space
     * point, a plain node aggregate id to the page in all of them.
     */
    #[Test]
    public function resolveDocumentFiltersTellsNodeAddressesFromAggregateIds(): void
    {
        $page = self::createTestNode('page', dimensions: ['language' => 'en']);

        self::assertSame(
            [
                ['identifier' => 'page', 'dimensions' => $page->dimensionSpacePoint->hash],
                ['identifier' => 'other-page', 'dimensions' => null],
            ],
            $this->createController()->resolveDocumentFiltersForTest([NodeAddress::fromNode($page)->toJson(), '{"broken', 'other-page'])
        );
    }

    #[Test]
    public function aPublishingActionReturnsToTheFilteredReviewInBothPresentations(): void
    {
        foreach ([false, true] as $popup) {
            $uriBuilder = $this->createMock(UriBuilder::class);
            $expected = ['workspace' => 'review', 'documents' => ['page']] + ($popup ? ['presentation' => 'popup'] : []);
            $uriBuilder->expects(self::once())->method('uriFor')->with('show', $expected)->willReturn('/review');
            $controller = $this->createController();
            $this->inject($controller, 'uriBuilder', $uriBuilder);

            $location = $this->redirectLocation(fn() => $controller->redirectToReviewForTest($this->createWorkspace('review'), ['documents' => ['page'], 'subtree' => null, 'popup' => $popup], null));

            self::assertSame('/review', $location);
        }
    }

    #[Test]
    public function aPublishingActionReturnsToTheReviewOfItsSubtree(): void
    {
        $uriBuilder = $this->createMock(UriBuilder::class);
        $uriBuilder->expects(self::once())->method('uriFor')
            ->with('show', ['workspace' => 'review', 'documents' => ['page'], 'subtree' => '/sites/site-b', 'presentation' => 'popup'])
            ->willReturn('/review');
        $controller = $this->createController();
        $this->inject($controller, 'uriBuilder', $uriBuilder);

        $location = $this->redirectLocation(fn() => $controller->redirectToReviewForTest($this->createWorkspace('review'), ['documents' => ['page'], 'subtree' => '/sites/site-b', 'popup' => true], null));

        self::assertSame('/review', $location);
    }

    #[Test]
    public function thePopupResultIsStoredWhenTheActionRedirectsAndHandedOutOnlyOnce(): void
    {
        $store = new PopupResultStore();
        $controller = $this->createController();
        $uriBuilder = $this->createMock(UriBuilder::class);
        $uriBuilder->method('uriFor')->willReturn('/review');
        $this->inject($controller, 'popupResultStore', $store);
        $this->inject($controller, 'uriBuilder', $uriBuilder);

        $this->redirectLocation(fn() => $controller->redirectToReviewForTest($this->createWorkspace('review'), ['documents' => [], 'subtree' => null, 'popup' => true], ['resultId' => 'r1']));
        $this->redirectLocation(fn() => $controller->redirectToReviewForTest($this->createWorkspace('review'), ['documents' => [], 'subtree' => null, 'popup' => true], null));

        self::assertSame([['resultId' => 'r1']], $store->takeAll());
        self::assertSame([], $store->takeAll());
    }

    /**
     * The popup reports every change with the page it belongs to, so the window
     * that opened it needs no further lookup.
     */
    #[Test]
    public function describePopupResultNamesEveryChangeWithItsPage(): void
    {
        $page = self::createTestNode('page', nodeTypeName: 'Vendor.Site:Page');
        $text = self::createTestNode('text', removed: true);
        $nodeAccessService = $this->createMock(NodeAccessService::class);
        $nodeAccessService->method('closestDocument')->willReturn($page);
        $nodeAccessService->method('nodePath')->willReturnCallback(static fn(Node $node): string => '/sites/site/' . $node->aggregateId->value);
        $nodeAccessService->method('label')->willReturnCallback(static fn(Node $node): string => ucfirst($node->aggregateId->value));
        $nodeAccessService->method('isRemoved')->willReturnCallback(static fn(Node $node): bool => $node === $text);
        $controller = $this->createController();
        $this->inject($controller, 'nodeAccessService', $nodeAccessService);
        $workspace = $this->createWorkspace('review');

        $published = $controller->describePopupResultForTest('publish', $workspace, [$text]);
        $discarded = $controller->describePopupResultForTest('discard', $workspace, []);

        self::assertSame(['published', 'review', 'live'], [$published['action'], $published['workspace'], $published['targetWorkspace']]);
        self::assertSame(['discarded', null, []], [$discarded['action'], $discarded['targetWorkspace'], $discarded['changes']]);
        self::assertNotSame($published['resultId'], $discarded['resultId']);
        self::assertSame([
            'nodeIdentifier' => 'text',
            'nodeAddress' => NodeAddress::fromNode($text)->toJson(),
            'nodePath' => '/sites/site/text',
            'nodeType' => 'Vendor.Site:Text',
            'label' => 'Text',
            'removed' => true,
            'dimensions' => ['language' => 'de'],
            'documentIdentifier' => 'page',
            'documentPath' => '/sites/site/page',
            'documentLabel' => 'Page',
        ], $published['changes'][0]);
    }

    /**
     * @return array<string, array{string, string, bool, bool, bool}>
     */
    public static function workspaceActionCases(): array
    {
        // action, workspace, may review, may publish to the base workspace, action runs
        return [
            'open without access' => ['open', 'review', false, true, false],
            'open a reviewable workspace' => ['open', 'review', true, false, true],
            'show without access' => ['show', 'review', false, true, false],
            'show a reviewable workspace' => ['show', 'review', true, false, true],
            'show the live workspace' => ['show', 'live', true, true, false],
            'show an unknown workspace' => ['show', 'unknown', true, true, false],
            'discard a workspace without access' => ['discardWorkspace', 'review', false, true, false],
            'discard a reviewable workspace' => ['discardWorkspace', 'review', true, false, true],
            'discard nodes without access' => ['discardNodes', 'review', false, true, false],
            'discard nodes of a reviewable workspace' => ['discardNodes', 'review', true, false, true],
            'publish a workspace without access' => ['publishWorkspace', 'review', false, true, false],
            'publish a workspace without publishing to its base' => ['publishWorkspace', 'review', true, false, false],
            'publish a workspace' => ['publishWorkspace', 'review', true, true, true],
            'publish nodes without access' => ['publishNodes', 'review', false, true, false],
            'publish nodes without publishing to the base' => ['publishNodes', 'review', true, false, false],
            'publish nodes' => ['publishNodes', 'review', true, true, true],
        ];
    }

    /**
     * The module privilege covers every action alike, so each action has to
     * check the user's rights on the workspace before it does anything.
     */
    #[Test]
    #[DataProvider('workspaceActionCases')]
    public function workspaceActionsRunOnlyWithTheRightsTheReviewOffersThemFor(
        string $action,
        string $workspaceName,
        bool $canReview,
        bool $canPublishToBase,
        bool $runs
    ): void {
        $actionRan = new \LogicException('The action ran.');
        $controller = $this->createControllerWithRights($actionRan, $canReview, $canPublishToBase);
        $nodes = [NodeAddress::fromNode(self::createTestNode('text', workspaceName: 'review'))->toJson()];

        if ($runs) {
            $this->expectExceptionObject($actionRan);
        } else {
            $this->expectException(AccessDeniedException::class);
        }
        match ($action) {
            'open' => $controller->openAction($workspaceName),
            'show' => $controller->showAction($workspaceName),
            'discardWorkspace' => $controller->discardWorkspaceAction($workspaceName),
            'discardNodes' => $controller->publishOrDiscardNodesAction($nodes, 'discard', $workspaceName),
            'publishWorkspace' => $controller->publishWorkspaceAction($workspaceName),
            'publishNodes' => $controller->publishOrDiscardNodesAction($nodes, 'publish', $workspaceName),
        };
    }

    #[Test]
    #[DataProvider('nodeActions')]
    public function nodesOfAnotherWorkspaceCannotBeSmuggledIntoAnAccessibleReview(string $action): void
    {
        $controller = $this->createControllerWithRights(new \LogicException('The action ran.'), true, true);
        $foreignNode = NodeAddress::fromNode(self::createTestNode('text', workspaceName: 'user-someone'))->toJson();

        $this->expectException(AccessDeniedException::class);
        $controller->publishOrDiscardNodesAction([$foreignNode], $action, 'review');
    }

    /**
     * A new subpage published without its new parent page would be left
     * without a parent in the base workspace; the review gets the pages to
     * select as well, and nothing is published.
     */
    #[Test]
    public function anIncompleteSelectionIsRefusedBeforeAnythingIsPublished(): void
    {
        $dependencies = new PublishingDependencies([
            ['id' => 'parent', 'label' => 'Parent', 'nodePath' => '/sites/site/parent', 'dimensions' => 'de', 'isNewOrMoved' => true, 'changes' => [
                ['nodeAddress' => 'parent@de', 'aggregateId' => 'parent', 'nodePath' => '/sites/site/parent', 'isNewOrMoved' => true],
            ]],
            ['id' => 'child', 'label' => 'Child', 'nodePath' => '/sites/site/parent/child', 'dimensions' => 'de', 'isNewOrMoved' => true, 'changes' => [
                ['nodeAddress' => 'child@de', 'aggregateId' => 'child', 'nodePath' => '/sites/site/parent/child', 'isNewOrMoved' => true],
            ]],
        ]);
        $dependencyService = $this->createMock(PublishingDependencyService::class);
        $dependencyService->method('forWorkspace')->willReturn($dependencies);
        $errorStore = new PublishingErrorStore();
        $uriBuilder = $this->createMock(UriBuilder::class);
        $uriBuilder->method('uriFor')->willReturn('/review');
        $controller = $this->createController();
        $this->inject($controller, 'publishingDependencyService', $dependencyService);
        $this->inject($controller, 'publishingErrorStore', $errorStore);
        $this->inject($controller, 'uriBuilder', $uriBuilder);
        $review = ['documents' => [], 'subtree' => null, 'popup' => true];

        $location = $this->redirectLocation(fn() => $controller->refuseMissingDependenciesForTest(self::createTestContentRepository(), $this->createWorkspace('review'), $review, 'publish', ['child@de'], ['child']));

        self::assertSame('/review', $location);
        self::assertSame([
            'kind' => 'missingDependencies',
            'action' => 'publish',
            'pages' => [['id' => 'parent', 'label' => 'Parent']],
            'selection' => ['child@de'],
        ], $errorStore->take());
    }

    /**
     * An outdated workspace makes Neos refuse a publish or discard; the
     * editor gets the review with what to do instead of the Flow error page.
     */
    #[Test]
    public function aRebaseFailureReturnsToTheReviewWithTheError(): void
    {
        $errorStore = new PublishingErrorStore();
        $uriBuilder = $this->createMock(UriBuilder::class);
        $uriBuilder->method('uriFor')->willReturn('/review');
        $controller = $this->createController();
        $this->inject($controller, 'publishingErrorStore', $errorStore);
        $this->inject($controller, 'uriBuilder', $uriBuilder);
        $review = ['documents' => [], 'subtree' => null, 'popup' => false];

        $location = $this->redirectLocation(fn() => $controller->refuseOnRebaseFailureForTest(
            self::createTestContentRepository(),
            $this->createWorkspace('review'),
            $review,
            'discard',
            static fn() => throw PartialWorkspaceRebaseFailed::duringPartialDiscard(new ConflictingEvents())
        ));

        self::assertSame('/review', $location);
        self::assertSame(['kind' => 'rebaseFailed', 'action' => 'discard', 'conflicts' => [], 'updateUri' => '/neos/content'], $errorStore->take());
    }

    public static function nodeActions(): array
    {
        return [
            'discard nodes' => ['discard'],
            'publish nodes' => ['publish'],
        ];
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
            'a list instead of a name' => [['review'], 'missing'],
            'a workspace that does not exist' => ['gone', 'notReviewable'],
            'a name no workspace can have' => ['Not A Name', 'notReviewable'],
            'the live workspace' => ['live', 'notReviewable'],
            'a workspace the user may not review' => ['foreign', 'notReviewable'],
            'a reviewable workspace' => ['review', null],
        ];
    }

    #[Test]
    #[DataProvider('reviewLinkWorkspaces')]
    public function aReviewLinkLeadsToTheReviewOnlyWithAWorkspaceTheUserMayReview(mixed $argument, ?string $expectedReason): void
    {
        $controller = $this->createControllerForReviewLinks($argument);

        try {
            $controller->initializeShowActionForTest();
            $forwarded = null;
        } catch (ForwardedForTest $forward) {
            $forwarded = [$forward->actionName, $forward->arguments];
        }

        self::assertSame(
            $expectedReason === null ? null : ['unavailable', ['reason' => $expectedReason, 'presentation' => 'popup']],
            $forwarded
        );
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

    #[Test]
    #[DataProvider('unavailableCases')]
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
            'indexUri' => 'uri:workspace-list',
        ]);
        $this->inject($controller, 'response', $response);
        $this->inject($controller, 'view', $view);

        $controller->unavailableAction($reason, $presentation);

        self::assertSame($expectedStatus, $response->getStatusCode());
    }

    /**
     * A controller whose content repository knows the workspaces "review"
     * (reviewable) and "foreign" (not reviewable) on top of "live", and that
     * throws where it would forward. The request is opened as a popup.
     */
    private function createControllerForReviewLinks(mixed $workspaceArgument): WorkspaceReviewController
    {
        $workspaces = [
            'review' => $this->createWorkspace('review'),
            'foreign' => $this->createWorkspace('foreign'),
            'live' => Workspace::create(WorkspaceName::forLive(), null, ContentStreamId::fromString('live'), WorkspaceStatus::UP_TO_DATE, false),
        ];
        $readModel = $this->createMock(ContentGraphReadModelInterface::class);
        $readModel->method('findWorkspaceByName')->willReturnCallback(static fn(WorkspaceName $name): ?Workspace => $workspaces[$name->value] ?? null);
        $contentRepository = self::createTestContentRepository(['contentGraphReadModel' => $readModel]);
        $workspaceAccessService = $this->createMock(WorkspaceAccessService::class);
        $workspaceAccessService->method('canReview')
            ->willReturnCallback(static fn(ContentRepositoryId $id, WorkspaceName $name): bool => $name->value !== 'foreign');
        $arguments = ['presentation' => 'popup'];
        if ($workspaceArgument !== null) {
            $arguments['workspace'] = $workspaceArgument;
        }
        $request = $this->createMock(ActionRequest::class);
        $request->method('getHttpRequest')->willReturn(
            SiteDetectionResult::create(SiteNodeName::fromString('site'), ContentRepositoryId::fromString('default'))
                ->storeInRequest(new ServerRequest('GET', 'http://localhost/neos/management/workspace-review'))
        );
        $request->method('hasArgument')->willReturnCallback(static fn(string $name): bool => array_key_exists($name, $arguments));
        $request->method('getArgument')->willReturnCallback(static fn(string $name): mixed => $arguments[$name]);

        $controller = new class extends WorkspaceReviewController {
            public function __construct()
            {
            }

            public function initializeShowActionForTest(): void
            {
                $this->initializeShowAction();
            }

            protected function forward(string $actionName, ?string $controllerName = null, ?string $packageKey = null, array $arguments = []): never
            {
                throw new ForwardedForTest($actionName, $arguments);
            }

            protected function buildWorkspaceListUri(): string
            {
                return 'uri:workspace-list';
            }
        };
        $this->inject($controller, 'contentRepositoryRegistry', self::createTestContentRepositoryRegistry($contentRepository));
        $this->inject($controller, 'workspaceAccessService', $workspaceAccessService);
        $this->inject($controller, 'request', $request);
        return $controller;
    }

    /**
     * A controller whose collaborators beyond the access check all throw
     * $actionRan, so a test tells "denied" from "the action went ahead". The
     * content repository knows the workspace "review" on top of "live".
     */
    private function createControllerWithRights(\Throwable $actionRan, bool $canReview, bool $canPublishToBase): WorkspaceReviewController
    {
        $workspaces = [
            'review' => $this->createWorkspace('review'),
            'live' => Workspace::create(WorkspaceName::forLive(), null, ContentStreamId::fromString('live'), WorkspaceStatus::UP_TO_DATE, false),
        ];
        $readModel = $this->createMock(ContentGraphReadModelInterface::class);
        $readModel->method('findWorkspaceByName')->willReturnCallback(static fn(WorkspaceName $name): ?Workspace => $workspaces[$name->value] ?? null);
        $authProvider = $this->createMock(AuthProviderInterface::class);
        $authProvider->method('canReadNodesFromWorkspace')->willThrowException($actionRan);
        $contentRepository = self::createTestContentRepository(['contentGraphReadModel' => $readModel, 'authProvider' => $authProvider]);

        $workspaceAccessService = $this->createMock(WorkspaceAccessService::class);
        $workspaceAccessService->method('canReview')->willReturn($canReview);
        $workspaceAccessService->method('canPublishToBase')->willReturn($canPublishToBase);
        $request = $this->createMock(ActionRequest::class);
        $request->method('getHttpRequest')->willReturn(
            SiteDetectionResult::create(SiteNodeName::fromString('site'), ContentRepositoryId::fromString('default'))
                ->storeInRequest(new ServerRequest('POST', 'http://localhost/neos/management/workspace-review'))
        );
        $request->method('hasArgument')->willThrowException($actionRan);
        $uriBuilder = $this->createMock(UriBuilder::class);
        $uriBuilder->method('uriFor')->willThrowException($actionRan);

        $controller = $this->createController();
        $this->inject($controller, 'contentRepositoryRegistry', self::createTestContentRepositoryRegistry($contentRepository));
        $this->inject($controller, 'workspaceAccessService', $workspaceAccessService);
        $this->inject($controller, 'workspaceService', $this->createWorkspaceServiceThrowing($actionRan));
        $this->inject($controller, 'request', $request);
        $this->inject($controller, 'response', new ActionResponse());
        $this->inject($controller, 'uriBuilder', $uriBuilder);
        $this->inject($controller, 'view', $this->createMock(ViewInterface::class));
        return $controller;
    }

    /**
     * The workspace service is final; this one fails on its first read of the
     * content repository.
     */
    private function createWorkspaceServiceThrowing(\Throwable $actionRan): WorkspaceService
    {
        $readModel = $this->createMock(ContentGraphReadModelInterface::class);
        $readModel->method('findWorkspaceByName')->willThrowException($actionRan);
        $registry = self::createTestContentRepositoryRegistry(self::createTestContentRepository(['contentGraphReadModel' => $readModel]));
        $workspaceService = (new \ReflectionClass(WorkspaceService::class))->newInstanceWithoutConstructor();
        (function () use ($registry): void {
            $this->contentRepositoryRegistry = $registry;
        })->call($workspaceService);
        return $workspaceService;
    }

    private function createWorkspace(string $name): Workspace
    {
        return Workspace::create(WorkspaceName::fromString($name), WorkspaceName::forLive(), ContentStreamId::fromString($name), WorkspaceStatus::UP_TO_DATE, true);
    }

    private function redirectLocation(callable $redirect): string
    {
        try {
            $redirect();
        } catch (StopActionException $exception) {
            return $exception->response->getHeaderLine('Location');
        }
        self::fail('The controller did not redirect.');
    }

    /**
     * The controller is exercised through an anonymous subclass, because a
     * unit test has neither Flow's dependency injection nor a request.
     */
    private function createController(): WorkspaceReviewController
    {
        $controller = new class extends WorkspaceReviewController {
            public function __construct()
            {
            }

            public function collectDocumentsForTest(?string $document, array $documents): array
            {
                return $this->collectDocuments($document, $documents);
            }

            public function resolveDocumentFiltersForTest(array $documents): array
            {
                return $this->resolveDocumentFilters($documents);
            }

            public function getFrontendConfigurationForTest(): array
            {
                return $this->getFrontendConfiguration();
            }

            public function describePopupResultForTest(string $action, Workspace $workspace, array $nodes): array
            {
                return $this->describePopupResult($action, $workspace, $nodes);
            }

            public function redirectToReviewForTest(Workspace $workspace, array $review, ?array $popupResult): never
            {
                $this->redirectToReview($workspace, $review, $popupResult);
            }

            public function refuseMissingDependenciesForTest(ContentRepository $contentRepository, Workspace $workspace, array $review, string $action, array $nodeAddresses, array $aggregateIds): void
            {
                $this->refuseMissingDependencies($contentRepository, $workspace, $review, $action, $nodeAddresses, $aggregateIds);
            }

            public function refuseOnRebaseFailureForTest(ContentRepository $contentRepository, Workspace $workspace, array $review, string $action, \Closure $operation): mixed
            {
                return $this->refuseOnRebaseFailure($contentRepository, $workspace, $review, $action, $operation);
            }

            protected function buildContentModuleUri(): string
            {
                return '/neos/content';
            }
        };
        $this->inject($controller, 'response', new ActionResponse());
        return $controller;
    }
}

/**
 * Thrown by the test controller where the real one forwards, which never returns.
 */
final class ForwardedForTest extends \RuntimeException
{
    public function __construct(public readonly string $actionName, public readonly array $arguments)
    {
        parent::__construct('Forwarded to ' . $actionName);
    }
}
