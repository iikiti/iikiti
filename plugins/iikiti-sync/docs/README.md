# Environment Promotion & Sync (`iikiti-sync`)

`iikiti-sync` is an opt-in application-scoped plugin providing selective
environment promotion, Release Bundles, and single-/bi-directional automatic
sync on top of core `src/Transfer/Config/` and `src/Transfer/ChangeSet/`.

## Security defaults

- Production **denies inbound push by default** (`accepts_inbound_push = false`).
- Peer authentication uses a dedicated per-peer service credential encrypted
  with `SyncCredentialKeyring` (`SYNC_CREDENTIAL_KEYRING` /
  `SYNC_CREDENTIAL_ACTIVE_KEY_ID`).
- Both inbound push and outbound pull endpoints enforce policy-level
  `resource_types` and `site_uuid` scoping.
- GitOps-owned types cannot be managed by an auto-sync policy.
- Conflicts quarantine by default (`conflict_policy = 'quarantine'`); deletes
  do not propagate by default (`propagate_deletes = false`).

## Key concepts

- **Transactional `xid8` change log (`sync_change_log`)**: watermarks advance
  only after a full page within `[prev_horizon, pg_snapshot_xmin)` completes.
- **Single coordinator + fencing-token lease (`sync_leases`)**: bidirectional
  pairs designate one coordinator; Phase 2 aborts if lease renewal fails.
- **Tombstone resurrection guard (`sync_tombstones`)**: 90-day retention;
  stale policies past retention are auto-paused.
- **Circuit breakers**: runs exceeding `max_changes_per_run` or
  `max_deletes_per_run` abort before writing and auto-pause the policy.

## Commands

- `iikiti:sync:remote:list`
- `iikiti:sync:conflicts:list [--policy=<id>]`

## Registered integrations

- **Audit actions**: `sync_pull`, `sync_push`, `sync_auto_run`,
  `sync_conflict_resolve`, `sync_policy_change`, `sync_remote_change`
- **Pipeline triggers**: `sync.promotion_applied`, `sync.auto_completed`,
  `sync.auto_failed`, `sync.conflict_detected`, `sync.circuit_breaker_tripped`
- **Pipeline action**: `sync.run_policy`
- **Outbound channels**: each configured row in `sync_remotes`
