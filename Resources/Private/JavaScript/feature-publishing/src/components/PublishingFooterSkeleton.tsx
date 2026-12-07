import * as React from 'react';
import { Skeleton } from '@neosidekick/workspace-review-core';

import styles from './PublishingFooter.module.css';

/** The footer while the review loads, in the frame of the loaded one. */
export function PublishingFooterSkeleton() {
    return (
        <div className={styles.footer}>
            <div className={styles.group}>
                <Skeleton width={132} />
            </div>
            <div className={styles.group}>
                <Skeleton width={176} height={40} className={styles.buttonPlaceholder} />
                <Skeleton width={248} height={40} className={styles.buttonPlaceholder} />
            </div>
        </div>
    );
}
