import type { ChangedPage, NodeChange } from '@neosidekick/workspace-review-core';

export type Selection = ReadonlySet<string>;

export type SelectableChange = Pick<NodeChange, 'nodeAddress' | 'nodePath' | 'requires'>;

export type SelectablePage = Pick<ChangedPage, 'id' | 'nodePath'> & {
    changes: SelectableChange[];
};

/*
 * The server tells each change which new or moved pages it can only be
 * published with ("requires", see PublishingDependencies in PHP). Checking a
 * change checks those pages, unchecking such a page unchecks everything that
 * requires it, and discarding the document node of such a page discards
 * everything that requires it. The server rejects any selection that breaks
 * this, so these helpers only spare the editor that rejection.
 */

function changesOfPages(pages: SelectablePage[], pageIds: ReadonlySet<string>): string[] {
    return pages.filter((page) => pageIds.has(page.id)).flatMap((page) => page.changes.map((c) => c.nodeAddress));
}

function changesRequiring(pages: SelectablePage[], pageIds: ReadonlySet<string>): string[] {
    return pages.flatMap((page) =>
        page.changes
            .filter((change) => change.requires.some((pageId) => pageIds.has(pageId)))
            .map((change) => change.nodeAddress),
    );
}

function pageOf(pages: SelectablePage[], nodeAddress: string): SelectablePage | undefined {
    return pages.find((page) => page.changes.some((change) => change.nodeAddress === nodeAddress));
}

/** Checks the given changes with every page they require. */
function check(pages: SelectablePage[], changes: SelectableChange[], selection: Selection): Set<string> {
    const next = new Set(selection);
    changes.forEach((change) => next.add(change.nodeAddress));
    changesOfPages(pages, new Set(changes.flatMap((change) => change.requires))).forEach((c) => next.add(c));
    return next;
}

/** Unchecks the given changes; once a required page loses one of them, so does everything that requires it. */
function uncheck(pages: SelectablePage[], changes: SelectableChange[], selection: Selection): Set<string> {
    const next = new Set(selection);
    const brokenPages = new Set<string>();
    changes.forEach((change) => {
        next.delete(change.nodeAddress);
        const ownPage = pageOf(pages, change.nodeAddress);
        if (ownPage && change.requires.includes(ownPage.id)) brokenPages.add(ownPage.id);
    });
    changesRequiring(pages, brokenPages).forEach((nodeAddress) => next.delete(nodeAddress));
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
export function withDiscardDependents(allPages: SelectablePage[], nodeAddresses: Iterable<string>): Set<string> {
    const scope = new Set(nodeAddresses);
    const discardedPages = new Set(
        allPages
            .filter((page) => page.changes.some((c) => c.nodePath === page.nodePath && scope.has(c.nodeAddress)))
            .map((page) => page.id),
    );
    changesRequiring(allPages, discardedPages).forEach((nodeAddress) => scope.add(nodeAddress));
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
        page.changes.forEach(({ nodeAddress }) => {
            if (selection.size === 0 || selection.has(nodeAddress)) scope.add(nodeAddress);
        }),
    );
    return scope;
}

/** The pages a discard takes along beyond the given changes, to name them before it runs. */
export function pagesAddedTo<Page extends SelectablePage>(
    allPages: Page[],
    nodeAddresses: Iterable<string>,
    scope: ReadonlySet<string>,
): Page[] {
    const own = new Set(nodeAddresses);
    const ownPages = new Set(allPages.filter((page) => page.changes.some((c) => own.has(c.nodeAddress))));
    return allPages.filter(
        (page) => !ownPages.has(page) && page.changes.some((c) => scope.has(c.nodeAddress) && !own.has(c.nodeAddress)),
    );
}

export type SelectionState = 'none' | 'some' | 'all';

export function pageSelectionState(page: SelectablePage, selection: Selection): SelectionState {
    if (!page.changes.length) return 'none';
    const selected = page.changes.filter((change) => selection.has(change.nodeAddress)).length;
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
            if (selection.has(change.nodeAddress)) selected++;
        }),
    );
    if (!total || !selected) return 'none';
    return selected === total ? 'all' : 'some';
}
