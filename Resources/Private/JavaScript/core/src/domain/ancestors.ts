import type { Translate } from '../intl';
import type { NodeAncestor } from '../types';

/** An ancestor's label, with its position where siblings share the label: "FAQ (2 of 2)". */
export function ancestorLabel(ancestor: NodeAncestor, translate: Translate): string {
    if (ancestor.sameLabelPosition === null) return ancestor.node.label;
    const ordinal = translate('position.ordinalOfTotal', '{0} of {1}', [
        ancestor.sameLabelPosition,
        ancestor.sameLabelCount,
    ]);
    return `${ancestor.node.label} (${ordinal})`;
}

/** The ancestor path as one line of text, ending with a separator: "FAQ (2 of 2) › ". Empty without ancestors. */
export function ancestorPathPrefix(ancestors: NodeAncestor[], translate: Translate): string {
    return ancestors.map((ancestor) => `${ancestorLabel(ancestor, translate)} › `).join('');
}
