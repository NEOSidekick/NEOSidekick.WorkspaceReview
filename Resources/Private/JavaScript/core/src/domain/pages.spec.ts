import { deepStrictEqual, strictEqual } from 'node:assert';
import { describe, it } from 'node:test';

import {
    clampPageIndex,
    collectSiteRoots,
    collectTreeRows,
    countChangedNodes,
    countChangedSites,
    filterTreeRows,
    matchesDocument,
    matchesReviewFilter,
    moduleIndexUri,
    parseDocumentFilters,
    subtreeLabel,
} from './pages';
import type { DocumentFilter, TreeRow } from './pages';
import type { Workspace } from '../types';

function node(identifier: string, nodePath = `/sites/example/${identifier}`) {
    return { identifier, nodePath, label: identifier, icon: 'fas fa-file', dimensionLabel: null, isHidden: false };
}

function page(id: string, nodePath: string, changeCount: number) {
    return {
        id,
        node: node(id, nodePath),
        nodePath,
        breadcrumb: [node('example', '/sites/example')],
        isNew: false,
        isMoved: false,
        isRemoved: false,
        previewUri: null,
        basePreviewUri: null,
        openUri: null,
        editUri: null,
        changes: Array.from({ length: changeCount }, (_unused, index) => ({
            id: `${id}-change-${index}`,
            identifier: `${id}-c${index}`,
            nodeAddress: `{"aggregateId":"${id}-c${index}"}`,
            dimensions: 'de',
            nodePath: `${nodePath}/main/c${index}`,
            label: 'c',
            typeLabel: 'Text',
            isNew: false,
            isMoved: false,
            isHidden: false,
            isRemoved: false,
            lastModified: 1700000000 + index,
            publishable: true,
            requires: [],
            ancestors: [],
            properties: [],
        })),
    };
}

const workspace: Workspace = {
    name: 'user-admin',
    title: 'Admin',
    baseWorkspaceTitle: 'Live',
    canPublishToBase: true,
    sites: [
        {
            name: 'example',
            dimensions: [
                {
                    hash: 'de',
                    label: 'Deutsch',
                    pages: [
                        { node: node('root', '/sites/example'), depth: 0, hasChildren: true, page: null },
                        { node: node('a'), depth: 1, hasChildren: false, page: page('a-de', '/sites/example/a', 2) },
                    ],
                },
                {
                    hash: 'en',
                    label: 'English',
                    pages: [
                        { node: node('a'), depth: 1, hasChildren: false, page: page('a-en', '/sites/example/a', 1) },
                    ],
                },
            ],
        },
    ],
};

describe('document filter', () => {
    const inLanguage = (identifier: string, language: string) => ({
        node: { identifier },
        nodePath: `/sites/example/${identifier}`,
        changes: [{ dimensions: language }],
    });

    it('reads the list of the data attribute and narrows nothing without one', () => {
        deepStrictEqual(
            parseDocumentFilters('[{"identifier": "a", "dimensions": "en"}, {"identifier": ""}, {"identifier": "b"}]'),
            [
                { identifier: 'a', dimensions: 'en' },
                { identifier: 'b', dimensions: null },
            ],
        );
        deepStrictEqual(parseDocumentFilters('[]'), []);
        deepStrictEqual(parseDocumentFilters(''), []);
        deepStrictEqual(parseDocumentFilters(undefined), []);
        deepStrictEqual(parseDocumentFilters('["a"]'), []);
        deepStrictEqual(parseDocumentFilters('{"document": "a"}'), []);
        deepStrictEqual(parseDocumentFilters('not json'), []);
    });

    it('matches the node aggregate id and, if given, the dimension space point', () => {
        const english = { identifier: 'a', dimensions: 'en' };
        strictEqual(matchesDocument(inLanguage('a', 'en'), english), true);
        strictEqual(matchesDocument(inLanguage('a', 'de'), english), false);
        strictEqual(matchesDocument(inLanguage('b', 'en'), english), false);
        strictEqual(matchesDocument(inLanguage('a', 'de'), { identifier: 'a', dimensions: null }), true);
    });

    const row = (
        key: string,
        depth: number,
        changedPage: TreeRow['page'],
        pageIndex: number,
        nodePath?: string,
    ): TreeRow => ({
        key,
        node: node(key, nodePath ?? changedPage?.nodePath),
        depth,
        hasChildren: true,
        page: changedPage,
        pageIndex,
        siteName: 'Example',
    });
    const rows = [
        row('root', 0, null, -1, '/sites/example'),
        row('blog', 1, page('blog', '/sites/example/blog', 1), 0),
        row('post', 2, page('post', '/sites/example/blog/post', 1), 1),
        row('other', 1, page('other', '/sites/example/other', 1), 2),
        row('team', 1, null, -1, '/sites/example/team'),
        row('jobs', 2, page('jobs', '/sites/example/team/jobs', 1), 3),
    ];
    const filter = (identifier: string) => ({ identifier, dimensions: null });
    const byDocuments = (documents: DocumentFilter[]) => ({ documents, subtree: null });
    const summary = (filtered: TreeRow[]) =>
        filtered.map((entry) => [entry.key, entry.page?.id ?? null, entry.pageIndex]);

    it('keeps the matching page with its ancestors and numbers it anew', () => {
        const filtered = filterTreeRows(rows, byDocuments([filter('post')]));
        deepStrictEqual(summary(filtered), [
            ['root', null, -1],
            // A changed ancestor is listed without its own changes.
            ['blog', null, -1],
            ['post', 'post', 0],
        ]);
    });

    it('keeps every page matching one of several filters in tree order', () => {
        const filtered = filterTreeRows(
            rows,
            byDocuments(['jobs', 'post', 'missing'].map(filter)),
        );
        deepStrictEqual(summary(filtered), [
            ['root', null, -1],
            ['blog', null, -1],
            ['post', 'post', 0],
            ['team', null, -1],
            ['jobs', 'jobs', 1],
        ]);
    });

    it('lists a matching ancestor once, as a page with its own changes', () => {
        const filtered = filterTreeRows(rows, byDocuments([filter('post'), filter('blog')]));
        deepStrictEqual(summary(filtered), [
            ['root', null, -1],
            ['blog', 'blog', 0],
            ['post', 'post', 1],
        ]);
    });

    it('keeps a subtree: the document and its descendants, not its namesakes', () => {
        const withNamesake = [...rows, row('blogroll', 1, page('blogroll', '/sites/example/blogroll', 1), 4)];
        const filtered = filterTreeRows(withNamesake, {
            documents: [],
            subtree: '/sites/example/blog',
        });
        deepStrictEqual(summary(filtered), [
            ['root', null, -1],
            ['blog', 'blog', 0],
            ['post', 'post', 1],
        ]);
    });

    it('lists a page only when it matches the documents and the subtree', () => {
        const both = {
            documents: [filter('post'), filter('other')],
            subtree: '/sites/example/blog',
        };
        deepStrictEqual(summary(filterTreeRows(rows, both)), [
            ['root', null, -1],
            ['blog', null, -1],
            ['post', 'post', 0],
        ]);
        strictEqual(matchesReviewFilter(page('other', '/sites/example/other', 1), both), false);
    });

    it('names a subtree by its Neos site and the pages down to it', () => {
        strictEqual(subtreeLabel(rows, '/sites/example/team/jobs', true), 'Example › team › jobs');
        strictEqual(subtreeLabel(rows, '/sites/example/team/jobs', false), 'root › team › jobs');
        strictEqual(subtreeLabel(rows, '/sites/example', true), 'Example');
        strictEqual(subtreeLabel(rows, '/sites/elsewhere', true), '/sites/elsewhere');
    });
});

describe('page order helpers', () => {
    it('counts every changed node once, over all pages', () => {
        const change = (nodeAddress: string) => ({ nodeAddress });
        strictEqual(countChangedNodes([]), 0);
        strictEqual(countChangedNodes([{ changes: [] }]), 0);
        strictEqual(
            countChangedNodes([
                { changes: [change('/a@user;language=de'), change('/b@user;language=de')] },
                // The same path in another dimension is a node of its own.
                { changes: [change('/a@user;language=en'), change('/a@user;language=de')] },
            ]),
            3,
        );
    });

    it('numbers the changed pages across dimensions and keeps the unchanged ancestors', () => {
        const rows = collectTreeRows(workspace);
        deepStrictEqual(
            rows.map((row) => row.pageIndex),
            [-1, 0, 1],
        );
        strictEqual(rows[0].page, null);
        deepStrictEqual(
            rows.filter((row) => row.page !== null).map((row) => row.page?.id),
            ['a-de', 'a-en'],
        );
    });

    it('adds an unchanged site root from the breadcrumb when asked to', () => {
        const rows = collectTreeRows(workspace, true);
        deepStrictEqual(
            rows.map((row) => [row.node.nodePath, row.depth, row.pageIndex]),
            [
                ['/sites/example', 0, -1],
                ['/sites/example/a', 1, 0],
                // The English group starts below the site, so its root is added.
                ['/sites/example', 0, -1],
                ['/sites/example/a', 1, 1],
            ],
        );
        strictEqual(collectTreeRows(workspace).length, 3);
    });

    it('counts the Neos sites with changes and offers each once', () => {
        const rows = collectTreeRows(
            {
                ...workspace,
                sites: [
                    ...workspace.sites,
                    {
                        name: 'second',
                        dimensions: [
                            {
                                hash: 'de',
                                label: 'Deutsch',
                                pages: [
                                    {
                                        node: node('b', '/sites/second/b'),
                                        depth: 1,
                                        hasChildren: false,
                                        page: {
                                            ...page('b', '/sites/second/b', 3),
                                            breadcrumb: [node('second', '/sites/second')],
                                        },
                                    },
                                ],
                            },
                        ],
                    },
                ],
            },
            true,
        );
        strictEqual(countChangedSites(rows), 2);
        strictEqual(countChangedSites(collectTreeRows(workspace)), 1);
        const sameName = rows.map((row) => (row.siteName === 'second' ? { ...row, siteName: 'example' } : row));
        // Two Neos sites may share their name.
        strictEqual(countChangedSites(sameName), 2);
        deepStrictEqual(collectSiteRoots(rows), [
            // Each dimension variant is a node address of its own.
            { nodePath: '/sites/example', siteName: 'example', changeCount: 3 },
            { nodePath: '/sites/second', siteName: 'second', changeCount: 3 },
        ]);
    });

    it('survives an empty workspace', () => {
        deepStrictEqual(collectTreeRows(null), []);
        strictEqual(clampPageIndex(3, 0), -1);
    });

    it('clamps a page index to the existing pages', () => {
        strictEqual(clampPageIndex(-2, 3), 0);
        strictEqual(clampPageIndex(9, 3), 2);
    });

    it('derives the module index from the show URI', () => {
        strictEqual(moduleIndexUri('/neos/management/workspaces/show'), '/neos/management/workspaces');
        strictEqual(moduleIndexUri('/neos/management/workspaces'), '/neos/management/workspaces');
    });
});
