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
}

/**
 * Flattens the tree entries of every site and dimension into the order the
 * server produced them, numbering the changed pages as the review stream shows
 * them. Both lists must stay in step: keyboard navigation and the current-page
 * tracking address pages by that index.
 */
export function collectTreeRows(workspace: Workspace | null | undefined): TreeRow[] {
    const rows: TreeRow[] = [];
    let pageIndex = 0;
    (workspace?.sites ?? []).forEach((site) => {
        site.dimensions.forEach((dimension) => {
            dimension.pages.forEach((entry, entryIndex) => {
                rows.push({
                    key: `${site.name}-${dimension.hash}-${entry.node.identifier}-${entryIndex}`,
                    node: entry.node,
                    depth: entry.depth,
                    hasChildren: entry.hasChildren,
                    page: entry.page,
                    pageIndex: entry.page ? pageIndex++ : -1,
                });
            });
        });
    });
    return rows;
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

export function matchesDocument(
    page: { node: Pick<NodeRef, 'identifier'>; changes: Pick<NodeChange, 'dimensions'>[] },
    filter: DocumentFilter,
): boolean {
    if (page.node.identifier !== filter.identifier) return false;
    if (filter.dimensions === null) return true;
    const sample = page.changes[0];
    return sample !== undefined && sample.dimensions === filter.dimensions;
}

/**
 * The rows of the pages matching any of the filters with the ancestors that
 * lead to them, numbered anew and kept in tree order. An ancestor that has
 * changes of its own is listed like an unchanged one, because its changes are
 * not part of the narrowed review - unless a filter matches it too, which
 * lists it as a page before its descendants.
 */
export function filterTreeRows(rows: TreeRow[], filters: DocumentFilter[]): TreeRow[] {
    const result: TreeRow[] = [];
    const ancestors: TreeRow[] = [];
    let pageIndex = 0;
    rows.forEach((row) => {
        while (ancestors.length && ancestors[ancestors.length - 1].depth >= row.depth) ancestors.pop();
        const { page } = row;
        if (page && filters.some((filter) => matchesDocument(page, filter))) {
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
