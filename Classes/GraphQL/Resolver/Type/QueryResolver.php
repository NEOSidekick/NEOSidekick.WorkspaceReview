<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\GraphQL\Resolver\Type;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use GraphQL\Error\UserError;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use NEOSidekick\WorkspaceReview\Domain\Service\ReviewService;
use NEOSidekick\WorkspaceReview\Domain\Service\WorkspaceAccessService;
use NEOSidekick\WorkspaceReview\GraphQL\Context\ReviewContext;

/**
 * The single entry point of the read-only review API.
 *
 * @Flow\Scope("singleton")
 */
class QueryResolver
{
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
     * @Flow\Inject
     * @var ReviewService
     */
    protected $reviewService;

    /**
     * @param mixed $_ the root value, which this schema has none of
     * @param array<string, mixed> $variables
     * @return array<string, mixed> a Workspace as the SDL describes it
     */
    public function workspace($_, array $variables, ReviewContext $context): array
    {
        $contentRepository = $this->contentRepositoryRegistry->get($context->getContentRepositoryId());
        $workspace = $this->findReadableWorkspace($contentRepository, (string)($variables['name'] ?? ''));

        return $this->reviewService->build($contentRepository, $workspace, $context);
    }

    /**
     * Denials are thrown as client-safe user errors rather than as Flow's
     * AccessDeniedException: the latter is an ordinary throwable, which the
     * error transform would have to log, so every editor opening someone
     * else's workspace would write an exception file.
     */
    protected function findReadableWorkspace(ContentRepository $contentRepository, string $name): Workspace
    {
        $workspaceName = WorkspaceName::tryFromString($name);
        $workspace = $workspaceName === null ? null : $contentRepository->findWorkspaceByName($workspaceName);
        if (
            $workspace === null
            || $workspace->baseWorkspaceName === null
            || !$this->workspaceAccessService->canReview($contentRepository->id, $workspace->workspaceName)
        ) {
            // Keep missing, non-reviewable and unauthorized workspaces indistinguishable.
            throw new UserError(sprintf('No reviewable workspace "%s" is available.', $name));
        }

        return $workspace;
    }
}
