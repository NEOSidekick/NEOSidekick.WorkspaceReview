import * as React from 'react';
import classnames from 'classnames';
import { Skeleton, useIntl } from '@neosidekick/workspace-review-core';

import styles from './PageTree.module.css';
import rowStyles from './PageTreeRow.module.css';
import { BackendBreadcrumb } from './BackendBreadcrumb';

/** The depth and label width of each placeholder row. */
const ROWS: [number, number][] = [
    [0, 96],
    [1, 148],
    [2, 112],
    [2, 164],
    [1, 124],
    [2, 136],
];

/** The page tree while the review loads, in the frame of the loaded one. */
export function PageTreeSkeleton({ isPopup }: { isPopup: boolean }) {
    const translate = useIntl();
    return (
        <div className={styles.column}>
            {/* As in the page tree: the breadcrumb takes its place in the sidebar
                right away instead of moving there once the review has loaded. */}
            {!isPopup && <BackendBreadcrumb />}
            <div className={styles.sidebar}>
                <div className={styles.header}>
                    <h2 className={styles.title}>{translate('navigation.pages', 'Changed pages')}</h2>
                </div>
                <ul className={styles.list} aria-hidden="true">
                    {ROWS.map(([depth, width], index) => (
                        <li
                            key={index}
                            className={rowStyles.item}
                            style={{ '--review-depth': depth } as React.CSSProperties}
                        >
                            <span className={classnames(rowStyles.row, rowStyles.ancestor)}>
                                <Skeleton width={width} />
                            </span>
                        </li>
                    ))}
                </ul>
            </div>
        </div>
    );
}
