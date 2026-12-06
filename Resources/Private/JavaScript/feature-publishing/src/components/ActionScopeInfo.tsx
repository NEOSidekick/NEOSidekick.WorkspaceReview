import * as React from 'react';
import { useState } from 'react';
import { Button, Icon } from '@neos-project/react-ui-components';
import { Dialog, useIntl } from '@neosidekick/workspace-review-core';

/** Explains what Neos 9 publishes or discards: the selected nodes only, never their nested content. */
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
                        'Neos publishes or discards exactly the selected changes: a page or content element without its nested content and without its child pages. Discarding removes newly created pages and content elements.',
                    )}
                </p>
                <p>
                    {translate(
                        'actions.scopeSelection',
                        'To act on a whole page, select the page instead of single changes. Publishing also adds new or moved parent pages to the selection; discarding does not.',
                    )}
                </p>
            </Dialog>
        </>
    );
}
