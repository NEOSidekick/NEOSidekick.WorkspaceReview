<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Domain\Service;

use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceStatus;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\Domain\Model\WorkspacePermissions;
use NEOSidekick\WorkspaceReview\Domain\Service\WorkspaceAccessService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class WorkspaceAccessServiceTest extends UnitTestCase
{
    public static function reviewPermissions(): array
    {
        return [
            'readable workspace' => [WorkspacePermissions::create(true, false, false, ''), true],
            'another owners private workspace with management permission' => [WorkspacePermissions::manage(''), true],
            'another owners workspace without permission' => [WorkspacePermissions::none(''), false],
        ];
    }

    #[Test]
    #[DataProvider('reviewPermissions')]
    public function canReviewRequiresReadOrManagementPermission(WorkspacePermissions $permissions, bool $allowed): void
    {
        $service = $this->createService(['review' => $permissions]);

        self::assertSame($allowed, $service->canReview(ContentRepositoryId::fromString('default'), WorkspaceName::fromString('review')));
    }

    /**
     * Publishing writes to the base workspace, so it is the rights on that
     * workspace that count, not those on the reviewed one.
     */
    #[Test]
    public function canPublishToBaseRequiresWritePermissionOnTheBaseWorkspace(): void
    {
        $contentRepositoryId = ContentRepositoryId::fromString('default');
        $review = Workspace::create(WorkspaceName::fromString('review'), WorkspaceName::fromString('staging'), ContentStreamId::fromString('cs'), WorkspaceStatus::UP_TO_DATE, true);
        $root = Workspace::create(WorkspaceName::fromString('staging'), null, ContentStreamId::fromString('cs2'), WorkspaceStatus::UP_TO_DATE, false);

        self::assertTrue($this->createService([
            'review' => WorkspacePermissions::none(''),
            'staging' => WorkspacePermissions::create(true, true, false, ''),
        ])->canPublishToBase($contentRepositoryId, $review));
        self::assertFalse($this->createService([
            'review' => WorkspacePermissions::all(''),
            'staging' => WorkspacePermissions::create(true, false, true, ''),
        ])->canPublishToBase($contentRepositoryId, $review));
        self::assertFalse($this->createService(['staging' => WorkspacePermissions::all('')])->canPublishToBase($contentRepositoryId, $root));
    }

    /**
     * The permissions are what the content repository authorization of Neos
     * answers for the current user, per workspace.
     *
     * @param array<string, WorkspacePermissions> $permissions
     */
    private function createService(array $permissions): WorkspaceAccessService
    {
        return new class ($permissions) extends WorkspaceAccessService {
            public function __construct(private readonly array $grantedPermissions)
            {
            }

            protected function permissions(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName): WorkspacePermissions
            {
                return $this->grantedPermissions[$workspaceName->value] ?? WorkspacePermissions::none('');
            }
        };
    }
}
