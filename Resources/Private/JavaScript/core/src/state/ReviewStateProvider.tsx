import * as React from 'react';
import { createContext, useCallback, useContext, useMemo, useReducer, useRef, useState } from 'react';

import { MODE_STORAGE_KEY, SUBTREE_ARGUMENT } from '../constants';
import {
    clampPageIndex,
    collectSiteRoots,
    collectTreeRows,
    countChangedSites,
    filterTreeRows,
    isNarrowed,
    parseDocumentFilter,
    subtreeLabel,
} from '../domain/pages';
import { focusWithoutScroll, pageElement, scrollIntoView, sidebarLinkElement } from '../dom';
import type { DocumentFilter, SiteRoot, TreeRow } from '../domain/pages';
import { readViewMode, safeLocalStorage } from '../domain/viewMode';
import type { StorageLike } from '../domain/viewMode';
import { createInitialState, reviewReducer } from './reducer';
import type { ReviewState, SingleAction } from './reducer';
import type { ChangedPage, FeatureFlags, ModuleUris, PublishingAction, ViewMode, Workspace } from '../types';

export interface ReviewData {
    workspace: Workspace;
    /** The pages the review shows: all of them, or those of the document filters. */
    pages: ChangedPage[];
    /** Every changed page of the workspace, whatever the review shows. */
    allPages: ChangedPage[];
    /** True while document or subtree filters narrow the review. */
    isFiltered: boolean;
    /** The number of documents the review is narrowed to, 0 for the whole workspace. */
    documentCount: number;
    /** The "subtree" argument as given, null without a subtree filter. */
    subtree: string | null;
    /** With changes in two or more Neos sites the subtree filter is offered and sites show their name. */
    isMultiSite: boolean;
    /** The subtree filter as the chip names it: "Site › Page". */
    subtreeLabel: string | null;
    /** The Neos site the review is narrowed to, when the subtree is a whole Neos site. */
    subtreeSite: SiteRoot | null;
    /** The Neos sites with changes, for the site dropdown. */
    siteRoots: SiteRoot[];
    /** Every row of the page tree, whatever the review shows. */
    allTreeRows: TreeRow[];
    treeRows: TreeRow[];
    features: FeatureFlags;
    uris: ModuleUris;
    /** True while the review is shown as a popup window (`presentation=popup`). */
    isPopup: boolean;
}

export interface ReviewActions {
    /** Replaces the subtree filter, null shows all pages again. */
    setSubtree(subtree: string | null): void;
    /** Sets the remembered default for every page and drops the views of single pages. */
    setViewMode(mode: ViewMode): void;
    /** Sets the view of one page while the review is open. */
    setPageMode(pageId: string, mode: ViewMode): void;
    setActivePage(index: number): void;
    setCollapsed(pageId: string, collapsed: boolean): void;
    setSelection(selection: ReadonlySet<string>): void;
    setShortcutsOpen(open: boolean): void;
    /** Shows the card of a change, switching only its page back to the change list. */
    showChangeInList(pageId: string, changeId: string): void;
    clearHighlight(): void;
    runSingleAction(contextPaths: string[], action: PublishingAction): void;
    clearSingleAction(): void;
}

const StateContext = createContext<ReviewState | null>(null);
const ActionsContext = createContext<ReviewActions | null>(null);
const DataContext = createContext<ReviewData | null>(null);

interface ProviderProps extends Pick<ReviewData, 'workspace' | 'features' | 'uris'> {
    isPopup?: boolean;
    documentFilters: DocumentFilter[];
    /** The "subtree" argument the review was opened with. */
    initialSubtree?: string | null;
    children: React.ReactNode;
}

const changedPagesOf = (rows: TreeRow[]): ChangedPage[] =>
    rows.filter((row): row is TreeRow & { page: ChangedPage } => row.page !== null).map((row) => row.page);

export function ReviewStateProvider({
    workspace,
    features,
    uris,
    documentFilters,
    initialSubtree = null,
    isPopup = false,
    children,
}: ProviderProps) {
    const storageRef = useRef<StorageLike | null>(null);
    if (storageRef.current === null) storageRef.current = safeLocalStorage();
    const storage = storageRef.current;

    const [subtree, setSubtreeState] = useState<string | null>(initialSubtree || null);
    const isMultiSite = useMemo(() => countChangedSites(collectTreeRows(workspace)) >= 2, [workspace]);
    const allTreeRows = useMemo(() => collectTreeRows(workspace, isMultiSite), [workspace, isMultiSite]);
    const siteRoots = useMemo(() => collectSiteRoots(allTreeRows), [allTreeRows]);
    const allPages = useMemo(() => changedPagesOf(allTreeRows), [allTreeRows]);
    const filter = useMemo(
        () => ({ documents: documentFilters, subtree: parseDocumentFilter(subtree) }),
        [documentFilters, subtree],
    );
    const treeRows = useMemo(
        () => (isNarrowed(filter) ? filterTreeRows(allTreeRows, filter) : allTreeRows),
        [allTreeRows, filter],
    );
    const pages = useMemo(() => changedPagesOf(treeRows), [treeRows]);

    const [state, dispatch] = useReducer(
        reviewReducer,
        readViewMode(storage, features.visualCompare),
        createInitialState,
    );

    const actions = useMemo<ReviewActions>(() => {
        const persistViewMode = (mode: ViewMode) => {
            try {
                storage?.setItem(MODE_STORAGE_KEY, mode);
            } catch (error) {
                // Without storage the choice lasts for this page view.
            }
        };
        return {
            setSubtree(next) {
                setSubtreeState(next);
                dispatch({ type: 'setActivePage', index: 0 });
                // A selection of the subtree left would be posted with the next action, unseen.
                dispatch({ type: 'setSelection', selection: new Set<string>() });
                // The URL follows without a reload, so a reload or a bookmark keeps the filter.
                const url = new URL(window.location.href);
                if (next) url.searchParams.set(SUBTREE_ARGUMENT, next);
                else url.searchParams.delete(SUBTREE_ARGUMENT);
                window.history.replaceState(window.history.state, '', url.toString());
            },
            setViewMode(mode) {
                persistViewMode(mode);
                dispatch({ type: 'setViewMode', mode });
            },
            setPageMode(pageId, mode) {
                dispatch({ type: 'setPageMode', pageId, mode });
            },
            setActivePage(index) {
                dispatch({ type: 'setActivePage', index });
            },
            setCollapsed(pageId, collapsed) {
                dispatch({ type: 'setCollapsed', pageId, collapsed });
            },
            setSelection(selection) {
                dispatch({ type: 'setSelection', selection });
            },
            setShortcutsOpen(open) {
                dispatch({ type: 'setShortcutsOpen', open });
            },
            showChangeInList(pageId, changeId) {
                dispatch({ type: 'highlightChange', pageId, changeId });
            },
            clearHighlight() {
                dispatch({ type: 'clearHighlight' });
            },
            runSingleAction(contextPaths, action) {
                dispatch({ type: 'setSingleAction', singleAction: { contextPaths, action } satisfies SingleAction });
            },
            clearSingleAction() {
                dispatch({ type: 'setSingleAction', singleAction: null });
            },
        };
    }, [storage]);

    const data = useMemo<ReviewData>(
        () => ({
            workspace,
            pages,
            allPages,
            isFiltered: isNarrowed(filter),
            documentCount: documentFilters.length,
            subtree,
            subtreeLabel: subtree === null ? null : subtreeLabel(allTreeRows, subtree, isMultiSite),
            subtreeSite: (isMultiSite && siteRoots.find((site) => site.nodePath === subtree)) || null,
            isMultiSite,
            siteRoots,
            allTreeRows,
            treeRows,
            features,
            uris,
            isPopup,
        }),
        [
            workspace,
            pages,
            allPages,
            filter,
            documentFilters,
            subtree,
            isMultiSite,
            siteRoots,
            allTreeRows,
            treeRows,
            features,
            uris,
            isPopup,
        ],
    );

    return (
        <DataContext.Provider value={data}>
            <StateContext.Provider value={state}>
                <ActionsContext.Provider value={actions}>{children}</ActionsContext.Provider>
            </StateContext.Provider>
        </DataContext.Provider>
    );
}

function useRequiredContext<T>(context: React.Context<T | null>, name: string): T {
    const value = useContext(context);
    if (value === null) throw new Error(`${name} must be used inside a ReviewStateProvider`);
    return value;
}

export function useReviewState(): ReviewState {
    return useRequiredContext(StateContext, 'useReviewState');
}

export function useReviewActions(): ReviewActions {
    return useRequiredContext(ActionsContext, 'useReviewActions');
}

export function useReviewData(): ReviewData {
    return useRequiredContext(DataContext, 'useReviewData');
}

/**
 * Moves the review to a page the way the sidebar and the shortcuts do: the index
 * follows, the page scrolls to the top of the stream and focus goes either to the
 * page heading or back to its sidebar entry.
 */
export function useJumpToPage(): (index: number, focusPage: boolean) => void {
    const actions = useReviewActions();
    const { pages } = useReviewData();
    return useCallback(
        (index: number, focusPage: boolean) => {
            if (!pages.length) return;
            const target = clampPageIndex(index, pages.length);
            actions.setActivePage(target);
            focusWithoutScroll(focusPage ? pageElement(target) : sidebarLinkElement(target));
            scrollIntoView(pageElement(target), 'start');
        },
        [actions, pages.length],
    );
}
