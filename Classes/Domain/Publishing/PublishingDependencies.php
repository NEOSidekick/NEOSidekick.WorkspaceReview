<?php

declare(strict_types=1);

namespace NEOSidekick\WorkspaceReview\Domain\Publishing;

/*
 * This file is part of the NEOSidekick.WorkspaceReview package.
 */

/**
 * Which changes of a workspace can only be published or discarded together.
 *
 * A new, moved or removed node exists in the base workspace as it should only
 * once the new, moved or removed pages it lives in are published as well.
 * Every such page of the same dimensions, its own page included, is
 * "required" by the change. A plain edit requires nothing.
 *
 * Neos 8 also changes every node below a moved page, and removes every node
 * below a removed page, each as a change of its own. So the document node of
 * a moved or removed page also requires the subpages that were below it in
 * the base workspace and moved or were removed along with it. A new subpage
 * and a page moved in from elsewhere are not required by it: they require the
 * page instead.
 *
 * The requirements are transitive: a change requires everything its required
 * pages require. A moved page and the subpages that moved along with it thus
 * form one unit that is only published or discarded as a whole.
 *
 * The browser takes the required pages along when a change is checked; the
 * server rejects a selection that lacks them. Publishing a change needs every
 * change of each page it requires that requires that page. Discarding the
 * document node of such a page needs every change that requires the page, or
 * those changes would be left without a parent.
 *
 * The review module and the plugin share this one rule.
 */
final class PublishingDependencies
{
    /**
     * @var array<string, array{id: string, label: string, nodePath: string, anchor: string|null, changes: string[]}>
     */
    private array $pages = [];

    /**
     * @var array<string, array{pageId: string, requires: string[]}>
     */
    private array $changes = [];

    /**
     * "basePath" is the path of the page in the base workspace, null for a new
     * page; without it a moved page carries no subpages. "isRemoved" defaults
     * to false.
     *
     * @param array<int, array{id: string, label: string, nodePath: string, basePath?: string|null, dimensions: string, isNewOrMoved: bool, isRemoved?: bool, changes: array<int, array{contextPath: string, nodePath: string, isNewOrMoved: bool, isRemoved?: bool}>}> $pages
     *        every changed page of a workspace, each dimension variant a page of its own
     */
    public function __construct(array $pages)
    {
        foreach ($pages as $page) {
            $anchor = null;
            foreach ($page['changes'] as $change) {
                if ($change['nodePath'] === $page['nodePath']) {
                    $anchor = $change['contextPath'];
                }
            }
            $this->pages[$page['id']] = [
                'id' => $page['id'],
                'label' => $page['label'],
                'nodePath' => $page['nodePath'],
                'anchor' => $anchor,
                'changes' => array_column($page['changes'], 'contextPath'),
            ];
        }

        $directRequires = [];
        foreach ($pages as $page) {
            $carried = self::carriedPageIds($page, $pages);
            foreach ($page['changes'] as $change) {
                $requires = [];
                if ($change['isNewOrMoved'] || ($change['isRemoved'] ?? false)) {
                    foreach ($pages as $candidate) {
                        if (
                            self::isNewMovedOrRemoved($candidate)
                            && $candidate['dimensions'] === $page['dimensions']
                            && self::isSelfOrBelow($change['nodePath'], $candidate['nodePath'])
                        ) {
                            $requires[] = $candidate['id'];
                        }
                    }
                    if ($change['nodePath'] === $page['nodePath']) {
                        $requires = array_merge($requires, $carried);
                    }
                }
                $directRequires[$change['contextPath']] = ['pageId' => $page['id'], 'requires' => $requires];
            }
        }

        $this->changes = self::withTransitiveRequires($directRequires, array_keys($this->pages));
    }

    /**
     * The ids of the pages a change can only be published with, empty for a
     * change that can be published on its own.
     *
     * @return string[]
     */
    public function requiredPageIds(string $contextPath): array
    {
        return $this->changes[$contextPath]['requires'] ?? [];
    }

    /**
     * The pages a publish of the given changes lacks: a required page of
     * which not every new or moved change is part of the selection.
     *
     * @param string[] $contextPaths
     * @return array<int, array{id: string, label: string, nodePath: string, changes: string[]}>
     */
    public function missingForPublish(array $contextPaths): array
    {
        $selected = array_flip($contextPaths);
        $missing = [];
        foreach ($contextPaths as $contextPath) {
            foreach ($this->requiredPageIds($contextPath) as $pageId) {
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
     * @param string[] $contextPaths
     * @return array<int, array{id: string, label: string, nodePath: string, changes: string[]}>
     */
    public function missingForDiscard(array $contextPaths): array
    {
        $selected = array_flip($contextPaths);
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
        foreach ($this->changes as $contextPath => $change) {
            if (($onPageId === null || $change['pageId'] === $onPageId) && in_array($pageId, $change['requires'], true)) {
                $result[] = (string)$contextPath;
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
     * The subpages the document node of a moved or removed page carries: those
     * of the same dimensions that were below it in the base workspace and
     * moved or were removed along with it.
     *
     * @param array<string, mixed> $page
     * @param array<int, array<string, mixed>> $pages
     * @return string[]
     */
    private static function carriedPageIds(array $page, array $pages): array
    {
        $basePath = $page['basePath'] ?? null;
        if ($basePath === null || !self::isMovedOrRemoved($page)) {
            return [];
        }
        $carried = [];
        foreach ($pages as $candidate) {
            $candidateBasePath = $candidate['basePath'] ?? null;
            if (
                $candidate['id'] !== $page['id']
                && $candidateBasePath !== null
                && self::isMovedOrRemoved($candidate)
                && $candidate['dimensions'] === $page['dimensions']
                && self::isSelfOrBelow($candidate['nodePath'], $page['nodePath'])
                && self::isSelfOrBelow($candidateBasePath, $basePath)
            ) {
                $carried[] = $candidate['id'];
            }
        }
        return $carried;
    }

    /**
     * Adds to every change what its required pages require, in page order.
     * What a page requires is what the changes on it require that require the
     * page itself, the ones a publish of the page needs.
     *
     * @param array<string, array{pageId: string, requires: string[]}> $changes
     * @param string[] $pageOrder
     * @return array<string, array{pageId: string, requires: string[]}>
     */
    private static function withTransitiveRequires(array $changes, array $pageOrder): array
    {
        $pageRequires = [];
        foreach ($changes as $change) {
            if (in_array($change['pageId'], $change['requires'], true)) {
                $pageRequires[$change['pageId']] = array_merge($pageRequires[$change['pageId']] ?? [], $change['requires']);
            }
        }

        $closures = [];
        foreach (array_keys($pageRequires) as $pageId) {
            $closure = [$pageId => true];
            $queue = [$pageId];
            while ($queue !== []) {
                foreach ($pageRequires[array_shift($queue)] ?? [] as $requiredPageId) {
                    if (!isset($closure[$requiredPageId])) {
                        $closure[$requiredPageId] = true;
                        $queue[] = $requiredPageId;
                    }
                }
            }
            $closures[$pageId] = $closure;
        }

        foreach ($changes as $contextPath => $change) {
            $required = array_fill_keys($change['requires'], true);
            foreach ($change['requires'] as $pageId) {
                $required += $closures[$pageId] ?? [];
            }
            $changes[$contextPath]['requires'] = array_values(array_filter(
                $pageOrder,
                static fn (string $pageId): bool => isset($required[$pageId])
            ));
        }
        return $changes;
    }

    /**
     * @param array<string, mixed> $page
     */
    private static function isNewMovedOrRemoved(array $page): bool
    {
        return $page['isNewOrMoved'] || ($page['isRemoved'] ?? false);
    }

    /**
     * Moved means known to the base workspace under another path; a new page
     * has no base path. A page only reordered among its siblings keeps its
     * path, so its subpages keep theirs and it carries none of them.
     *
     * @param array<string, mixed> $page
     */
    private static function isMovedOrRemoved(array $page): bool
    {
        $basePath = $page['basePath'] ?? null;
        return ($page['isRemoved'] ?? false)
            || ($page['isNewOrMoved'] && $basePath !== null && $basePath !== $page['nodePath']);
    }

    /**
     * Whole path segments only: "/news" is no ancestor of "/newsletter".
     */
    private static function isSelfOrBelow(string $nodePath, string $ancestorPath): bool
    {
        return $nodePath === $ancestorPath || str_starts_with($nodePath, rtrim($ancestorPath, '/') . '/');
    }
}
