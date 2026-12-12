/**
 * Hand-written client contract for Resources/Private/GraphQL/schema.root.graphql.
 * Every nullable SDL field is typed as `| null`, because the server sends null
 * rather than omitting the key.
 */

export type PropertyChangeKind =
    | 'TEXT'
    | 'VALUE'
    | 'LINK'
    | 'FORMATTING'
    | 'DATETIME'
    | 'IMAGE'
    | 'ASSET'
    | 'VISIBILITY'
    | 'NOTE';

export interface MediaRef {
    label: string;
    thumbnailUri: string | null;
    uri: string | null;
    filename: string | null;
}

export interface NodeRef {
    identifier: string;
    nodePath: string;
    label: string;
    icon: string;
    dimensionLabel: string | null;
    isHidden: boolean;
}

export interface PropertyChange {
    kind: PropertyChangeKind;
    property: string;
    label: string;
    detail: string | null;
    diffHtml: string | null;
    diffHtmlFull: string | null;
    changedText: string | null;
    original: string | null;
    changed: string | null;
    originalMedia: MediaRef | null;
    changedMedia: MediaRef | null;
    hidden: boolean | null;
    message: string | null;
    help: string | null;
}

export interface NodeChange {
    id: string;
    identifier: string;
    /** The serialized node address, the value of the moduleArguments[nodes][] checkbox. */
    nodeAddress: string;
    /** The hash of the node's dimension space point. */
    dimensions: string;
    nodePath: string;
    label: string;
    typeLabel: string;
    isNew: boolean;
    isMoved: boolean;
    isHidden: boolean;
    isRemoved: boolean;
    lastModified: number;
    publishable: boolean;
    /** Ids of the new or moved pages (ChangedPage.id) the change can only be published with. */
    requires: string[];
    properties: PropertyChange[];
    /** The content between the page and the element, top-down; empty for a top-level element. */
    ancestors: NodeAncestor[];
}

export interface NodeAncestor {
    node: NodeRef;
    /** A plain content collection, named only where its parent has several. */
    isCollection: boolean;
    /** Position among the parent's children with the same label; null when the label is unique there. */
    sameLabelPosition: number | null;
    sameLabelCount: number;
}

export interface ChangedPage {
    id: string;
    node: NodeRef;
    nodePath: string;
    breadcrumb: NodeRef[];
    isNew: boolean;
    isMoved: boolean;
    isRemoved: boolean;
    previewUri: string | null;
    basePreviewUri: string | null;
    openUri: string | null;
    editUri: string | null;
    changes: NodeChange[];
}

export interface PageTreeEntry {
    node: NodeRef;
    depth: number;
    hasChildren: boolean;
    page: ChangedPage | null;
}

export interface Dimension {
    hash: string;
    label: string;
    pages: PageTreeEntry[];
}

export interface Site {
    name: string;
    dimensions: Dimension[];
}

export interface Workspace {
    name: string;
    title: string;
    baseWorkspaceTitle: string;
    canPublishToBase: boolean;
    sites: Site[];
}

export interface WorkspaceQueryResult {
    workspace: Workspace;
}

/** Feature flags from Neos.Neos.Ui.frontendConfiguration, see the architecture §5. */
export interface FeatureFlags {
    visualCompare: boolean;
}

/** Server-built URIs handed to the client through data attributes. */
export interface ModuleUris {
    publishWorkspace: string;
    discardWorkspace: string;
    /** The review of the whole workspace, without a document filter. */
    showAll: string;
    index: string;
    /** The same review as a module page, where a popup goes that cannot close itself. */
    exit: string;
}

export type ViewMode = 'list' | 'visual';

export type PublishingAction = 'publish' | 'discard';
