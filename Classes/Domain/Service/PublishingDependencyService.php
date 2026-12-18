<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Service;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\Workspace;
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

    public function forWorkspace(Workspace $workspace): PublishingDependencies
    {
        return self::fromSiteChanges($this->reviewService->computeSiteChanges($workspace));
    }

    /**
     * @param array<string, array<string, mixed>> $siteChanges as ReviewService::computeSiteChanges() returns them
     */
    public static function fromSiteChanges(array $siteChanges): PublishingDependencies
    {
        $pages = [];
        foreach ($siteChanges as $site) {
            foreach ($site['documents'] ?? [] as $dimensionHash => $documents) {
                foreach ($documents as $document) {
                    /** @var NodeInterface $documentNode */
                    $documentNode = $document['documentNode'];
                    $changes = [];
                    foreach ($document['changes'] ?? [] as $change) {
                        /** @var NodeInterface $node */
                        $node = $change['node'];
                        $changes[] = [
                            'contextPath' => $node->getContextPath(),
                            'nodePath' => $node->getPath(),
                            'isNewOrMoved' => ($change['isNew'] ?? false) || ($change['isMoved'] ?? false),
                            'isRemoved' => $node->isRemoved(),
                        ];
                    }
                    $pages[] = [
                        'id' => self::pageId($documentNode, (string)$dimensionHash),
                        'label' => (string)$documentNode->getLabel(),
                        'nodePath' => $documentNode->getPath(),
                        // Without the path in the base workspace, a moved page
                        // carries no subpages.
                        'basePath' => $document['basePath'] ?? null,
                        'dimensions' => (string)$dimensionHash,
                        'isNewOrMoved' => ($document['isNew'] ?? false) || ($document['isMoved'] ?? false),
                        'isRemoved' => $documentNode->isRemoved(),
                        'changes' => $changes,
                    ];
                }
            }
        }
        return new PublishingDependencies($pages);
    }

    /**
     * The id of a changed page in the GraphQL API: "<identifier>-<dimensionHash>".
     */
    public static function pageId(NodeInterface $documentNode, string $dimensionHash): string
    {
        return $documentNode->getIdentifier() . '-' . $dimensionHash;
    }
}
