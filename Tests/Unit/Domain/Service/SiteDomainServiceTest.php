<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Tests\Unit\Domain\Service;

use Doctrine\Common\Collections\ArrayCollection;
use GuzzleHttp\Psr7\Uri;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Model\SiteNodeName;
use NEOSidekick\WorkspaceReview\Domain\Service\SiteDomainService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SiteDomainServiceTest extends UnitTestCase
{
    private const EDIT = '/neos/content?node=%7B%22aggregateId%22%3A%22contact%22%7D';

    public static function cases(): array
    {
        return [
            'relative URI of another Neos site' => [
                self::EDIT, 'https://backend.test/neos/management/workspace-review', 'https://b.test' . self::EDIT,
            ],
            'request on a further domain of the same Neos site' => [
                self::EDIT, 'https://www.b.test/neos/management/workspace-review', self::EDIT,
            ],
            'request port kept when the domain has none' => [
                self::EDIT, 'https://backend.test:8443/neos', 'https://b.test:8443' . self::EDIT,
            ],
        ];
    }

    #[Test]
    #[DataProvider('cases')]
    public function movesTheUriToThePrimaryDomainOfTheSite(string $uri, string $requestUri, string $expected): void
    {
        $primary = $this->domain('b.test');
        $site = $this->createMock(Site::class);
        $site->method('getPrimaryDomain')->willReturn($primary);
        $site->method('getActiveDomains')->willReturn(new ArrayCollection([$primary, $this->domain('www.b.test')]));

        self::assertSame($expected, (string)(new SiteDomainService())->onDomainOfSite(new Uri($uri), $site, null, new Uri($requestUri)));
    }

    /**
     * Neos matches "backend.b.test" to the domain "b.test", so a request there
     * already belongs to site B, whatever its hostname.
     */
    #[Test]
    public function followsTheSiteNeosResolvedForTheRequest(): void
    {
        $site = $this->createMock(Site::class);
        $site->method('getNodeName')->willReturn(SiteNodeName::fromString('site-b'));
        $site->method('getPrimaryDomain')->willReturn($this->domain('b.test'));
        $site->method('getActiveDomains')->willReturn(new ArrayCollection([$this->domain('b.test')]));
        $service = new SiteDomainService();
        $requestUri = new Uri('https://backend.b.test/neos');

        self::assertSame(self::EDIT, (string)$service->onDomainOfSite(new Uri(self::EDIT), $site, SiteNodeName::fromString('site-b'), $requestUri));
        self::assertSame(
            'https://b.test' . self::EDIT,
            (string)$service->onDomainOfSite(new Uri(self::EDIT), $site, SiteNodeName::fromString('site-a'), $requestUri)
        );
    }

    #[Test]
    public function keepsTheUriWhenTheSiteHasNoDomainOrIsUnknown(): void
    {
        $site = $this->createMock(Site::class);
        $site->method('getPrimaryDomain')->willReturn(null);
        $service = new SiteDomainService();

        self::assertSame(self::EDIT, (string)$service->onDomainOfSite(new Uri(self::EDIT), $site, null, new Uri('https://backend.test/neos')));
        self::assertSame(self::EDIT, (string)$service->onDomainOfSite(new Uri(self::EDIT), null, null, new Uri('https://backend.test/neos')));
    }

    private function domain(string $hostname): Domain
    {
        $domain = $this->createMock(Domain::class);
        $domain->method('getHostname')->willReturn($hostname);
        $domain->method('getScheme')->willReturn('https');
        $domain->method('getPort')->willReturn(null);
        return $domain;
    }
}
