import * as React from 'react';
import classnames from 'classnames';
import { Icon } from '@neos-project/react-ui-components';
import { NodeTypeIcon, ancestorLabel, useIntl } from '@neosidekick/workspace-review-core';
import type { NodeAncestor } from '@neosidekick/workspace-review-core';

import crumbStyles from './PageSection.module.css';
import styles from './ChangeCard.module.css';

function Separator() {
    return (
        <span className={crumbStyles.separator}>
            <Icon icon="chevron-right" />
        </span>
    );
}

/**
 * Where a nested element sits: its ancestors below the page, styled like the
 * page breadcrumb and ending with a separator that leads to the card's header.
 */
export function AncestorPath({ ancestors }: { ancestors: NodeAncestor[] }) {
    const translate = useIntl();
    if (!ancestors.length) return null;
    return (
        <div className={styles.ancestorPath}>
            {ancestors.map((ancestor) => (
                <span
                    className={classnames(crumbStyles.crumb, ancestor.isCollection && styles.ancestorCollection)}
                    key={ancestor.node.identifier}
                >
                    <NodeTypeIcon icon={ancestor.node.icon} />
                    {ancestorLabel(ancestor, translate)}
                    <Separator />
                </span>
            ))}
        </div>
    );
}
