import * as React from 'react';
import { Icon } from '@neos-project/react-ui-components';
import {
    countDifferingPages,
    pageViewMode,
    useIntl,
    useReviewActions,
    useReviewData,
    useReviewState,
} from '@neosidekick/workspace-review-core';
import type { Translate } from '@neosidekick/workspace-review-core';

import styles from './ModeSwitch.module.css';

function differingLabel(translate: Translate, count: number): string {
    return count === 1
        ? translate('mode.differs.one', '1 page differs')
        : translate('mode.differs.many', '{0} pages differ', [count]);
}

/**
 * Sets the default view of every page; a page's own switch overrides it. With a
 * single page it is that page's switch and shows the page's view.
 */
export function ModeSwitch() {
    const translate = useIntl();
    const actions = useReviewActions();
    const state = useReviewState();
    const { pages } = useReviewData();
    const singlePage = pages.length === 1 ? pages[0] : undefined;
    const viewMode = singlePage ? pageViewMode(state, singlePage.id) : state.viewMode;
    const differing = singlePage
        ? 0
        : countDifferingPages(
              state,
              pages.map((page) => page.id),
          );

    return (
        <>
            {differing > 0 && <span className={styles.differing}>{differingLabel(translate, differing)}</span>}
            <div className={styles.modes} role="group" aria-label={translate('mode.label', 'View')}>
                <button
                    type="button"
                    className={styles.button}
                    aria-pressed={viewMode === 'list'}
                    title={translate('mode.unifiedHelp', 'Every change as a card with the changed words')}
                    onClick={() => actions.setViewMode('list')}
                >
                    <Icon icon="list-ul" />
                    {translate('mode.unified', 'Change list')}
                </button>
                <button
                    type="button"
                    className={styles.button}
                    aria-pressed={viewMode === 'visual'}
                    title={translate('mode.visualHelp', 'The page as it will look, with the changes marked in place')}
                    onClick={() => actions.setViewMode('visual')}
                >
                    <Icon icon="eye" />
                    {translate('mode.visual', 'Visual compare')}
                </button>
            </div>
        </>
    );
}
