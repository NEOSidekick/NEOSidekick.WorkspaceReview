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
        const pages = rows.flatMap((row) => (row.page && matchesSubtree(row.page, nodePath) ? [row.page] : []));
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
 * Narrows the review to one document: its node aggregate id, and the hash of
 * one dimension space point, or null for every dimension space point.
 */
export interface DocumentFilter {
    identifier: string;
    dimensions: string | null;
}

/**
 * Reads the JSON list of the root's `data-documents` attribute: the values of
 * the "document" and "documents" arguments, resolved by the server. An empty
 * list - or an unreadable one - leaves the review unfiltered.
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
        if (!value || typeof value !== 'object') return [];
        const { identifier, dimensions } = value as Record<string, unknown>;
        if (typeof identifier !== 'string' || !identifier) return [];
        return [{ identifier, dimensions: typeof dimensions === 'string' ? dimensions : null }];
    });
}

type FilterablePage = {
    node: Pick<NodeRef, 'identifier'>;
    nodePath: string;
    changes: Pick<NodeChange, 'dimensions'>[];
};

export function matchesDocument(page: FilterablePage, filter: DocumentFilter): boolean {
    if (page.node.identifier !== filter.identifier) return false;
    if (filter.dimensions === null) return true;
    const sample = page.changes[0];
    return sample !== undefined && sample.dimensions === filter.dimensions;
}

/**
 * The document at the node path of the "subtree" argument itself or one of
 * its descendants, in every dimension space point.
 */
export function matchesSubtree(page: Pick<FilterablePage, 'nodePath'>, subtree: string): boolean {
    return page.nodePath === subtree || page.nodePath.startsWith(subtree + '/');
}

/** What narrows the review: the "document"/"documents" arguments and the "subtree" argument. */
export interface ReviewFilter {
    documents: DocumentFilter[];
    subtree: string | null;
}

export function isNarrowed(filter: ReviewFilter): boolean {
    return filter.documents.length > 0 || filter.subtree !== null;
}

/** A page must match one of the documents, if any are given, and the subtree, if one is given. */
export function matchesReviewFilter(page: FilterablePage, filter: ReviewFilter): boolean {
    return (
        (!filter.documents.length || filter.documents.some((document) => matchesDocument(page, document))) &&
        (filter.subtree === null || matchesSubtree(page, filter.subtree))
    );
}

/**
 * The rows of the pages matching the filter with the ancestors that lead to
 * them, numbered anew and kept in tree order. An ancestor that has changes of
 * its own is listed like an unchanged one, because its changes are not part
 * of the narrowed review - unless the filter matches it too, which lists it as
 * a page before its descendants.
 */
export function filterTreeRows(rows: TreeRow[], filter: ReviewFilter): TreeRow[] {
    const result: TreeRow[] = [];
    const ancestors: TreeRow[] = [];
    let pageIndex = 0;
    rows.forEach((row) => {
        while (ancestors.length && ancestors[ancestors.length - 1].depth >= row.depth) ancestors.pop();
        const { page } = row;
        if (page && matchesReviewFilter(page, filter)) {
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
 * The number of changed elements on the given pages: the distinct node
 * addresses that can be published or discarded. An element counts once, however
 * many of its properties changed.
 */
export function countChangedNodes(pages: { changes: Pick<NodeChange, 'nodeAddress'>[] }[]): number {
    const nodeAddresses = new Set<string>();
    pages.forEach((page) => page.changes.forEach((change) => nodeAddresses.add(change.nodeAddress)));
    return nodeAddresses.size;
}

/** Clamps a page index to the existing pages, as the keyboard navigation does. */
export function clampPageIndex(index: number, pageCount: number): number {
    if (pageCount <= 0) return -1;
    return Math.max(0, Math.min(index, pageCount - 1));
}

/**
 * The module index, for the footer's back link. `showAction` builds no index
 * URI, so it is derived from the current location.
 */
export function moduleIndexUri(pathname: string): string {
    const index = pathname.replace(/\/show\/*$/, '');
    return index || '/';
}
