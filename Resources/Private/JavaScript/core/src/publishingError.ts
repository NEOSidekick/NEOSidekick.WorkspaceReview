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

/**
 * Neos refused the action because the workspace is outdated: changes in its
 * base workspace conflict with the ones acted on. The editor updates the
 * workspace in the Neos UI and tries again.
 */
export interface RebaseFailedError {
    kind: 'rebaseFailed';
    action: PublishingAction;
    /** The conflicting nodes with their page, as far as Neos could still find them. */
    conflicts: { page: string | null; element: string | null }[];
    /** The Neos UI, where the workspace is updated. */
    updateUri: string;
}

export type PublishingError = MissingDependenciesError | RebaseFailedError;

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
    if (
        value.kind === 'rebaseFailed' &&
        (value.action === 'publish' || value.action === 'discard') &&
        Array.isArray(value.conflicts) &&
        typeof value.updateUri === 'string'
    ) {
        return value as unknown as RebaseFailedError;
    }
    return null;
}
