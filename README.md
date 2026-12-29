# Akkoma → littleFedi database converter

**Note** : this code is entirely written by AI and tested only on Akkoma 3.10.

**Source:** Akkoma `v3.10.4`, tag commit `0af8e93135a49fcdd0051d99512324036b8e620a`, on PostgreSQL. **Target:** littleFedi `26.11.16`, the release served by `/downloads/latest.tar.gz` when checked on 24 November 2026. Target can be SQLite or PostgreSQL. Do not assume later schema versions are compatible.

## Run on a staging copy first

1. Back up the Akkoma database, upload/object storage, and instance configuration. Use a read-only PostgreSQL account for the converter. Keep the backups private: they contain signing keys and private posts. Use an isolated staging deployment of littleFedi, with outbound federation blocked until you finish checks.
2. Set littleFedi’s actor/web domain to the existing HTTPS Akkoma hostname and configure multi-user mode and SMTP. Initialize a **fresh** littleFedi database using `littlefedi --config /path/to/config migrate` (migrations only, not normal server startup). Stop littleFedi and its workers before importing. The converter is not a merge tool and refuses populated core tables.
3. Install PHP CLI 8.1 or newer with PDO PostgreSQL, OpenSSL, mbstring, and XML/DOM; install PDO SQLite if using SQLite. Run `composer install --no-dev` from this directory. Set the DSNs and load `AKKOMA_PASSWORD` and `LITTLEFEDI_PASSWORD`, if needed, from a protected environment or secret manager. Don't put passwords on the command line or in shell history.

```sh
export AKKOMA_DSN='pgsql:host=/var/run/postgresql;dbname=akkoma'
export AKKOMA_USER=akkoma_reader
export LITTLEFEDI_DSN='sqlite:/absolute/path/littlefedi.db'
# Or use these two settings for a PostgreSQL target:
# export LITTLEFEDI_DSN='pgsql:host=/var/run/postgresql;dbname=littlefedi'
# export LITTLEFEDI_USER=littlefedi

php migrate.php --domain=fedi.example          # dry run; writes are rolled back
php migrate.php --domain=fedi.example --commit # persists only if checks pass
```

A dry run performs the real inserts in a transaction, then rolls them back. It reports counts, not post bodies, keys, or emails. If any posts or boosts cannot be represented, commit exits with code 3 and rolls back unless you explicitly add `--allow-archived-posts`. That flag **does not publish** the archived records. If you need to inspect their contents, use an isolated copy and inspect the archive there. Runtime failures roll back the target transaction. For cutover, stop Akkoma's writes and workers and re-run from the final frozen source into a fresh target; the converter does not apply changes made after its source snapshot. Cursor batches bound the source fetch size, but URI/relationship maps are kept in PHP memory, and a large migration needs disk headroom for its target transaction.

## Schema mapping and data handling

| Akkoma 3.10.4 | littleFedi 26.11.16 |
| --- | --- |
| `users` | `accounts`, with local accounts identified by `domain IS NULL`. Copies actor ID, profile, follow collections/endpoints, profile fields, aliases, lock and discovery settings, approval/suspension, admin role, email verification state, and default language/visibility where supported. Unrepresentable default post scopes default to `private`. Cached remote actors are not assigned local credentials. |
| `users.keys` | Exact RSA private PEM goes to `accounts.private_key_pem`, not a new key. Public PEM is derived from an existing private key; remote cached public keys are copied. Missing/invalid keys on normal local actors stop the run rather than silently changing federation identity. |
| Local passwords | A unique 256-bit random secret per local account is bcrypt-hashed at cost 10; plaintext is discarded. No old password hash, tokens, sessions, or 2FA secrets are copied. Users request a reset with their **username** and receive it at their migrated email. Test SMTP, approval and email verification settings, and remediate users without reset email addresses before cutover. |
| Current `objects.data` + `Create` activities | `statuses`, reply links, conversation IDs, attachment references, tags, pins, content warnings, source text, and edit timestamps. Imported HTML is sanitized. Supported boosts reference their original status. Expirations are imported from post metadata or scheduled Oban jobs and rebuilt as littleFedi expiration jobs. Polls are read-only snapshots (closed), not live polls with reconstructed voter identities. |
| `formerRepresentations` and post `Update` activities | The current edited status and `edited_at` are native. Prior versions and raw post updates are in `akkoma_import_archive`, because this littleFedi release updates the status in place and has no native revision-history store. Archived versions are not shown by the littleFedi UI or replayed to federation. |
| `following_relationships` + `Follow` activities | Native `follows` with accepted/pending state, preserved Follow URI when present, and `notify` and `show_reblogs` from related Akkoma preferences. Notifications-only subscriptions without a corresponding follow are archived rather than creating a follow. Rejected edges are archived, not reactivated. Hashtag follows become `followed_tags`. |
| Block/mute settings | Account blocks, mutes, notification mutes, and per-account domain blocks are copied. Rebuilds `home_feed` and counts without delivering new follows or posts. Instance-wide federation/moderation settings must be reviewed separately. |

### Visibility

- Public and unlisted retain their distinct visibility. Followers-only is `private`; direct is `direct`. For restricted posts, authorized actor recipients are written to `mentions`, which littleFedi uses in its read checks. Display-only tags are not used to grant access to restricted posts. The converter archives rather than guesses when audience forms or Create/object audiences cannot be reconciled.
- **Akkoma local-only is not equivalent to littleFedi `local`.** Akkoma excludes anonymous readers from local-only posts; littleFedi's web read path can serve `local` to anonymous readers. Local-only posts, list-targeted posts, unknown collections, or unknown addressed recipients therefore go into the database-only archive. They are not published or cast to public/private. A native import of those records would require a littleFedi ACL change.
- Review Akkoma’s `restrict_unauthenticated` settings before migration. Those site settings are outside the per-post database mapping. If you cannot reproduce equivalent controls on the target, run with `--archive-world-readable` to keep public and unlisted source records offline too. Pending follow requests do not grant access.
- The archive is **not a public endpoint**. Its JSON can contain private content, and it is not HTML-sanitized. Protect it and all backups with the same restrictions as the source. Set a deliberate archive retention policy; native post/account deletions do not automatically delete these auxiliary rows.

## Same-domain cutover checks

- Compare representative `/users/<name>` actor documents and the `#main-key` public key before and after cutover. Verify WebFinger, inboxes and signed delivery with a separate test instance. Nonstandard local actor paths (e.g. relay or internal actors) require route review; preserving a database actor URI alone does not install a route. Never run both servers publicly as writers for the same identity.
- The converter uses the existing local `/objects/<id>` segment as the littleFedi row ID so native object lookup can keep resolving that URL. Other rows get timestamp-based IDs. `akkoma_import_ids(kind, uri, target_id)` records actors, objects, Creates, boosts, and old `/notice/<id>` links where available. A same-domain cutover does not automatically preserve old web routes such as `/notice`. If you install legacy link handling, forward to a visibility-checked littleFedi page; **do not** serve post bodies directly using the mapping table. Test timeline pagination on older IDs and URL resolution on noncanonical objects.
- Attachment records and avatar/header URLs are migrated, **not the media bytes**. Keep existing upload URLs working, with equivalent access controls and appropriate separation from littleFedi's own media routes. Restore site blocks and configuration separately. Back up the target before opening writes or federation, and keep the frozen source available for rollback.
- Check visibility from an anonymous browser, an unrelated authenticated account, an accepted follower, a pending follower, and a DM recipient. Check recovery mail and login as a migrated normal user and administrator. Do not make the target public if any privacy or identity check fails.

## Validation and sources

`php -l migrate.php` and `python3 tests/smoke.py /path/to/littlefedi-26.11.16` were run against synthetic Akkoma-shaped PostgreSQL data and SQLite and PostgreSQL targets using upstream littleFedi table DDL. The smoke test checks dry-run rollback, explicit opt-in for archived content, key equality, bcrypt storage, edit history, replies, direct recipients, follow notifications, expiration, HTML sanitization, and local-only exclusion. It needs local PostgreSQL `CREATEDB` rights, Python 3, OpenSSL, and both PHP PDO drivers. This is not a test against your production database or an end-to-end federation test.

- [Akkoma v3.10.4 source](https://akkoma.dev/AkkomaGang/akkoma/src/tag/v3.10.4): `priv/repo/migrations`, `lib/pleroma/user.ex`, `lib/pleroma/ecto_enums.ex`, `lib/pleroma/object/updater.ex`, and `lib/pleroma/web/activity_pub/visibility.ex`.
- [littleFedi 26.11.16 source archive](https://littlefedi.org/downloads/littlefedi-26.11.16-source.tar.gz), SHA-256 `53ee1f8c744fdc04c39fa4c7c9f40206e35f274191059c45346e849600d5c08e`: `internal/storage/migrations`, `internal/storage/edit.go`, `internal/app/service.go`, `internal/federation/handler.go`, and `internal/webui/auth.go`.
