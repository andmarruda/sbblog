# ADR 0005: Per-blog encryption keys

- **Status:** Proposed
- **Date:** 2026-12-07

## Context

- Blogs will hold real credentials: Cloudflare and R2 tokens, Kafka SASL passwords and webhook
  secrets (ADR 0002).
- Today the only encrypted per-blog column is `event_transports.config`, using Laravel's
  `encrypted` cast with the instance-wide `APP_KEY`. Two weaknesses follow:
  - **A leaked `APP_KEY` with a database dump decrypts every secret of every blog.** `APP_KEY`
    is also the key most often exposed: in `.env` files, debug pages and CI logs.
  - **Ciphertext is not bound to its owner.** A value copied from one blog's row to another
    blog's row, through a bug or an attacker with write access, still decrypts.
- Other sensitive data: 2FA secrets and recovery codes are per user, not per blog, and stay on
  `APP_KEY`. Comment emails and IPs are already stored only as hashes. Integration IDs are
  public by design (they end up in public HTML).

## Decision

### Envelope encryption: one data key per blog, wrapped by a separate master key

- **KEK (key-encryption key):**
  - One per instance, from `SBBLOG_MASTER_KEY` (32 random bytes, base64).
  - **Separate from `APP_KEY`.** On the VPS it lives in a file readable only by the app user,
    referenced by `SBBLOG_MASTER_KEY_FILE`, and never in the image or the repository.
  - The interface leaves room for a KMS later (Cloudflare, AWS or Vault) without schema changes.
- **DEK (data-encryption key):**
  - 32 random bytes per blog, generated inside `CreateBlog`, in the same transaction.
  - Stored only wrapped: new table `blog_keys` (`blog_id`, `version`, `wrapped_key`,
    `kek_version`, `created_at`, `retired_at`).
- **Cipher:** XChaCha20-Poly1305 (libsodium, already in PHP) with a random 24-byte nonce.
- **Associated data binds every value to where it lives:** `blog_id`, table, column and row ID.
  A value moved to another blog, row or column fails to decrypt instead of being accepted.
- **Stored format:** `sbk1:{key_version}:{base64(nonce‖ciphertext)}`. The prefix makes old
  `APP_KEY` values recognisable during the migration.

### In code

- A `BlogEncrypted` Eloquent cast, with an `array` variant, resolves the row's blog and its active
  DEK and encrypts with the associated data above. It applies first to
  `event_transports.config`, and to any future per-blog secret.
- `BlogKeyring::for(Blog)` unwraps the DEK once per process and keeps it **only in memory**: never
  in Redis, cache, logs, queues or serialized jobs.
  - Jobs carry model IDs, and the worker unwraps the key itself.
  - Unwrapped keys are wiped with `sodium_memzero` when the request or job ends.
- The UI never sends a stored secret back. Forms show "•••• saved" with a replace action, as the
  webhook secret already does.

### Rotation and deletion

- **Rotating a blog's DEK** (`sbblog:keys:rotate {blog}`, also run on suspicion):
  - A new version becomes active.
  - Every encrypted value of the blog is re-encrypted.
  - The old version is retired.
- **Rotating the KEK** (`sbblog:keys:rewrap`): only re-wraps the DEKs. It is a few rows per blog
  and no data is touched.
- **Deleting a blog destroys its keys** (crypto-shredding). Any backup that still holds the blog's
  rows can no longer reveal its secrets.

### Migration

- A one-time command re-encrypts the existing `event_transports.config` values from `APP_KEY` to
  each blog's DEK.
- Blogs that predate this ADR, including the v1 import, get a DEK on the first run.
- The cast reads both formats until the command reports zero legacy values. Then the
  compatibility path is removed.

## What this protects against, and what it doesn't

| Threat | Protected? |
| --- | --- |
| Database dump or backup leaked | **Yes.** The master key is not in the database. |
| `APP_KEY` leaked, alone or with the database | **Yes.** It no longer decrypts blog secrets. |
| A ciphertext copied across blogs, rows or columns | **Yes.** It fails the associated-data check. |
| One blog's key exposed | **Limited to that blog.** Rotate that blog only. |
| Deleted blog's secrets in old backups | **Yes.** Its key is destroyed. |
| Full compromise of the running app (code execution with the master key in memory) | **No.** Only a KMS that requires a separate authorisation for each decryption would help. That is a possible later step, not part of this ADR. |

## Consequences

- One more secret to provision and back up (`SBBLOG_MASTER_KEY`). **Losing it makes every blog
  secret unrecoverable**, so `deploy.md` gains a section on storing it, with an offline copy.
- Blog creation writes a key row. Each process unwraps a blog's key once (microseconds).
- Encrypted columns can't be searched or indexed. None of the planned secrets needs that.
- ADR 0002's credentials depend on this ADR, so it is implemented first.

## Alternatives considered

- **Keep Laravel's `encrypted` cast with `APP_KEY`:** none of the protections above.
- **One key per workspace:** coarser blast radius, and a blog moved between workspaces would have
  to be re-encrypted anyway.
- **A KMS from day one:** the right end state for a hosted multi-tenant offering, but it adds an
  external dependency and per-call latency to every worker. The keyring interface makes it a
  drop-in later.
