# Front-end block editor

Live-page block editor for iikiti, built with **Svelte 5 (runes)** and layered onto
server-rendered Twig output. Content is edited *on the live page*; the public page
is pure server-rendered HTML (no editor JS for visitors).

## Rendering model
- Each block is rendered server-side by a Twig template (`templates/blocks/*.twig`).
- Each block type declares a `renderTemplate` (Twig) and an `editorComponent` (Svelte).
- `PageRendering` resolves a `Template` (via `TemplateResolver`) and renders its
  regions with `TemplateRenderer` -> `BlockRenderer`.
- Block classes, element styles, and `data-block-*` editor metadata are applied to
  the widget's single root element whenever its template has one. A block wrapper
  is kept only when content has multiple roots, is text-only, or needs a semantic
  container. Editor metadata is **not** emitted for public visitors.
- In consumer mode, each direct block under a region/shell tree renders as an
  independent API fragment by default. Deeper widgets are inline by default and
  can be set to `Always async` or `Never async` in the block's **Rendering**
  section. The consumer composes all fragments into one DOM document before
  output filters run; it does not progressively expose partial HTML.
- In the editor, selection controls use a separate preview frame; widget type
  classes, element IDs, and custom classes are placed on the rendered content root
  so nested CSS targets the widget rather than the full-width selection frame.

## Activation
- Loaded only when authorised (`?edit` + logged-in user with `Page:write` /
  `Template:write`). Unauthorized `?edit` renders the public page.
- `assets/js/iikti/index.js` (always on) reads `window.iikti.config`, shows a ✏
  edit icon on each region, auto-loads the editor on `?edit`, and auto-loads plugin
  `site_ui` bundles. Editor chunk is code-split / on demand for visitors.

## Block types (core)
container, dynamic, heading, inline_text, text, image, icon, video_embed,
social_embed, query, form, button, input, textarea, select, range, checkbox,
radio, legend, fieldset
(`src/Web/BlockEditor/BlockType/CoreBlockTypeProvider.php`).

- **Form blocks** render native HTML controls and containers only; they do not
  provide submission endpoints or server-side processing. Form exposes an
  action URL and GET/POST method (POST by default). Input supports text,
  password, email and number types (text by default). Text Area, Select, Range,
  Checkbox and Radio expose applicable labels and native attributes; Select
  options are editable label/value pairs, and radios with the same name form a
  native group. Labels wrap controls for accessibility. Button has editable
  text and `button`/`submit` types; it is available in generic containers,
  Forms and Fieldsets, and defaults to `button`. User content is escaped, input
  and button types and methods are allowlisted, and form actions accept relative
  or HTTP(S) destinations.
- **Form hierarchy:** Form accepts controls (including Button) and Fieldset;
  Fieldset accepts controls and at most one Legend, which must be its first
  child. Forms cannot nest, and Legend is only offered inside Fieldset. These
  rules are checked by editor insertion/reorder controls and draft-save API
  validation. Form blocks must still be nested under a region-root Container.
- Form and Fieldset are semantic container elements; Legend renders as the
  Fieldset's semantic `<legend>` child. Form controls may also be used directly
  inside existing generic containers.

- **icon** renders one icon from the shared `IconSet` (`src/Web/Icon/`) as
  server-generated inline SVG. Content: `name` (picked from the set) and
  `renderer` (`svg`; an unsupported renderer renders nothing). The SVG sizes to
  its container (`1em`) and inherits `currentColor`, so the block's inline
  `font-size`/`color` style controls it. Unknown names render nothing on both the
  public site and the canvas. The canvas receives the same SVG through
  `/api/editor/context` (`iconSvgs`), so the two cannot drift. The bundled set is
  Lucide (ISC), with geometry generated into `src/Web/Icon/LucideIconData.php`.
  `renderer: font` renders the glyph from the Lucide icon font (`lucide-static`, ISC)
  instead; the font stylesheet is linked only on pages that use it, and always on
  editor/admin pages. Set `ICON_PUBLIC_FONT=false` to stop public pages loading it.
  Admin-managed sets are referenced as `set/name` and managed through
  `/api/admin/icon-sets` (writes need Template write). Every uploaded SVG is checked
  by a strict allowlist sanitiser; unsafe files are rejected and never stored.

- **heading** ("Header") is a mini-container for emphasised text: it accepts
  only `inline_text` children (plus an optional direct `text` field). Its
  children are **not** wysiwyg — an `inline_text` child is a basic text node or
  a non-block element (`span`, `em`, `strong`, `b`, `u`, `i`, `small`, `code`,
  `mark`, allowlist-enforced server-side; `plain` renders a bare escaped text
  node). The selected inline element is the block root; plain text uses a `span`
  only because it needs an element for block metadata and styling.
- **query** executes a query definition server-side and renders its children
  **once per result row** (per-result template). Each result row is exposed to
  child templates as `item`, and each child block can bind its content fields
  to row fields via dynamic bindings (see *Dynamic field bindings* below).
  In consumer-mode widget rendering, a query block and its complete row loop are
  atomic; descendants inside its row templates are not split into requests.
  When no children are configured the block falls back to its built-in result
  list; `query.twig` also runs the query itself for standalone renders.
- Blocks whose `category` is `inline` (currently `inline_text`) are only
  offered where a parent explicitly allows them — never at region root or
  inside generic containers.
- **Root-container rule:** only `container` blocks may sit at the root of a
  region. Every other block must be nested inside a container. Enforced in three
  places: save validation (`RootContainerRule` in `DraftPublishWorkflow::save`,
  which rejects the save with the offending region/index), public rendering
  (`BlockRenderer::renderRegionTree` skips invalid root nodes), and the editor
  (`addBlock`/`moveBlock` and the Add block dialog offer only Container at root).
  Nested child lists are not affected.

## Templates
DbObject (type discriminator `iikiti\\CMS\Entity\Object\Template`)` with JSON properties:
- `layout` — Twig layout (default `@Forma2026/default-block-editor-content.twig`,
  supplied by the built-in Forma-2026 plugin; the historic generic path remains
  an alias).
- `regions` — `{id,name,role,allowed_types}` (a `main` region is required or an
  error is shown).
- `blocks` / `blocks_draft` — `{regionId:[blockNode,...]}`.
- `assignments` — `[{rule,config,priority}]` (extensible via `TemplateRuleInterface`).
- `settings` — template-level editor settings.

Rules (tagged `iikiti.cms.template_rule`): `object_type`, `object`, `site`.

## Async Rendering and Cache

The **Rendering** block settings expose `Default`, `Always async`, and `Never
async`. A missing value uses `Default`: direct region/shell children render as
separate fragments; deeper descendants stay inline. `Always async` opts a deeper
widget into its own fragment, while `Never async` suppresses the normal
region/shell split for that widget. Settings are per saved widget instance and
are preserved by editor save/copy operations. Programmatic block-tree producers
can set the same `renderMode` value.

An independently rendered widget can also use `None` (default), `All visitors
(this site)`, or a selected `UserGroup` as its rendered-output cache scope. The
group limits cache sharing only; nonmembers still render the same widget without
using that cache entry. Cache scope controls are available only when the widget
resolves to an independent fragment. Shared scopes assert that the rendered
output is invariant for all visitors or all members of the chosen group. Editor,
draft, and edit-capable renders bypass shared output caching. `None` disables
only rendered HTML caching; existing query-result and oEmbed caches still apply.

Rendered fragments use the API runtime's server-side cache, not browser/CDN
response caching. `CACHE_RENDERED_FRAGMENT_TTL` sets a system-wide TTL (300
seconds by default); known CMS object/property writes invalidate rendered
fragments and object-query results. Remote or undeclared dependencies rely on the
TTL. The 32-task batch and 128-fragment page limits remain in force; selected
widgets over the cap render inline. See
[Fiber Request Composition](fiber-request-composition.md) for API, cache
invalidation, and plugin dependency-tag details.

## Saving / publishing
- Snapshot autosave to `*_draft`; ETag concurrency (`409` on stale version ->
  editor re-snapshots). `Publish` first saves any dirty block tree, then copies
  draft -> published and updates the editor's version. Public rendering always
  reads published.
- API: `POST /api/editor/save`, `POST /api/editor/publish`,
  `GET /api/editor/context`, `POST /api/editor/render-block`,
  `GET /api/editor/query-fields` (mappable query result fields for the binding
  picker; `objectType` query parameter optional).

## Dynamic field bindings (query children)
- A block node may carry `bindings: {<contentFieldKey>: <spec>}` (hydrated via
  `data-block-bindings`). When the block is rendered as a `query` child, each
  spec is resolved against the current result row and the resolved value
  overlays the field's static content (markup is stripped first, then templates
  escape once; unresolvable specs keep the static value).
- Specs: `id`, `type`, `created_date`, whitelisted property columns (`title`,
  `slug`, `tags`, `content`), arbitrary object properties
  (`properties.<name>`), related-entity scalar fields one level deep
  (`<relation>.<field>`, e.g. `site.title`), and plugin functions
  (`fn:<key>[:<arg>…]`).
- The field list comes from `QueryFieldCatalog`: reflection over the object
  type's entity class (text-castable getters), to-one relation targets, and
  plugin `QueryFieldFunctionInterface` implementations (tag
  `iikiti.cms.query_field`: `fields(?string $objectType): array` +
  `value(DbObject $item, string $key, array $args): ?string`).
- In the editor, any sidebar field of a block inside a query shows a database
  icon in its corner (hover reveal, long-press on touch). Clicking opens the
  binding picker; selecting a field stores `node.bindings.<fieldKey>`,
  "Remove binding" clears it.

## Collaboration (realtime) & Editing Modes
- Configurable across a 3-tier hierarchy (**Application default → Site override → Template/Page/ReusableBlock override**) between **Collaborative** (`collaborative`, default) and **Single-User Lock** (`exclusive`).
- **Collaborative mode:** Normalized Yjs block-tree CRDT (`yjsTree.js`) + Tiptap rich-text sync over `tools/collab-server/server.mjs`, per-user `Y.UndoManager`, debounced autosave with version broadcast & epoch-aware `409` reconciliation, and colored peer selection outlines/badges on `BlockView`. When `COLLAB_WS_URL` is unset, the toolbar displays a `Polling (no live sync)` indicator.
- **Single-User Lock mode:** Atomic PostgreSQL `editor_locks` with monotonic `fencing_token` and `423 Locked` write gates. Additional users open in read-only mode with a lock banner showing the current holder, an in-place **Retry** button, and an authorized **Take over lock** action.
- Plugin transports (Redis/Mercure) remain plugin territory via `CollaborationTransportInterface`. See `docs/realtime-collaboration.md`.

## Editor UI
- **Top bar** (sticky, never covers content): registered with the viewport
  [bars standard](front-end-ui-standard.md) as a top bar (order -100,
  always pinned, not resizable) and mounted into the manager-owned slot
  (`Toolbar.svelte`). The page content is pushed down by document flow while
  the bar stays pinned on scroll, and the bar spans the full viewport width —
  the docked sidebar rail sits below it. Undo/redo are disabled at the
  history floor; save shows an unsaved-changes dot; publish is gated by
  `canPublish`.
- **Settings sidebar**: docked via the bars standard (default left; flippable
  left/right/top/bottom with `⇄` button; width resizable) and styled to match
  the top bar (same translucent panel background + blur, `--ik-*` tokens and
   button metrics). Tabs: **Content**, **Element**, **Style**, **Rendering**
  (schema-driven). The Element tab includes built-in `id`/`cssClass` fields
  and an **Attributes** repeater (name/value rows, add/remove) that renders
  onto the block root element.
- **Page/Template settings**: the toolbar settings icon switches the same
  sidebar from block settings to **Page Settings** for the current Page object,
  or **Template Settings** in a template-only context. The settings target is
  independent of the block-tree target. Settings tabs default to **General**
  and **Advanced** and use the shared field controls. Their values are drafted
  and published against the settings target with an independent version; a
  target/version conflict is reported without silently clearing edits. Admin UI
  for defining custom settings fields is not part of this feature. General
  includes a Name property; Advanced has a **Style** accordion with a CSS-language
  Custom CSS editor. It follows the page's light/dark theme, has a Format action,
  two-space indentation and plugin autocomplete. The block **Style** tab also
  includes an **Advanced** accordion with block-scoped Custom CSS. It supports
  the active responsive breakpoint and nested selectors using `&`.
  Selecting a block from the canvas or Layers menu switches back to that
  block's settings.
- Page CSS is scoped to `body.iikiti-page-id--<id>`; Template CSS uses
  `body.iikiti-template-id--<id>`. Widget CSS is scoped to the selected block
  selector, minified, and delivered in one generated stylesheet after the
  bundled styles. Invalid CSS is skipped and the editor warns with a link to
  [CSS syntax documentation](https://developer.mozilla.org/en-US/docs/Web/CSS).
  CSS is nested inside its scope: use `&` to target the Page, Template or widget
  element itself, and normal nested selectors to target its descendants.
  Public requests use published Page/Template CSS; the editor previews the active
  settings draft. Publish the draft for its CSS to appear on public pages.
- **Dark/light theme**: the bar and every floating panel follow the shared
  `--ik-*` tokens, which flip with the `.dark` class applied pre-paint by
  the theme bootstrap in `layout.twig` (stored preference, else OS
  preference). A sun/moon toggle on the bar exposes the front-end theme API
  (`iikiti.theme.toggle()`); the preference persists in localStorage under
  the `theme` key.
- **Icon actions + tooltips**: undo (`undo-2`), redo (`redo-2`), save draft
  (`save`, dirty dot), publish (`rocket`) — Lucide icons via the shared
  `Icon` component with hover/focus tooltips (`Tooltip` component).
- **Layers tree**: each row whose block type accepts children shows a disclosure
  arrow on its left (right when closed, down when open), even when the container is
  empty. A single click on the arrow toggles that row's children. Double-click on a
  row toggles the row and all of its descendant containers; double-clicking an
  unselected row also selects it. The expand-all icon in the dialog header expands
  every container in the active region, or collapses them all when they are already
  open. Expansion persists per browser under `iikiti.panel.editor.layers.state` and
  survives close, reopen and reload; ids of removed blocks are ignored.
- **Layers menu**: floating, draggable dialog (built on the native-`<dialog>`
  `Dialog.svelte`) listing the **active region** only (the page "content",
  i.e. the `main` region). Clicking a row selects the block, scrolls the
  canvas to it and highlights the current selection; position/size persist
  per browser.
  - **Reorder by dragging**: drag a row and drop it on the top or bottom half
    of another row to place it before or after that row (same parent). On a
    container row, drop on the middle band to nest it as the last child. Drop
    targets are validated with the same rules as the canvas: a container may
    only nest allowed child types, a non-container cannot sit at the region
    root, and a block cannot be dropped into its own subtree. Invalid drops
    show no indicator. Undo/redo covers layer moves.
- **Chrome regions (locked)**: `header`/`dialog`/`footer`/`sidebar` regions
  are rendered as locked chrome (read-only). Clicking a locked region makes
  it the active (editable) region; a "Back to content" button returns to
  `main`.
- **Add block dialog + canvas pluses**: a shared modal "Add block" dialog
  (`AddBlockDialog.svelte`, search + category grouping) is the single add-block
  UI. It opens from:
  - the "+" **toolbar button** (appends to the end of the active region);
  - the circular "+" buttons **before and after every block** on the canvas —
    revealed on hover (always visible on touch, compact inside headings) —
    which insert at that exact gap;
  - the region-level "+" control (region root);
  - the block context menu **"Add child…"** (shown for any type that accepts
    children; the palette is filtered to its allowed child types).
  Inserting selects the new block. Types whose category is `inline` are only
  offered where a parent explicitly allows them.
- **Notifications**: bottom-right stack, 10s auto-dismiss (configurable) or
  dismissible, scrollable on overflow.

## Settings sidebar extension API

- Content, Element, Style and plugin tabs use independently expandable accordion
  groups. Every tab provides Expand all / Collapse all; groups start collapsed.
  State is saved per context, block, tab and group in `localStorage` and context
  records expire after seven days without a read or write.
- `window.iikiti.editor.sidebar` exposes:
  - `registerSection({id,label,icon,order,build(ctx)})` — add a tab; `build`
    returns nodes from `{node, schema, blockTypes, update}`.
  - `registerGroup(sectionId, {id,label,order})` — register a tab-scoped
    accordion. `order` sorts groups ascending; equal orders retain registration
    order.
  - `getGroups(sectionId)` — return that tab's registered groups ordered by
    `order`.
  - `registerFieldControl(type, Component, {priority})` — map a schema field
    `type` to a Svelte control `{field, value, onChange}`; higher priority wins.
  - `registerFieldDecorator({id, applies(ctx, fieldNode), component},
    {priority})` — render a decorator affordance in the corner of any sidebar
    field control. `applies` gates visibility; `component` receives
    `{node, fieldNode, fieldKey}`.
  - `patchSection(sectionId, (nodes, ctx) => nodes, {priority})` — insert,
    remove or reorder nodes in an existing tab.
  - `getSections()`, `buildSectionNodes(id, ctx)`, `setActiveSection(id)`.
- A separate settings registry is exposed through the same API:
  - `registerSettingsSection({id,label,icon?,order?,targetTypes?,build(ctx)})` —
    add or replace a settings tab. `targetTypes` accepts `page`, `template`,
    or both (the default).
  - `patchSettingsSection(id, (nodes, ctx) => nodes, {priority?,targetTypes?})` —
    insert, remove or reorder nodes in General, Advanced or a plugin tab.
  - `getSettingsSections(targetType)`, `buildSettingsSectionNodes(targetType,id,ctx)`,
    and `setActiveSettingsSection(id)` inspect or select settings tabs.
- A settings tab's `build(ctx)` receives `targetType`, `targetId`, `settings`,
  `values`, and `update(key, value)`. Its fields use the shared field-control
  registry and `{kind:'field', field, path:'settings'}` nodes. Values are stored
  by key on the target object; keys not currently rendered by a plugin remain
  preserved. For example:

```js
const sidebar = window.iikiti.editor.sidebar;
sidebar.registerSettingsSection({
  id: 'seo', label: 'SEO', order: 30, targetTypes: ['page'],
  build: ({ values }) => [{
    kind: 'field', path: 'settings',
    field: { key: 'meta_title', label: 'Meta title', type: 'text', group: 'general' },
  }],
});
sidebar.patchSettingsSection('advanced', (nodes) => [
  ...nodes,
  { kind: 'field', path: 'settings', field: { key: 'robots', label: 'Robots', type: 'text' } },
], { targetTypes: ['page'], priority: 10 });
```
- A field schema may specify `group` (registered group id) and numeric `order`.
  Fields sort by ascending order within that group; ties retain schema order.
  Unassigned or unknown-group fields are placed in General. Plugin-built group
  nodes can specify `order`, and their children may also use field `order`.
- Core Style groups are Layout, Size, Spacing, Typography, Background, Borders,
  Effects and Position. Every core block exposes the common style controls.
  Values are left unset unless the block already has a saved value. Style fields
  expose their `group` and `order` in `blockTypes` for plugin providers.
- The Style tab breakpoint selector uses `base`, `sm`, `md`, `lg` and `xl`
  (mobile-first min-widths from editor config). A setting not set at a selected
  breakpoint inherits the closest smaller breakpoint; Reset breakpoint override
  removes that explicit value. Saved style values remain in the `node.style`
  breakpoint map and public output applies scoped media rules.
- Field write paths: `path:'content'` → `node.content.<key>`, `path:'element'` →
  `node.element.<key>`, `path:'style'` →
  `node.style.<active-breakpoint>.<key>` in the Style tab (other tabs use
  `base`). Plugins can override with a node-level `get(ctx)`/`set(ctx,v)`.
- `BlockType` exposes `elementFields` (parallel to `contentFields`/
  `styleFields`) and a `source` provider slug in `blockTypes` output (used by
  the editor and block-widget enumeration API).

## Tour / spotlight framework
- `window.iikiti.tour` (shared editor + admin SPA):
  `register(tour)`, `start(id)`, `next/prev/jumpTo/end`, `on(state=>)`,
  `registerAction(type, handler)`.
- Steps target `[data-tour="<id>"]` anchors or CSS selectors; show a popover
  above/beside the target with `placement` and optional spotlight (dim +
  outline). `before`/`after` action lists run on step enter/leave.
- Built-in actions: `highlight`, `scrollIntoView`, `emit`. The editor
  registers `sidebar.tab` (switches the active settings tab), `sidebar.side`
  (flips the sidebar), and `open` (e.g. `target:'layers'`). Plugins register
  their own via `registerAction`.
- `TourPopover.svelte` (exported via `@iikiti/ui`) renders the active step;
  mount it once in the editor (`Editor.svelte`) and in `AdminLayout.svelte`.
- Authoring actual tours is plugin work; the framework is in place for you.

## Plugin extensibility
- Block types via `BlockTypeInterface` (`iikiti.cms.block_type`), now with
  `elementFields` and a `source` slug.
- Manifest `editor_ui` entries are loaded by the editor on mount and may call
  the sidebar, toolbar (`window.iikiti.editor.toolbar`), block-action
  (`window.iikiti.editor.blockActions`), document
  (`window.iikiti.editor.document`), and tour APIs above.
- `iikiti.plugins.register(...)` for plugin front-end bundles.

## Follow-ups
- Default template seeding migration (built-in fallback used for now).
- Admin Templates CRUD screen (API resource + provider).
- Tiptap + `y-prosemirror` real-time rich-text adapter (contenteditable fallback in v1).
- MFA multistep fetch-submission branch.

## Revision History & Checkpoints

The toolbar **History** button opens `RevisionsPanel.svelte` in the editor sidebar to browse timestamped snapshots, save a noted checkpoint, compare structured/word-level diffs and sandboxed side-by-side HTML previews, and restore (`both`, `blocks`, or `settings`, with optional immediate publish). On a `409` save conflict or `stale_epoch` room poll notice, the editor shows a **Reload latest draft** banner. See [content-revisions.md](content-revisions.md).
