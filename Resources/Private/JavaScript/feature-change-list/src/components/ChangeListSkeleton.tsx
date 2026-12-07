import * as React from 'react';
import classnames from 'classnames';
import { ReviewHeading, Skeleton } from '@neosidekick/workspace-review-core';
import { CardActionsSkeleton } from '@neosidekick/workspace-review-publishing';

import styles from './ChangeList.module.css';
import cardStyles from './ChangeCard.module.css';
import pageStyles from './PageSection.module.css';

/** The widths of a card's label and of the values of its properties. */
type CardShape = [number, string[]];

const PAGES: CardShape[][] = [
    [
        [180, ['72%', '48%']],
        [132, ['60%']],
        [208, ['84%', '36%']],
    ],
    [
        [156, ['66%']],
        [196, ['78%', '52%']],
    ],
];

/** Puts a checkbox placeholder where the box of the real one sits. */
const CHECKBOX_PADDING = '2px 4px 4px';

function ChangeCardSkeleton({ shape: [labelWidth, values] }: { shape: CardShape }) {
    return (
        <div className={classnames(cardStyles.card, cardStyles.placeholder)}>
            <Skeleton width={16} height={16} padding={CHECKBOX_PADDING} />
            <div className={cardStyles.body}>
                <div className={cardStyles.header}>
                    <Skeleton width={labelWidth} padding="4px 0" />
                    <Skeleton width={64} height={10} padding="5px 0" />
                    <span className={cardStyles.meta}>
                        <Skeleton width={84} height={10} padding="5px 0" />
                    </span>
                </div>
                {values.map((width, index) => (
                    <div key={index} className={cardStyles.property}>
                        <div className={cardStyles.propertyLabel}>
                            <Skeleton width={72} height={10} padding="5px 0" />
                        </div>
                        <div className={cardStyles.propertyValue}>
                            <Skeleton width={width} padding="4px 0 5px" />
                        </div>
                    </div>
                ))}
            </div>
            <CardActionsSkeleton />
        </div>
    );
}

function PageSectionSkeleton({ cards }: { cards: CardShape[] }) {
    return (
        <div className={pageStyles.page}>
            <div className={pageStyles.header}>
                <Skeleton width={16} height={16} padding={CHECKBOX_PADDING} />
                <div className={pageStyles.text}>
                    <div className={pageStyles.title}>
                        <Skeleton width="32%" height={14} padding="3px 0" />
                    </div>
                    <div className={pageStyles.path}>
                        <Skeleton width="48%" height={10} padding="5px 0" />
                    </div>
                </div>
                <div className={pageStyles.actions}>
                    <Skeleton width={52} height={32} />
                    <Skeleton width={52} height={32} />
                </div>
                <Skeleton width={32} height={32} />
            </div>
            <div className={pageStyles.cards}>
                {cards.map((shape, index) => (
                    <ChangeCardSkeleton key={index} shape={shape} />
                ))}
            </div>
        </div>
    );
}

/** The review stream while the review loads, in the frame of the loaded one. */
export function ChangeListSkeleton({ visualCompare }: { visualCompare: boolean }) {
    return (
        <div className={styles.stream}>
            <ReviewHeading>
                <Skeleton width={320} padding="5px 0" />
            </ReviewHeading>
            <div className={styles.toolbar}>
                <div className={styles.selectAll}>
                    <Skeleton width={148} height={16} padding="4px" />
                </div>
                {visualCompare && <Skeleton width={150} height={32} />}
            </div>
            {PAGES.map((cards, index) => (
                <PageSectionSkeleton key={index} cards={cards} />
            ))}
        </div>
    );
}
