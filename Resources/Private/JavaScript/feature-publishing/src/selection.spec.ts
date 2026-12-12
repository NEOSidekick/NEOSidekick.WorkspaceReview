import { deepStrictEqual, strictEqual } from 'node:assert';
import { describe, it } from 'node:test';

import {
    allSelectionState,
    discardSelection,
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
        { nodeAddress: 'parent-doc', nodePath: '/sites/example/parent', requires: ['parent'] },
        { nodeAddress: 'parent-text', nodePath: '/sites/example/parent/main/text', requires: ['parent'] },
    ],
};

const newChild: SelectablePage = {
    id: 'child',
    nodePath: '/sites/example/parent/child',
    changes: [{ nodeAddress: 'child-doc', nodePath: '/sites/example/parent/child', requires: ['parent', 'child'] }],
};

const editedPage: SelectablePage = {
    id: 'edited',
    nodePath: '/sites/example/parent/edited',
    changes: [{ nodeAddress: 'edited-text', nodePath: '/sites/example/parent/edited/main/text', requires: [] }],
};

const unrelatedPage: SelectablePage = {
    id: 'other',
    nodePath: '/sites/example/other',
    changes: [{ nodeAddress: 'other-doc', nodePath: '/sites/example/other', requires: ['other'] }],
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
