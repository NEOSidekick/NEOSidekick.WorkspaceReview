<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Domain\Service;

use Doctrine\Common\Collections\ArrayCollection;
use GuzzleHttp\Psr7\Uri;
use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\SiteRepository;
use NEOSidekick\WorkspaceReview\Domain\Service\SiteDomainService;

class SiteDomainServiceTest extends UnitTestCase
{
    private const PREVIEW = '/neos/preview?node%5B__contextNodePath%5D=%2Fsites%2Fsite-b%40user-admin';

    public static function cases(): array
    {
        return [
            'page of another Neos site' => [
                'https://backend.test' . self::PREVIEW, 'https://backend.test/neos/management/workspaces', 'https://b.test' . self::PREVIEW,
            ],
            'relative URI of another Neos site' => [
                self::PREVIEW, 'https://backend.test/neos/management/workspaces', 'https://b.test' . self::PREVIEW,
            ],
            'request on a further domain of the same Neos site' => [
                'https://www.b.test' . self::PREVIEW, 'https://www.b.test/neos/management/workspaces', 'https://www.b.test' . self::PREVIEW,
            ],
            'request port kept when the domain has none' => [
                'https://backend.test:8443' . self::PREVIEW, 'https://backend.test:8443/neos', 'https://b.test:8443' . self::PREVIEW,
            ],
        ];
    }

    /**
     * @test
     * @dataProvider cases
     */
    public function movesTheUriToAPrimaryDomainOfTheNodesSite(string $uri, string $requestUri, string $expected): void
    {
        $primary = $this->domain('b.test');
        $site = $this->createMock(Site::class);
        $site->method('getPrimaryDomain')->willReturn($primary);
        $site->method('getActiveDomains')->willReturn(new ArrayCollection([$primary, $this->domain('www.b.test')]));
        $siteRepository = $this->createMock(SiteRepository::class);
        $siteRepository->method('findOneByNodeName')->with('site-b')->willReturn($site);

        $service = new SiteDomainService();
        $this->inject($service, 'siteRepository', $siteRepository);

        self::assertSame($expected, (string)$service->onDomainOfNodeSite(new Uri($uri), $this->node('/sites/site-b/about'), new Uri($requestUri)));
    }

    /**
     * @test
     */
    public function keepsTheUriWhenTheNodesSiteHasNoDomain(): void
    {
        $site = $this->createMock(Site::class);
        $site->method('getPrimaryDomain')->willReturn(null);
        $siteRepository = $this->createMock(SiteRepository::class);
        $siteRepository->method('findOneByNodeName')->willReturn($site);

        $service = new SiteDomainService();
        $this->inject($service, 'siteRepository', $siteRepository);

        $uri = 'https://backend.test' . self::PREVIEW;
        self::assertSame($uri, (string)$service->onDomainOfNodeSite(new Uri($uri), $this->node('/sites/site-b'), new Uri('https://backend.test/neos')));
    }

    private function domain(string $hostname): Domain
    {
        $domain = $this->createMock(Domain::class);
        $domain->method('getHostname')->willReturn($hostname);
        $domain->method('getScheme')->willReturn('https');
        $domain->method('getPort')->willReturn(null);
        return $domain;
    }

    private function node(string $path): NodeInterface
    {
        $node = $this->createMock(NodeInterface::class);
        $node->method('getPath')->willReturn($path);
        return $node;
    }
}
