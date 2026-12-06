import * as React from 'react';
import classnames from 'classnames';
import { Icon } from '@neos-project/react-ui-components';
import {
    LINK_ATTRIBUTE,
    NodeTypeIcon,
    SrOnly,
    useIntl,
    useJumpToPage,
    useReviewActions,
    useReviewData,
    useReviewState,
} from '@neosidekick/workspace-review-core';
import type { TreeRow } from '@neosidekick/workspace-review-core';

import styles from './PageTreeRow.module.css';

/** The chevron, node type icon and label shared by both row kinds. */
function RowContent({ row }: { row: TreeRow }) {
    const translate = useIntl();
    const { isMultiSite } = useReviewData();
    // Neos sites whose homepages share a title are told apart by their name.
    const isSiteRoot = isMultiSite && row.depth === 0;
    return (
        <>
            <span className={styles.chevron}>{row.hasChildren && <Icon icon="caret-down" />}</span>
            <span className={styles.icon}>
                <NodeTypeIcon icon={row.node.icon} />
            </span>
            <span
                className={classnames(
                    styles.label,
                    isSiteRoot && styles.siteName,
                    row.node.isHidden && styles.hiddenPage,
                )}
            >
                {isSiteRoot ? row.siteName : row.node.label}
            </span>
            {isSiteRoot && <span className={styles.secondary}>{row.node.label}</span>}
            {row.node.isHidden && (
                <span className={styles.hiddenMark} title={translate('status.hidden', 'hidden')}>
                    <Icon icon="eye-slash" />
                    <SrOnly>{translate('status.hidden', 'hidden')}</SrOnly>
                </span>
            )}
        </>
    );
}

/**
 * Narrows the review to the row's page and its subpages, or, on the row the
 * review is narrowed to, shows all pages again.
 */
function SubtreeButton({ row }: { row: TreeRow }) {
    const translate = useIntl();
    const { isMultiSite, subtree } = useReviewData();
    const actions = useReviewActions();
    if (!isMultiSite || !(row.depth === 0 || row.hasChildren)) return null;
    if (subtree === row.node.nodePath) {
        return (
            <button
                type="button"
                className={classnames(styles.subtreeButton, styles.subtreeButtonActive)}
                title={translate('filter.showAllPages', 'Show all changed pages')}
                onClick={() => actions.setSubtree(null)}
            >
                <Icon icon="times" /> {translate('filter.showAllShort', 'Show all')}
            </button>
        );
    }
    return (
        <button
            type="button"
            className={styles.subtreeButton}
            title={translate('filter.onlyThisHelp', 'Show only the changes on this page and its subpages')}
            onClick={() => actions.setSubtree(row.node.nodePath)}
        >
            <Icon icon="filter" /> {translate('filter.onlyThis', 'Only this')}
        </button>
    );
}

export function PageTreeRow({ row }: { row: TreeRow }) {
    const translate = useIntl();
    const jumpTo = useJumpToPage();
    const { activePageIndex } = useReviewState();
    const { subtree } = useReviewData();
    const style = { '--review-depth': row.depth } as React.CSSProperties;
    const itemClassName = classnames(styles.item, subtree === row.node.nodePath && styles.filterRoot);

    if (!row.page) {
        return (
            <li className={itemClassName} style={style}>
                <span
                    className={classnames(styles.row, styles.ancestor)}
                    title={translate('navigation.unchangedPage', 'Unchanged page with changed subpages')}
                >
                    <RowContent row={row} />
                </span>
                <SubtreeButton row={row} />
            </li>
        );
    }

    const linkAttributes = { [LINK_ATTRIBUTE]: row.pageIndex };

    return (
        <li className={itemClassName} style={style}>
            <a
                {...linkAttributes}
                className={classnames(styles.row, styles.link)}
                href={`#page-${row.page.id}`}
                aria-current={activePageIndex === row.pageIndex ? 'location' : undefined}
                title={
                    activePageIndex === row.pageIndex ? translate('navigation.currentPage', 'Current page') : undefined
                }
                onClick={(event) => {
                    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
                    event.preventDefault();
                    // A keyboard activation (detail 0) moves on to the page itself.
                    jumpTo(row.pageIndex, event.detail === 0);
                }}
            >
                <RowContent row={row} />
                {row.node.dimensionLabel && (
                    <span className={styles.dimensions}>
                        <span className={styles.dimensionLabel}>{row.node.dimensionLabel}</span>
                    </span>
                )}
            </a>
            <SubtreeButton row={row} />
        </li>
    );
}
