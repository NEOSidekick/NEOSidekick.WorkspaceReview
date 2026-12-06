<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Controller;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\Flow\Mvc\Controller\ActionController;

/**
 * The "Review changes" link of the Neos UI points to the review of the core
 * workspace module. A route in front of it sends that link here, and this
 * controller forwards it to the review of this package. Whether the user may
 * review the workspace is checked there.
 */
class ReviewLinkController extends ActionController
{
    /**
     * @param array $moduleArguments the arguments of the core review, of which "workspace" is read
     */
    public function redirectAction(array $moduleArguments = []): void
    {
        $workspace = $moduleArguments['workspace'] ?? null;
        $arguments = is_string($workspace) && $workspace !== ''
            ? ['module' => 'management/workspace-review', 'moduleArguments' => ['@action' => 'show', 'workspace' => $workspace]]
            : ['module' => 'management/workspace'];

        $this->redirectToUri(
            $this->uriBuilder->reset()
                ->setCreateAbsoluteUri(false)
                ->uriFor('index', $arguments, 'Backend\\Module', 'Neos.Neos')
        );
    }
}
