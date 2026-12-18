import { deepStrictEqual, strictEqual } from 'node:assert';
import { describe, it } from 'node:test';

import {
    appendQueryArgument,
    clampPageIndex,
    collectSiteRoots,
    collectTreeRows,
    countChangedNodes,
    countChangedSites,
    filterTreeRows,
    matchesDocument,
    matchesReviewFilter,
    moduleIndexUri,
    pageContextPath,
    parseDocumentFilter,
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
        changes: Array.from({ length: changeCount }, (_unused, index) => ({
            id: `${id}-change-${index}`,
            identifier: `${id}-c${index}`,
            contextPath: `${nodePath}/main/c${index}@user-admin;language=de`,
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
    const inLanguage = (nodePath: string, language: string) => ({
        nodePath,
        changes: [{ contextPath: `${nodePath}/main/text@user-admin;language=${language}` }],
    });

    it('reads a context path, a node path and nothing', () => {
        deepStrictEqual(parseDocumentFilter('/sites/example/a@user-admin;language=en'), {
            nodePath: '/sites/example/a',
            dimensions: 'language=en',
        });
        deepStrictEqual(parseDocumentFilter('/sites/example/a'), { nodePath: '/sites/example/a', dimensions: null });
        // What is left of a context path whose ";" was not URL-encoded.
        deepStrictEqual(parseDocumentFilter('/sites/example/a@user-admin'), {
            nodePath: '/sites/example/a',
            dimensions: null,
        });
        strictEqual(parseDocumentFilter(''), null);
        strictEqual(parseDocumentFilter(undefined), null);
    });

    it('reads the list of the data attribute and narrows nothing without one', () => {
        deepStrictEqual(parseDocumentFilters('["/sites/example/a@user-admin;language=en", "", "/sites/example/b"]'), [
            { nodePath: '/sites/example/a', dimensions: 'language=en' },
            { nodePath: '/sites/example/b', dimensions: null },
        ]);
        deepStrictEqual(parseDocumentFilters('[]'), []);
        deepStrictEqual(parseDocumentFilters(''), []);
        deepStrictEqual(parseDocumentFilters(undefined), []);
        deepStrictEqual(parseDocumentFilters('{"document": "/sites/example/a"}'), []);
        deepStrictEqual(parseDocumentFilters('not json'), []);
    });

    it('matches the node path and, if given, the dimensions', () => {
        const english = parseDocumentFilter('/sites/example/a@live;language=en')!;
        strictEqual(matchesDocument(inLanguage('/sites/example/a', 'en'), english), true);
        strictEqual(matchesDocument(inLanguage('/sites/example/a', 'de'), english), false);
        strictEqual(matchesDocument(inLanguage('/sites/example/a/b', 'en'), english), false);
        strictEqual(
            matchesDocument(inLanguage('/sites/example/a', 'de'), parseDocumentFilter('/sites/example/a')!),
            true,
        );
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
    const byDocuments = (documents: (DocumentFilter | null)[]) => ({
        documents: documents as DocumentFilter[],
        subtree: null,
    });
    const summary = (filtered: TreeRow[]) =>
        filtered.map((entry) => [entry.key, entry.page?.id ?? null, entry.pageIndex]);

    it('keeps the matching page with its ancestors and numbers it anew', () => {
        const filtered = filterTreeRows(rows, byDocuments([parseDocumentFilter('/sites/example/blog/post')]));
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
            byDocuments(
                ['/sites/example/team/jobs', '/sites/example/blog/post', '/sites/example/missing'].map(
                    parseDocumentFilter,
                ),
            ),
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
        const filtered = filterTreeRows(
            rows,
            byDocuments([parseDocumentFilter('/sites/example/blog/post'), parseDocumentFilter('/sites/example/blog')]),
        );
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
            subtree: parseDocumentFilter('/sites/example/blog'),
        });
        deepStrictEqual(summary(filtered), [
            ['root', null, -1],
            ['blog', 'blog', 0],
            ['post', 'post', 1],
        ]);
    });

    it('lists a page only when it matches the documents and the subtree', () => {
        const filter = {
            documents: [parseDocumentFilter('/sites/example/blog/post')!, parseDocumentFilter('/sites/example/other')!],
            subtree: parseDocumentFilter('/sites/example/blog'),
        };
        deepStrictEqual(summary(filterTreeRows(rows, filter)), [
            ['root', null, -1],
            ['blog', null, -1],
            ['post', 'post', 0],
        ]);
        strictEqual(matchesReviewFilter(page('other', '/sites/example/other', 1), filter), false);
    });

    it('pins a subtree to one dimension combination with a context path', () => {
        const subtree = parseDocumentFilter('/sites/example/blog@user-admin;language=en');
        strictEqual(
            matchesReviewFilter(page('post', '/sites/example/blog/post', 1), { documents: [], subtree }),
            false,
        );
    });

    describe('a moved page with the subpages that moved along', () => {
        // As the server sends "requires" for a moved page: its own changes
        // need the subpages that moved along with it (#38), a new subpage and
        // a page moved in from elsewhere need the moved page.
        const requiring = (changedPage: ReturnType<typeof page>, requires: string[]) => ({
            ...changedPage,
            changes: changedPage.changes.map((change) => ({ ...change, requires })),
        });
        const unit = ['moved', 'child', 'grandchild'];
        const movedRows = [
            row('root', 0, null, -1, '/sites/example'),
            row('target', 1, requiring(page('target', '/sites/example/target', 1), ['target']), 0),
            row('moved', 2, requiring(page('moved', '/sites/example/target/moved', 3), ['target', ...unit]), 1),
            row('child', 3, requiring(page('child', '/sites/example/target/moved/child', 2), ['target', ...unit]), 2),
            row('team', 3, null, -1, '/sites/example/target/moved/team'),
            row(
                'grandchild',
                4,
                requiring(page('grandchild', '/sites/example/target/moved/team/grandchild', 1), ['target', ...unit]),
                3,
            ),
            row(
                'fresh',
                3,
                requiring(page('fresh', '/sites/example/target/moved/fresh', 1), ['target', ...unit, 'fresh']),
                4,
            ),
            row('other', 1, page('other', '/sites/example/other', 1), 5),
        ];
        const narrowedToMoved = byDocuments([
            parseDocumentFilter('/sites/example/target/moved@user-admin;language=de'),
        ]);

        it('lists the subpages that moved along, not the pages that only need the moved page', () => {
            deepStrictEqual(summary(filterTreeRows(movedRows, narrowedToMoved)), [
                ['root', null, -1],
                // The new parent page is published along, but stays hidden.
                ['target', null, -1],
                ['moved', 'moved', 0],
                ['child', 'child', 1],
                ['team', null, -1],
                ['grandchild', 'grandchild', 2],
            ]);
        });

        it('counts the subpages that moved along in the scope of a popup', () => {
            const shown = filterTreeRows(movedRows, narrowedToMoved).flatMap((entry) =>
                entry.page ? [entry.page] : [],
            );
            strictEqual(countChangedNodes(shown), 6);
            // Once the moved page is published, its subpages still count.
            strictEqual(countChangedNodes(shown.filter((shownPage) => shownPage.id !== 'moved')), 3);
        });

        it('applies the subtree filter to the subpages that moved along as well', () => {
            const filtered = filterTreeRows(movedRows, {
                ...narrowedToMoved,
                subtree: parseDocumentFilter('/sites/example/target/moved/team'),
            });
            deepStrictEqual(summary(filtered), [
                ['root', null, -1],
                ['target', null, -1],
                ['moved', null, -1],
                ['team', null, -1],
                ['grandchild', 'grandchild', 0],
            ]);
        });

        it('adds nothing for another dimension combination', () => {
            const english = byDocuments([parseDocumentFilter('/sites/example/target/moved@user-admin;language=en')]);
            deepStrictEqual(summary(filterTreeRows(movedRows, english)), []);
        });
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
        const change = (contextPath: string) => ({ contextPath });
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
            // Both dimension variants of the fixture share their context paths.
            { nodePath: '/sites/example', siteName: 'example', changeCount: 2 },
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

    it('derives the page context path from one of its changes', () => {
        strictEqual(pageContextPath(page('a-de', '/sites/example/a', 1)), '/sites/example/a@user-admin;language=de');
        strictEqual(pageContextPath(page('a-de', '/sites/example/a', 0)), null);
    });

    it('appends arguments to a URI that already carries a query', () => {
        strictEqual(
            appendQueryArgument('/neos/management/workspaces/rebase?moduleArguments[a]=1', 'b', '/sites/x@user'),
            '/neos/management/workspaces/rebase?moduleArguments[a]=1&b=%2Fsites%2Fx%40user',
        );
        strictEqual(appendQueryArgument('/neos/x', 'b', 'c'), '/neos/x?b=c');
    });

    it('derives the module index from the show URI', () => {
        strictEqual(moduleIndexUri('/neos/management/workspaces/show'), '/neos/management/workspaces');
        strictEqual(moduleIndexUri('/neos/management/workspaces'), '/neos/management/workspaces');
    });
});
