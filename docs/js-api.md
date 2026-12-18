# Client-side JavaScript API (`window.iikiti`)

`window.iikiti` is the public browser API for themes, plugins and the editor.
It is created by `assets/js/iikiti/index.js`, which is loaded on every public
and admin page. This document covers only the public surface on
`window.iikiti`; internal modules under `assets/js/iikiti/` are not part of the
contract.

Stability: each member is tagged `stable` (safe to depend on) or
`experimental` (may change between releases).

## Load timing and readiness

Members are not all available at the same moment. Use `whenReady` rather than
polling or assuming availability.

```js
await window.iikiti.whenReady('iikiti:ready'); // base set is usable
const sidebar = await window.iikiti.whenReady('editor.sidebar'); // editor only
```

`whenReady(name)` returns a promise. It resolves once `name` is ready, including
when it became ready before the call. A name that never becomes ready (for
example `editor.sidebar` on a public page) stays **pending indefinitely**: there
is no built-in timeout or rejection. Add your own timeout if you need one.

| Name | Ready when | Stability |
|------|-----------|-----------|
| `components` | component registry is installed | stable |
| `bars` | viewport bars are wired on DOM ready | stable |
| `theme` | theme API is installed | stable |
| `notifications` | notification API is installed | stable |
| `plugins` | plugin start-up has finished (also set if a plugin fails) | stable |
| `tour` | tour framework is installed | stable |
| `iikiti:ready` | every base name above is ready | stable |
| `editor.sidebar` | front-end editor has installed its sidebar API | experimental |
| `editor.blockActions` | front-end editor has installed its block action API | experimental |

`editor.sidebar` is **not** part of `iikiti:ready`. It exists only in editor
mode, so waiting for it on every page would block readiness on public pages.

## Members

### `config` (stable)

A read-only snapshot parsed from the `<script id="iikiti-config">` JSON block
emitted by the server. The keys present depend on the page context:

- Always: `timezone` (IANA name or `null`), `notifications`.
- Editor-capable users only (`canEdit: true`): `canEdit`, `canPublish`,
  `apiBase`, `apiToken`, `contextType`, `contextId`, `version`, `room`,
  `breakpoints`, `plugins`.

`notifications` is `{ autoDismiss, durationSeconds, position }`.

```js
const { timezone, notifications } = window.iikiti.config;
console.log(timezone);                    // e.g. "Europe/Amsterdam" or null
console.log(notifications.position);      // e.g. "bottom-right"
```

`apiToken` (editor-capable users only) is a credential for the signed-in user.
Do not log it, persist it, or send it to third-party origins:

```js
const { apiBase, apiToken } = window.iikiti.config;
const res = await fetch(`${apiBase}/user`, {
  headers: { Authorization: `Bearer ${apiToken}` },
});
```

### `whenReady(name)` (stable)

Returns `Promise<void>` for a readiness name from the table above. See
[Load timing and readiness](#load-timing-and-readiness).

```js
window.iikiti.whenReady('bars').then(() => {
  console.log('bars offset:', window.iikiti.bars.getOffset('top'));
});
```

### `domReady` and `onLoad` (stable)

Promises that resolve when the DOM is parsed (`domReady`) or the window `load`
event fires (`onLoad`). Prefer `whenReady` for framework components; use these
only for general DOM work.

```js
await window.iikiti.domReady;
document.querySelectorAll('.gallery img').forEach(lazyInit);

await window.iikiti.onLoad;   // images, fonts and iframes have finished loading
```

### `loader` (stable)

Dependency- and version-aware script/style loading with cached promises.

- `loader.loadScript(nameOrUrl, { strategy? })`: strategy is one of `async`,
  `defer`, `complete` (default) or `interaction`.
- `loader.loadStyle(url, { strategy? })`: loads a stylesheet once. `strategy` is one of:
  - `complete` (default): inserted immediately; render-blocking, as before.
  - `async`: low priority and does not block layout. The link is added with
    `media="print"` and switched to `media="all"` once loaded.
  - `onload`: inserted after the DOM is ready.
  - `interaction`: inserted after the first pointer or key event.
- `loader.registerLibrary(name, { url, version?, type?, deps? })`: registers a
  named library so later `loadScript(name)` calls resolve to it. `deps` are loaded
  first. `version` is informational only; it does not select or cache-bust a file.
- `loader.loadIf(probe, { url, read, strategy? })`: resolves to the native value
  when `probe()` returns one (not `undefined`); otherwise loads the polyfill once
  and resolves to `read()`. Concurrent callers share one load.

```js
// Load a script after the page is interactive, unless the user never interacts.
await window.iikiti.loader.loadScript('/js/charts.js', { strategy: 'interaction' });

// Load a stylesheet once; repeated calls are no-ops.
await window.iikiti.loader.loadStyle('/css/charts.css');

// Low-priority stylesheet that does not block first paint.
window.iikiti.loader.loadStyle('/css/charts-extras.css', { strategy: 'async' });

// Stylesheet for below-the-fold content, inserted after DOM ready.
window.iikiti.loader.loadStyle('/css/gallery.css', { strategy: 'onload' });

// Stylesheet only needed once the user interacts with the page.
window.iikiti.loader.loadStyle('/css/editor-extras.css', { strategy: 'interaction' });

// Register a named library, then load it by name (and its dependencies).
window.iikiti.loader.registerLibrary('charts', {
  url: '/js/charts.js',
  version: '2.1.0',
  deps: ['/js/d3.js'],
});
await window.iikiti.loader.loadScript('charts');

// Use native Temporal when present; otherwise load the polyfill once.
const Temporal = await window.iikiti.loader.loadIf(
  () => globalThis.Temporal,
  { url: '/js/temporal-polyfill.js', read: () => globalThis.Temporal },
);
```

### `fragments` (stable)

The fragment facade is available on public pages, but its implementation is
loaded only when used. Pages without a fragment API call or an explicit
browser-delivery descriptor do not download the fragment implementation chunk.
The first caller and concurrent callers share the same import.

- `fragments.load(provider, { params?, target?, signal? })`: requests a named
  public provider from the same-origin `/_iikiti/fragments/{provider}` route and
  resolves to `{ html, styles }`. `params` is a JSON object. `target` may be an
  Element or selector; the target is replaced only after a successful response.
  `signal` is an optional `AbortSignal`.
- `fragments.mount(root?)`: loads explicit Twig browser-delivery placeholders in
  `root` (default `document`), respecting their declared dependencies. DOM ready
  automatically calls it only when such a descriptor is present; plugins that
  add descriptors later can call `mount(root)` themselves.

The API is same-origin and needs no plugin environment variable, public API URL,
or browser credential. The implementation validates response shape, installs
and deduplicates provider CSS, and rejects failed requests without replacing the
target. Provider HTML is trusted server-rendered output; do not return unescaped
user input. Providers are read-only and site-bound.

```js
const target = document.querySelector('#recommendations');
const controller = new AbortController();

const result = await window.iikiti.fragments.load('my-blog.recommendations', {
  params: { productId: 42 },
  target,
  signal: controller.signal,
});
console.log(result.html);

// After adding a fragment descriptor to the DOM dynamically:
await window.iikiti.fragments.mount(newSection);
```

Svelte bundles can use the `Fragment` component from `@iikiti/ui`; mounting the
component requests its provider and exposes loading/error states:

```svelte
<script>
  import { Fragment } from '@iikiti/ui';
</script>

<Fragment provider="my-blog.recommendations" params={{ productId: 42 }} />
```

See [plugin-development.md](plugin-development.md#fragment-api) for provider
registration, Twig delivery modes, dependency keys, and server-side rendering.

### `plugins` (stable)

- `plugins.register({ name, entry?, css?, strategy?, cssStrategy?, deps? })`: queues a
  front-end plugin bundle. Bundles start on DOM ready in registration order.
  `strategy` applies to `entry`; `cssStrategy` (default `complete`) applies to `css`
  and accepts the same values as `loader.loadStyle`.
- `plugins.list()`: returns the registered definitions.

```js
window.iikiti.plugins.register({
  name: 'acme-gallery',
  entry: '/plugins/acme-gallery/gallery.js',
  css: '/plugins/acme-gallery/gallery.css',
  strategy: 'defer',
});

console.log(window.iikiti.plugins.list().map((p) => p.name));
```

### `notifications` (stable)

- `notifications.notify({ message, type?, duration?, action? })`: shows a toast
  and returns its `id`. `type` is `info`, `success`, `warning` or `error`.
  `action` is `{ label, run }`. Auto-dismiss follows `config.notifications`.
- `notifications.dismiss(id)`: dismisses one notification.
- `notifications.on(fn)`: subscribes to `notify` and `dismiss` events; returns an
  unsubscribe function.

```js
const id = window.iikiti.notifications.notify({
  message: 'Settings saved',
  type: 'success',
  duration: 5,
});

window.iikiti.notifications.notify({
  message: 'Draft not published',
  type: 'warning',
  action: { label: 'Undo', run: () => undoPublish() },
});

window.iikiti.notifications.dismiss(id);

const stop = window.iikiti.notifications.on((event) => {
  if (event.kind === 'notify') console.log('shown:', event.notification.message);
});
stop(); // unsubscribe
```

### `components` (stable)

Imperative registry for layout components (`banner`, `header`, `footer`,
`sidebar`, `panel`).

- `components.create(name, el, opts?)`: instantiates a component on an element
  (replacing any existing instance). Returns the instance or `null`.
- `components.autoWire(scope?)`: wires any unwired `data-component` elements in
  `scope` (default `document`).
- `components.on(name, fn)` / `off(name, fn?)` / `emit(name, payload)`: pub/sub on
  the shared event bus. `on` returns an unsubscribe function.
- `components.classes`: the map of component names to their classes.
- `components.off(name, fn?)`: removes one listener, or all listeners for `name` when `fn` is omitted.
- `components.emit(name, payload)`: dispatches `payload` to listeners of `name`.

```js
window.iikiti.components.emit('banner:update', { id: 'promo' });
window.iikiti.components.off('banner:update'); // remove every listener for this event
```

```js
const sidebar = window.iikiti.components.create('sidebar', el, {
  triggers: 'scroll,edge,button',
  toggleSelector: '#sidebar-toggle',
});

window.iikiti.components.autoWire(document.getElementById('new-section'));

const unsubscribe = window.iikiti.components.on('banner:update', (payload) => {
  console.log('banner updated', payload);
});
window.iikiti.components.off('banner:update', fnRef); // remove one listener
window.iikiti.components.emit('banner:update', { id: 'promo' });
unsubscribe();

console.log(Object.keys(window.iikiti.components.classes)); // ['banner', 'header', ...]
```

### `bars` (stable)

The viewport bars stacking standard. Full details, including the
`data-iikiti-bar` markup, are in [front-end-ui-standard.md](front-end-ui-standard.md).

- `bars.register(el | null, opts)`: registers a bar and returns a handle with
  `{ id, el, destroy(), setIncluded(), setVisible(), setSticky(), refresh(), onChange() }`
  or `null`. `opts` includes `id`, `side` (`top`/`right`/`bottom`/`left`), `order`,
  `sticky`, `resizable`, `mode`, optional `type`, `includeInLayout`
  (`auto`/`include`/`exclude`), and `collapse` (`auto`/`none`/`flow`). Passing
  `null` creates a slot element.
- `bars.unregister(id)`: removes a bar and returns its element (or `null`).
- `bars.getOffset(side)`: current pixels reserved on that side, including
  explicitly included bars and external bottom chrome.
- `bars.list()`, `bars.list(side)`: preserve the legacy compact summary shape.
  `bars.list({ side?, type?, mode?, position?, includeExcluded? })` returns
  detailed snapshots with current width/height, last nonzero measured size,
  effective contribution size, viewport rect, sticky/stuck/visibility status,
  and the actual DOM element. By default the options form returns bars eligible
  to contribute; set `includeExcluded: true` to inspect absolute/fixed or other
  excluded bars without including them in calculations.
- `bars.refresh()`: schedules a fresh measurement after a custom CSS/JS change.
- `bars.onChange(fn)`: fires after each re-layout with `{ sides, changes }`;
  returns an unsubscribe function. Registration handles also expose
  `onChange(fn)`, which fires only on that bar's state transitions and returns
  an unsubscribe function.
- `bars.autoWire(scope?)`: registers every `[data-iikiti-bar]` element in `scope`.

```js
// Wire bars added to the DOM after page load (e.g. by a plugin's injected markup).
window.iikiti.bars.autoWire(document.getElementById('plugin-root'));
```

```js
const bar = window.iikiti.bars.register(myHeaderEl, {
  id: 'site-header',
  side: 'top',
  order: 0,
  sticky: true,
  type: 'header',
  includeInLayout: 'auto',
  collapse: 'flow',
});
bar.setIncluded(true); // force inclusion; false excludes; null restores auto
bar.setVisible(false); // tell the manager about JS/CSS-driven visibility
bar.setSticky(false);
const stopBarChanges = bar.onChange(({ property, previous, current, element, bar }) => {
  console.log(property, previous, current, element, bar);
});
stopBarChanges();
bar.destroy();

window.iikiti.bars.register(null, { id: 'promo-slot', side: 'top', sticky: true });
window.iikiti.bars.unregister('promo-slot');

const topOffset = window.iikiti.bars.getOffset('top'); // px reserved at the top edge

const stop = window.iikiti.bars.onChange(({ sides }) => {
  console.log('top reserved:', sides.top);
});
stop();

const topChrome = window.iikiti.bars.list({ side: 'top', includeExcluded: true });
const absoluteBars = window.iikiti.bars.list({ position: 'absolute', includeExcluded: true });
console.log(topChrome[0]?.lastMeasuredSize, topChrome[0]?.rect, topChrome[0]?.element);
```

### `theme` (stable)

- `theme.get()`: returns `true` when the dark theme is active, `false` otherwise.
- `theme.toggle()`: switches between light and dark.
- `theme.apply()`: applies the stored preference (or the OS preference when none is stored). Runs at page start.
- `theme.STORAGE_THEME_KEY`: the `localStorage` key holding the preference (`'theme'`).

```js
if (window.iikiti.theme.get()) {
  console.log('dark theme active');
}

document.getElementById('theme-button').addEventListener('click', () => {
  window.iikiti.theme.toggle();
});

// Re-apply the stored preference, e.g. after another tab changed it.
window.addEventListener('storage', (e) => {
  if (e.key === window.iikiti.theme.STORAGE_THEME_KEY) window.iikiti.theme.apply();
});

console.log(window.iikiti.theme.STORAGE_THEME_KEY); // "theme"
```

### `tour` (experimental)

Tour and spotlight framework. Tours are sequences of steps that target elements
by `data-tour="<id>"` or a CSS selector.

- `tour.register(tour)`: registers a tour `{ id, name, steps }`.
- `tour.list()`: returns the registered tours.
- `tour.start(id, stepIndex?)`: starts a tour at a step (default `0`).
- `tour.next()` / `tour.prev()`: moves to the next or previous step. `next` on the
  last step ends the tour.
- `tour.jumpTo(index)`: moves to a step by index (ignored when out of range).
- `tour.end()`: ends the active tour.
- `tour.getState()`: returns `{ tourId, stepIndex, total, step }` for the active
  tour, or `null` when no tour is running.
- `tour.on(fn)`: subscribes to state changes. `fn` is called immediately with the
  current state; returns an unsubscribe function.
- `tour.registerAction(type, handler)`: registers a handler for a step action
  type used in a step's `before`/`after` lists. `handler(action, step)` receives
  the action object and its step.
- `tour.highlight(target, on)`: toggles the spotlight class on a target.
- `tour.resolveTarget(target)`: resolves a `data-tour` id, selector or element.

```js
window.iikiti.tour.highlight('toolbar.layers', true);   // spotlight on
window.iikiti.tour.highlight('toolbar.layers', false);  // spotlight off

const el = window.iikiti.tour.resolveTarget('toolbar.layers'); // HTMLElement | null
const byId = window.iikiti.tour.resolveTarget('#publish');
```

**Starter Site Blueprint onboarding hook:** When the Front-End Editor is opened with `?tour=blueprint:<slug>`, it automatically registers and starts the matching `blueprint:<slug>:editor` tour and strips the `tour` query parameter via `history.replaceState` so refreshing does not replay it. See [docs/starter-site-blueprints.md](starter-site-blueprints.md).


```js
window.iikiti.tour.register({
  id: 'intro',
  name: 'Intro',
  steps: [
    { target: 'toolbar.layers', placement: 'bottom', title: 'Layers',
      content: 'Open the structure of this region.' },
    { target: '#publish', placement: 'left', title: 'Publish',
      content: 'Publish when you are done.' },
  ],
});

window.iikiti.tour.start('intro');
window.iikiti.tour.next();

const stop = window.iikiti.tour.on((state) => console.log('tour state', state));
stop();

window.iikiti.tour.registerAction('flash', (action) => {
  window.iikiti.tour.highlight(action.target, true);
});
// A step can then run it: { target: '#publish', before: [{ type: 'flash', target: '#publish' }] }

console.log(window.iikiti.tour.getState()); // null when no tour is running
window.iikiti.tour.end();
```

### `editor` (experimental)

- `editor.launch()`: opens the front-end editor on the current page. Only
  meaningful for users with `canEdit`.
- `editor.sidebar` (experimental, available after `whenReady('editor.sidebar')`):
  registers sidebar sections, field controls, decorators and patches. Plugin
  editor UI bundles should wait for readiness, then use:

```js
// Open the editor from a custom button (editor-capable users only).
document.getElementById('edit-button').addEventListener('click', () => {
  window.iikiti.editor.launch();
});

// Plugin editor bundles: wait for the sidebar, then use its API.
const sidebar = await window.iikiti.whenReady('editor.sidebar')
  .then(() => window.iikiti.editor.sidebar);
sidebar.registerSection({ id: 'acme', label: 'Acme', build: (ctx) => [] });
```

`sidebar.registerGroup(sectionId, { id, label, order })` registers an ordered,
section-scoped accordion group for plugin settings. Groups sort by ascending
`order`; registration order breaks ties.

```js
sidebar.registerGroup('acme', { id: 'appearance', label: 'Appearance', order: 20 });
```

`sidebar.getGroups(sectionId)` returns the registered groups in display order.

```js
const groups = sidebar.getGroups('acme');
console.log(groups.map((group) => group.id));
```

The settings panel has a separate section registry from block tabs. It defaults
to General and Advanced; plugins may add a tab, scope it to `page` or `template`,
or patch an existing tab's field nodes:

```js
sidebar.registerSettingsSection({
  id: 'seo', label: 'SEO', order: 30, targetTypes: ['page'],
  build: ({ targetType, targetId, values, update }) => [{
    kind: 'field', path: 'settings',
    field: { key: 'meta_title', label: 'Meta title', type: 'text' },
  }],
});
sidebar.patchSettingsSection('advanced', (nodes) => [...nodes, mySettingNode], {
  targetTypes: ['page'], priority: 10,
});
```

`registerSettingsSection({id,label,icon?,order?,targetTypes?,build(ctx)})` adds
or replaces a tab. `targetTypes` defaults to both supported targets. A settings
build context contains `targetType`, `targetId`, `settings`, `values`, and
`update(key, value)`. `patchSettingsSection(id, transformer, {priority?,
targetTypes?})` inserts, removes or reorders nodes after the tab builds. The
API also exposes `getSettingsSections(targetType)`,
`buildSettingsSectionNodes(targetType,id,ctx)`, and
`setActiveSettingsSection(id)`. Settings values are drafted/published separately
from the block tree; custom-field authoring in the admin is not included.

```js
// Read the tabs available for Pages and build nodes with the editor context shape.
const pageTabs = sidebar.getSettingsSections('page');
const pageSettingsContext = {
  targetType: 'page', targetId: 42,
  settings: { meta_title: 'Example' },
  values: { meta_title: 'Example' },
  update: (key, value) => console.log('update', key, value),
};
const seoNodes = sidebar.buildSettingsSectionNodes('page', 'seo', pageSettingsContext);
console.log(pageTabs, seoNodes);

// Select a settings tab from a plugin action or guided tour.
sidebar.setActiveSettingsSection('advanced');
```

`sidebar.registerCssAutocompleteProvider(provider, {priority?})` contributes
suggestions to the Custom CSS editor. The provider receives the CodeMirror
`completionContext`, settings `targetType`/`targetId`, `settings`, `fieldKey`,
optional selected `block`, and current `value`. `targetType` is `page`,
`template`, or `block`. The provider returns an array of CodeMirror completion
options or a Promise of that array. Registration returns a cleanup function:

```js
const removeSuggestions = sidebar.registerCssAutocompleteProvider(
  ({ targetType }) => [{
    label: '--brand-color', type: 'variable', detail: `Shared ${targetType} color`,
  }],
  { priority: 20 },
);
removeSuggestions(); // unregister the provider when its plugin UI is removed
```

Block type field schemas can assign fields to a registered accordion and order
them inside it with `group` and numeric `order`:

```js
const field = { key: 'surface', label: 'Surface', type: 'color', group: 'appearance', order: 10 };
```

`editor.sidebar` is set only in editor mode. On public pages it never exists
and `whenReady` never resolves for it.

- `editor.blockActions` (experimental, available after
  `whenReady('editor.blockActions')`): adds items to the Layers right-click
  menu. Each action can target specific block types (`blockTypes`) or apply to
  every block when `blockTypes` is omitted. Core Copy, Paste and Delete use the
  same registry, so a plugin can reorder or remove them.

```js
const blockActions = await window.iikiti.whenReady('editor.blockActions')
  .then(() => window.iikiti.editor.blockActions);

// registerBlockAction(action): add or replace an action by id.
// Shown only for `acme-card` blocks; `run` receives { node, parentId, regionId, index }.
blockActions.registerBlockAction({
  id: 'acme.duplicate-card',
  label: 'Duplicate card',
  order: 40,
  blockTypes: ['acme-card'],
  applies: (ctx) => Boolean(ctx.node?.content?.title),
  run: (ctx) => console.log('duplicate', ctx.node.id),
});

// unregisterBlockAction(id): remove an action previously added by id.
blockActions.unregisterBlockAction('acme.duplicate-card');

// patchBlockActions(transform, opts): add, remove or reorder the resolved items.
// Lower priority runs first. A throwing transform leaves the items unchanged.
blockActions.patchBlockActions((items, ctx) => items.filter((item) => item.id !== 'core.delete'), { priority: 10 });

// resolveBlockActions(ctx): the items the menu would show for a context.
const items = blockActions.resolveBlockActions({ node: null, parentId: null, regionId: 'main', index: null });
```

Action `run` callbacks and `applies` checks are wrapped in `try`/`catch`, so a
broken plugin action cannot break the editor. `editor.blockActions` is set only in
editor mode, like `editor.sidebar`.

## Related

- [plugin-development.md](plugin-development.md): building plugins that use these members.
- [front-end-ui-standard.md](front-end-ui-standard.md): viewport bars and layering.
- [front-end-editor.md](front-end-editor.md): editor architecture and extension points.
