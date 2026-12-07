import * as React from 'react';

import styles from './Skeleton.module.css';

/**
 * A placeholder bar for content that is still loading. Screen readers skip it:
 * whoever renders a skeleton announces the loading state once.
 */
export function Skeleton({
    width,
    height = 12,
    padding,
}: {
    /** The size of the bar itself, without the padding around it. */
    width: number | string;
    height?: number;
    /** Fills the bar up to the line or box of the content it stands for. */
    padding?: string;
}) {
    return <span aria-hidden="true" className={styles.skeleton} style={{ width, height, padding }} />;
}
