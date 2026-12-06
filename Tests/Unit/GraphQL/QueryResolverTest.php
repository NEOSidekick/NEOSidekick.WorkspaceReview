<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\GraphQL;

require_once __DIR__ . '/../CreatesNodes.php';

use GraphQL\Error\UserError;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphReadModelInterface;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceStatus;
use Neos\Flow\Tests\UnitTestCase;
use NEOSidekick\WorkspaceReview\Domain\Service\ReviewService;
use NEOSidekick\WorkspaceReview\Domain\Service\WorkspaceAccessService;
use NEOSidekick\WorkspaceReview\GraphQL\Context\ReviewContext;
use NEOSidekick\WorkspaceReview\GraphQL\Resolver\Type\QueryResolver;
use NEOSidekick\WorkspaceReview\Tests\Unit\CreatesNodes;
use PHPUnit\Framework\Attributes\Test;

class QueryResolverTest extends UnitTestCase
{
    use CreatesNodes;

    /**
     * The resolver hands the review array on unchanged: graphql-php's default
     * field resolver reads it by key, so no mapping sits in between.
     */
    #[Test]
    public function workspaceAnswersWithTheReviewOfTheNamedWorkspace(): void
    {
        $review = ['name' => 'user-admin', 'title' => 'Admin', 'sites' => []];
        $workspace = $this->createWorkspace('user-admin', true);
        $context = $this->createContext();
        $contentRepository = $this->createContentRepository($workspace);
        $reviewService = $this->createMock(ReviewService::class);
        $reviewService->expects(self::once())->method('build')->with($contentRepository, $workspace, $context)->willReturn($review);

        $resolver = $this->createResolver($contentRepository, true, $reviewService);

        self::assertSame($review, $resolver->workspace(null, ['name' => 'user-admin'], $context));
    }

    #[Test]
    public function workspaceRefusesAWorkspaceTheCurrentUserMayNotReview(): void
    {
        $resolver = $this->createResolver($this->createContentRepository($this->createWorkspace('user-someone', true)), false);

        $this->expectException(UserError::class);
        $resolver->workspace(null, ['name' => 'user-someone'], $this->createContext());
    }

    /**
     * Live has no base workspace, so there is nothing a review could compare
     * it against - and every editor may read it.
     */
    #[Test]
    public function workspaceRefusesTheLiveWorkspace(): void
    {
        $resolver = $this->createResolver($this->createContentRepository($this->createWorkspace('live', false)), true);

        $this->expectException(UserError::class);
        $resolver->workspace(null, ['name' => 'live'], $this->createContext());
    }

    #[Test]
    public function workspaceRefusesAnUnknownWorkspace(): void
    {
        $resolver = $this->createResolver($this->createContentRepository(null), true);

        $this->expectException(UserError::class);
        $resolver->workspace(null, ['name' => 'does-not-exist'], $this->createContext());
    }

    #[Test]
    public function workspaceRefusesAnInvalidWorkspaceName(): void
    {
        $resolver = $this->createResolver($this->createContentRepository(null), true);

        $this->expectException(UserError::class);
        $resolver->workspace(null, ['name' => 'Not a workspace name!'], $this->createContext());
    }

    private function createWorkspace(string $name, bool $hasBaseWorkspace): Workspace
    {
        return Workspace::create(
            WorkspaceName::fromString($name),
            $hasBaseWorkspace ? WorkspaceName::forLive() : null,
            ContentStreamId::fromString('cs'),
            WorkspaceStatus::UP_TO_DATE,
            $hasBaseWorkspace
        );
    }

    private function createContentRepository(?Workspace $workspace): ContentRepository
    {
        $readModel = $this->createMock(ContentGraphReadModelInterface::class);
        $readModel->method('findWorkspaceByName')->willReturnCallback(
            static fn(WorkspaceName $name): ?Workspace => $workspace !== null && $workspace->workspaceName->equals($name) ? $workspace : null
        );
        return self::createTestContentRepository(['contentGraphReadModel' => $readModel]);
    }

    private function createContext(): ReviewContext
    {
        $context = $this->createMock(ReviewContext::class);
        $context->method('getContentRepositoryId')->willReturn(ContentRepositoryId::fromString('default'));
        return $context;
    }

    private function createResolver(ContentRepository $contentRepository, bool $canReview, ?ReviewService $reviewService = null): QueryResolver
    {
        $workspaceAccessService = $this->createMock(WorkspaceAccessService::class);
        $workspaceAccessService->method('canReview')->willReturn($canReview);

        $resolver = new QueryResolver();
        $this->inject($resolver, 'contentRepositoryRegistry', self::createTestContentRepositoryRegistry($contentRepository));
        $this->inject($resolver, 'workspaceAccessService', $workspaceAccessService);
        $this->inject($resolver, 'reviewService', $reviewService ?? $this->createMock(ReviewService::class));
        return $resolver;
    }
}
