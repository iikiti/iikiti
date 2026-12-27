# GitOps Config-as-Code & CI Drift Guard

Core `src/Transfer/Config/` and `src/Transfer/ChangeSet/` provide deterministic
YAML manifests for PR-reviewable configuration management and automated CI drift
detection.

## Eligible types

- `content_type` (`ContentTypeDefinition`, global)
- `template` (`Template`, site-scoped)
- `shell` (`Shell`, site-scoped)
- `reusable_block` (`ReusableBlock`, global)
- `taxonomy` (`Taxonomy` schema, global)
- `workflow_definition` (`core` and `site` owners only, global)
- `pipeline` (`global/<slug>` or `<site-uuid>/<slug>`)
- `design_token_set` (W3C DTCG JSON via `iikiti-design-tokens`)

Runtime/content codecs (`content_release`) are marked `isGitOpsEligible() === false`
and excluded from `iikiti:config:*`.

## Layout

```
config/iikiti/
  iikiti-config.yaml
  global/<type>/<slug>.<uuid8>.yaml
  sites/<alias>/<type>/<slug>.<uuid8>.yaml
  schema/<type>.schema.json
```

## Commands

| Command | Purpose | Exit codes |
|---|---|---|
| `iikiti:config:export [--dir] [--types] [--site]` | Write manifests and JSON schemas from the DB | `0` / `2` error |
| `iikiti:config:validate [--dir]` | Offline validation (no DB needed) | `0` valid / `1` invalid |
| `iikiti:config:diff [--dir] [--format=table\|json\|github]` | 3-way diff against `config_sync_state` | `0` none / `1` diffs / `2` error |
| `iikiti:config:apply [--dir] [--dry-run] [--allow-delete] [--allow-breaking] [--on-conflict=abort\|source\|target]` | Apply manifests under `iikiti.config.apply` lock | `0` / `1` refused / `2` error |
| `iikiti:config:drift-check [--dir] [--format=table\|json\|github]` | Detect unmanaged production drift | `0` clean / `3` drift / `2` error |

## Safety invariants

- Safe YAML parsing disables object, constant, and custom-tag parsing and enforces
  a 1 MiB per-file limit, 5,000 file limit, and strict root confinement.
- Secret/credential fields are serialized as `{secretRef: "<name>"}` only;
  `SecretSanitizer::assertNoRawSecrets()` fails closed on raw secret values.
- Dual-hash `config_sync_state` (`source_hash`, `target_hash`) prevents spurious
  drift and supports converge-on-equal-hash.
