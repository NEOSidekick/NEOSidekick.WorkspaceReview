import * as React from 'react';
import { useState } from 'react';
import { Button, Icon } from '@neos-project/react-ui-components';
import { Dialog, useIntl } from '@neosidekick/workspace-review-core';

/** Explains what Neos 9 publishes or discards: the selected nodes in all their variants, without their nested content. */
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
                        'Neos publishes or discards each selected page or content element as a whole, in every language variant with changes, but without its nested content and without its child pages. Publishing the deletion of a page or content element also deletes its nested content and child pages. Discarding removes newly created pages and content elements.',
                    )}
                </p>
                <p>
                    {translate(
                        'actions.scopeSelection',
                        'To act on a whole page, select the page instead of single changes. Publishing also adds new or moved parent pages to the selection. Discarding a new or moved page also discards its new or moved subpages.',
                    )}
                </p>
            </Dialog>
        </>
    );
}
