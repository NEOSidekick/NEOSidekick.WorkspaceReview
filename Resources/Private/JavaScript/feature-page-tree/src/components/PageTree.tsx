import * as React from 'react';
import { useEffect, useRef } from 'react';
import {
    Kbd,
    revealInScroller,
    sidebarLinkElement,
    useIntl,
    useReviewActions,
    useReviewData,
    useReviewState,
} from '@neosidekick/workspace-review-core';

import styles from './PageTree.module.css';
import { BackendBreadcrumb } from './BackendBreadcrumb';
import { PageTreeRow } from './PageTreeRow';
import { SiteSelect } from './SiteSelect';
import { useCurrentPageTracking } from '../useCurrentPageTracking';

const TITLE_ID = 'neosidekick-review-pages-title';

/**
 * The changed pages in page-tree order, including the unchanged ancestors the
 * server lists so the structure stays readable.
 */
export function PageTree() {
    const translate = useIntl();
    const { treeRows, isPopup, isMultiSite } = useReviewData();
    const { activePageIndex } = useReviewState();
    const actions = useReviewActions();
    const listRef = useRef<HTMLUListElement>(null);

    useCurrentPageTracking();

    // Scroll only the index, leaving the review stream and keyboard focus alone.
    useEffect(() => {
        revealInScroller(sidebarLinkElement(activePageIndex), listRef.current);
    }, [activePageIndex]);

    return (
        <div className={styles.column}>
            {/* A popup shows no backend chrome, the breadcrumb included. */}
            {!isPopup && <BackendBreadcrumb />}
            <nav className={styles.sidebar} aria-labelledby={TITLE_ID}>
                <div className={styles.header}>
                    <h2 className={styles.title} id={TITLE_ID}>
                        {translate('navigation.pages', 'Changed pages')}
                    </h2>
                    {isMultiSite && <SiteSelect />}
                </div>
                <ul className={styles.list} ref={listRef}>
                    {treeRows.map((row) => (
                        <PageTreeRow key={row.key} row={row} />
                    ))}
                </ul>
                <p className={styles.help}>
                    <button
                        type="button"
                        className={styles.shortcuts}
                        aria-haspopup="dialog"
                        title={translate('shortcuts.open', 'Show the keyboard shortcuts')}
                        onClick={() => actions.setShortcutsOpen(true)}
                    >
                        <Kbd>?</Kbd> {translate('shortcuts.title', 'Keyboard shortcuts')}
                    </button>
                </p>
            </nav>
        </div>
    );
}
