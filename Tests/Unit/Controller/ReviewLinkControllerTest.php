<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Controller;

use Neos\Flow\Mvc\ActionResponse;
use Neos\Flow\Mvc\Exception\StopActionException;
use Neos\Flow\Mvc\Routing\UriBuilder;
use Neos\Flow\Tests\UnitTestCase;
use NEOSidekick\WorkspaceReview\Controller\ReviewLinkController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ReviewLinkControllerTest extends UnitTestCase
{
    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function links(): array
    {
        return [
            'a workspace' => [
                ['workspace' => 'user-admin'],
                ['module' => 'management/workspace-review', 'moduleArguments' => ['@action' => 'show', 'workspace' => 'user-admin']],
            ],
            'no workspace' => [[], ['module' => 'management/workspace']],
        ];
    }

    /**
     * @param array<string, mixed> $moduleArguments
     * @param array<string, mixed> $expectedArguments
     */
    #[Test]
    #[DataProvider('links')]
    public function theReviewLinkOfTheNeosUiOpensTheReviewOfThisPackage(array $moduleArguments, array $expectedArguments): void
    {
        $uriBuilder = $this->createMock(UriBuilder::class);
        $uriBuilder->method('reset')->willReturnSelf();
        $uriBuilder->method('setCreateAbsoluteUri')->willReturnSelf();
        $uriBuilder->expects(self::once())->method('uriFor')
            ->with('index', $expectedArguments, 'Backend\\Module', 'Neos.Neos')
            ->willReturn('/neos/target');
        $controller = new ReviewLinkController();
        $this->inject($controller, 'uriBuilder', $uriBuilder);
        $this->inject($controller, 'response', new ActionResponse());

        try {
            $controller->redirectAction($moduleArguments);
            self::fail('The action did not redirect.');
        } catch (StopActionException $exception) {
            $location = $exception->response->getHeaderLine('Location');
        }

        self::assertSame('/neos/target', $location);
    }
}
