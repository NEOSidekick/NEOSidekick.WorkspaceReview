import type { ChangedPage, NodeChange, NodeRef, Workspace } from '../types';

/** One row of the page tree sidebar, flattened over sites and dimensions. */
export interface TreeRow {
    key: string;
    node: NodeRef;
    depth: number;
    hasChildren: boolean;
    /** null for an unchanged ancestor, which is listed greyed and unlinked. */
    page: ChangedPage | null;
    /** Index into the ordered list of changed pages; -1 for an unchanged ancestor. */
    pageIndex: number;
    /** The name of the Neos site the row belongs to. */
    siteName: string;
}

/**
 * Flattens the tree entries of every site and dimension into the order the
 * server produced them, numbering the changed pages as the review stream shows
 * them. Both lists must stay in step: keyboard navigation and the current-page
 * tracking address pages by that index.
 *
 * The server lists a site root only when it has changes of its own. With
 * `withSiteRoots` an unchanged one is added from the breadcrumb, so every
 * Neos site starts with a row that names it and can filter by it.
 */
export function collectTreeRows(workspace: Workspace | null | undefined, withSiteRoots = false): TreeRow[] {
    const rows: TreeRow[] = [];
    let pageIndex = 0;
    (workspace?.sites ?? []).forEach((site) => {
        site.dimensions.forEach((dimension) => {
            const siteRoot = dimension.pages.find((entry) => entry.page)?.page?.breadcrumb[0];
            if (withSiteRoots && siteRoot && dimension.pages[0]?.depth !== 0) {
                rows.push({
                    key: `${site.name}-${dimension.hash}-${siteRoot.identifier}-root`,
                    node: siteRoot,
                    depth: 0,
                    hasChildren: true,
                    page: null,
                    pageIndex: -1,
                    siteName: site.name,
                });
            }
            dimension.pages.forEach((entry, entryIndex) => {
                rows.push({
                    key: `${site.name}-${dimension.hash}-${entry.node.identifier}-${entryIndex}`,
                    node: entry.node,
                    depth: entry.depth,
                    hasChildren: entry.hasChildren,
                    page: entry.page,
                    pageIndex: entry.page ? pageIndex++ : -1,
                    siteName: site.name,
                });
            });
        });
    });
    return rows;
}

/**
 * The number of Neos sites with changes; the subtree filter is offered from
 * two on. Sites are told apart by their root, as two may share a name.
 */
export function countChangedSites(rows: TreeRow[]): number {
    return new Set(rows.flatMap((row) => (row.page ? [row.page.breadcrumb[0]?.nodePath ?? ''] : []))).size;
}

/** A Neos site of the review, as the site dropdown offers it. */
export interface SiteRoot {
    nodePath: string;
    siteName: string;
    /** The changed elements of the Neos site, over all its dimensions. */
    changeCount: number;
}

/** The Neos sites with changes, once each, in review order. */
export function collectSiteRoots(rows: TreeRow[]): SiteRoot[] {
    const roots = new Map<string, string>();
    rows.forEach((row) => {
        if (row.depth === 0 && !roots.has(row.node.nodePath)) roots.set(row.node.nodePath, row.siteName);
    });
    return [...roots].map(([nodePath, siteName]) => {
        const filter = { nodePath, dimensions: null };
        const pages = rows.flatMap((row) => (row.page && matchesSubtree(row.page, filter) ? [row.page] : []));
        return { nodePath, siteName, changeCount: countChangedNodes(pages) };
    });
}

/**
 * The name of a filter as the chip and the site dropdown show it: the Neos
 * site name, followed by the labels of the pages down to the filtered one.
 * A path the review does not list is shown as it is.
 */
export function subtreeLabel(rows: TreeRow[], nodePath: string, siteNames: boolean): string {
    const index = rows.findIndex((row) => row.node.nodePath === nodePath);
    if (index === -1) return nodePath;
    const chain = [rows[index]];
    for (let i = index - 1; i >= 0 && chain[0].depth > 0; i--) {
        if (rows[i].depth < chain[0].depth) chain.unshift(rows[i]);
    }
    return chain.map((row) => (siteNames && row.depth === 0 ? row.siteName : row.node.label)).join(' › ');
}

/**
 * The dimension part of a context path ("/path@workspace;language=en"). The
 * same node path exists once per dimension combination, and each variant is
 * published on its own.
 */
export function dimensionsOf(contextPath: string): string {
    const separator = contextPath.indexOf(';');
    return separator === -1 ? '' : contextPath.slice(separator + 1);
}

/** Narrows the review to one document; without dimensions to all its variants. */
export interface DocumentFilter {
    nodePath: string;
    dimensions: string | null;
}

/**
 * Reads the optional "document" argument of the module: the context path of a
 * document node, or its plain node path. The workspace part is ignored - the
 * review is about the workspace it was opened for.
 */
export function parseDocumentFilter(value: string | null | undefined): DocumentFilter | null {
    const document = (value || '').trim();
    if (!document) return null;
    const separator = document.indexOf('@');
    if (separator === -1) return { nodePath: document, dimensions: null };
    // No dimension part: a site without dimensions, or a link whose ";" was
    // not encoded - query strings end an argument there, which cuts it off.
    const dimensions = document.includes(';') ? dimensionsOf(document) : null;
    return { nodePath: document.slice(0, separator), dimensions };
}

/**
 * Reads the JSON list of the root's `data-documents` attribute: the values of
 * the "document" and "documents" arguments, each read like a single one. An
 * empty list - or an unreadable one - leaves the review unfiltered.
 */
export function parseDocumentFilters(raw: string | null | undefined): DocumentFilter[] {
    let values: unknown;
    try {
        values = JSON.parse(raw || '[]');
    } catch (error) {
        return [];
    }
    if (!Array.isArray(values)) return [];
    return values.flatMap((value) => {
        const filter = typeof value === 'string' ? parseDocumentFilter(value) : null;
        return filter ? [filter] : [];
    });
}

type FilterablePage = { nodePath: string; changes: Pick<NodeChange, 'contextPath'>[] };

function matchesDimensions(page: FilterablePage, filter: DocumentFilter): boolean {
    if (filter.dimensions === null) return true;
    const sample = page.changes[0]?.contextPath;
    return sample !== undefined && dimensionsOf(sample) === filter.dimensions;
}

export function matchesDocument(page: FilterablePage, filter: DocumentFilter): boolean {
    return page.nodePath === filter.nodePath && matchesDimensions(page, filter);
}

/** The filtered document itself or one of its descendants. */
export function matchesSubtree(page: FilterablePage, filter: DocumentFilter): boolean {
    const isInside = page.nodePath === filter.nodePath || page.nodePath.startsWith(filter.nodePath + '/');
    return isInside && matchesDimensions(page, filter);
}

/** What narrows the review: the "document"/"documents" arguments and the "subtree" argument. */
export interface ReviewFilter {
    documents: DocumentFilter[];
    subtree: DocumentFilter | null;
}

export function isNarrowed(filter: ReviewFilter): boolean {
    return filter.documents.length > 0 || filter.subtree !== null;
}

/**
 * A page must match one of the documents, if any are given, and the subtree,
 * if one is given. A page the documents carry along, see carriedPageIds(),
 * counts as one of the documents.
 */
export function matchesReviewFilter(
    page: FilterablePage & { id?: string },
    filter: ReviewFilter,
    carried: ReadonlySet<string> = new Set(),
): boolean {
    return (
        (!filter.documents.length ||
            filter.documents.some((document) => matchesDocument(page, document)) ||
            (page.id !== undefined && carried.has(page.id))) &&
        (filter.subtree === null || matchesSubtree(page, filter.subtree))
    );
}

type CarryingPage = Pick<ChangedPage, 'id' | 'nodePath'> & { changes: Pick<NodeChange, 'contextPath' | 'requires'>[] };

/**
 * The pages a review narrowed to the given documents counts as theirs: the
 * pages below a document that its changes can only be published with. In
 * Neos 8 these are the subpages that moved or were deleted together with a
 * moved or deleted page; they cannot stay behind, so the review lists them
 * and counts them in its scope. The pages a document lives in are published
 * along as well, but stay hidden.
 */
export function carriedPageIds(pages: CarryingPage[], documents: DocumentFilter[]): Set<string> {
    const carried = new Set<string>();
    pages
        .filter((page) => documents.some((document) => matchesDocument(page, document)))
        .forEach((document) => {
            const required = new Set(document.changes.flatMap((change) => change.requires));
            pages.forEach((page) => {
                if (required.has(page.id) && page.nodePath.startsWith(document.nodePath + '/')) carried.add(page.id);
            });
        });
    return carried;
}

/**
 * The rows of the pages matching the filter, with the pages the documents
 * carry along, and the ancestors that lead to them, numbered anew and kept in
 * tree order. An ancestor that has changes of
 * its own is listed like an unchanged one, because its changes are not part
 * of the narrowed review - unless the filter matches it too, which lists it as
 * a page before its descendants.
 */
export function filterTreeRows(rows: TreeRow[], filter: ReviewFilter): TreeRow[] {
    const result: TreeRow[] = [];
    const ancestors: TreeRow[] = [];
    const carried = carriedPageIds(
        rows.flatMap((row) => (row.page ? [row.page] : [])),
        filter.documents,
    );
    let pageIndex = 0;
    rows.forEach((row) => {
        while (ancestors.length && ancestors[ancestors.length - 1].depth >= row.depth) ancestors.pop();
        const { page } = row;
        if (page && matchesReviewFilter(page, filter, carried)) {
            ancestors.forEach((ancestor) => {
                if (!result.some((listed) => listed.key === ancestor.key)) {
                    result.push({ ...ancestor, page: null, pageIndex: -1 });
                }
            });
            result.push({ ...row, pageIndex: pageIndex++ });
        }
        ancestors.push(row);
    });
    return result;
}

/**
 * The number of changed elements on the given pages: the distinct context
 * paths that can be published or discarded. An element counts once, however
 * many of its properties changed.
 */
export function countChangedNodes(pages: { changes: Pick<NodeChange, 'contextPath'>[] }[]): number {
    const contextPaths = new Set<string>();
    pages.forEach((page) => page.changes.forEach((change) => contextPaths.add(change.contextPath)));
    return contextPaths.size;
}

/** Clamps a page index to the existing pages, as the keyboard navigation does. */
export function clampPageIndex(index: number, pageCount: number): number {
    if (pageCount <= 0) return -1;
    return Math.max(0, Math.min(index, pageCount - 1));
}

/**
 * The context path of the page node, which the "edit page" button appends to the
 * server-built rebase URI. `ChangedPage` carries only the absolute node path, so
 * the workspace and dimension part is taken from a change of the same page –
 * every change of a page shares it.
 */
export function pageContextPath(page: Pick<ChangedPage, 'nodePath' | 'changes'>): string | null {
    const sample = page.changes[0]?.contextPath;
    if (!sample) return null;
    const separator = sample.indexOf('@');
    return separator === -1 ? page.nodePath : page.nodePath + sample.slice(separator);
}

/** Appends a query argument to a URI that may already carry one. */
export function appendQueryArgument(uri: string, name: string, value: string): string {
    return `${uri}${uri.includes('?') ? '&' : '?'}${encodeURIComponent(name)}=${encodeURIComponent(value)}`;
}

/**
 * The module index, for the footer's back link. `showAction` builds no index
 * URI, so it is derived from the current location.
 */
export function moduleIndexUri(pathname: string): string {
    const index = pathname.replace(/\/show\/*$/, '');
    return index || '/';
}
