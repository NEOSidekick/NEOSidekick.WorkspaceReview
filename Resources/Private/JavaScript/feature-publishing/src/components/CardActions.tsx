import * as React from 'react';
import { useMemo, useState } from 'react';
import { Button, Icon } from '@neos-project/react-ui-components';
import { Dialog, useIntl, useReviewActions, useReviewData, useReviewState } from '@neosidekick/workspace-review-core';
import type { NodeChange } from '@neosidekick/workspace-review-core';

import { pagesAddedTo, withDiscardDependents } from '../selection';

import { DependentPages } from './DependentPages';
import styles from './CardActions.module.css';

/**
 * Publish or discard a single element. Both run through the batch form with only
 * this node checked, because the core controller has no single-node action that
 * the module's form could post to (see the architecture §3.1).
 *
 * The buttons are labelled and neutral until hovered: green and red already
 * mean "added" and "deleted" inside a card, and the saturated buttons belong to
 * the batch actions of the footer.
 *
 * Discarding a new or moved page also takes the pages that need it, which a
 * question names first.
 */
export function CardActions({ change }: { change: NodeChange }) {
    const translate = useIntl();
    const actions = useReviewActions();
    const { workspace, allPages } = useReviewData();
    // A second action while the first one is posting would abort its navigation.
    const isPending = useReviewState().singleAction !== null;
    const [isConfirming, setIsConfirming] = useState(false);

    const discardScope = useMemo(() => withDiscardDependents(allPages, [change.nodeAddress]), [allPages, change]);
    const dependentPages = useMemo(
        () => pagesAddedTo(allPages, [change.nodeAddress], discardScope),
        [allPages, change, discardScope],
    );

    const discard = () => actions.runSingleAction([...discardScope], 'discard');

    return (
        <div className={styles.actions}>
            <Button
                style="lighter"
                hoverStyle="error"
                disabled={isPending}
                title={translate('actions.discardChange', 'Discard this change')}
                onClick={() => (dependentPages.length > 0 ? setIsConfirming(true) : discard())}
            >
                <Icon icon="trash-alt" />
                {translate('actions.discard', 'Discard')}
            </Button>
            {workspace.canPublishToBase && (
                <Button
                    style="lighter"
                    hoverStyle="success"
                    disabled={isPending || !change.publishable}
                    title={
                        change.publishable
                            ? translate('actions.publishChange', 'Publish this change')
                            : translate(
                                  'actions.cantPublishAlone',
                                  'This change needs its new or moved page. Check the page to publish them together.',
                              )
                    }
                    onClick={() => actions.runSingleAction([change.nodeAddress], 'publish')}
                >
                    <Icon icon="check" />
                    {translate('actions.publish', 'Publish')}
                </Button>
            )}
            <Dialog
                isOpen={isConfirming}
                type="error"
                style="narrow"
                title={translate('actions.discardChange', 'Discard this change')}
                onRequestClose={() => setIsConfirming(false)}
                actions={[
                    <Button key="cancel" style="lighter" onClick={() => setIsConfirming(false)}>
                        {translate('actions.cancel', 'Cancel')}
                    </Button>,
                    <Button
                        key="discard"
                        style="error"
                        hoverStyle="error"
                        disabled={isPending}
                        onClick={() => {
                            setIsConfirming(false);
                            discard();
                        }}
                    >
                        <Icon icon="trash-alt" />
                        {translate('actions.discard', 'Discard')}
                    </Button>,
                ]}
            >
                {translate('actions.confirmDiscardPage', 'Discard this page?')}
                <DependentPages pages={dependentPages} />
            </Dialog>
        </div>
    );
}
