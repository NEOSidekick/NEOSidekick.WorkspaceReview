<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Domain\Service;

use GuzzleHttp\Psr7\Uri;
use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\DomainRepository;
use Neos\Neos\Domain\Repository\SiteRepository;
use NEOSidekick\WorkspaceReview\Domain\Service\SiteDomainService;

class SiteDomainServiceTest extends UnitTestCase
{
    private const PREVIEW = '/neos/preview?node%5B__contextNodePath%5D=%2Fsites%2Fsite-b%40user-admin';

    /**
     * The site Neos resolves the request's host to: "b" for the node's site,
     * "other" for another site, null for none.
     */
    public static function cases(): array
    {
        return [
            'page of another Neos site' => [
                'https://backend.test' . self::PREVIEW, 'https://backend.test/neos/management/workspaces', 'other', 'https://b.test' . self::PREVIEW,
            ],
            'relative URI of another Neos site' => [
                self::PREVIEW, 'https://backend.test/neos/management/workspaces', 'other', 'https://b.test' . self::PREVIEW,
            ],
            'request on a host without a Neos site' => [
                'https://unknown.test' . self::PREVIEW, 'https://unknown.test/neos', null, 'https://b.test' . self::PREVIEW,
            ],
            'request on a further domain of the same Neos site' => [
                'https://www.b.test' . self::PREVIEW, 'https://www.b.test/neos/management/workspaces', 'b', 'https://www.b.test' . self::PREVIEW,
            ],
            'request on a host Neos matches to the same Neos site by its suffix' => [
                'https://backend.b.test' . self::PREVIEW, 'https://backend.b.test/neos', 'b', 'https://backend.b.test' . self::PREVIEW,
            ],
            'request port kept when the domain has none' => [
                'https://backend.test:8443' . self::PREVIEW, 'https://backend.test:8443/neos', 'other', 'https://b.test:8443' . self::PREVIEW,
            ],
        ];
    }

    /**
     * @test
     * @dataProvider cases
     */
    public function movesTheUriToAPrimaryDomainOfTheNodesSite(string $uri, string $requestUri, ?string $requestSite, string $expected): void
    {
        $site = $this->createMock(Site::class);
        $site->method('getPrimaryDomain')->willReturn($this->domain('b.test'));
        $siteRepository = $this->createMock(SiteRepository::class);
        $siteRepository->method('findOneByNodeName')->with('site-b')->willReturn($site);
        $sites = ['b' => $site, 'other' => $this->createMock(Site::class)];
        $requestDomain = null;
        if ($requestSite !== null) {
            $requestDomain = $this->domain((new Uri($requestUri))->getHost());
            $requestDomain->method('getSite')->willReturn($sites[$requestSite]);
        }
        $domainRepository = $this->createMock(DomainRepository::class);
        $domainRepository->method('findOneByHost')->with((new Uri($requestUri))->getHost(), true)->willReturn($requestDomain);

        $service = new SiteDomainService();
        $this->inject($service, 'siteRepository', $siteRepository);
        $this->inject($service, 'domainRepository', $domainRepository);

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

    /**
     * @return Domain&\PHPUnit\Framework\MockObject\MockObject
     */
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
