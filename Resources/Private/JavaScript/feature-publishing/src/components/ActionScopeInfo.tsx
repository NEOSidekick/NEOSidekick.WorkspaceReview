import * as React from 'react';
import { useState } from 'react';
import { Button, Icon } from '@neos-project/react-ui-components';
import { Dialog, useIntl } from '@neosidekick/workspace-review-core';

/** Explains the recursive scope inherited from Neos without changing its actions. */
export function ActionScopeInfo() {
    const translate = useIntl();
    const [isOpen, setIsOpen] = useState(false);
    const title = translate('actions.scopeHelp', 'What will be published or discarded?');

    return (
        <>
            <Button type="button" style="lighter" title={title} aria-label={title} onClick={() => setIsOpen(true)}>
                <Icon icon="info-circle" />
            </Button>
            <Dialog
                isOpen={isOpen}
                type="success"
                style="narrow"
                title={title}
                onRequestClose={() => setIsOpen(false)}
                actions={[
                    <Button key="close" style="lighter" onClick={() => setIsOpen(false)}>
                        {translate('shortcuts.close', 'Close')}
                    </Button>,
                ]}
            >
                <p>
                    {translate(
                        'actions.scopeContent',
                        'Neos publishes or discards a page or content element together with its nested content, even nested changes that are not selected. Child pages are not included. Discarding removes newly created pages and content elements.',
                    )}
                </p>
                <p>
                    {translate(
                        'actions.scopeSelection',
                        'To act on individual changes, select the content changes instead of their page. Publishing also adds new, moved or deleted parent pages to the selection, and a moved or deleted page takes along the subpages that moved or were deleted with it. Discarding such a page also discards the pages that belong with it.',
                    )}
                </p>
            </Dialog>
        </>
    );
}
