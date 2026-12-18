# Technical Documentation

## What reviewers see

Every changed node becomes one card with one entry for each effect publishing would have. Cards are grouped beneath their page header. When no renderable property changed, the card explains why instead of staying empty.

| Entry        | Appears when                                                                 | Reads like                                                          |
| ------------ | ---------------------------------------------------------------------------- | ------------------------------------------------------------------- |
| Text         | the wording changed                                                          | `… startet am ~~15.~~ 1. September, Karten kosten ~~12~~ 14 Euro …` |
| Link         | a link points elsewhere, opens differently, or words were linked or unlinked | `Link "Anfahrt und Kontakt" · Text Hero → Image Hero`               |
| Formatting   | the same words carry different formatting                                    | `"18 Uhr," · no formatting → bold`                                  |
| Value        | a property changed, shown with its editor labels                             | `Abstand unten · Groß → Klein`                                      |
| Position     | a node was reordered among its siblings                                      | `Position · 3 of 3 → 1 of 3`                                        |
| Image, Asset | media was replaced                                                           | the published and the new file side by side, framed red and green                         |
| Visibility   | a node was hidden or made visible                                            | `Visible → Hidden`                                                  |
| Note         | nothing renderable changed                                                   | an explanation of the remaining difference                          |

The card header names the element type next to the node label, because the label is usually the element's own text ("Minimalismus" alone does not say that a headline was hidden), and shows whether the node was created, deleted, moved or hidden. A deleted element shows its values struck through only, without an arrow to an empty new value.

### Detailed behavior

- **Text changes** are compared word by word. An unchanged run longer than two dozen words collapses to the words surrounding the edit plus an ellipsis. Deleted words are struck through in addition to their colouring, and each edited run starts with a visually hidden "deleted:" or "added:" label, because `<del>` and `<ins>` alone are not reliably announced by screen readers. HTML entities are decoded before comparison, so titles show `&` instead of `&amp;`.
- **Configuration values** use translated `editorOptions.values` labels, such as "Kein Abstand" instead of `none`. Booleans render as Yes or No, references as node labels. A property changed back to its NodeType default is still reported.
- **Gallery and asset lists** compare persisted asset identities in order. Replacements, additions, removals and reordering show asset titles or filenames; equally named lists include identifiers to distinguish them.
- **Links and formatting** are compared a second time on the markup level, conservatively: a link pointing elsewhere (internal `node://` and `asset://` targets resolved to page and asset names), a changed window behavior, links added or removed even alongside rewritten or newly created text, and bold, italic, underline, strikethrough, subscript, superscript, code, highlight and heading-level changes per passage. Two targets that resolve to the same label keep their raw URIs, so the result never claims `X → X`.
- **Position and status**: a moved node shows its place among siblings, such as `3 of 3 → 1 of 3`. An index changed only by sibling renumbering is identified as internal re-sorting.
- **Changes without a visible diff** use three distinct notes: "Changed – the wording is unchanged, please check details in the preview.", "Edited, but matching the published version again – no content differences found." and "No visible changes (internal update)."

### Visual compare

Visual comparison currently supports Fusion-rendered websites. Next.js/Zebra frontends need a dedicated preview adapter: the current endpoint can render their structured Neos editing view instead of the public layout, and deleted elements may be missing. WorkspaceReview automatically disables visual comparison when Flow reports the Zebra integration package `Networkteam.Neos.Next` as available. The change list remains usable. Detection applies to the whole installation; mixed Fusion/Zebra installations can override it explicitly.

Each page shows either the change list or the visual compare, which renders the reviewed workspace in the site's own layout and adds status labels and outlines to changed elements: green for created, orange for changed, blue for moved, hatched grey for hidden and a red overlay for a deleted element restored from the published rendering. Text edits appear in place when the new wording can be matched to a text element on the page. Changes with no visible matching element are listed below the frame with links to their cards.

The switch above the review stream, or **Shift+D**, sets the view of every page. The review remembers this default in the browser. The eye or list button in a page's header, or **D** on that page, switches only that page, also when it is collapsed; this choice lasts while the review is open. While pages differ from the default, a note next to the switch counts them, and setting the default again switches them back. "Show in list" on a marker switches only that page to the change list. With a single page, the switch and **D** act on that page and the button in its header is left out. The marker legend shows while at least one page is in the visual compare.

### Pages of other Neos sites

In a website with several Neos sites, the visual compare and the **Open** button render every page with its own Neos site, because Neos 9 resolves the Neos site of a preview from the page. The Neos editor takes its Neos site from the domain it is open on, so the **Edit** button of a page of another Neos site leads to the primary domain of that site.

The backend session belongs to one domain. Without a session on the other domain, Neos first shows its login page there; after the login it continues to the page. The editor logs in once per domain and browser session.

### Keyboard review

| Keys | Action |
| --- | --- |
| **↓ / J**, **↑ / K** | next / previous page |
| **Home / End** | first / last page |
| **Enter** | focus the page in the review stream (from the sidebar) |
| **]** / **[** | next / previous change on the page |
| **D** | switch the page between change list and visual compare |
| **Shift+D** | switch all pages |
| **Esc** | one step back, or close the overlay |

Shortcuts stay off inside form controls, and combinations with Ctrl, Alt or Cmd are left to the browser.

### Pages that belong together

A new or moved node exists in the base workspace only together with the new or moved pages it lives in. The core module publishes and discards node by node and checks none of this, so a new subpage published without its new parent page, or a new parent page discarded without its new subpages, is left without a parent.

- **Checking takes the pages along.** Checking a new or moved change also checks every new or moved page of the same dimensions it lives in.
- **Unchecking takes the subpages along.** Unchecking such a page unchecks every new or moved change below it. Plain edits stay checked.
- **Discarding takes the subpages along.** Discarding a new or moved page, from the footer or from its card, also discards its new or moved subpages, also those a page filter hides. The confirmation names them.
- **The server checks every selection.** A publish or discard that lacks such a page is refused as a whole: nothing is published or discarded. A box above the review names the pages to select as well, and its button restores the refused selection with those pages checked. The box stays until it is closed, in the module and in the popup.
- **A single element needs its page.** The publish button of a card is disabled while the change needs a new or moved page; its page checkbox publishes both.

The GraphQL field `NodeChange.requires` lists those pages for every change. `PublishingDependencyService::forWorkspace()` gives the same rule to PHP code, such as the NEOSidekick plugin, before it publishes or discards a selection.

### An outdated workspace

Neos refuses a publish or discard when changes published in the meantime conflict with the workspace (`WorkspaceRebaseFailed`, or `PartialWorkspaceRebaseFailed` for a selection). Every publishing action of the review catches both. Nothing is published or discarded, and the review shows a box above the changes with the conflicting pages and elements. In the module the box links to the content module, where the editor updates the workspace. In a popup it asks the editor to update the workspace in the Neos main window first and then open the review again; nothing is reported to the window that opened it.

### Review selected pages

The review accepts the optional module arguments `document`, with one document node, and `documents`, with a list of them. Another package, a bookmark or a message to a reviewer can link straight to the changes of one page or of several pages that belong together:

```
/neos/management/workspace-review?moduleArguments[@action]=show&moduleArguments[workspace]=user-admin&moduleArguments[document]=f3b4c4e1-6d3a-4c5e-9a1b-2f8e7d6c5b4a
/neos/management/workspace-review?moduleArguments[@action]=show&moduleArguments[workspace]=user-admin&moduleArguments[documents][]=f3b4c4e1-6d3a-4c5e-9a1b-2f8e7d6c5b4a&moduleArguments[documents][]=7a1d2e3f-4b5c-4d6e-8f9a-0b1c2d3e4f5a
```

Both arguments can be combined; repeated values count once.

What the arguments change:

- **The review lists only those pages.** With one page the heading reads "Review changes on *Page title*", with several "Review changes on selected pages". The subtitle counts the shown pages and their changed elements, and the page tree shows the pages with the ancestors that lead to them, in tree order.
- **The batch buttons act on those pages only.** "Publish all" and "Discard all" post everything shown through the batch form instead of calling the core actions for the whole workspace. Selecting single changes and the buttons of a single element work as in the full review.
- **Other changes stay reachable.** If other pages have changes too, the footer says "There are more changes on other pages, show all" and links to the review without the arguments.
- **Pages without changes are left out.** A requested page without unpublished changes is not listed. If none of them has changes, a notice says so instead of an empty list and links to the whole workspace.
- **New pages are published with what they need.** A new page is published together with the new or moved pages it lives in, as in the full review, even though the filter hides them.
- **Discard stays within the shown pages.** Hidden ancestors needed for publishing are excluded from both "Discard all" and "Discard selected". Only hidden subpages that would lose their parent page are discarded too, see [Pages that belong together](#pages-that-belong-together). The discard count reflects that scope.

The value of each entry:

| Value | Matches |
| --- | --- |
| a node aggregate id, such as `f3b4c4e1-6d3a-4c5e-9a1b-2f8e7d6c5b4a` | every dimension variant of the page |
| a URL-encoded node address, such as `{"contentRepositoryId":"default","workspaceName":"user-admin","dimensionSpacePoint":{"language":"de"},"aggregateId":"f3b4c4e1-…"}` | that page in that dimension space point |

The workspace part of a node address is ignored; the review is about the workspace it was opened for. Each entry of `documents` needs its own `[]`.

After publishing or discarding selected changes, the review returns to the same pages: the arguments are kept.

A review link always names its workspace. The module never picks one itself, not even the personal workspace of the person opening the link. A link that names no workspace, or one that person may not review, is a broken link, and the module says so instead of showing changes:

| The link | Message |
| --- | --- |
| names no workspace | "This review link is incomplete. It does not say which workspace to review." |
| names a workspace that does not exist, or `live` | "The workspace in this link does not exist, or you are not allowed to read it." |
| names a workspace the person may not read | the same as above |

A workspace can be reviewed if it has a base workspace and the person may read or manage it, the same rule the GraphQL API and the visual compare apply. The page shows neither changes nor buttons to publish or discard, and it does not name the workspace, so a link cannot reveal which workspaces exist. A module page links to the workspace list. In a popup the message appears in the popup, the close button closes it, and nothing is reported to the window that opened it. The `document`, `documents` and `subtree` arguments make no difference. The message appears in the language of the Neos backend. Someone who is not logged in is sent to the Neos login first, and back to the link afterwards.

The module answers 400 for a link without a workspace and 404 otherwise. Neos 9 renders the HTML of a backend module into a page with status 200, though, so the browser receives 200 in every case.

### Review a Neos site or subtree

The module argument `subtree` narrows the review to a document and all its descendant documents. Its value is the node path of that document, as the review builds it from node names, and it covers every dimension variant. A Neos site is filtered by its root:

```
/neos/management/workspace-review?moduleArguments[@action]=show&moduleArguments[workspace]=user-admin&moduleArguments[subtree]=/sites/site-b
/neos/management/workspace-review?moduleArguments[@action]=show&moduleArguments[workspace]=user-admin&moduleArguments[subtree]=/sites/site/blog
```

It narrows the review exactly like `document`/`documents`: the change list, the visual compare, the page tree, the counts and the batch buttons. The heading reads "Review changes on Neos site *Name*" for a Neos site and "Review changes on *Page title* and its subpages" otherwise. Combined with `document`/`documents`, a page must match both.

When the workspace has changes in two or more Neos sites, the review offers the filter itself, and the site roots in the page tree and in the breadcrumbs show the Neos site name, with the homepage title next to it:

- **A Neos site dropdown** under "Changed pages", with "All Neos sites" and one entry per Neos site with its number of changes.
- **"Only this"** on the site root and on every page with subpages, shown on hover or focus. On the row the review is narrowed to it reads "Show all".
- **A chip** "Only: *Site › Page*" next to the heading removes the filter.

The client switches the filter without a reload and keeps the URL in step. A `subtree` from the URL always applies and shows its chip, also when the workspace has changes in one Neos site only. After publishing or discarding, the review returns with the subtree it showed, in popup mode as well. The footer link "show all" and the notice of a subtree without changes go back to all changes.

### Review as a popup

The module argument `presentation=popup` shows the review in a popup window, for example one another package opens with `window.open()`:

```
/neos/management/workspace-review?moduleArguments[@action]=show&moduleArguments[workspace]=user-admin&moduleArguments[presentation]=popup&moduleArguments[documents][]=f3b4c4e1-6d3a-4c5e-9a1b-2f8e7d6c5b4a
```

- **No backend chrome.** The top bar with the menu and the user and the breadcrumb are hidden, and the page has less padding.
- **Close instead of "Go to workspaces".** The footer button closes the window. A window the browser does not let a script close goes to the same review as a module page.
- **The editor opens behind the popup.** The edit button of a page opens the Neos editor in the window that opened the popup.
- **Publishing returns to the popup.** Every action - also "Publish all" and "Discard all" without a page filter - redirects back to the popup review with its arguments.
- **It closes once nothing is left.** When an action leaves no change on the reviewed pages, the popup closes. Opened without changes, it stays open.
- **A refused action keeps it open.** When the server refuses a selection or Neos refuses an outdated workspace, the popup shows why and reports nothing to the window that opened it.
- **It reports what was done.** The page after each action posts a message to `window.opener`, restricted to the page's own origin. The result is kept in the session for that one page view, so a reload or the back button sends nothing twice. Without an opener nothing is sent.

```js
window.addEventListener('message', (event) => {
    if (event.origin !== window.location.origin || event.data?.type !== 'workspace-review:result') return;
    // event.data.version === 1
    // event.data.result: { resultId, action: 'published' | 'discarded', workspace, targetWorkspace,
    //   remainingInScope, scopeResolved, changes: [{ nodeIdentifier, nodeAddress, nodePath, nodeType,
    //   label, removed, dimensions, documentIdentifier, documentPath, documentLabel }] }
    // nodeAddress is the serialized Neos 9 node address, dimensions the dimension space point
    // as an object such as { language: 'de' }.
});
```

`remainingInScope` counts the changes still pending on the reviewed pages - the whole workspace without a page filter. A failing action shows the error page of Flow, as in the module, and reports nothing.

## Configuration

```yaml
Neos:
  Neos:
    Ui:
      frontendConfiguration:
        'NEOSidekick.WorkspaceReview':
          visualCompare: null   # automatic detection (default)
```

With `null` (or no value), visual comparison is enabled unless `Networkteam.Neos.Next` is available. Set `false` to disable it on any installation, or `true` to enable it explicitly, for example after installing a compatible preview adapter. Enabling it alone does not add Zebra rendering support. Use YAML booleans, not quoted strings.

When disabled, the review stays in the change-list view, even if visual comparison was previously selected. The view switch and visual-comparison keyboard shortcut are hidden/disabled.

`showAction` resolves detection, reads that namespace and renders it into the `data-features` attribute of the application root, which is how a Neos UI setting reaches a backend module.

Word-diff thresholds (24 context words, 50 edited words) are constants in `Domain\Diff\WordDiffer`: they shape server-rendered HTML and therefore cannot be client-side flags.

After installing the package into a running website, sign out of Neos and sign back in so the session picks up the new backend request patterns.

The info icon beside publishing and discarding actions explains Neos’s recursive behavior: pages and containers include their nested content, even when those child changes are not selected. Child pages are excluded from that content cascade. The native publishing and discarding behavior is unchanged.

## GraphQL API

The review data is served read-only by this package’s `GraphQLController` at `neos/graphql/workspace-review`, described by `Resources/Private/GraphQL/schema.root.graphql`. It uses `webonyx/graphql-php` directly and supports both the 0.13 library used by older Media UI installations and version 15 used by newer installations. It does not change other packages’ GraphQL endpoints or field resolvers. One query answers the whole review:

```graphql
query { workspace(name: "user-admin") { name canPublishToBase sites { name dimensions { hash label pages { depth hasChildren page { id changes { label properties { kind label diffHtml } } } } } } } }
```

There are no mutations: publishing and discarding stay actions of the review module controller, reached through Flow forms with their CSRF token. The endpoint is bound to the `Neos.Neos:Backend` authentication provider, and `QueryResolver` refuses any workspace the current user may not read; such a denial is a client-safe GraphQL error that writes no exception log.

## Development

The client lives in `Resources/Private/JavaScript` as Yarn workspaces and is built with esbuild into the committed bundles `Resources/Public/Assets/main.bundle.js|css`:

```bash
yarn install
yarn build     # or: yarn watch
```

`ddev` serves the built files directly, so there is no dev server.

## Technical implementation

- The review is its own backend module, `management/workspace-review`, hidden from the menu and served by `NEOSidekick\WorkspaceReview\Controller\Module\Management\WorkspaceReviewController`. The Neos 9 workspace module (`Neos.Workspace.Ui`) is left as it is: its controller is internal and renders with Fusion and htmx.
- `Configuration/Views.yaml` adds `Resources/Private/WorkspaceUiFusion` to the Fusion of that module. It points the *Review* button of the workspace list at the `open` action, which answers the htmx request with an `HX-Redirect` to the review page.
- The *Review changes* link of the Neos UI publish menu opens `neos/management/workspace/review`. A route of this package in front of the Neos routes sends it to `ReviewLinkController`, which redirects to the review module.
- `Configuration/Policy.yaml` grants the module, the resolver, the preview and the review link to `Neos.Neos:AbstractEditor`. The controller checks the workspace permissions of the current user through `ContentRepositoryAuthorizationService` (`Domain\Service\WorkspaceAccessService`): reviewing and discarding need read or manage permission on the workspace, publishing write permission on its base workspace. The content repository checks its own permissions on top.
- `Domain\Service\ReviewService` groups the pending changes of `WorkspacePublishingService::pendingWorkspaceChanges()` by site, dimension space point and document, as the core module does.
- `Domain\Service\NodeAccessService` reads every node without visibility constraints, so the review sees hidden and soft-removed nodes alike. A node counts as removed when it carries the `removed` subtree tag.
- `Domain\Service\NodeChangeService` compares a changed node with the same node aggregate in the base workspace. `Domain\Diff\WordDiffer` is the word-level diff and `Domain\Diff\RichTextDiffer` the markup-level comparison, which has no injected dependencies and no content repository knowledge.
- Neos 9 has no sorting index. A position is the place among the siblings that exist in both workspaces, and it is shown only for the node the content repository recorded as moved.
- `Controller/PreviewController.php` renders pages through `neos/workspace-review/preview?node=<node address>` in frontend mode, with the Fusion content cache disabled and `Cache-Control: no-store`.
- `Resources/Private/Fusion/Root.fusion` adds node aggregate ids to `Neos.Neos:ContentComponent` and `Neos.Neos:Content` in that preview. Public page rendering is unaffected.

### Differences to 1.x on Neos 8

- **Publishing and discarding act on node aggregates.** The content repository publishes and discards a node in all dimension space points it was changed in, also when only one of them was selected.
- **Document filters and popup results use Neos 9 identities.** Node aggregate ids and node addresses replace node paths and context paths; the popup result carries `nodeAddress` instead of `contextPath`.
- **Times after a rebase.** Publishing part of a workspace rebases the rest, which sets the modification time of the remaining changes to the time of the rebase.
- **The edit button opens the Neos UI in the user's own workspace,** as the Neos 9 UI always does.
- **A moved or deleted page needs no subpages.** In Neos 8 a move or a deletion is a change of every node below the page, so 1.x keeps those subpages with the page. In Neos 9 the pending changes hold only the moved page (`NodeAggregateWasMoved`) or the deleted one (the `removed` subtree tag); the pages below follow it in the content graph. Publishing that one change publishes the whole move or deletion, and a review narrowed to the page shows all of it. Edits on a subpage stay changes of their own, as they are no part of the move or deletion. `Tests/Functional/Domain/Publishing/PagesWithSubpagesTest` keeps this true.

## Tests

```bash
ddev exec bin/phpunit --configuration Build/BuildEssentials/PhpUnit/UnitTests.xml \
  DistributionPackages/NEOSidekick.WorkspaceReview/Tests/Unit
```

GitHub Actions runs the same suite plus `phpcs` and `phpstan` on PHP 8.3 and 8.4 × Neos 9.0 and 9.1.

The functional tests run against a real content repository and need a MySQL or MariaDB database in the `Testing` context, as the Neos 9 content graph does not support SQLite. GitHub Actions does not run them. Their node types are in `Configuration/Testing/NodeTypes.yaml`.

```bash
ddev exec FLOW_CONTEXT=Testing bin/phpunit --configuration Build/BuildEssentials/PhpUnit/FunctionalTests.xml \
  DistributionPackages/NEOSidekick.WorkspaceReview/Tests/Functional
```
