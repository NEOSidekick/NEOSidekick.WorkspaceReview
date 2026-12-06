<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\GraphQL\Context;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Neos\FrontendRouting\SiteDetection\SiteDetectionResult;

/** Holds the request the review's preview and backend URIs are built for. */
class ReviewContext
{
    public function __construct(
        protected readonly ActionRequest $request
    ) {
    }

    public function getRequest(): ActionRequest
    {
        return $this->request;
    }

    public function getContentRepositoryId(): ContentRepositoryId
    {
        return SiteDetectionResult::fromRequest($this->request->getHttpRequest())->contentRepositoryId;
    }
}
