import * as React from 'react';
import { Skeleton } from '@neosidekick/workspace-review-core';

import styles from './CardActions.module.css';

/** The buttons of a change card while the review loads. */
export function CardActionsSkeleton() {
    return (
        <div className={styles.actions}>
            <Skeleton width={96} height={32} />
            <Skeleton width={104} height={32} />
        </div>
    );
}
