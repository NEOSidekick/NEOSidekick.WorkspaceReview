import * as React from 'react';
import { useIntl } from '@neosidekick/workspace-review-core';
import type { ChangedPage } from '@neosidekick/workspace-review-core';

/** Names the pages a discard takes along because they would lose their new or moved parent page. */
export function DependentPages({ pages }: { pages: Pick<ChangedPage, 'id' | 'node'>[] }) {
    const translate = useIntl();
    return (
        <>
            <p>
                {pages.length === 1
                    ? translate(
                          'actions.discardDependentPagesOne',
                          'This also discards a page that cannot exist without it:',
                      )
                    : translate(
                          'actions.discardDependentPages',
                          'This also discards {0} pages that cannot exist without it:',
                          [pages.length],
                      )}
            </p>
            <ul>
                {pages.map((page) => (
                    <li key={page.id}>{page.node.label}</li>
                ))}
            </ul>
        </>
    );
}
