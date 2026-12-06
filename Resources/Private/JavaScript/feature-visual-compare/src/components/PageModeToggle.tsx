import * as React from 'react';
import { Icon } from '@neos-project/react-ui-components';
import { pageViewMode, useIntl, useReviewActions, useReviewState } from '@neosidekick/workspace-review-core';

import styles from './ModeSwitch.module.css';

/**
 * Switches one page between change list and visual compare. Like Open and Edit
 * next to it, it is an action: it shows the view it switches to, not a state.
 */
export function PageModeToggle({ pageId }: { pageId: string }) {
    const translate = useIntl();
    const actions = useReviewActions();
    const next = pageViewMode(useReviewState(), pageId) === 'visual' ? 'list' : 'visual';
    const label =
        next === 'visual'
            ? translate('mode.visualPage', 'Show this page as visual compare (D)')
            : translate('mode.listPage', 'Show this page as change list (D)');

    return (
        <button
            type="button"
            className={styles.pageToggle}
            title={label}
            onClick={() => actions.setPageMode(pageId, next)}
        >
            <Icon icon={next === 'visual' ? 'eye' : 'list-ul'} label={label} />
        </button>
    );
}
