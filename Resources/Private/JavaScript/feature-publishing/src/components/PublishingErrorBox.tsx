import * as React from 'react';
import { useState } from 'react';
import { Button, Icon } from '@neos-project/react-ui-components';
import { useIntl, useReviewActions, useReviewData } from '@neosidekick/workspace-review-core';
import type { PublishingError } from '@neosidekick/workspace-review-core';

import { togglePage } from '../selection';

import styles from './PublishingErrorBox.module.css';

/**
 * Why the last publish or discard was refused, above the review until the
 * editor closes it. A flash message would vanish too soon for a list of
 * pages, and a popup has no backend chrome that shows one.
 */
export function PublishingErrorBox({ error }: { error: PublishingError }) {
    const translate = useIntl();
    const { allPages } = useReviewData();
    const actions = useReviewActions();
    const [isOpen, setIsOpen] = useState(true);
    if (!isOpen) return null;

    const missingPages = error.pages.map(
        (missing) => allPages.find((page) => page.id === missing.id) ?? { id: missing.id, label: missing.label },
    );
    const knownChanges = new Set(allPages.flatMap((page) => page.changes.map((change) => change.contextPath)));

    // Restores the refused selection with the missing pages checked as well.
    const selectMissingPages = () => {
        const refused = new Set(error.selection.filter((contextPath) => knownChanges.has(contextPath)));
        const selection = missingPages.reduce(
            (next, page) => ('changes' in page ? togglePage(allPages, page, true, next) : next),
            refused,
        );
        actions.setSelection(selection);
        setIsOpen(false);
    };

    return (
        <div className={styles.box} role="alert">
            <div className={styles.text}>
                <strong>
                    {error.action === 'publish'
                        ? translate('error.nothingPublished', 'Nothing was published.')
                        : translate('error.nothingDiscarded', 'Nothing was discarded.')}
                </strong>{' '}
                {error.action === 'publish'
                    ? translate(
                          'error.missingForPublish',
                          'The selection lacks pages it can only be published with: new, moved or deleted pages its changes live in, or subpages that moved or were deleted together with a selected page. Select these pages as well:',
                      )
                    : translate(
                          'error.missingForDiscard',
                          'The selection discards a new, moved or deleted page without the pages that belong with it. Select these pages as well:',
                      )}
                <ul className={styles.pages}>
                    {missingPages.map((page) => (
                        <li key={page.id}>{'node' in page ? page.node.label : page.label}</li>
                    ))}
                </ul>
            </div>
            <div className={styles.actions}>
                <Button style="lighter" onClick={selectMissingPages}>
                    <Icon icon="check" />
                    {translate('error.selectMissingPages', 'Select these pages too')}
                </Button>
                <Button style="lighter" onClick={() => setIsOpen(false)}>
                    {translate('error.close', 'Close')}
                </Button>
            </div>
        </div>
    );
}
