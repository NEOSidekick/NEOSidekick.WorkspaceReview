<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Service;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Repository\DomainRepository;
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
     * @Flow\Inject
     * @var DomainRepository
     */
    protected $domainRepository;

    /**
     * The URI on the primary domain of the node's Neos site, unchanged when
     * Neos already resolves the request's host to that site or the site has
     * no domain. Neos matches a host by its trailing labels as well, so a
     * backend.example.org belongs to the site of example.org.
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
        if ($this->domainRepository->findOneByHost($requestUri->getHost(), true)?->getSite() === $site) {
            return $uri;
        }

        // The port follows LinkingService::createSiteUri: the domain's own, else the request's.
        return $uri
            ->withScheme($primaryDomain->getScheme() ?: $requestUri->getScheme())
            ->withHost($primaryDomain->getHostname())
            ->withPort($primaryDomain->getPort() ?: $requestUri->getPort());
    }
}
