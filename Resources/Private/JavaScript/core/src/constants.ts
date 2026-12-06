import type { NodeChange } from './types';

/** The view mode is stored per browser. */
export const STORAGE_PREFIX = 'neosidekick-workspace-review:';
export const MODE_STORAGE_KEY = STORAGE_PREFIX + 'mode';

/** Screen-reader-only text; the rule lives in the global diff.css (§4.3). */
export const SR_ONLY_CLASS = 'neosidekick-review-sr-only';

/** Set on every content element of a page rendered for the visual compare (Root.fusion). */
export const NODE_ATTRIBUTE = 'data-neosidekick-review-node';

/** The Fluid forms the React root is rendered next to, see the architecture §3.1. */
export const PUBLISH_FORM_ID = 'publishOrDiscardNodes';
export const DISCARD_FORM_ID = 'discardReviewNodes';
export const POST_HELPER_FORM_ID = 'postHelper';
export const NODES_FIELD_NAME = 'moduleArguments[nodes][]';
export const ACTION_FIELD_NAME = 'moduleArguments[action]';
/** The module argument of the subtree filter, in the URL and in the posted forms. */
export const SUBTREE_ARGUMENT = 'moduleArguments[subtree]';

/**
 * The statuses in legend order, with the translation ids the whole module
 * names them by: the legend, the halo chips of the visual compare and the
 * notes below a frame all read from this one list.
 */
export const STATUS_LABELS = [
    { status: 'created', id: 'status.created', fallback: 'created' },
    { status: 'edited', id: 'status.edited', fallback: 'changed' },
    { status: 'moved', id: 'status.moved', fallback: 'moved' },
    { status: 'hidden', id: 'status.hidden', fallback: 'hidden' },
    { status: 'deleted', id: 'status.deleted', fallback: 'deleted' },
] as const;

export type ChangeStatus = (typeof STATUS_LABELS)[number]['status'];

/**
 * A card carries independent badges, the visual compare needs a single colour.
 * Removal is the strongest statement, an unchanged-but-reordered node the weakest.
 */
export function changeStatusOf(change: Pick<NodeChange, 'isRemoved' | 'isNew' | 'isMoved' | 'isHidden'>): ChangeStatus {
    if (change.isRemoved) return 'deleted';
    if (change.isNew) return 'created';
    if (change.isMoved) return 'moved';
    if (change.isHidden) return 'hidden';
    return 'edited';
}
