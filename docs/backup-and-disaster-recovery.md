# Scheduled Encrypted Backup & Disaster Recovery

`src/Backup/` provides asymmetric, streaming encryption and Ed25519 manifest
signing for whole-instance backups. `iikiti-storage-s3` adds an S3-compatible
destination (`S3BackupDestination`) reusing `AwsSigV4Signer`.

## Key model

Generate fresh keys with `php bin/console iikiti:backup:keygen` (printed once,
never stored in Git):

- `BACKUP_PUBLIC_KEY` (X25519, **production**): seals per-artifact data keys.
- `BACKUP_PRIVATE_KEY` (X25519, **offline / DR host only**): decrypts backups.
- `BACKUP_SIGNING_KEY` (Ed25519, **production**): signs snapshot manifests.
- `BACKUP_SIGNING_PUBLIC_KEY` (Ed25519, **DR host**): verifies manifest signatures.
- `BACKUP_INDEX_KEY` (32-byte HMAC secret): derives opaque incremental `blob_id`s
  without leaking plaintext SHA-256 hashes.

## Security & IAM model

- Production backup credentials should allow **Put, Get, and List only** (no
  Delete) to protect snapshots against ransomware.
- Prune and garbage collection run on the DR host with separate delete-capable
  credentials via `BackupRetentionPlanner` (GFS retention + 7-day grace period
  for unreferenced blobs).
- Restore and deep verification always verify each artifact's and blob's
  plaintext SHA-256 against the signed manifest/index (fail closed on mismatch).

## Commands

- `iikiti:backup:keygen` — print fresh keypairs and index key once.
