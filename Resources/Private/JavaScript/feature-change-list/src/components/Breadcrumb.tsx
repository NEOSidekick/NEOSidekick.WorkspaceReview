import * as React from 'react';
import { Icon } from '@neos-project/react-ui-components';
import { NodeTypeIcon } from '@neosidekick/workspace-review-core';
import type { NodeRef } from '@neosidekick/workspace-review-core';

import styles from './PageSection.module.css';

/**
 * The path of a page as node labels with their node type icons. With a site
 * name the site part shows it, followed by the homepage title.
 */
export function Breadcrumb({ nodes, siteName }: { nodes: NodeRef[]; siteName?: string }) {
    if (!nodes.length) return null;
    return (
        <span>
            {nodes.map((node, index) => (
                <span className={styles.crumb} key={`${node.identifier}-${index}`}>
                    {index > 0 && (
                        <span className={styles.separator}>
                            <Icon icon="chevron-right" />
                        </span>
                    )}
                    <NodeTypeIcon icon={node.icon} />
                    {index === 0 && siteName ? (
                        <>
                            <span className={styles.siteName}>{siteName}</span>
                            <span className={styles.homepageTitle}>{node.label}</span>
                        </>
                    ) : (
                        node.label
                    )}
                </span>
            ))}
        </span>
    );
}
