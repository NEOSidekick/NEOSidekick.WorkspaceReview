// The module itself, not the package index: the index also loads the
// components with their stylesheets, which the specs of these pure helpers
// cannot run.
import { dimensionsOf } from '@neosidekick/workspace-review-core/src/domain/pages';
import type { ChangedPage, NodeChange } from '@neosidekick/workspace-review-core';

export type Selection = ReadonlySet<string>;

export type SelectableChange = Pick<NodeChange, 'contextPath' | 'nodePath' | 'requires'>;

export type SelectablePage = Pick<ChangedPage, 'id' | 'nodePath'> & {
    changes: SelectableChange[];
};

/*
 * The server tells each change which pages it can only be published with
 * ("requires", see PublishingDependencies in PHP): the new, moved or deleted
 * pages it lives in, and for a moved or deleted page the subpages that moved
 * or were deleted along with it, transitively. Checking a
 * change checks those pages, unchecking such a page unchecks everything that
 * requires it, and discarding the document node of such a page discards
 * everything that requires it. The server rejects any selection that breaks
 * this, so these helpers only spare the editor that rejection.
 */

function changesOfPages(pages: SelectablePage[], pageIds: ReadonlySet<string>): string[] {
    return pages.filter((page) => pageIds.has(page.id)).flatMap((page) => page.changes.map((c) => c.contextPath));
}

function changesRequiring(pages: SelectablePage[], pageIds: ReadonlySet<string>): string[] {
    return pages.flatMap((page) =>
        page.changes
            .filter((change) => change.requires.some((pageId) => pageIds.has(pageId)))
            .map((change) => change.contextPath),
    );
}

function pageOf(pages: SelectablePage[], contextPath: string): SelectablePage | undefined {
    return pages.find((page) => page.changes.some((change) => change.contextPath === contextPath));
}

/** Checks the given changes with every page they require. */
function check(pages: SelectablePage[], changes: SelectableChange[], selection: Selection): Set<string> {
    const next = new Set(selection);
    changes.forEach((change) => next.add(change.contextPath));
    changesOfPages(pages, new Set(changes.flatMap((change) => change.requires))).forEach((c) => next.add(c));
    return next;
}

/** Unchecks the given changes; once a required page loses one of them, so does everything that requires it. */
function uncheck(pages: SelectablePage[], changes: SelectableChange[], selection: Selection): Set<string> {
    const next = new Set(selection);
    const brokenPages = new Set<string>();
    changes.forEach((change) => {
        next.delete(change.contextPath);
        const ownPage = pageOf(pages, change.contextPath);
        if (ownPage && change.requires.includes(ownPage.id)) brokenPages.add(ownPage.id);
    });
    changesRequiring(pages, brokenPages).forEach((contextPath) => next.delete(contextPath));
    return next;
}

/** Checking or unchecking a single change card. */
export function toggleChange(
    pages: SelectablePage[],
    change: SelectableChange,
    checked: boolean,
    selection: Selection,
): Set<string> {
    return checked ? check(pages, [change], selection) : uncheck(pages, [change], selection);
}

/** The page checkbox checks or unchecks every change of its page, with what depends on it. */
export function togglePage(
    pages: SelectablePage[],
    page: SelectablePage,
    checked: boolean,
    selection: Selection,
): Set<string> {
    return checked ? check(pages, page.changes, selection) : uncheck(pages, page.changes, selection);
}

/**
 * The toolbar checkbox above the stream: every change of the shown pages. A
 * document filter may hide the new or moved pages a shown page lives in, so
 * each page propagates over all pages and takes those ancestors along.
 */
export function selectAll(allPages: SelectablePage[], shownPages: SelectablePage[], checked: boolean): Set<string> {
    if (!checked) return new Set<string>();
    return shownPages.reduce((next, page) => togglePage(allPages, page, true, next), new Set<string>());
}

/**
 * What a discard of the given changes has to take along: once the document
 * node of a page is discarded, every change that requires the page goes too,
 * also on pages a document filter hides.
 */
export function withDiscardDependents(allPages: SelectablePage[], contextPaths: Iterable<string>): Set<string> {
    const scope = new Set(contextPaths);
    const discardedPages = new Set(
        allPages
            .filter((page) => page.changes.some((c) => c.nodePath === page.nodePath && scope.has(c.contextPath)))
            .map((page) => page.id),
    );
    changesRequiring(allPages, discardedPages).forEach((contextPath) => scope.add(contextPath));
    return scope;
}

/**
 * What the batch discard was asked for: the selected changes of the shown
 * pages, or all of them without a selection. The hidden ancestors checked for
 * publishing are left out.
 */
export function discardSelection(shownPages: SelectablePage[], selection: Selection): Set<string> {
    const scope = new Set<string>();
    shownPages.forEach((page) =>
        page.changes.forEach(({ contextPath }) => {
            if (selection.size === 0 || selection.has(contextPath)) scope.add(contextPath);
        }),
    );
    return scope;
}

/** The pages a discard takes along beyond the given changes, to name them before it runs. */
export function pagesAddedTo<Page extends SelectablePage>(
    allPages: Page[],
    contextPaths: Iterable<string>,
    scope: ReadonlySet<string>,
): Page[] {
    const own = new Set(contextPaths);
    const ownPages = new Set(allPages.filter((page) => page.changes.some((c) => own.has(c.contextPath))));
    return allPages.filter(
        (page) => !ownPages.has(page) && page.changes.some((c) => scope.has(c.contextPath) && !own.has(c.contextPath)),
    );
}

export type SelectionState = 'none' | 'some' | 'all';

export function pageSelectionState(page: SelectablePage, selection: Selection): SelectionState {
    if (!page.changes.length) return 'none';
    const selected = page.changes.filter((change) => selection.has(change.contextPath)).length;
    if (selected === 0) return 'none';
    return selected === page.changes.length ? 'all' : 'some';
}

export function allSelectionState(pages: SelectablePage[], selection: Selection): SelectionState {
    // Counted over the given pages only: the selection may hold changes of
    // pages a document filter hides.
    let total = 0;
    let selected = 0;
    pages.forEach((page) =>
        page.changes.forEach((change) => {
            total++;
            if (selection.has(change.contextPath)) selected++;
        }),
    );
    if (!total || !selected) return 'none';
    return selected === total ? 'all' : 'some';
}

/**
 * The changes Neos publishes or discards together with a card's node: those
 * below it on the same page in the same dimensions. Child pages are pages of
 * their own and never in this page's changes.
 */
export function nestedChangesOf(
    page: { changes: Pick<NodeChange, 'contextPath' | 'nodePath'>[] } | undefined,
    change: Pick<NodeChange, 'contextPath' | 'nodePath'>,
): number {
    if (!page) return 0;
    const dimensions = dimensionsOf(change.contextPath);
    return page.changes.filter(
        (other) =>
            other.nodePath.indexOf(`${change.nodePath}/`) === 0 && dimensionsOf(other.contextPath) === dimensions,
    ).length;
}
