<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Service;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Neos\Domain\Model\WorkspacePermissions;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;

/**
 * The rules by which the review, its API and its preview decide what the
 * current user may do with a workspace: review the changes of a workspace
 * the user may read or manage, and publish them to a base workspace the user
 * may write to.
 *
 * @Flow\Scope("singleton")
 */
class WorkspaceAccessService
{
    /**
     * @Flow\Inject
     * @var ContentRepositoryAuthorizationService
     */
    protected $authorizationService;

    /**
     * @Flow\Inject
     * @var SecurityContext
     */
    protected $securityContext;

    /**
     * @Flow\Inject
     * @var UserService
     */
    protected $userService;

    public function canReview(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName): bool
    {
        $permissions = $this->permissions($contentRepositoryId, $workspaceName);
        return $permissions->read || $permissions->manage;
    }

    public function canPublishToBase(ContentRepositoryId $contentRepositoryId, Workspace $workspace): bool
    {
        return $workspace->baseWorkspaceName !== null
            && $this->permissions($contentRepositoryId, $workspace->baseWorkspaceName)->write;
    }

    protected function permissions(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName): WorkspacePermissions
    {
        return $this->authorizationService->getWorkspacePermissions(
            $contentRepositoryId,
            $workspaceName,
            $this->securityContext->getRoles(),
            $this->userService->getCurrentUser()?->getId()
        );
    }
}
