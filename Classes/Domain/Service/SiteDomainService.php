<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Service;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Repository\SiteRepository;
use Psr\Http\Message\UriInterface;

/**
 * Neos 8 takes the Neos site of the preview and of the Neos UI from the
 * request's domain, so a page of another Neos site can only be shown and
 * edited on a domain of that site. The backend session is bound to its host:
 * on another domain the editor logs in once and Neos then continues to the
 * requested page.
 *
 * @Flow\Scope("singleton")
 */
class SiteDomainService
{
    /**
     * @Flow\Inject
     * @var SiteRepository
     */
    protected $siteRepository;

    /**
     * The URI on the primary domain of the node's Neos site, unchanged when the
     * request already uses one of its domains or the site has none.
     */
    public function onDomainOfNodeSite(UriInterface $uri, NodeInterface $node, UriInterface $requestUri): UriInterface
    {
        // Node paths of Neos sites have the form /sites/<site node name>/…
        $siteNodeName = explode('/', $node->getPath())[2] ?? '';
        $site = $siteNodeName !== '' ? $this->siteRepository->findOneByNodeName($siteNodeName) : null;
        $primaryDomain = $site?->getPrimaryDomain();
        if ($primaryDomain === null) {
            return $uri;
        }
        foreach ($site->getActiveDomains() as $domain) {
            /** @var Domain $domain */
            if ($domain->getHostname() === $requestUri->getHost()) {
                return $uri;
            }
        }

        // The port follows LinkingService::createSiteUri: the domain's own, else the request's.
        return $uri
            ->withScheme($primaryDomain->getScheme() ?: $requestUri->getScheme())
            ->withHost($primaryDomain->getHostname())
            ->withPort($primaryDomain->getPort() ?: $requestUri->getPort());
    }
}
