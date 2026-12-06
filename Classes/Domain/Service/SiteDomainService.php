<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Service;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Model\Site;
use Psr\Http\Message\UriInterface;

/**
 * The Neos UI of Neos 9 takes its Neos site from the request's domain, so a
 * page of another Neos site can only be edited on a domain of that site. The
 * backend session is bound to its host: on another domain the editor logs in
 * once and Neos then continues to the requested page.
 *
 * @Flow\Scope("singleton")
 */
class SiteDomainService
{
    /**
     * The URI on the primary domain of the Neos site, unchanged when the
     * request already uses one of its domains or the site has none.
     */
    public function onDomainOfSite(UriInterface $uri, ?Site $site, UriInterface $requestUri): UriInterface
    {
        $primaryDomain = $site?->getPrimaryDomain();
        if ($site === null || $primaryDomain === null) {
            return $uri;
        }
        foreach ($site->getActiveDomains() as $domain) {
            /** @var Domain $domain */
            if ($domain->getHostname() === $requestUri->getHost()) {
                return $uri;
            }
        }

        // The port follows the core's site URIs: the domain's own, else the request's.
        return $uri
            ->withScheme($primaryDomain->getScheme() ?: $requestUri->getScheme())
            ->withHost($primaryDomain->getHostname())
            ->withPort($primaryDomain->getPort() ?: $requestUri->getPort());
    }
}
