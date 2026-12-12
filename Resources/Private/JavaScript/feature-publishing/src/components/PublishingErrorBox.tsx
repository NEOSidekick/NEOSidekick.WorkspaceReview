import * as React from 'react';
import { useState } from 'react';
import { Button, Icon } from '@neos-project/react-ui-components';
import { useIntl, useReviewActions, useReviewData } from '@neosidekick/workspace-review-core';
import type { MissingDependenciesError, PublishingError, RebaseFailedError } from '@neosidekick/workspace-review-core';

import { togglePage } from '../selection';

import styles from './PublishingErrorBox.module.css';

/**
 * Why the last publish or discard was refused, above the review until the
 * editor closes it. A flash message would vanish too soon for a list of
 * pages, and a popup has no backend chrome that shows one.
 */
export function PublishingErrorBox({ error }: { error: PublishingError }) {
    const translate = useIntl();
    const [isOpen, setIsOpen] = useState(true);
    if (!isOpen) return null;

    const close = () => setIsOpen(false);
    return (
        <div className={styles.box} role="alert">
            <div className={styles.text}>
                <strong>
                    {error.action === 'publish'
                        ? translate('error.nothingPublished', 'Nothing was published.')
                        : translate('error.nothingDiscarded', 'Nothing was discarded.')}
                </strong>{' '}
                {error.kind === 'missingDependencies' ? (
                    <MissingDependencies error={error} />
                ) : (
                    <RebaseFailed error={error} />
                )}
            </div>
            <div className={styles.actions}>
                {error.kind === 'missingDependencies' && <SelectMissingPages error={error} close={close} />}
                <Button style="lighter" onClick={close}>
                    {translate('error.close', 'Close')}
                </Button>
            </div>
        </div>
    );
}

function missingPagesOf(error: MissingDependenciesError, allPages: ReturnType<typeof useReviewData>['allPages']) {
    return error.pages.map(
        (missing) => allPages.find((page) => page.id === missing.id) ?? { id: missing.id, label: missing.label },
    );
}

function MissingDependencies({ error }: { error: MissingDependenciesError }) {
    const translate = useIntl();
    const { allPages } = useReviewData();
    return (
        <>
            {error.action === 'publish'
                ? translate(
                      'error.missingForPublish',
                      'The selection contains new or moved pages whose new or moved parent page was not selected. Select these pages as well:',
                  )
                : translate(
                      'error.missingForDiscard',
                      'The selection discards a new or moved page whose subpages would be left without it. Select these pages as well:',
                  )}
            <ul className={styles.pages}>
                {missingPagesOf(error, allPages).map((page) => (
                    <li key={page.id}>{'node' in page ? page.node.label : page.label}</li>
                ))}
            </ul>
        </>
    );
}

/** Restores the refused selection with the missing pages checked as well. */
function SelectMissingPages({ error, close }: { error: MissingDependenciesError; close: () => void }) {
    const translate = useIntl();
    const { allPages } = useReviewData();
    const actions = useReviewActions();
    const selectMissingPages = () => {
        const knownChanges = new Set(allPages.flatMap((page) => page.changes.map((change) => change.nodeAddress)));
        const refused = new Set(error.selection.filter((nodeAddress) => knownChanges.has(nodeAddress)));
        const selection = missingPagesOf(error, allPages).reduce(
            (next, page) => ('changes' in page ? togglePage(allPages, page, true, next) : next),
            refused,
        );
        actions.setSelection(selection);
        close();
    };
    return (
        <Button style="lighter" onClick={selectMissingPages}>
            <Icon icon="check" />
            {translate('error.selectMissingPages', 'Select these pages too')}
        </Button>
    );
}

/**
 * The popup cannot update the workspace itself and reports nothing to its
 * opener, so it sends the editor to the main window instead of the Neos UI.
 */
function RebaseFailed({ error }: { error: RebaseFailedError }) {
    const translate = useIntl();
    const { isPopup } = useReviewData();
    return (
        <>
            {translate(
                'error.rebaseFailed',
                'Your workspace is outdated: changes published in the meantime conflict with these of your changes:',
            )}
            <ul className={styles.pages}>
                {error.conflicts.map((conflict, index) => (
                    <li key={index}>
                        {[conflict.page, conflict.element !== conflict.page ? conflict.element : null]
                            .filter(Boolean)
                            .join(' › ') || translate('error.unknownConflict', 'A change Neos cannot name anymore')}
                    </li>
                ))}
            </ul>
            <p className={styles.hint}>
                {isPopup ? (
                    translate(
                        'error.rebaseInMainWindow',
                        'Update your workspace in the Neos main window first, then open this review again.',
                    )
                ) : (
                    <>
                        {translate(
                            'error.rebaseInContentModule',
                            'Update your workspace in the content module, then try again.',
                        )}{' '}
                        <a className={styles.link} href={error.updateUri}>
                            {translate('error.openContentModule', 'Open the content module')}
                        </a>
                    </>
                )}
            </p>
        </>
    );
}
