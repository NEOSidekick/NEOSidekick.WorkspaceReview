import type { PublishingAction } from './types';

/** The server refused a selection that lacks pages it can only be published or discarded with. */
export interface MissingDependenciesError {
    kind: 'missingDependencies';
    action: PublishingAction;
    /** The pages to select as well; ChangedPage.id with the label the server knew. */
    pages: { id: string; label: string }[];
    /** The refused selection, so it can be restored. */
    selection: string[];
}

export type PublishingError = MissingDependenciesError;

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null;
}

/** Reads why the publishing action that led here was refused; null when it was not. */
export function parsePublishingError(raw: string | null | undefined): PublishingError | null {
    let value: unknown;
    try {
        value = JSON.parse(raw || 'null');
    } catch (error) {
        return null;
    }
    if (!isRecord(value)) return null;
    if (
        value.kind === 'missingDependencies' &&
        (value.action === 'publish' || value.action === 'discard') &&
        Array.isArray(value.pages) &&
        Array.isArray(value.selection)
    ) {
        return value as unknown as MissingDependenciesError;
    }
    return null;
}
