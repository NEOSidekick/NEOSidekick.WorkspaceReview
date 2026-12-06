import { deepStrictEqual, strictEqual } from 'node:assert';
import { describe, it } from 'node:test';

import { countDifferingPages, createInitialState, isAnyPageVisual, pageViewMode, reviewReducer } from './reducer';
import type { ReviewAction, ReviewState } from './reducer';

const PAGES = ['a', 'b', 'c'];

function run(state: ReviewState, ...actions: ReviewAction[]): ReviewState {
    return actions.reduce(reviewReducer, state);
}

describe('view per page', () => {
    it('shows the default on every page without a view of its own', () => {
        const state = createInitialState('visual');
        strictEqual(pageViewMode(state, 'a'), 'visual');
        strictEqual(countDifferingPages(state, PAGES), 0);
    });

    it('lets one page differ from the default', () => {
        const state = run(createInitialState('list'), { type: 'setPageMode', pageId: 'b', mode: 'visual' });
        strictEqual(pageViewMode(state, 'a'), 'list');
        strictEqual(pageViewMode(state, 'b'), 'visual');
        strictEqual(countDifferingPages(state, PAGES), 1);
    });

    it('drops the view of a page that is switched back to the default', () => {
        const state = run(
            createInitialState('list'),
            { type: 'setPageMode', pageId: 'b', mode: 'visual' },
            { type: 'setPageMode', pageId: 'b', mode: 'list' },
        );
        deepStrictEqual(state.pageModes, {});
    });

    it('expands a collapsed page that is switched', () => {
        const state = run(
            createInitialState('list'),
            { type: 'setCollapsed', pageId: 'b', collapsed: true },
            { type: 'setPageMode', pageId: 'b', mode: 'visual' },
        );
        strictEqual(state.collapsed.b, false);
    });

    it('clears every page view when the default is set', () => {
        const state = run(
            createInitialState('list'),
            { type: 'setPageMode', pageId: 'a', mode: 'visual' },
            { type: 'setPageMode', pageId: 'b', mode: 'visual' },
            { type: 'setViewMode', mode: 'list' },
        );
        deepStrictEqual(state.pageModes, {});
        strictEqual(state.viewMode, 'list');
    });

    it('keeps the state when the default is set again without page views', () => {
        const state = createInitialState('visual');
        strictEqual(reviewReducer(state, { type: 'setViewMode', mode: 'visual' }), state);
    });

    it('switches only the page of a change shown in the list', () => {
        const state = run(createInitialState('visual'), { type: 'highlightChange', pageId: 'b', changeId: 'x' });
        strictEqual(state.viewMode, 'visual');
        strictEqual(pageViewMode(state, 'a'), 'visual');
        strictEqual(pageViewMode(state, 'b'), 'list');
        strictEqual(state.highlightedChangeId, 'x');
    });

    it('counts only the pages the review shows', () => {
        const state = run(createInitialState('list'), { type: 'setPageMode', pageId: 'z', mode: 'visual' });
        strictEqual(countDifferingPages(state, PAGES), 0);
    });

    it('needs the legend while any page shows the visual compare', () => {
        const list = createInitialState('list');
        strictEqual(isAnyPageVisual(list, PAGES), false);
        strictEqual(isAnyPageVisual(run(list, { type: 'setPageMode', pageId: 'c', mode: 'visual' }), PAGES), true);
        const visual = run(
            createInitialState('visual'),
            ...PAGES.map((pageId): ReviewAction => ({ type: 'setPageMode', pageId, mode: 'list' })),
        );
        strictEqual(isAnyPageVisual(visual, PAGES), false);
    });
});
