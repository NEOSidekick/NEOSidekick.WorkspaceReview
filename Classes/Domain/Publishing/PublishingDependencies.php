<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Publishing;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

/**
 * Which changes of a workspace can only be published or discarded together.
 *
 * A new or moved node exists in the base workspace only once the new or moved
 * pages it lives in are published as well. Every such page of the same
 * dimensions, its own page included, is "required" by the change. A plain
 * edit requires nothing. The browser takes these pages along when a change is
 * checked; the server rejects a selection that lacks them.
 *
 * Publishing a change needs the new or moved changes of every page it
 * requires. Discarding the document node of such a page needs every change
 * that requires the page, or those changes would be left without a parent.
 *
 * The review module and the plugin share this one rule.
 */
final class PublishingDependencies
{
    /**
     * @var array<string, array{id: string, label: string, nodePath: string, isNewOrMoved: bool, anchor: string|null, changes: string[]}>
     */
    private array $pages = [];

    /**
     * @var array<string, array{pageId: string, aggregateId: string, requires: string[]}>
     */
    private array $changes = [];

    /**
     * @param array<int, array{id: string, label: string, nodePath: string, dimensions: string, isNewOrMoved: bool, changes: array<int, array{nodeAddress: string, aggregateId: string, nodePath: string, isNewOrMoved: bool}>}> $pages
     *        every changed page of a workspace, each dimension variant a page of its own
     */
    public function __construct(array $pages)
    {
        foreach ($pages as $page) {
            $anchor = null;
            foreach ($page['changes'] as $change) {
                if ($change['nodePath'] === $page['nodePath']) {
                    $anchor = $change['nodeAddress'];
                }
            }
            $this->pages[$page['id']] = [
                'id' => $page['id'],
                'label' => $page['label'],
                'nodePath' => $page['nodePath'],
                'isNewOrMoved' => $page['isNewOrMoved'],
                'anchor' => $anchor,
                'changes' => array_column($page['changes'], 'nodeAddress'),
            ];
        }

        foreach ($pages as $page) {
            foreach ($page['changes'] as $change) {
                $requires = [];
                if ($change['isNewOrMoved']) {
                    foreach ($pages as $candidate) {
                        if (
                            $candidate['isNewOrMoved']
                            && $candidate['dimensions'] === $page['dimensions']
                            && self::isSelfOrBelow($change['nodePath'], $candidate['nodePath'])
                        ) {
                            $requires[] = $candidate['id'];
                        }
                    }
                }
                $this->changes[$change['nodeAddress']] = ['pageId' => $page['id'], 'aggregateId' => $change['aggregateId'], 'requires' => $requires];
            }
        }
    }

    /**
     * The ids of the pages a change can only be published with, empty for a
     * change that can be published on its own.
     *
     * @return string[]
     */
    public function requiredPageIds(string $nodeAddress): array
    {
        return $this->changes[$nodeAddress]['requires'] ?? [];
    }

    /**
     * The changes a publish or discard of the given node aggregates acts on:
     * the content repository acts on an aggregate in every dimension space
     * point it was changed in.
     *
     * @param string[] $aggregateIds
     * @return string[]
     */
    public function changesOfAggregates(array $aggregateIds): array
    {
        $aggregateIds = array_flip($aggregateIds);
        $result = [];
        foreach ($this->changes as $nodeAddress => $change) {
            if (isset($aggregateIds[$change['aggregateId']])) {
                $result[] = (string)$nodeAddress;
            }
        }
        return $result;
    }

    /**
     * The pages a publish of the given changes lacks: a required page of
     * which not every new or moved change is part of the selection.
     *
     * @param string[] $nodeAddresses
     * @return array<int, array{id: string, label: string, nodePath: string, changes: string[]}>
     */
    public function missingForPublish(array $nodeAddresses): array
    {
        $selected = array_flip($nodeAddresses);
        $missing = [];
        foreach ($nodeAddresses as $nodeAddress) {
            foreach ($this->requiredPageIds($nodeAddress) as $pageId) {
                if (isset($missing[$pageId])) {
                    continue;
                }
                foreach ($this->changesRequiring($pageId, $pageId) as $requiredChange) {
                    if (!isset($selected[$requiredChange])) {
                        $missing[$pageId] = $this->describePage($pageId);
                        break;
                    }
                }
            }
        }
        return array_values($missing);
    }

    /**
     * The pages a discard of the given changes lacks: once the document node
     * of a new or moved page is discarded, every change that requires the
     * page has to go too.
     *
     * @param string[] $nodeAddresses
     * @return array<int, array{id: string, label: string, nodePath: string, changes: string[]}>
     */
    public function missingForDiscard(array $nodeAddresses): array
    {
        $selected = array_flip($nodeAddresses);
        $missing = [];
        foreach ($this->pages as $page) {
            if ($page['anchor'] === null || !isset($selected[$page['anchor']])) {
                continue;
            }
            foreach ($this->changesRequiring($page['id']) as $requiringChange) {
                $requiringPageId = $this->changes[$requiringChange]['pageId'];
                if (!isset($selected[$requiringChange]) && !isset($missing[$requiringPageId])) {
                    $missing[$requiringPageId] = $this->describePage($requiringPageId);
                }
            }
        }
        return array_values($missing);
    }

    /**
     * The changes that require a page, optionally only those of one page.
     *
     * @return string[]
     */
    private function changesRequiring(string $pageId, ?string $onPageId = null): array
    {
        $result = [];
        foreach ($this->changes as $nodeAddress => $change) {
            if (($onPageId === null || $change['pageId'] === $onPageId) && in_array($pageId, $change['requires'], true)) {
                $result[] = (string)$nodeAddress;
            }
        }
        return $result;
    }

    /**
     * @return array{id: string, label: string, nodePath: string, changes: string[]}
     */
    private function describePage(string $pageId): array
    {
        $page = $this->pages[$pageId];
        return ['id' => $page['id'], 'label' => $page['label'], 'nodePath' => $page['nodePath'], 'changes' => $page['changes']];
    }

    /**
     * Whole path segments only: "/news" is no ancestor of "/newsletter".
     */
    private static function isSelfOrBelow(string $nodePath, string $ancestorPath): bool
    {
        return $nodePath === $ancestorPath || str_starts_with($nodePath, rtrim($ancestorPath, '/') . '/');
    }
}
