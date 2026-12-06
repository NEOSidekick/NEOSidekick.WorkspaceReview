import * as React from 'react';

import { useReviewActions, useReviewData } from '../state/ReviewStateProvider';

/**
 * Goes back to all changes of the workspace. A subtree filter alone is left
 * without a reload; document filters come from the server, so the link loads
 * the review without them.
 */
export function ShowAllLink({ children }: { children: React.ReactNode }) {
    const { documentCount, uris } = useReviewData();
    const actions = useReviewActions();
    return (
        <a
            href={uris.showAll}
            onClick={(event) => {
                if (documentCount > 0) return;
                event.preventDefault();
                actions.setSubtree(null);
            }}
        >
            {children}
        </a>
    );
}
