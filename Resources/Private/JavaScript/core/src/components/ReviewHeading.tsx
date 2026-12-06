import * as React from 'react';

import { useIntl } from '../intl';
import styles from './ReviewHeading.module.css';
import neosidekickLogo from '../../../../../Public/Images/neosidekick-logo.svg';

const PLACEHOLDER = '\u0000';

/**
 * The heading of the review stream. It is the only title of the module view,
 * also while the review loads or failed to load, when there is no subtitle yet.
 */
export function ReviewHeading({
    pageLabel,
    pageTemplate = ['review.headingOnPage', 'Review changes on {0}'],
    onSelectedPages,
    chip,
    children,
}: {
    pageLabel?: string;
    /** The translation id and fallback of the sentence that names `pageLabel`. */
    pageTemplate?: [string, string];
    /** A review narrowed to several pages; the page tree names them. */
    onSelectedPages?: boolean;
    /** Shown next to the title, such as the chip of an active filter. */
    chip?: React.ReactNode;
    children?: React.ReactNode;
}) {
    const translate = useIntl();
    // A review narrowed to one page names it. The label is set in italics, so
    // the translated sentence is split at the place it gives to the label.
    const [before, after] = translate(pageTemplate[0], pageTemplate[1], [PLACEHOLDER]).split(PLACEHOLDER);
    return (
        <div className={styles.head}>
            <div className={styles.titleRow}>
                <h1 className={styles.title}>
                    {pageLabel ? (
                        <>
                            {before}
                            <i>{pageLabel}</i>
                            {after}
                        </>
                    ) : onSelectedPages ? (
                        translate('review.headingOnSelectedPages', 'Review changes on selected pages')
                    ) : (
                        translate('review.heading', 'Review changes')
                    )}
                </h1>
                {chip}
                <a className={styles.brand} href="https://neosidekick.com/" target="_blank" rel="noopener noreferrer">
                    <img src={neosidekickLogo} alt="NEOSidekick" width={118} height={28} />
                </a>
            </div>
            {children && <p className={styles.subtitle}>{children}</p>}
        </div>
    );
}
