<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Service;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\Flow\Annotations as Flow;
use NEOSidekick\WorkspaceReview\Domain\Publishing\PublishingDependencies;

/**
 * The publishing dependencies of a workspace, read from the same grouping of
 * its changes the review shows. The review module and the plugin call it
 * before they publish or discard a selection of changes.
 *
 * @Flow\Scope("singleton")
 * @api
 */
class PublishingDependencyService
{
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

    public function forWorkspace(ContentRepository $contentRepository, Workspace $workspace): PublishingDependencies
    {
        if ($workspace->baseWorkspaceName === null) {
            return new PublishingDependencies([]);
        }
        return $this->fromSiteChanges(
            $this->reviewService->computeSiteChanges($contentRepository, $workspace, $workspace->baseWorkspaceName)
        );
    }

    /**
     * @param array<string, array<string, mixed>> $siteChanges as ReviewService::computeSiteChanges() returns them
     */
    public function fromSiteChanges(array $siteChanges): PublishingDependencies
    {
        $pages = [];
        foreach ($siteChanges as $site) {
            foreach ($site['documents'] ?? [] as $dimensionHash => $documents) {
                foreach ($documents as $document) {
                    /** @var Node $documentNode */
                    $documentNode = $document['documentNode'];
                    $changes = [];
                    foreach ($document['changes'] ?? [] as $change) {
                        /** @var Node $node */
                        $node = $change['node'];
                        $changes[] = [
                            'nodeAddress' => NodeAddress::fromNode($node)->toJson(),
                            'aggregateId' => $node->aggregateId->value,
                            'nodePath' => $this->nodeAccessService->nodePath($node),
                            'isNewOrMoved' => ($change['isNew'] ?? false) || ($change['isMoved'] ?? false),
                        ];
                    }
                    $pages[] = [
                        'id' => self::pageId($documentNode),
                        'label' => $this->nodeAccessService->label($documentNode),
                        'nodePath' => $this->nodeAccessService->nodePath($documentNode),
                        'dimensions' => (string)$dimensionHash,
                        'isNewOrMoved' => ($document['isNew'] ?? false) || ($document['isMoved'] ?? false),
                        'changes' => $changes,
                    ];
                }
            }
        }
        return new PublishingDependencies($pages);
    }

    /**
     * The id of a changed page in the GraphQL API: "<aggregate id>-<dimension space point hash>".
     */
    public static function pageId(Node $documentNode): string
    {
        return $documentNode->aggregateId->value . '-' . $documentNode->dimensionSpacePoint->hash;
    }
}
