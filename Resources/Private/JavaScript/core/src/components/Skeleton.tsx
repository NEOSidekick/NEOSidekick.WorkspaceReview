import * as React from 'react';
import classnames from 'classnames';

import styles from './Skeleton.module.css';

/**
 * A placeholder bar for content that is still loading. Screen readers skip it:
 * whoever renders a skeleton announces the loading state once.
 */
export function Skeleton({
    width,
    height = 12,
    padding,
    className,
}: {
    /** The size of the bar itself, without the padding around it. */
    width: number | string;
    height?: number;
    /** Fills the bar up to the line or box of the content it stands for. */
    padding?: string;
    /** Lets the placeholder follow the responsive rules of the component it stands for. */
    className?: string;
}) {
    return (
        <span
            aria-hidden="true"
            className={classnames(styles.skeleton, className)}
            style={{ width, height, padding }}
        />
    );
}
