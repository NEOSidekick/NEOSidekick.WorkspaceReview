<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Service;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use GuzzleHttp\Psr7\Uri;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Mvc\Routing\UriBuilder;
use Neos\Neos\Domain\Model\SiteNodeName;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\Service\WorkspacePublishingService;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\FrontendRouting\NodeUriBuilderFactory;
use Neos\Neos\FrontendRouting\SiteDetection\SiteDetectionFailedException;
use Neos\Neos\FrontendRouting\SiteDetection\SiteDetectionResult;
use Neos\Neos\PendingChangesProjection\Change;
use NEOSidekick\WorkspaceReview\Domain\Publishing\PublishingDependencies;
use NEOSidekick\WorkspaceReview\GraphQL\Context\ReviewContext;

/**
 * Builds the whole review of one workspace as a nested array shaped exactly
 * like the GraphQL schema: sites, dimension space points, the page tree of
 * the changed documents and, per document, its changes in page order.
 *
 * The grouping follows the core workspace module's computeSiteChanges(),
 * which is protected and lives in a controller the GraphQL request has no
 * instance of.
 *
 * @Flow\Scope("singleton")
 */
class ReviewService
{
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
     * @var WorkspaceAccessService
     */
    protected $workspaceAccessService;

    /**
     * @Flow\Inject
     * @var SiteRepository
     */
    protected $siteRepository;

    /**
     * @Flow\Inject
     * @var NodeUriBuilderFactory
     */
    protected $nodeUriBuilderFactory;

    /**
     * @Flow\Inject
     * @var NodeAccessService
     */
    protected $nodeAccessService;

    /**
     * @Flow\Inject
     * @var SiteDomainService
     */
    protected $siteDomainService;

    /**
     * @Flow\Inject
     * @var NodeChangeService
     */
    protected $nodeChangeService;

    /**
     * @Flow\Inject
     * @var PageTreeService
     */
    protected $pageTreeService;

    /**
     * @Flow\Inject
     * @var NodeTypeIconService
     */
    protected $nodeTypeIconService;

    /**
     * @Flow\Inject
     * @var PublishingDependencyService
     */
    protected $publishingDependencyService;

    /** @var array<string, Node[]> the children per parent, for the review being built */
    protected array $childrenByParent = [];

    /** @var array<string, array<string, string>> the children's labels per parent, for the review being built */
    protected array $siblingLabelsByParent = [];

    /**
     * @return array<string, mixed> a Workspace as the SDL describes it
     */
    public function build(ContentRepository $contentRepository, Workspace $workspace, ReviewContext $context): array
    {
        // The service is a singleton; a review reads the content as it is now.
        $this->childrenByParent = [];
        $this->siblingLabelsByParent = [];

        $baseWorkspaceName = $workspace->baseWorkspaceName;

        return [
            'name' => $workspace->workspaceName->value,
            'title' => $this->workspaceTitle($contentRepository, $workspace->workspaceName),
            'baseWorkspaceTitle' => $baseWorkspaceName === null ? '' : $this->workspaceTitle($contentRepository, $baseWorkspaceName),
            'canPublishToBase' => $this->workspaceAccessService->canPublishToBase($contentRepository->id, $workspace),
            'sites' => $baseWorkspaceName === null ? [] : $this->buildSites($contentRepository, $workspace, $baseWorkspaceName, $context->getRequest()),
        ];
    }

    protected function workspaceTitle(ContentRepository $contentRepository, WorkspaceName $workspaceName): string
    {
        return $this->workspaceService->getWorkspaceMetadata($contentRepository->id, $workspaceName)->title->value;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function buildSites(ContentRepository $contentRepository, Workspace $workspace, WorkspaceName $baseWorkspaceName, ActionRequest $request): array
    {
        $sites = [];
        $siteChanges = $this->computeSiteChanges($contentRepository, $workspace, $baseWorkspaceName);
        $dependencies = $this->publishingDependencyService->fromSiteChanges($siteChanges);
        foreach ($siteChanges as $siteNodeName => $site) {
            $dimensions = [];
            foreach ($site['documents'] as $dimensionHash => $documents) {
                foreach ($documents as $documentPath => $document) {
                    $documents[$documentPath]['changes'] = $this->pageTreeService->sortChangesInPageOrder(
                        $document['changes'] ?? [],
                        $document['documentNode']
                    );
                }
                $firstDocument = reset($documents);
                $dimensions[] = [
                    'hash' => (string)$dimensionHash,
                    // Every document of this group lives in the same dimension
                    // space point, so the first one names the whole group.
                    'label' => $firstDocument === false
                        ? ''
                        : ($this->nodeAccessService->dimensionLabel($firstDocument['documentNode']) ?? ''),
                    'pages' => $this->buildPages(
                        $this->pageTreeService->computePageTree($documents),
                        $baseWorkspaceName,
                        $request,
                        $dependencies
                    ),
                ];
            }
            $sites[] = [
                'name' => $this->renderSiteName((string)$siteNodeName),
                'dimensions' => $dimensions,
            ];
        }
        return $sites;
    }

    protected function renderSiteName(string $siteNodeName): string
    {
        $site = $this->siteRepository->findOneByNodeName(SiteNodeName::fromString($siteNodeName));
        $name = $site === null ? '' : (string)$site->getName();
        return $name === '' ? $siteNodeName : $name;
    }

    /**
     * @param array<int, array<string, mixed>> $entries page tree entries
     * @return array<int, array<string, mixed>>
     */
    protected function buildPages(array $entries, WorkspaceName $baseWorkspaceName, ActionRequest $request, PublishingDependencies $dependencies): array
    {
        $pages = [];
        foreach ($entries as $entry) {
            $pages[] = [
                'node' => $this->buildNodeRef($entry['node']),
                'depth' => $entry['depth'],
                'hasChildren' => $entry['hasChildren'],
                'page' => $entry['document'] === null
                    ? null
                    : $this->buildChangedPage($entry['document'], $baseWorkspaceName, $request, $dependencies),
            ];
        }
        return $pages;
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed> a ChangedPage as the SDL describes it
     */
    protected function buildChangedPage(array $document, WorkspaceName $baseWorkspaceName, ActionRequest $request, PublishingDependencies $dependencies): array
    {
        /** @var Node $documentNode */
        $documentNode = $document['documentNode'];
        $isNew = (bool)($document['isNew'] ?? false);
        $isRemoved = $this->nodeAccessService->isRemoved($documentNode);

        $changes = [];
        foreach ($document['changes'] ?? [] as $change) {
            $requires = $dependencies->requiredPageIds(NodeAddress::fromNode($change['node'])->toJson());
            $changes[] = $this->nodeChangeService->buildChange(
                $change['node'],
                $baseWorkspaceName,
                (bool)($change['isNew'] ?? false),
                (bool)($change['isMoved'] ?? false),
                (bool)($change['recordedMove'] ?? false),
                $requires === []
            ) + ['ancestors' => $this->buildAncestors($change['node']), 'requires' => $requires];
        }

        return [
            'id' => PublishingDependencyService::pageId($documentNode),
            'node' => $this->buildNodeRef($documentNode),
            'nodePath' => $this->nodeAccessService->nodePath($documentNode),
            'breadcrumb' => array_map([$this, 'buildNodeRef'], $this->collectBreadcrumb($documentNode)),
            'isNew' => $isNew,
            'isMoved' => (bool)($document['isMoved'] ?? false),
            'isRemoved' => $isRemoved,
            'previewUri' => $isRemoved ? null : $this->buildPreviewUri(NodeAddress::fromNode($documentNode), $request),
            'basePreviewUri' => $this->buildBasePreviewUri($documentNode, $baseWorkspaceName, $request),
            'openUri' => $isRemoved ? null : $this->buildOpenUri($documentNode, $request),
            'editUri' => $isRemoved ? null : $this->buildEditUri($documentNode, $request),
            'changes' => $changes,
        ];
    }

    /**
     * @return array<string, mixed> a NodeRef as the SDL describes it
     */
    protected function buildNodeRef(Node $node): array
    {
        return [
            'identifier' => $node->aggregateId->value,
            'nodePath' => $this->nodeAccessService->nodePath($node),
            'label' => $this->nodeAccessService->label($node),
            'icon' => $this->nodeTypeIconService->forNodeType($this->nodeAccessService->nodeType($node)),
            'dimensionLabel' => $this->nodeAccessService->dimensionLabel($node),
            'isHidden' => $this->nodeAccessService->isHidden($node),
        ];
    }

    /**
     * The content between the page and a changed element, top-down, so that a
     * nested card can say where it sits. Changes to plain content collections
     * are not listed, so the path is read from the node's parents and not from
     * other cards. A content collection is named only where its parent has
     * more than one, and never directly below the page: an element there is
     * top-level. A label shared with siblings carries its position among them.
     *
     * @return array<int, array<string, mixed>> NodeAncestor entries as the SDL describes them
     */
    protected function buildAncestors(Node $node): array
    {
        $ancestors = [];
        $lineage = $this->nodeAccessService->ancestors($node);
        foreach ($lineage as $index => $current) {
            // Above the content of a page lie documents, or for the site
            // node itself the sites root.
            $isContent = $this->nodeAccessService->isOfType($current, 'Neos.Neos:Content')
                || $this->nodeAccessService->isOfType($current, 'Neos.Neos:ContentCollection');
            $parent = $lineage[$index + 1] ?? null;
            if ($parent === null || !$isContent) {
                break;
            }
            $siblings = $this->childrenOf($parent);
            $isCollection = $this->isPlainContentCollection($current);
            if ($isCollection) {
                $collections = array_filter($siblings, [$this, 'isPlainContentCollection']);
                if ($this->nodeAccessService->isDocument($parent) || count($collections) < 2) {
                    continue;
                }
            }

            $nodeRef = $this->buildNodeRef($current);
            $sameLabelIds = array_map('strval', array_keys($this->siblingLabels($parent, $siblings), $nodeRef['label'], true));
            $position = array_search($current->aggregateId->value, $sameLabelIds, true);
            $ancestors[] = [
                'node' => $nodeRef,
                'isCollection' => $isCollection,
                'sameLabelPosition' => count($sameLabelIds) > 1 && $position !== false ? $position + 1 : null,
                'sameLabelCount' => count($sameLabelIds),
            ];
        }
        return array_reverse($ancestors);
    }

    /**
     * The children of a parent, read once per review: in a page with many
     * sections, changes in each of them share their parents.
     *
     * @return Node[]
     */
    protected function childrenOf(Node $parent): array
    {
        return $this->childrenByParent[$this->parentKey($parent)] ??= $this->nodeAccessService->children($parent);
    }

    /**
     * The labels of a parent's children by their aggregate id, rendered once
     * per review.
     *
     * @param Node[] $siblings
     * @return array<string, string>
     */
    protected function siblingLabels(Node $parent, array $siblings): array
    {
        $key = $this->parentKey($parent);
        if (!isset($this->siblingLabelsByParent[$key])) {
            $labels = [];
            foreach ($siblings as $sibling) {
                $labels[$sibling->aggregateId->value] = $this->nodeAccessService->label($sibling);
            }
            $this->siblingLabelsByParent[$key] = $labels;
        }
        return $this->siblingLabelsByParent[$key];
    }

    protected function parentKey(Node $parent): string
    {
        return $parent->workspaceName->value . '|' . $parent->dimensionSpacePoint->hash . '|' . $parent->aggregateId->value;
    }

    /**
     * A content collection that is no content element of its own, such as the
     * "main" collection of a page or the items of a section.
     */
    protected function isPlainContentCollection(Node $node): bool
    {
        return $this->nodeAccessService->isOfType($node, 'Neos.Neos:ContentCollection')
            && !$this->nodeAccessService->isOfType($node, 'Neos.Neos:Content');
    }

    /**
     * The documents from the site down to the given page, the page included.
     *
     * @return Node[]
     */
    protected function collectBreadcrumb(Node $node): array
    {
        $documents = [];
        foreach (array_merge([$node], $this->nodeAccessService->ancestors($node)) as $current) {
            if (!$this->nodeAccessService->isDocument($current)) {
                break;
            }
            $documents[] = $current;
        }
        return array_reverse($documents);
    }

    /**
     * The visual compare renders a page through this package's preview route.
     * A fresh UriBuilder on the main request is needed because the GraphQL
     * request has its own format ("json"), for which no preview route exists;
     * setRequest() resets the format, so the route default "html" applies.
     */
    protected function buildPreviewUri(NodeAddress $nodeAddress, ActionRequest $request): string
    {
        $uriBuilder = new UriBuilder();
        $uriBuilder->setRequest($request->getMainRequest());
        return $uriBuilder->reset()
            ->setCreateAbsoluteUri(false)
            ->uriFor('show', ['node' => $nodeAddress->toJson()], 'Preview', 'NEOSidekick.WorkspaceReview');
    }

    /**
     * The "before" rendering of a page is its state in the base workspace of
     * the reviewed one, read in the page's own dimension space point.
     */
    protected function buildBasePreviewUri(Node $documentNode, WorkspaceName $baseWorkspaceName, ActionRequest $request): ?string
    {
        $baseNode = $this->nodeAccessService->findInWorkspace($documentNode, $baseWorkspaceName);
        if ($baseNode === null || $this->nodeAccessService->isRemoved($baseNode)) {
            return null;
        }
        return $this->buildPreviewUri(NodeAddress::fromNode($baseNode), $request);
    }

    /**
     * Neos 9 has no frontend URI for a workspace other than "live", so the
     * page opens in the backend preview of the reviewed workspace.
     */
    protected function buildOpenUri(Node $documentNode, ActionRequest $request): ?string
    {
        try {
            return (string)$this->nodeUriBuilderFactory
                ->forActionRequest($request->getMainRequest())
                ->previewUriFor(NodeAddress::fromNode($documentNode));
        } catch (\Throwable $exception) {
            // A page outside a site has no URI; the review still lists its changes.
            return null;
        }
    }

    /**
     * The page in the Neos UI, which always opens the current user's own
     * workspace, on a domain of the page's Neos site: the Neos UI takes its
     * Neos site from the request's domain.
     */
    protected function buildEditUri(Node $documentNode, ActionRequest $request): ?string
    {
        $uriBuilder = new UriBuilder();
        $uriBuilder->setRequest($request->getMainRequest());
        try {
            $uri = $uriBuilder->reset()
                ->setCreateAbsoluteUri(false)
                ->setFormat('html')
                ->uriFor('index', ['node' => NodeAddress::fromNode($documentNode)->toJson()], 'Backend', 'Neos.Neos.Ui');
        } catch (\Throwable $exception) {
            return null;
        }
        $siteNode = $this->findSiteNode($documentNode);
        $site = $siteNode?->name === null ? null : $this->siteRepository->findOneByNodeName(SiteNodeName::fromNodeName($siteNode->name));
        $httpRequest = $request->getMainRequest()->getHttpRequest();
        try {
            $requestSite = SiteDetectionResult::fromRequest($httpRequest)->siteNodeName;
        } catch (SiteDetectionFailedException $exception) {
            $requestSite = null;
        }
        return (string)$this->siteDomainService->onDomainOfSite(new Uri($uri), $site, $requestSite, $httpRequest->getUri());
    }

    /**
     * Builds an array of changes for the sites in the given workspace, grouped
     * by site node name, dimension space point hash and document path below
     * the site node. Unlike the core, "isNew" and "isMoved" refer to the base
     * workspace in the node's own dimension space point.
     *
     * @return array<string, array<string, mixed>>
     */
    public function computeSiteChanges(ContentRepository $contentRepository, Workspace $workspace, WorkspaceName $baseWorkspaceName): array
    {
        $siteChanges = [];
        foreach ($this->findChangedNodesWithChanges($contentRepository, $workspace) as [$node, $change]) {
            if ($this->isPlainContentCollection($node)) {
                continue;
            }

            $document = $this->nodeAccessService->closestDocument($node);
            $site = $document === null ? null : $this->findSiteNode($document);
            // A broken root line should not happen, but leaves nothing to group by.
            if ($document === null || $site === null || $site->name === null) {
                continue;
            }

            $siteNodeName = $site->name->value;
            $sitePath = $this->nodeAccessService->nodePath($site);
            $documentPath = ltrim(substr($this->nodeAccessService->nodePath($document), strlen($sitePath)), '/');
            $relativePath = substr($this->nodeAccessService->nodePath($node), strlen($sitePath) + 1 + strlen($documentPath));
            $dimensionHash = $node->dimensionSpacePoint->hash;

            $siteChanges[$siteNodeName]['documents'][$dimensionHash][$documentPath]['documentNode'] = $document;
            $siteChanges[$siteNodeName]['documents'][$dimensionHash][$documentPath]['changes'][$relativePath] = [
                'node' => $node,
                'recordedMove' => $change->moved,
            ];
        }

        ksort($siteChanges);
        foreach ($siteChanges as $siteKey => $site) {
            foreach ($site['documents'] as $dimensionHash => $documentsPerDimension) {
                foreach ($documentsPerDimension as $documentKey => $document) {
                    $flags = $this->nodeChangeService->flagsAgainstBaseWorkspace($document['documentNode'], $baseWorkspaceName);
                    $siteChanges[$siteKey]['documents'][$dimensionHash][$documentKey]['isNew'] = $flags['isNew'];
                    $siteChanges[$siteKey]['documents'][$dimensionHash][$documentKey]['isMoved'] = $flags['isMoved'];
                    foreach ($document['changes'] as $changeKey => $change) {
                        $flags = $this->nodeChangeService->flagsAgainstBaseWorkspace($change['node'], $baseWorkspaceName);
                        $siteChanges[$siteKey]['documents'][$dimensionHash][$documentKey]['changes'][$changeKey]['isNew'] = $flags['isNew'];
                        $siteChanges[$siteKey]['documents'][$dimensionHash][$documentKey]['changes'][$changeKey]['isMoved'] = $flags['isMoved'];
                    }
                }
                ksort($siteChanges[$siteKey]['documents'][$dimensionHash]);
            }
        }
        return $siteChanges;
    }

    /**
     * The nodes with pending changes in the workspace, as the review lists
     * them.
     *
     * @return Node[]
     */
    public function findChangedNodes(ContentRepository $contentRepository, Workspace $workspace): array
    {
        return array_map(
            static fn(array $nodeAndChange): Node => $nodeAndChange[0],
            $this->findChangedNodesWithChanges($contentRepository, $workspace)
        );
    }

    /**
     * Resolves every pending change to the node it concerns, read without
     * visibility constraints so removed and hidden nodes are found as well.
     *
     * @return array<int, array{0: Node, 1: Change}>
     */
    protected function findChangedNodesWithChanges(ContentRepository $contentRepository, Workspace $workspace): array
    {
        $result = [];
        $contentGraph = $contentRepository->getContentGraph($workspace->workspaceName);
        foreach ($this->workspacePublishingService->pendingWorkspaceChanges($contentRepository->id, $workspace->workspaceName) as $change) {
            if ($change->originDimensionSpacePoint !== null) {
                $node = $contentGraph
                    ->getSubgraph($change->originDimensionSpacePoint->toDimensionSpacePoint(), VisibilityConstraints::createEmpty())
                    ->findNodeById($change->nodeAggregateId);
            } else {
                // Changes such as a new node type apply to the whole aggregate;
                // any of its nodes stands for it, as in the core module.
                $nodeAggregate = $contentGraph->findNodeAggregateById($change->nodeAggregateId);
                $occupied = $nodeAggregate?->occupiedDimensionSpacePoints->getPoints() ?? [];
                $node = $occupied === [] ? null : $contentGraph
                    ->getSubgraph(reset($occupied)->toDimensionSpacePoint(), VisibilityConstraints::createEmpty())
                    ->findNodeById($change->nodeAggregateId);
            }
            if ($node !== null) {
                $result[] = [$node, $change];
            }
        }
        return $result;
    }

    protected function findSiteNode(Node $document): ?Node
    {
        foreach (array_merge([$document], $this->nodeAccessService->ancestors($document)) as $node) {
            if ($this->nodeAccessService->isOfType($node, NodeTypeNameFactory::NAME_SITE)) {
                return $node;
            }
        }
        return null;
    }
}
