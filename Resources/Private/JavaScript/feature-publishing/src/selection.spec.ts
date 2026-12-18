import { deepStrictEqual, strictEqual } from 'node:assert';
import { describe, it } from 'node:test';

import {
    allSelectionState,
    discardSelection,
    nestedChangesOf,
    pageSelectionState,
    pagesAddedTo,
    selectAll,
    toggleChange,
    togglePage,
    withDiscardDependents,
} from './selection';
import type { SelectablePage } from './selection';

// A new parent page with a new element and a plain edit, a new subpage below
// it, an edited page below it, and an unrelated page. "requires" is what the
// server computes: the new or moved pages a new or moved change lives in.
const newParent: SelectablePage = {
    id: 'parent',
    nodePath: '/sites/example/parent',
    changes: [
        { contextPath: 'parent-doc', nodePath: '/sites/example/parent', requires: ['parent'] },
        { contextPath: 'parent-text', nodePath: '/sites/example/parent/main/text', requires: ['parent'] },
    ],
};

const newChild: SelectablePage = {
    id: 'child',
    nodePath: '/sites/example/parent/child',
    changes: [{ contextPath: 'child-doc', nodePath: '/sites/example/parent/child', requires: ['parent', 'child'] }],
};

const editedPage: SelectablePage = {
    id: 'edited',
    nodePath: '/sites/example/parent/edited',
    changes: [{ contextPath: 'edited-text', nodePath: '/sites/example/parent/edited/main/text', requires: [] }],
};

const unrelatedPage: SelectablePage = {
    id: 'other',
    nodePath: '/sites/example/other',
    changes: [{ contextPath: 'other-doc', nodePath: '/sites/example/other', requires: ['other'] }],
};

const pages = [newParent, newChild, editedPage, unrelatedPage];
const sorted = (selection: Iterable<string>) => [...selection].sort();

describe('selection propagation', () => {
    it('checks the pages a new change requires', () => {
        deepStrictEqual(sorted(toggleChange(pages, newChild.changes[0], true, new Set())), [
            'child-doc',
            'parent-doc',
            'parent-text',
        ]);
    });

    it('leaves a plain edit alone', () => {
        deepStrictEqual(sorted(toggleChange(pages, editedPage.changes[0], true, new Set())), ['edited-text']);
    });

    it('unchecks the subpages of an unchecked new parent page', () => {
        const checked = togglePage(pages, newChild, true, new Set(['edited-text', 'other-doc']));

        const unchecked = togglePage(pages, newParent, false, checked);

        deepStrictEqual(sorted(unchecked), ['edited-text', 'other-doc']);
    });

    it('unchecks the whole new page and its subpages with one of its new elements', () => {
        const checked = togglePage(pages, newChild, true, new Set());

        deepStrictEqual(sorted(toggleChange(pages, newParent.changes[1], false, checked)), []);
    });

    it('keeps the parent page checked when only the subpage is unchecked', () => {
        const checked = togglePage(pages, newChild, true, new Set());

        deepStrictEqual(sorted(togglePage(pages, newChild, false, checked)), ['parent-doc', 'parent-text']);
    });

    it('takes the hidden new ancestor pages of a filtered review along', () => {
        const all = selectAll(pages, [newChild], true);

        deepStrictEqual(sorted(all), ['child-doc', 'parent-doc', 'parent-text']);
        strictEqual(allSelectionState([newChild], all), 'all');
    });

    it('reports the selection state of a page and of the whole stream', () => {
        const all = selectAll(pages, pages, true);

        strictEqual(allSelectionState(pages, all), 'all');
        strictEqual(allSelectionState(pages, new Set()), 'none');
        strictEqual(pageSelectionState(newParent, new Set(['parent-doc'])), 'some');
        strictEqual(pageSelectionState(newParent, all), 'all');
    });
});

describe('discard', () => {
    it('discards only the shown changes, without the hidden ancestors checked for publishing', () => {
        const selected = selectAll(pages, [newChild], true);

        deepStrictEqual(sorted(discardSelection([newChild], selected)), ['child-doc']);
        deepStrictEqual(sorted(discardSelection([newChild], new Set())), ['child-doc']);
    });

    it('takes the changes along that require a discarded page, and names their pages', () => {
        const scope = withDiscardDependents(pages, ['parent-doc']);

        deepStrictEqual(sorted(scope), ['child-doc', 'parent-doc', 'parent-text']);
        deepStrictEqual(
            pagesAddedTo(pages, ['parent-doc'], scope).map((page) => page.id),
            ['child'],
        );
    });

    it('takes nothing along for an element of a new page', () => {
        deepStrictEqual(sorted(withDiscardDependents(pages, ['parent-text'])), ['parent-text']);
    });
});

describe('a moved page with the subpages that moved along', () => {
    // As the server sends "requires" for a moved page (#38): the moved page
    // and the subpage that moved along require each other, a new subpage
    // requires both, and the moved page does not require the new subpage.
    const unit = ['moved', 'movedChild'];
    const moved: SelectablePage = {
        id: 'moved',
        nodePath: '/sites/example/moved',
        changes: [
            { contextPath: 'moved-doc', nodePath: '/sites/example/moved', requires: unit },
            { contextPath: 'moved-text', nodePath: '/sites/example/moved/main/text', requires: unit },
        ],
    };
    const movedChild: SelectablePage = {
        id: 'movedChild',
        nodePath: '/sites/example/moved/child',
        changes: [
            { contextPath: 'child-doc', nodePath: '/sites/example/moved/child', requires: unit },
            { contextPath: 'child-text', nodePath: '/sites/example/moved/child/main/text', requires: unit },
        ],
    };
    const freshChild: SelectablePage = {
        id: 'fresh',
        nodePath: '/sites/example/moved/fresh',
        changes: [{ contextPath: 'fresh-doc', nodePath: '/sites/example/moved/fresh', requires: [...unit, 'fresh'] }],
    };
    const movedPages = [moved, movedChild, freshChild];

    it('checks the subpages that moved along with the moved page, not a new subpage', () => {
        deepStrictEqual(sorted(togglePage(movedPages, moved, true, new Set())), [
            'child-doc',
            'child-text',
            'moved-doc',
            'moved-text',
        ]);
    });

    it('unchecks the whole move, and what needs it, with one of its subpages', () => {
        const checked = togglePage(movedPages, freshChild, true, new Set());

        deepStrictEqual(sorted(togglePage(movedPages, movedChild, false, checked)), []);
    });

    it('discards the whole move with one of its subpages', () => {
        const scope = withDiscardDependents(movedPages, ['child-doc', 'child-text']);

        deepStrictEqual(sorted(scope), ['child-doc', 'child-text', 'fresh-doc', 'moved-doc', 'moved-text']);
        deepStrictEqual(
            pagesAddedTo(movedPages, ['child-doc', 'child-text'], scope).map((page) => page.id),
            ['moved', 'fresh'],
        );
    });
});

describe('nested changes', () => {
    const page = {
        changes: [
            { contextPath: '/sites/example/page@user-a;language=en', nodePath: '/sites/example/page' },
            {
                contextPath: '/sites/example/page/main/faq@user-a;language=en',
                nodePath: '/sites/example/page/main/faq',
            },
            {
                contextPath: '/sites/example/page/main/faq/item@user-a;language=en',
                nodePath: '/sites/example/page/main/faq/item',
            },
            {
                contextPath: '/sites/example/page/main/faqs@user-a;language=en',
                nodePath: '/sites/example/page/main/faqs',
            },
            {
                contextPath: '/sites/example/page/main/faq@user-a;language=de',
                nodePath: '/sites/example/page/main/faq',
            },
        ],
    };

    it('counts every change below a page in its dimensions', () => {
        strictEqual(nestedChangesOf(page, page.changes[0]), 3);
    });

    it('counts the changes below a content element by whole path segments', () => {
        strictEqual(nestedChangesOf(page, page.changes[1]), 1);
    });

    it('counts nothing for a content element without nested changes', () => {
        strictEqual(nestedChangesOf(page, page.changes[2]), 0);
    });

    it('ignores the same nodes in other dimensions', () => {
        strictEqual(nestedChangesOf(page, page.changes[4]), 0);
    });

    it('counts nothing without a page', () => {
        strictEqual(nestedChangesOf(undefined, page.changes[0]), 0);
    });
});
