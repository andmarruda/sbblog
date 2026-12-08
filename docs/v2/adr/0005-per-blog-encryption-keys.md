# ADR 0005: Per-blog encryption keys

- **Status:** Accepted (implemented, with the post-quantum rule below)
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

### Post-quantum: use it wherever it applies

Rule: **where a post-quantum algorithm is available for a step, that step uses it.** Checked
against this design (PHP 8.4, OpenSSL 3.5, libsodium 1.0.18 in our images):

- **Data and key wrapping are symmetric, and already quantum-safe.**
  - The DEK and KEK are 256-bit keys used with XChaCha20-Poly1305.
  - The best known quantum attack on symmetric ciphers (Grover) only halves the effective
    strength, to about 128 bits, which is still out of reach. This is why NIST's post-quantum
    guidance keeps AES-256 and ChaCha20.
  - Post-quantum algorithms (ML-KEM, ML-DSA) replace public-key steps (RSA, elliptic curves),
    and this design has none. So nothing changes here, except one rule: **keys stay at 256
    bits, never 128.**
- **Every public-key step must be post-quantum, in hybrid mode.** That applies to anything
  added later: a KMS that wraps keys with a public key, or sending a DEK to a frontend or
  another service.
  - Key exchange uses **ML-KEM-768 combined with X25519** (`X25519MLKEM768`), never ML-KEM
    alone. If either algorithm is broken, the other still protects the key.
  - Signatures, if ever needed, use ML-DSA, also in hybrid mode.
  - PHP doesn't expose ML-KEM yet: libsodium 1.0.18 lacks it, and the openssl extension has no
    KEM functions. Such a step therefore waits for a supported library. We don't write our own
    implementation.
- **Connections that carry secrets negotiate post-quantum key exchange.** OpenSSL 3.5 (in our
  images, used by curl) offers `X25519MLKEM768` by default in TLS 1.3. That covers R2,
  Cloudflare and webhook calls, which carry credentials and payloads, so traffic recorded today
  can't be decrypted later by a quantum computer. The implementation checks which group
  librdkafka actually negotiates with the brokers, and pins it if needed.
- **Crypto agility:**
  - The stored format's `sbk1` prefix names the algorithm.
  - `blog_keys.kek_version` lets the KEK move to a post-quantum or KMS-backed wrapping
    without touching the data.
  - A later algorithm becomes `sbk2`, migrated by the same rotation commands.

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

## Implementation notes

- **Code:**
  - `App\Security\Encryption`:
    - `MasterKeyWrapper`, the `KeyWrapper` implementation (a KMS would be another one).
    - `BlogKeyring`, `BlogCipher` and `BlogSecrets`, which lists the encrypted columns and runs
      migration and rotation.
    - The `EncryptsBlogSecrets` trait with the `HasBlogSecrets` interface.
  - The cast is `App\Casts\BlogEncryptedArray`, used on `event_transports.config`.
- **Encrypting on save:** a new row has no id, and often no `blog_id`, when its attributes are
  filled (relation `create()` sets the foreign key last).
  - So the cast keeps the new value in memory and the trait encrypts it in `save()`. Its
    `saveQuietly()` goes through there too.
  - Rotation and migration write the column directly, because an unchanged value isn't dirty
    and `save()` would skip it.
- **Keys in memory:**
  - The active version is read from the database on every encryption, so a rotation is seen at
    once. Unwrapped keys are cached by version.
  - Keys are wiped with `sodium_memzero` at the end of each request (`terminating`) and job
    (`JobProcessed` and `JobExceptionOccurred`). The master key is wiped with them.
  - In PHP the wipe is best effort: a string another variable still points to is released, not
    overwritten.
- **Master key:**
  - `SBBLOG_MASTER_KEY` or `SBBLOG_MASTER_KEY_FILE`, in base64, and it must decode to exactly 32
    bytes.
  - The file form is read only when needed, so the key never lands in the cached config.
  - In production it is a Docker secret (`deploy/docker-compose.yml`).
  - Master key rotation uses `SBBLOG_PREVIOUS_MASTER_KEY[_FILE]` with its version, then
    `sbblog:keys:rewrap`.
- **Commands:**
  - `sbblog:keys:migrate` creates the missing blog keys and moves `APP_KEY` values. It is
    idempotent and fails while values are left.
  - `sbblog:keys:rotate {id | workspace/blog} [--destroy-retired]`.
  - `sbblog:keys:rewrap`.
- **Destroying keys:**
  - `--destroy-retired` deletes only retired versions that no stored value uses. A version still
    in use is kept and reported.
  - Blogs are soft-deleted and can be restored, so their keys stay. A key is destroyed when the
    blog row is permanently deleted (foreign key cascade).
  - There is no permanent-purge command yet.
- **Legacy values:** the cast still reads `APP_KEY` values until `sbblog:keys:migrate` reports
  0. That read path is removed in a later release.
- **Post-quantum, checked:**
  - Local and production images both have OpenSSL 3.5 (3.5.10 and 3.5.7). curl, which Laravel's
    HTTP client uses, and librdkafka are both linked against it.
  - Both clients completed a TLS handshake with a server that accepts only `X25519MLKEM768`. Both
    failed against a server that accepts only `ffdhe8192` (the control).
  - So no pinning was needed: the hybrid group is OpenSSL 3.5's default.
  - Blog keys and the master key are 256-bit, and wrapping is symmetric.
- **Tests:** `tests/Feature/Security/BlogEncryptionTest.php` covers:
  - round trip, and APP_KEY can't read the stored value;
  - `saveQuietly`;
  - values moved to another row or blog;
  - key creation with the blog;
  - migration, rotation and destroying retired versions;
  - master key rewrap and a wrapped key moved to another blog;
  - missing, invalid and file-based master keys;
  - crypto-shredding and the wipe after each job.
