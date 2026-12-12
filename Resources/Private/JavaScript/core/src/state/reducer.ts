import type { PublishingAction, ViewMode } from '../types';

export interface SingleAction {
    /** The card's node, and for a discard what has to go with it. */
    nodeAddresses: string[];
    action: PublishingAction;
}

export interface ReviewState {
    /** The default view of every page, remembered by the toolbar switch. */
    viewMode: ViewMode;
    /**
     * Pages whose view differs from the default, keyed by ChangedPage.id. They
     * last while the review is open and are not remembered.
     */
    pageModes: Record<string, ViewMode>;
    activePageIndex: number;
    /** Keyed by ChangedPage.id. */
    collapsed: Record<string, boolean>;
    /** Context paths of the selected changes. */
    selection: ReadonlySet<string>;
    shortcutsOpen: boolean;
    highlightedChangeId: string | null;
    /** Set while a single card publishes or discards itself through the batch form. */
    singleAction: SingleAction | null;
}

export type ReviewAction =
    | { type: 'setViewMode'; mode: ViewMode }
    | { type: 'setPageMode'; pageId: string; mode: ViewMode }
    | { type: 'setActivePage'; index: number }
    | { type: 'setCollapsed'; pageId: string; collapsed: boolean }
    | { type: 'setSelection'; selection: ReadonlySet<string> }
    | { type: 'setShortcutsOpen'; open: boolean }
    | { type: 'highlightChange'; pageId: string; changeId: string }
    | { type: 'clearHighlight' }
    | { type: 'setSingleAction'; singleAction: SingleAction | null };

export function createInitialState(viewMode: ViewMode): ReviewState {
    return {
        viewMode,
        pageModes: {},
        activePageIndex: 0,
        collapsed: {},
        selection: new Set<string>(),
        shortcutsOpen: false,
        highlightedChangeId: null,
        singleAction: null,
    };
}

/** The view a page shows: its own, or the default. */
export function pageViewMode(state: Pick<ReviewState, 'viewMode' | 'pageModes'>, pageId: string): ViewMode {
    return state.pageModes[pageId] ?? state.viewMode;
}

/** How many of the given pages show another view than the default. */
export function countDifferingPages(state: Pick<ReviewState, 'pageModes'>, pageIds: readonly string[]): number {
    return pageIds.filter((pageId) => pageId in state.pageModes).length;
}

/** True while at least one of the given pages shows the visual compare. */
export function isAnyPageVisual(
    state: Pick<ReviewState, 'viewMode' | 'pageModes'>,
    pageIds: readonly string[],
): boolean {
    return pageIds.some((pageId) => pageViewMode(state, pageId) === 'visual');
}

/** Only a view that differs from the default is kept as the page's own. */
function withPageMode(state: ReviewState, pageId: string, mode: ViewMode): Record<string, ViewMode> {
    const pageModes = { ...state.pageModes };
    if (mode === state.viewMode) delete pageModes[pageId];
    else pageModes[pageId] = mode;
    return pageModes;
}

export function reviewReducer(state: ReviewState, action: ReviewAction): ReviewState {
    switch (action.type) {
        case 'setViewMode':
            return state.viewMode === action.mode && Object.keys(state.pageModes).length === 0
                ? state
                : { ...state, viewMode: action.mode, pageModes: {} };
        case 'setPageMode':
            // A collapsed page expands, so the chosen view is what the editor sees next.
            return {
                ...state,
                pageModes: withPageMode(state, action.pageId, action.mode),
                collapsed: { ...state.collapsed, [action.pageId]: false },
            };
        case 'setActivePage':
            return state.activePageIndex === action.index ? state : { ...state, activePageIndex: action.index };
        case 'setCollapsed':
            return { ...state, collapsed: { ...state.collapsed, [action.pageId]: action.collapsed } };
        case 'setSelection':
            return { ...state, selection: action.selection };
        case 'setShortcutsOpen':
            return { ...state, shortcutsOpen: action.open };
        case 'highlightChange':
            return {
                ...state,
                pageModes: withPageMode(state, action.pageId, 'list'),
                highlightedChangeId: action.changeId,
            };
        case 'clearHighlight':
            return state.highlightedChangeId === null ? state : { ...state, highlightedChangeId: null };
        case 'setSingleAction':
            // A second card action while the first one is posting would replace
            // the hidden field and abort the running navigation.
            return state.singleAction !== null && action.singleAction !== null
                ? state
                : { ...state, singleAction: action.singleAction };
        default:
            return state;
    }
}
