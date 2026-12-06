import * as React from 'react';
import { Icon } from '@neos-project/react-ui-components';
import {
    ReviewHeading,
    ShowAllLink,
    SrOnly,
    countChangedNodes,
    elementCountLabel,
    isAnyPageVisual,
    pageCountLabel,
    translateWithLabel,
    useIntl,
    useReviewActions,
    useReviewData,
    useReviewState,
} from '@neosidekick/workspace-review-core';
import { SelectAllCheckbox } from '@neosidekick/workspace-review-publishing';
import { Legend, ModeSwitch } from '@neosidekick/workspace-review-visual-compare';

import styles from './ChangeList.module.css';
import { PageSection } from './PageSection';

/** The review stream: the toolbar and one section per changed page. */
export function ChangeList() {
    const translate = useIntl();
    const {
        pages,
        allPages,
        allTreeRows,
        features,
        workspace,
        isFiltered,
        documentCount,
        subtree,
        subtreeLabel,
        subtreeSite,
    } = useReviewData();
    const actions = useReviewActions();
    const state = useReviewState();

    // The heading names the documents the review is narrowed to, otherwise the subtree.
    const [pageLabel, pageTemplate] = ((): [string | undefined, [string, string] | undefined] => {
        if (documentCount === 1) return [pages[0]?.node.label, undefined];
        if (documentCount > 1 || subtree === null) return [undefined, undefined];
        if (subtreeSite) return [subtreeSite.siteName, ['review.headingOnSite', 'Review changes on Neos site {0}']];
        const root = allTreeRows.find((row) => row.node.nodePath === subtree);
        return [root?.node.label ?? subtree, ['review.headingOnSubtree', 'Review changes on {0} and its subpages']];
    })();

    const chip = subtree !== null && (
        <span className={styles.chip}>
            {translateWithLabel(translate, 'filter.chip', 'Only: {0}', subtreeLabel ?? '')}
            <button
                type="button"
                className={styles.chipRemove}
                title={translate('filter.showAllPages', 'Show all changed pages')}
                onClick={() => actions.setSubtree(null)}
            >
                <Icon icon="times" />
                <SrOnly>{translate('filter.showAllPages', 'Show all changed pages')}</SrOnly>
            </button>
        </span>
    );

    // What is published where, and how much of it. A dimension variant of a
    // page is a review entry of its own, so it counts as a page of its own.
    const heading = (
        <ReviewHeading
            pageLabel={pageLabel}
            pageTemplate={pageTemplate}
            onSelectedPages={documentCount > 1}
            chip={chip}
        >
            {workspace.title || workspace.name}
            <span className={styles.to} aria-hidden="true">
                →
            </span>
            <SrOnly>{translate('review.publishesTo', 'publishes to')}</SrOnly>
            {workspace.baseWorkspaceTitle}
            {' · '}
            {pageCountLabel(translate, pages.length)}
            {' · '}
            {elementCountLabel(translate, countChangedNodes(pages))}
        </ReviewHeading>
    );

    if (!pages.length) {
        return (
            <div className={styles.stream}>
                {heading}
                {isFiltered ? (
                    <p className={styles.notice} role="status">
                        <Icon icon="info-circle" />
                        <span>
                            {documentCount === 0
                                ? translateWithLabel(
                                      translate,
                                      'filter.noChangesInSubtree',
                                      'There are no unpublished changes on {0} or its subpages.',
                                      subtreeLabel ?? '',
                                  )
                                : documentCount === 1
                                  ? translate('filter.noChanges', 'This page has no unpublished changes.')
                                  : translate(
                                        'filter.noChangesOnPages',
                                        'These pages have no unpublished changes.',
                                    )}{' '}
                            {allPages.length > 0 && (
                                <ShowAllLink>
                                    {translate('filter.showAllChanges', 'Show all changes of the workspace')}
                                </ShowAllLink>
                            )}
                        </span>
                    </p>
                ) : (
                    <p className={styles.empty}>
                        {translate('review.noChanges', 'This workspace has no unpublished changes.')}
                    </p>
                )}
            </div>
        );
    }

    return (
        <div className={styles.stream}>
            {heading}
            <div className={styles.toolbar}>
                <div className={styles.selectAll}>
                    <SelectAllCheckbox />
                </div>
                {features.visualCompare && <ModeSwitch />}
            </div>
            {features.visualCompare &&
                isAnyPageVisual(
                    state,
                    pages.map((page) => page.id),
                ) && <Legend />}
            {pages.map((page, pageIndex) => (
                <PageSection key={page.id} page={page} pageIndex={pageIndex} />
            ))}
        </div>
    );
}
