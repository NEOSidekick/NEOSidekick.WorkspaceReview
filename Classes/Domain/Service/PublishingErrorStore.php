<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Service;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\Flow\Annotations as Flow;

/**
 * Hands why a publish or discard was refused to the review page the action
 * redirects to, and to that page view only. A flash message would be too
 * short for the list of pages, and the popup has no backend chrome that shows
 * one; the review renders the error as a box above its changes instead.
 *
 * @Flow\Scope("session")
 */
class PublishingErrorStore
{
    /**
     * @var array<string, mixed>|null
     */
    protected $error = null;

    /**
     * @param array<string, mixed> $error
     * @Flow\Session(autoStart=true)
     */
    public function set(array $error): void
    {
        $this->error = $error;
    }

    /**
     * Returns the stored error and forgets it.
     *
     * @return array<string, mixed>|null
     */
    public function take(): ?array
    {
        $error = $this->error;
        $this->error = null;
        return $error;
    }
}
