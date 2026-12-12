<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Controller\Module\Management;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Feature\WorkspacePublication\Command\DiscardIndividualNodesFromWorkspace;
use Neos\ContentRepository\Core\Feature\WorkspacePublication\Command\PublishIndividualNodesFromWorkspace;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\ConflictingEvents;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\Exception\PartialWorkspaceRebaseFailed;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\Exception\WorkspaceRebaseFailed;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateIds;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\Translator;
use Neos\Flow\Mvc\Routing\UriBuilder;
use Neos\Flow\Mvc\View\ViewInterface;
use Neos\Flow\Package\PackageManager;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Neos\FluidAdaptor\View\AbstractTemplateView;
use Neos\Neos\Controller\Module\AbstractModuleController;
use Neos\Neos\Domain\Service\WorkspacePublishingService;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\Domain\SubtreeTagging\SoftRemoval\SoftRemovalGarbageCollector;
use Neos\Neos\FrontendRouting\SiteDetection\SiteDetectionResult;
use NEOSidekick\WorkspaceReview\Domain\Service\NodeAccessService;
use NEOSidekick\WorkspaceReview\Domain\Service\PopupResultStore;
use NEOSidekick\WorkspaceReview\Domain\Service\PublishingDependencyService;
use NEOSidekick\WorkspaceReview\Domain\Service\PublishingErrorStore;
use NEOSidekick\WorkspaceReview\Domain\Service\ReviewService;
use NEOSidekick\WorkspaceReview\Domain\Service\WorkspaceAccessService;

/**
 * The review of a workspace, a backend module of its own beside the
 * workspace module of Neos.Workspace.Ui, whose list links its review button
 * here (see Root.fusion).
 *
 * The show action computes nothing about the changes - that is the job of
 * the read-only GraphQL API - and hands the React application the workspace
 * name, its endpoint and the module URIs of the actions the review's buttons
 * post to. The publishing actions publish or discard individual nodes, the
 * whole workspace or the pages a review is narrowed to.
 *
 * Every action checks the current user's rights on the workspace first: the
 * module privilege covers all actions alike and knows nothing of workspaces.
 *
 * @Flow\Scope("singleton")
 */
class WorkspaceReviewController extends AbstractModuleController
{
    /**
     * The value of the "presentation" argument that shows the review as a
     * popup: without the backend chrome, with a close button instead of the
     * back link, and reporting what was published or discarded to the window
     * that opened it.
     */
    public const PRESENTATION_POPUP = 'popup';

    /**
     * Why a review link leads to no review, see unavailableAction: it names
     * no workspace, or one the current user cannot review. The second reason
     * covers missing and unreadable workspaces alike, so a link cannot be
     * used to find out which workspaces exist.
     */
    public const UNAVAILABLE_MISSING = 'missing';
    public const UNAVAILABLE_NOT_REVIEWABLE = 'notReviewable';

    /**
     * @Flow\Inject
     * @var ContentRepositoryRegistry
     */
    protected $contentRepositoryRegistry;

    /**
     * @Flow\Inject
     * @var WorkspacePublishingService
     */
    protected $workspacePublishingService;

    /**
     * @Flow\Inject
     * @var WorkspaceService
     */
    protected $workspaceService;

    /**
     * @Flow\Inject
     * @var SoftRemovalGarbageCollector
     */
    protected $softRemovalGarbageCollector;

    /**
     * @Flow\Inject
     * @var WorkspaceAccessService
     */
    protected $workspaceAccessService;

    /**
     * @Flow\Inject
     * @var ReviewService
     */
    protected $reviewService;

    /**
     * @Flow\Inject
     * @var NodeAccessService
     */
    protected $nodeAccessService;

    /**
     * @Flow\Inject
     * @var PopupResultStore
     */
    protected $popupResultStore;

    /**
     * @Flow\Inject
     * @var PublishingDependencyService
     */
    protected $publishingDependencyService;

    /**
     * @Flow\Inject
     * @var PublishingErrorStore
     */
    protected $publishingErrorStore;

    /**
     * @Flow\Inject
     * @var PackageManager
     */
    protected $packageManager;

    /**
     * @Flow\Inject
     * @var Translator
     */
    protected $translator;

    /**
     * The Neos UI serialises this configuration only into the editor host,
     * never into a backend module, and Flow's InjectConfiguration cannot
     * address the dotted package key inside it - so the whole map is injected
     * and indexed by hand.
     *
     * @Flow\InjectConfiguration(package="Neos.Neos.Ui", path="frontendConfiguration")
     * @var array
     */
    protected $frontendConfiguration;

    /**
     * The module has no list of its own; the workspace list is the one of
     * Neos.Workspace.Ui.
     */
    public function indexAction(): void
    {
        $this->redirectToUri($this->buildWorkspaceListUri());
    }

    /**
     * The target of the review button of the workspace list, which htmx
     * requests in place of the core review. HX-Redirect makes htmx load the
     * review as a page of its own.
     *
     * @param string $workspace the name of the reviewed workspace
     */
    public function openAction(string $workspace): string
    {
        $this->requireReviewAccess($this->contentRepository(), $workspace);
        $this->response->setHttpHeader('HX-Redirect', $this->buildModuleUri('show', ['workspace' => $workspace], 'html'));
        return '';
    }

    /**
     * Fluid applies the layouts of the module this controller belongs to;
     * this package ships none and uses the Neos backend's.
     */
    protected function initializeView(ViewInterface $view)
    {
        parent::initializeView($view);
        if ($view instanceof AbstractTemplateView) {
            $view->getTemplatePaths()->setLayoutRootPaths(['resource://Neos.Neos/Private/Layouts']);
        }
    }

    /**
     * Turns a review link without a reviewable workspace into the page of
     * unavailableAction, before Flow maps the argument. Left to Flow, a link
     * without the workspace ends in a bare "Required argument is missing",
     * and one with a workspace that does not exist or that the user may not
     * read in an error page with status 403 that quotes the workspace name.
     *
     * The module never picks a workspace itself: a link that names none, or
     * the wrong one, is a broken link, and the person who opened it sees so.
     *
     * @throws \Neos\Flow\Mvc\Exception\ForwardException
     */
    protected function initializeShowAction(): void
    {
        $reason = $this->unavailableReason(
            $this->request->hasArgument('workspace') ? $this->request->getArgument('workspace') : null
        );
        if ($reason === null) {
            return;
        }
        $presentation = $this->request->hasArgument('presentation') ? $this->request->getArgument('presentation') : null;
        $this->forward('unavailable', null, null, [
            'reason' => $reason,
            'presentation' => is_string($presentation) ? $presentation : null,
        ]);
    }

    /**
     * Why the workspace argument of a review link leads to no review, or null
     * when it names a workspace the current user may review, by the rule of
     * requireReviewAccess.
     */
    protected function unavailableReason(mixed $argument): ?string
    {
        if (!is_string($argument) || trim($argument) === '') {
            return self::UNAVAILABLE_MISSING;
        }
        try {
            $this->requireReviewAccess($this->contentRepository(), $argument);
        } catch (AccessDeniedException) {
            return self::UNAVAILABLE_NOT_REVIEWABLE;
        }
        return null;
    }

    /**
     * Shows why a review link leads to no review, see initializeShowAction:
     * without the changes and without the buttons to publish or discard them,
     * and without naming the workspace. A module page links to the workspace
     * list; a popup offers its close button and reports nothing to the window
     * that opened it.
     *
     * A workspace that does not exist and one the user may not review share
     * the message, so the answer is the same for both. The module response
     * carries 400 for a link without a workspace and 404 otherwise, but the
     * Neos 9 module controller renders an HTML module with status 200: only
     * its body reaches the backend page.
     */
    public function unavailableAction(string $reason = self::UNAVAILABLE_NOT_REVIEWABLE, ?string $presentation = null): void
    {
        $reason = $reason === self::UNAVAILABLE_MISSING ? self::UNAVAILABLE_MISSING : self::UNAVAILABLE_NOT_REVIEWABLE;
        $this->response->setStatusCode($reason === self::UNAVAILABLE_MISSING ? 400 : 404);
        $this->view->assignMultiple([
            'reason' => $reason,
            'presentation' => $presentation === self::PRESENTATION_POPUP ? self::PRESENTATION_POPUP : '',
            'indexUri' => $this->buildWorkspaceListUri(),
        ]);
    }

    /**
     * Renders the review application shell. The change data is fetched by the
     * client from the GraphQL endpoint; everything assigned here is what the
     * server alone can know: the endpoint, the feature flags and the module
     * URIs that carry the module argument namespace.
     *
     * With documents the review is narrowed to those pages: only their changes
     * are listed, and the batch actions publish or discard only them. Each
     * value is the serialized node address of a document node, or its node
     * aggregate id to cover every dimension space point. "document" takes one
     * page, "documents" a list of them; both can be combined. The client
     * applies them, because it needs the whole review anyway to tell whether
     * other pages have changes too.
     *
     * With subtree the review is narrowed to a document and all its descendant
     * documents, given by its node path, such as "/sites/site-b" for a whole
     * Neos site. Combined with documents, a page must match both. The client
     * switches it without a reload.
     *
     * With the presentation "popup" the review is shown in a popup window, see
     * PRESENTATION_POPUP. The results of the publishing actions that redirected
     * here are handed to the page once.
     *
     * @param string $workspace the name of the reviewed workspace
     * @param string|null $document
     * @param array $documents
     * @param string|null $subtree
     * @param string|null $presentation
     */
    public function showAction(string $workspace, ?string $document = null, array $documents = [], ?string $subtree = null, ?string $presentation = null): void
    {
        $contentRepository = $this->contentRepository();
        $selectedWorkspace = $this->requireReviewAccess($contentRepository, $workspace);
        $isPopup = $presentation === self::PRESENTATION_POPUP;
        $documentList = $this->collectDocuments($document, $documents);
        $subtree = $this->normalizeSubtree($subtree);
        $reviewArguments = $this->reviewArguments($documentList, $subtree, $isPopup);
        $workspaceArgument = ['workspace' => $selectedWorkspace->workspaceName->value];
        $this->view->assignMultiple([
            'selectedWorkspace' => $selectedWorkspace->workspaceName->value,
            'selectedWorkspaceLabel' => $this->workspaceService->getWorkspaceMetadata($contentRepository->id, $selectedWorkspace->workspaceName)->title->value,
            // Only whether there is anything to review; what changed is
            // answered by the GraphQL query, not by this request.
            'hasChanges' => $this->workspacePublishingService->countPendingWorkspaceChanges($contentRepository->id, $selectedWorkspace->workspaceName) > 0,
            'graphQlUri' => $this->buildGraphQlUri(),
            'features' => json_encode($this->getFrontendConfiguration(), JSON_THROW_ON_ERROR),
            'publishWorkspaceUri' => $this->buildModuleUri('publishWorkspace', $workspaceArgument + $reviewArguments),
            'discardWorkspaceUri' => $this->buildModuleUri('discardWorkspace', $workspaceArgument + $reviewArguments),
            'documents' => json_encode($this->resolveDocumentFilters($documentList), JSON_THROW_ON_ERROR),
            'subtree' => $subtree ?? '',
            // "Show all" leaves the document and subtree filters, but not the popup.
            'showUri' => $this->buildModuleUri('show', $workspaceArgument + $this->reviewArguments([], null, $isPopup)),
            // Where the close button of a popup goes when the window cannot
            // close itself: the same review, shown as a module page.
            'exitUri' => $this->buildModuleUri('show', $workspaceArgument + $this->reviewArguments($documentList, $subtree, false)),
            'indexUri' => $this->buildWorkspaceListUri(),
            // Carried by the forms, so the publishing actions can return to
            // this review rather than to the whole workspace.
            'reviewArguments' => $reviewArguments,
            'presentation' => $isPopup ? self::PRESENTATION_POPUP : '',
            'popupResults' => json_encode($isPopup ? $this->popupResultStore->takeAll() : [], JSON_THROW_ON_ERROR),
            'publishingError' => json_encode($this->publishingErrorStore->take(), JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * Publishes or discards the given nodes and returns to the review they
     * were selected in: its document filter and its presentation are kept. In
     * popup mode it also records what was done.
     *
     * The content repository publishes and discards node aggregates: a node
     * changed in several dimension space points is published or discarded in
     * all of them.
     *
     * The content repository does not check which pages a new or moved node
     * needs, so a selection that lacks them is refused here as a whole, see
     * PublishingDependencies.
     *
     * @param array $nodes serialized node addresses
     * @psalm-param list<string> $nodes
     * @param string $action "publish" or "discard"
     * @param string $selectedWorkspace the name of the reviewed workspace
     */
    public function publishOrDiscardNodesAction(array $nodes, string $action, string $selectedWorkspace): void
    {
        $this->requireUnsafeHttpMethod();
        $contentRepository = $this->contentRepository();
        $workspace = $action === 'publish'
            ? $this->requirePublishAccess($contentRepository, $selectedWorkspace)
            : $this->requireReviewAccess($contentRepository, $selectedWorkspace);

        $changedNodes = [];
        $nodeAggregateIds = [];
        foreach ($nodes as $serializedNodeAddress) {
            $nodeAddress = NodeAddress::fromJsonString((string)$serializedNodeAddress);
            if (!$nodeAddress->workspaceName->equals($workspace->workspaceName)) {
                throw new AccessDeniedException('Only nodes of the reviewed workspace can be published or discarded.', 1765000004);
            }
            $nodeAggregateIds[$nodeAddress->aggregateId->value] = $nodeAddress->aggregateId;
            $node = $this->findNode($contentRepository, $nodeAddress);
            if ($node !== null) {
                $changedNodes[] = $node;
            }
        }

        if ($action !== 'publish' && $action !== 'discard') {
            throw new \RuntimeException('Invalid action "' . htmlspecialchars($action) . '" given.', 1765000005);
        }

        $review = $this->readReviewArguments();
        $this->refuseMissingDependencies($contentRepository, $workspace, $review, $action, array_map('strval', $nodes), array_keys($nodeAggregateIds));
        $popupResult = $review['popup'] ? $this->describePopupResult($action, $workspace, $changedNodes) : null;
        $nodeAggregateIds = NodeAggregateIds::fromArray(array_values($nodeAggregateIds));
        $this->refuseOnRebaseFailure($contentRepository, $workspace, $review, $action, function () use ($action, $contentRepository, $workspace, $nodeAggregateIds) {
            $contentRepository->handle($action === 'publish'
                ? PublishIndividualNodesFromWorkspace::create($workspace->workspaceName, $nodeAggregateIds)
                : DiscardIndividualNodesFromWorkspace::create($workspace->workspaceName, $nodeAggregateIds));
        });
        $this->softRemovalGarbageCollector->run($contentRepository->id);
        $this->addFlashMessage($this->translateWorkspaceUi($action === 'publish'
            ? 'workspaces.selectedChangesHaveBeenPublished'
            : 'workspaces.selectedChangesHaveBeenDiscarded'));
        $this->redirectToReview($workspace, $review, $popupResult);
    }

    /**
     * Publishes the whole workspace and returns to the workspace list, or in
     * popup mode to the review, recording what was published.
     *
     * @param string $workspace the name of the reviewed workspace
     */
    public function publishWorkspaceAction(string $workspace): void
    {
        $this->requireUnsafeHttpMethod();
        $contentRepository = $this->contentRepository();
        $selectedWorkspace = $this->requirePublishAccess($contentRepository, $workspace);
        $review = $this->readReviewArguments();
        $popupResult = $review['popup']
            ? $this->describePopupResult('publish', $selectedWorkspace, $this->reviewService->findChangedNodes($contentRepository, $selectedWorkspace))
            : null;

        $publishingResult = $this->refuseOnRebaseFailure(
            $contentRepository,
            $selectedWorkspace,
            $review,
            'publish',
            fn() => $this->workspacePublishingService->publishWorkspace($contentRepository->id, $selectedWorkspace->workspaceName)
        );
        $this->addFlashMessage($this->translateWorkspaceUi('workspaces.allChangesInWorkspaceHaveBeenPublished', [
            htmlspecialchars($selectedWorkspace->workspaceName->value),
            htmlspecialchars($publishingResult->targetWorkspaceName->value),
        ]));
        if (!$review['popup']) {
            $this->redirectToUri($this->buildWorkspaceListUri());
        }
        $this->redirectToReview($selectedWorkspace, $review, $popupResult);
    }

    /**
     * Discards the whole workspace and returns to the review, which then has
     * nothing left to show. In popup mode it records what was discarded.
     *
     * @param string $workspace the name of the reviewed workspace
     */
    public function discardWorkspaceAction(string $workspace): void
    {
        $this->requireUnsafeHttpMethod();
        $contentRepository = $this->contentRepository();
        $selectedWorkspace = $this->requireReviewAccess($contentRepository, $workspace);
        $review = $this->readReviewArguments();
        $popupResult = $review['popup']
            ? $this->describePopupResult('discard', $selectedWorkspace, $this->reviewService->findChangedNodes($contentRepository, $selectedWorkspace))
            : null;

        $this->refuseOnRebaseFailure(
            $contentRepository,
            $selectedWorkspace,
            $review,
            'discard',
            fn() => $this->workspacePublishingService->discardAllWorkspaceChanges($contentRepository->id, $selectedWorkspace->workspaceName)
        );
        $this->addFlashMessage($this->translateWorkspaceUi('workspaces.allChangesInWorkspaceHaveBeenDiscarded', [
            htmlspecialchars($selectedWorkspace->workspaceName->value),
        ]));
        $this->redirectToReview($selectedWorkspace, $review, $popupResult);
    }

    /**
     * Returns to the review with the pages a publish or discard of the
     * given changes lacks, before anything happened.
     *
     * @param array{documents: string[], subtree: string|null, popup: bool} $review
     * @param string[] $nodeAddresses as the review posted them
     * @param string[] $aggregateIds the node aggregates acted on
     */
    protected function refuseMissingDependencies(ContentRepository $contentRepository, Workspace $workspace, array $review, string $action, array $nodeAddresses, array $aggregateIds): void
    {
        $dependencies = $this->publishingDependencyService->forWorkspace($contentRepository, $workspace);
        $actedOn = $dependencies->changesOfAggregates($aggregateIds);
        $missingPages = $action === 'publish'
            ? $dependencies->missingForPublish($actedOn)
            : $dependencies->missingForDiscard($actedOn);
        if ($missingPages === []) {
            return;
        }
        $this->publishingErrorStore->set([
            'kind' => 'missingDependencies',
            'action' => $action,
            'pages' => array_map(static fn(array $page): array => ['id' => $page['id'], 'label' => $page['label']], $missingPages),
            'selection' => $nodeAddresses,
        ]);
        $this->redirectToReview($workspace, $review, null);
    }

    /**
     * Runs a publish or discard, and returns to the review with the
     * conflicting changes if the content repository refuses it because the
     * workspace is outdated. Neos then changed nothing; the editor updates
     * the workspace in the Neos UI and tries again.
     *
     * @template T
     * @param array{documents: string[], subtree: string|null, popup: bool} $review
     * @param \Closure(): T $operation
     * @return T
     */
    protected function refuseOnRebaseFailure(ContentRepository $contentRepository, Workspace $workspace, array $review, string $action, \Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (WorkspaceRebaseFailed | PartialWorkspaceRebaseFailed $exception) {
            $this->publishingErrorStore->set([
                'kind' => 'rebaseFailed',
                'action' => $action,
                'conflicts' => $this->describeConflicts($contentRepository, $workspace, $exception->conflictingEvents),
                'updateUri' => $this->buildContentModuleUri(),
            ]);
            $this->redirectToReview($workspace, $review, null);
        }
    }

    /**
     * The page and element of every conflicting node, once per node, as far
     * as the workspace still holds them.
     *
     * @return array<int, array{page: string|null, element: string|null}>
     */
    protected function describeConflicts(ContentRepository $contentRepository, Workspace $workspace, ConflictingEvents $conflictingEvents): array
    {
        $conflicts = [];
        foreach ($conflictingEvents as $conflictingEvent) {
            $aggregateId = $conflictingEvent->getAffectedNodeAggregateId();
            $key = $aggregateId?->value ?? 'unknown-' . count($conflicts);
            if (isset($conflicts[$key])) {
                continue;
            }
            $node = $aggregateId === null ? null : $this->findAnyNode($contentRepository, $workspace, $aggregateId->value);
            $document = $node === null ? null : $this->nodeAccessService->closestDocument($node);
            $conflicts[$key] = [
                'page' => $document === null ? null : $this->nodeAccessService->label($document),
                'element' => $node === null ? null : $this->nodeAccessService->label($node),
            ];
        }
        return array_values($conflicts);
    }

    protected function findAnyNode(ContentRepository $contentRepository, Workspace $workspace, string $aggregateId): ?Node
    {
        $contentGraph = $contentRepository->getContentGraph($workspace->workspaceName);
        $nodeAggregate = $contentGraph->findNodeAggregateById(NodeAggregateId::fromString($aggregateId));
        foreach ($nodeAggregate?->coveredDimensionSpacePoints ?? [] as $dimensionSpacePoint) {
            return $contentGraph
                ->getSubgraph($dimensionSpacePoint, VisibilityConstraints::createEmpty())
                ->findNodeById($nodeAggregate->nodeAggregateId);
        }
        return null;
    }

    /**
     * The Neos UI, where an outdated workspace is updated.
     */
    protected function buildContentModuleUri(): string
    {
        $uriBuilder = new UriBuilder();
        $uriBuilder->setRequest($this->request->getMainRequest());
        return $uriBuilder->reset()
            ->setCreateAbsoluteUri(false)
            ->setFormat('html')
            ->uriFor('index', [], 'Backend', 'Neos.Neos.Ui');
    }

    protected function contentRepository(): ContentRepository
    {
        return $this->contentRepositoryRegistry->get(
            SiteDetectionResult::fromRequest($this->request->getHttpRequest())->contentRepositoryId
        );
    }

    /**
     * The rule the GraphQL API and the preview apply to the changes of a
     * workspace: it has to exist, have a base workspace to publish to, and
     * the user has to be allowed to read or manage it.
     *
     * @throws AccessDeniedException
     */
    protected function requireReviewAccess(ContentRepository $contentRepository, string $workspaceName): Workspace
    {
        $name = WorkspaceName::tryFromString($workspaceName);
        $workspace = $name === null ? null : $contentRepository->findWorkspaceByName($name);
        if (
            $workspace === null
            || $workspace->baseWorkspaceName === null
            || !$this->workspaceAccessService->canReview($contentRepository->id, $workspace->workspaceName)
        ) {
            throw new AccessDeniedException('The current user may not review workspace "' . $workspaceName . '".', 1765000001);
        }
        return $workspace;
    }

    /**
     * Publishing is offered by the review only to those who may publish to
     * the base workspace, see "canPublishToBase" of the ReviewService.
     *
     * @throws AccessDeniedException
     */
    protected function requirePublishAccess(ContentRepository $contentRepository, string $workspaceName): Workspace
    {
        $workspace = $this->requireReviewAccess($contentRepository, $workspaceName);
        if (!$this->workspaceAccessService->canPublishToBase($contentRepository->id, $workspace)) {
            throw new AccessDeniedException('The current user may not publish workspace "' . $workspaceName . '" to its base workspace.', 1765000002);
        }
        return $workspace;
    }

    protected function findNode(ContentRepository $contentRepository, NodeAddress $nodeAddress): ?Node
    {
        return $contentRepository->getContentGraph($nodeAddress->workspaceName)
            ->getSubgraph($nodeAddress->dimensionSpacePoint, VisibilityConstraints::createEmpty())
            ->findNodeById($nodeAddress->aggregateId);
    }

    /**
     * Returns to the review with its document filter and presentation, and
     * stores what a popup has to report once the action succeeded: an action
     * that fails throws before it gets here, and leaves nothing to report.
     *
     * @param array{documents: string[], subtree: string|null, popup: bool} $review
     * @param array<string, mixed>|null $popupResult
     */
    protected function redirectToReview(Workspace $workspace, array $review, ?array $popupResult): never
    {
        if ($popupResult !== null) {
            $this->popupResultStore->add($popupResult);
        }
        $this->redirectToUri($this->buildModuleUri(
            'show',
            ['workspace' => $workspace->workspaceName->value] + $this->reviewArguments($review['documents'], $review['subtree'], $review['popup'])
        ));
    }

    /**
     * Reads the review arguments the forms and URIs of the review carry along
     * with every publishing request.
     *
     * @return array{documents: string[], subtree: string|null, popup: bool}
     */
    protected function readReviewArguments(): array
    {
        $document = $this->request->hasArgument('document') ? $this->request->getArgument('document') : null;
        $documents = $this->request->hasArgument('documents') ? $this->request->getArgument('documents') : [];
        $subtree = $this->request->hasArgument('subtree') ? $this->request->getArgument('subtree') : null;
        $presentation = $this->request->hasArgument('presentation') ? $this->request->getArgument('presentation') : null;
        return [
            'documents' => $this->collectDocuments(
                is_string($document) ? $document : null,
                is_array($documents) ? $documents : []
            ),
            'subtree' => $this->normalizeSubtree(is_string($subtree) ? $subtree : null),
            'popup' => $presentation === self::PRESENTATION_POPUP,
        ];
    }

    /**
     * The module arguments that address a review besides its workspace.
     *
     * @param string[] $documents
     * @return array<string, mixed>
     */
    protected function reviewArguments(array $documents, ?string $subtree, bool $isPopup): array
    {
        $arguments = [];
        if ($documents !== []) {
            $arguments['documents'] = $documents;
        }
        if ($subtree !== null) {
            $arguments['subtree'] = $subtree;
        }
        if ($isPopup) {
            $arguments['presentation'] = self::PRESENTATION_POPUP;
        }
        return $arguments;
    }

    /**
     * Turns the values of the document arguments into what the client matches
     * pages with: the node aggregate id, and the dimension space point hash
     * for a node address, null for a plain id. Unreadable values are dropped.
     *
     * @param string[] $documents
     * @return array<int, array{identifier: string, dimensions: string|null}>
     */
    protected function resolveDocumentFilters(array $documents): array
    {
        $filters = [];
        foreach ($documents as $document) {
            try {
                if (str_starts_with($document, '{')) {
                    $nodeAddress = NodeAddress::fromJsonString($document);
                    $filters[] = ['identifier' => $nodeAddress->aggregateId->value, 'dimensions' => $nodeAddress->dimensionSpacePoint->hash];
                } else {
                    $filters[] = ['identifier' => $document, 'dimensions' => null];
                }
            } catch (\Throwable $exception) {
                continue;
            }
        }
        return $filters;
    }

    /**
     * What a publishing action did, as the popup reports it: every change with
     * the page it belongs to, so the receiver needs no further lookup.
     *
     * @param Node[] $nodes
     * @return array<string, mixed>
     */
    protected function describePopupResult(string $action, Workspace $workspace, array $nodes): array
    {
        return [
            'resultId' => bin2hex(random_bytes(16)),
            'action' => $action === 'publish' ? 'published' : 'discarded',
            'workspace' => $workspace->workspaceName->value,
            'targetWorkspace' => $action === 'publish' ? $workspace->baseWorkspaceName?->value : null,
            'changes' => array_values(array_map(fn (Node $node): array => $this->describeNode($node), $nodes)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function describeNode(Node $node): array
    {
        $document = $this->nodeAccessService->closestDocument($node);

        return [
            'nodeIdentifier' => $node->aggregateId->value,
            'nodeAddress' => NodeAddress::fromNode($node)->toJson(),
            'nodePath' => $this->nodeAccessService->nodePath($node),
            'nodeType' => $node->nodeTypeName->value,
            'label' => $this->nodeAccessService->label($node),
            'removed' => $this->nodeAccessService->isRemoved($node),
            'dimensions' => $node->dimensionSpacePoint->coordinates,
            'documentIdentifier' => $document?->aggregateId->value,
            'documentPath' => $document === null ? null : $this->nodeAccessService->nodePath($document),
            'documentLabel' => $document === null ? null : $this->nodeAccessService->label($document),
        ];
    }

    /**
     * The values of both document arguments in the order given, without blanks
     * and repetitions. The list comes from the query string as it is, so an
     * entry that is not a string - a nested array - is dropped.
     *
     * @param array<mixed> $documents
     * @return string[]
     */
    protected function collectDocuments(?string $document, array $documents): array
    {
        $values = array_filter(
            array_merge([$document], $documents),
            static fn ($value): bool => is_string($value) && trim($value) !== ''
        );

        return array_values(array_unique(array_map('trim', $values)));
    }

    /**
     * The review forms post the subtree the client shows, which is empty once
     * the editor went back to all changes.
     */
    protected function normalizeSubtree(?string $subtree): ?string
    {
        $subtree = trim((string)$subtree);
        return $subtree === '' ? null : $subtree;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getFrontendConfiguration(): array
    {
        $configuration = $this->frontendConfiguration['NEOSidekick.WorkspaceReview'] ?? [];
        $configuration = is_array($configuration) ? $configuration : [];
        // Only explicit booleans override automatic detection. The Fusion
        // preview endpoint cannot render a Zebra frontend faithfully.
        if (!is_bool($configuration['visualCompare'] ?? null)) {
            $configuration['visualCompare'] = !$this->packageManager->isPackageAvailable('Networkteam.Neos.Next');
        }
        return $configuration;
    }

    /**
     * @param array<int, string> $arguments
     */
    protected function translateWorkspaceUi(string $id, array $arguments = []): string
    {
        return (string)$this->translator->translateById($id, $arguments, null, null, 'Main', 'Neos.Workspace.Ui');
    }

    /**
     * The endpoint lives outside the module, so its URI is built on the main
     * request. The API route only matches the format "json", which the main
     * request does not carry, hence the explicit setFormat().
     */
    protected function buildGraphQlUri(): string
    {
        $uriBuilder = new UriBuilder();
        $uriBuilder->setRequest($this->request->getMainRequest());
        return $uriBuilder->reset()
            ->setCreateAbsoluteUri(false)
            ->setFormat('json')
            ->uriFor('query', [], 'GraphQL', 'NEOSidekick.WorkspaceReview');
    }

    protected function buildWorkspaceListUri(): string
    {
        $uriBuilder = new UriBuilder();
        $uriBuilder->setRequest($this->request->getMainRequest());
        return $uriBuilder->reset()
            ->setCreateAbsoluteUri(false)
            ->uriFor('index', ['module' => 'management/workspace'], 'Backend\\Module', 'Neos.Neos');
    }

    /**
     * An action of this module, addressed through the module's own URI
     * builder so the arguments land in the "moduleArguments" namespace.
     *
     * @param array<string, mixed> $arguments
     */
    protected function buildModuleUri(string $actionName, array $arguments, ?string $format = null): string
    {
        $this->uriBuilder->reset();
        if ($format !== null) {
            $this->uriBuilder->setFormat($format);
        }
        return $this->uriBuilder->uriFor($actionName, $arguments);
    }
}
