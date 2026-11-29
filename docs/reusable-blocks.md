# Reusable / Synced Blocks & Starter Patterns

`ReusableBlock` (`#[DbObjectDiscriminator('reusableblock')]`) lets editors save any block or subtree from the front-end block editor as either:

- **Synced Component (`synced_component`)**: A single-source-of-truth component referenced via `{ type: 'synced_component', content: { componentId: <id> } }`. Editing the master component updates every page, template, shell, and nested synced component that references it.
- **Starter Pattern (`pattern`)**: A reusable library item whose block tree is deep-cloned with fresh generated IDs (`blk_*`) upon insertion, so editors can customize the copy independently.

## Scoping & Permissions

- **Site-scoped (`site_id = <site>`)**: Visible and usable only within that site.
- **Global (`site_id = 0`)**: Visible to all sites, but creating, editing, publishing, restoring, or deleting global reusable blocks requires global administrator privileges (`SiteAccessPolicy::isGlobalAdmin()`).
- **RootContainerRule**: When a `synced_component` or non-container pattern is inserted at a region root, it is automatically wrapped in a `container` block.

## Rendering, Recursion Caps & Caching

- `SyncedComponentResolver` prefetches referenced `reusable_block` entities in a breadth-first batch before rendering (`MAX_DEPTH = 8`, `MAX_UNIQUE = 64`, `MAX_TOTAL_EXPANSIONS = 128`).
- `SyncedComponentTreeValidator` rejects missing/cross-site component IDs, direct self-references, and transitive cycles using the `reusable_block_usages` inverted index.
- Rendered fragments tag cache entries with `reusable_block_{id}` so publishing a Synced Component invalidates all dependent cached fragments.

## Editor & Admin Workflows

- **Save from Editor**: Right-click a block in the Layers menu and choose **Save as Synced Component…** or **Save as Starter Pattern…**.
- **Insert**: Open the **Add block** dialog and switch to the **Synced** or **Patterns** tab.
- **Edit Master / Detach**: Click **Edit master** (opens `/_editor/reusable-blocks/{id}`) or **Detach** (expands into local blocks).
- **Admin Screen**: Navigate to **Content → Reusable Blocks** (`/content/reusable-blocks`) to filter, rename, publish/unpublish, or delete reusable blocks. Deleting a referenced Synced Component returns `409 Conflict` unless `?force=1` is passed (which detaches all usages atomically).
- **CLI**: `php bin/console iikiti:reusable-blocks:rebuild-usage` rebuilds `reusable_block_usages`.
