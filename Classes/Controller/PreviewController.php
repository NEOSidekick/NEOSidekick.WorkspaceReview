<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Controller;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\SubtreeTagging\NeosVisibilityConstraints;
use Neos\Neos\View\FusionView;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindClosestNodeFilter;
use NEOSidekick\WorkspaceReview\Domain\Service\WorkspaceAccessService;

/**
 * Renders a document for the visual compare of the workspace review: the
 * page as the site renders it, in the reviewed workspace or in its base
 * workspace. While this controller renders, Root.fusion marks every content
 * element with its node identifier, so the review can place change markers on
 * the page.
 *
 * Hidden elements are rendered, removed ones are not: the compare marks the
 * former in place and restores the latter from the base rendering.
 *
 * The content cache is switched off for this rendering. The marked-up output
 * must never be cached for site visitors, and a cached plain rendering must
 * not be served here instead of the marked-up one.
 */
class PreviewController extends ActionController
{
    protected $defaultViewObjectName = FusionView::class;

    /**
     * @Flow\Inject
     * @var ContentRepositoryRegistry
     */
    protected $contentRepositoryRegistry;

    /**
     * @Flow\Inject
     * @var WorkspaceAccessService
     */
    protected $workspaceAccessService;

    /**
     * @param string $node the serialized node address of the document
     * @throws AccessDeniedException
     */
    public function showAction(string $node): void
    {
        $nodeAddress = NodeAddress::fromJsonString($node);
        if (
            !$nodeAddress->workspaceName->isLive()
            && !$this->workspaceAccessService->canReview($nodeAddress->contentRepositoryId, $nodeAddress->workspaceName)
        ) {
            throw new AccessDeniedException('The current user may not read workspace "' . $nodeAddress->workspaceName->value . '".', 1757600000);
        }

        $subgraph = $this->contentRepositoryRegistry->get($nodeAddress->contentRepositoryId)
            ->getContentGraph($nodeAddress->workspaceName)
            ->getSubgraph($nodeAddress->dimensionSpacePoint, NeosVisibilityConstraints::excludeRemoved());
        $documentNode = $subgraph->findNodeById($nodeAddress->aggregateId);
        $site = $subgraph->findClosestNode($nodeAddress->aggregateId, FindClosestNodeFilter::create(nodeTypes: NodeTypeNameFactory::NAME_SITE));
        if ($documentNode === null || $site === null) {
            $this->throwStatus(404, 'The page does not exist in this workspace.');
        }

        $this->response->setHttpHeader('Cache-Control', 'no-store');
        $this->view->setOption('enableContentCache', false);
        $this->view->assignMultiple([
            'value' => $documentNode,
            'site' => $site,
        ]);
    }
}
