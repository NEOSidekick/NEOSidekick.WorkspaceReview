import * as React from 'react';
import {
    countChangedNodes,
    translateWithLabel,
    useIntl,
    useReviewActions,
    useReviewData,
} from '@neosidekick/workspace-review-core';

import styles from './PageTree.module.css';

/**
 * Narrows the review to one Neos site. A deeper subtree filter, set by a row
 * button, is listed as an entry of its own while it is active.
 */
export function SiteSelect() {
    const translate = useIntl();
    const { allPages, siteRoots, subtree, subtreeSite, subtreeLabel } = useReviewData();
    const actions = useReviewActions();
    const total = countChangedNodes(allPages);
    return (
        <select
            className={styles.siteSelect}
            aria-label={translate('filter.siteSelect', 'Neos site')}
            value={subtree ?? ''}
            onChange={(event) => actions.setSubtree(event.target.value || null)}
        >
            <option value="">{translate('filter.allSites', 'All Neos sites ({0} changes)', [total])}</option>
            {siteRoots.map((site) => (
                <option key={site.nodePath} value={site.nodePath}>
                    {site.siteName} ({site.changeCount})
                </option>
            ))}
            {subtree !== null && !subtreeSite && (
                <option value={subtree}>
                    {translateWithLabel(translate, 'filter.subtreeOption', 'Subtree: {0}', subtreeLabel ?? '')}
                </option>
            )}
        </select>
    );
}
