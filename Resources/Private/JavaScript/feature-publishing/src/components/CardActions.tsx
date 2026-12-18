import * as React from 'react';
import { useMemo, useState } from 'react';
import { Button, Icon } from '@neos-project/react-ui-components';
import { Dialog, useIntl, useReviewActions, useReviewData, useReviewState } from '@neosidekick/workspace-review-core';
import type { NodeChange } from '@neosidekick/workspace-review-core';

import { nestedChangesOf, pagesAddedTo, withDiscardDependents } from '../selection';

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
 * Neos acts on the node together with its nested content, so the hover texts
 * name those nested changes, and discarding them asks first. Discarding a new
 * or moved page also takes the pages that need it, which the question names.
 */
export function CardActions({ change }: { change: NodeChange }) {
    const translate = useIntl();
    const actions = useReviewActions();
    const { workspace, allPages } = useReviewData();
    // A second action while the first one is posting would abort its navigation.
    const isPending = useReviewState().singleAction !== null;
    const [isConfirming, setIsConfirming] = useState(false);

    const page = useMemo(
        () => allPages.find((candidate) => candidate.changes.some((other) => other.contextPath === change.contextPath)),
        [allPages, change.contextPath],
    );
    const nestedCount = useMemo(() => nestedChangesOf(page, change), [page, change]);
    const isPage = page?.nodePath === change.nodePath;
    const discardScope = useMemo(() => withDiscardDependents(allPages, [change.contextPath]), [allPages, change]);
    const dependentPages = useMemo(
        () => pagesAddedTo(allPages, [change.contextPath], discardScope),
        [allPages, change, discardScope],
    );
    const needsConfirmation = nestedCount > 0 || dependentPages.length > 0;

    const discard = () => actions.runSingleAction([...discardScope], 'discard');

    return (
        <div className={styles.actions}>
            <Button
                style="lighter"
                hoverStyle="error"
                disabled={isPending}
                title={
                    nestedCount === 0
                        ? translate('actions.discardChange', 'Discard this change')
                        : nestedCount === 1
                          ? translate('actions.discardChangeNestedOne', 'Discard this change and 1 nested change')
                          : translate('actions.discardChangeNested', 'Discard this change and {0} nested changes', [
                                nestedCount,
                            ])
                }
                onClick={() => (needsConfirmation ? setIsConfirming(true) : discard())}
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
                        !change.publishable
                            ? translate(
                                  'actions.cantPublishAlone',
                                  'This change needs its new, moved or deleted page. Check the page to publish them together.',
                              )
                            : nestedCount === 0
                              ? translate('actions.publishChange', 'Publish this change')
                              : nestedCount === 1
                                ? translate('actions.publishChangeNestedOne', 'Publish this change and 1 nested change')
                                : translate(
                                      'actions.publishChangeNested',
                                      'Publish this change and {0} nested changes',
                                      [nestedCount],
                                  )
                    }
                    onClick={() => actions.runSingleAction([change.contextPath], 'publish')}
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
                {nestedCount === 0
                    ? isPage
                        ? translate('actions.confirmDiscardPage', 'Discard this page?')
                        : translate('actions.confirmDiscardElement', 'Discard this content element?')
                    : isPage
                      ? nestedCount === 1
                          ? translate('actions.confirmDiscardPageNestedOne', 'Discard this page and its nested change?')
                          : translate(
                                'actions.confirmDiscardPageNested',
                                'Discard this page and its {0} nested changes?',
                                [nestedCount],
                            )
                      : nestedCount === 1
                        ? translate(
                              'actions.confirmDiscardElementNestedOne',
                              'Discard this content element and its nested change?',
                          )
                        : translate(
                              'actions.confirmDiscardElementNested',
                              'Discard this content element and its {0} nested changes?',
                              [nestedCount],
                          )}
                {dependentPages.length > 0 && <DependentPages pages={dependentPages} />}
            </Dialog>
        </div>
    );
}
