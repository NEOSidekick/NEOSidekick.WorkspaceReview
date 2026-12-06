import * as React from 'react';
import classnames from 'classnames';
import { Button } from '@neos-project/react-ui-components';
import {
    ReviewHeading,
    ReviewStateProvider,
    theme,
    useIntl,
    useWorkspaceQuery,
} from '@neosidekick/workspace-review-core';
import type { DocumentFilter, FeatureFlags, ModuleUris, PopupResult } from '@neosidekick/workspace-review-core';

import styles from './App.module.css';
import { App } from './App';

interface ReviewRootProps {
    graphQlUri: string;
    workspaceName: string;
    features: FeatureFlags;
    documentFilters: DocumentFilter[];
    initialSubtree: string | null;
    uris: ModuleUris;
    isPopup: boolean;
    /** What the publishing action that led here did; only ever set in a popup. */
    popupResults: PopupResult[];
    notify: (message: string) => void;
}

/** Loads the single review query and hands its result to the state provider. */
export function ReviewRoot({
    graphQlUri,
    workspaceName,
    features,
    documentFilters,
    initialSubtree,
    uris,
    isPopup,
    popupResults,
    notify,
}: ReviewRootProps) {
    const translate = useIntl();
    const { data, loading, failed, refetch } = useWorkspaceQuery(graphQlUri, workspaceName, notify);

    if (loading) {
        return (
            <div className={classnames(theme.workspaceReviewTheme, styles.state)}>
                <ReviewHeading />
                {translate('review.loading', 'Loading the changes…')}
            </div>
        );
    }

    if (failed || !data) {
        return (
            <div className={classnames(theme.workspaceReviewTheme, styles.state, styles.error)} role="alert">
                <ReviewHeading />
                <p>{translate('review.loadingFailed', 'The changes of this workspace could not be loaded.')}</p>
                <Button style="lighter" onClick={refetch}>
                    {translate('review.retry', 'Try again')}
                </Button>
            </div>
        );
    }

    return (
        <ReviewStateProvider
            workspace={data.workspace}
            features={features}
            uris={uris}
            documentFilters={documentFilters}
            initialSubtree={initialSubtree}
            isPopup={isPopup}
        >
            <App popupResults={popupResults} />
        </ReviewStateProvider>
    );
}
