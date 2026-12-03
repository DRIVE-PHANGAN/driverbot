# Manual native ARM artifact candidate

This workflow produces a downloadable candidate for review. It does not activate a target, connect to either server, start the bot, send email, call operational providers or authorize promotion.

The accepted base source is PR44's normal merge 252f9fefb1b55e11bc4f93298d1be5db9345dbdf. Its tree 8be9cc8381841fc4464f40577ae9cf4e7b984c53 equals the GitHub virtual merge tested successfully in backend run47053109948 and bot run47053109933, including ARM64 PHP8.5/Node24/PostgreSQL18. This packaging change requires its own review. The current live migration uses separately accepted runtime bytes.

## Operator inputs and gates

After root reviews and publishes this change, merge it into the approved release branch before creating a reviewed immutable release-YYYYMMDD.N tag. Do not tag PR44's earlier commit: it does not contain this packager.

The existing manual workflow requires RECONCILED_RELEASE_SOURCE_READY=true, the exact APPROVED_RELEASE_REPOSITORY, RELEASE_BRANCH, tag, reviewed 40-character commit and reviewed native Vite manifest SHA256. These variable values/settings have not been changed by this patch. Both compatibility jobs must succeed before package-arm starts.

The first native qualification may need to discover a manifest digest. The ARM compatibility boundary prints the actual manifest digest and full public build-graph receipt before comparing the reviewed value. A mismatch fails validation and prevents runtime upload. Review that graph and source correspondence, then use the accepted digest in a later manual run; do not remove or bypass the gate. Native build/UI acceptance still follows artifact review on isolated TEST.

## What is uploaded

The new job uses the standard ubuntu-26.04-arm runner, PHP8.5 and Node24. It builds frontend assets, installs a fresh locked Composer production tree without development dependencies and with authoritative classmaps, and installs the bot's locked production packages with lifecycle scripts disabled as in the existing Linux dependency proof. Package discovery and platform requirements are checked with outbound behavior disabled. No private target configuration enters this job.

Four files are uploaded together under a unique tag/run/attempt name, with overwrite=false and 14-day retention:

- runtime.tar.gz: runtime only, containing backend/ and bot/ paths.
- receipt.json: exact commit/tag, workflow run/attempt, packer/policy/lock hashes, native toolchain, archive SHA256/bytes, every file's SHA256/bytes/mode and every symlink's relative target.
- build-graph.json: complete manifest/import/assets/local CSS URL inventory from the existing graph checker.
- SHA256SUMS: integrity checks for those three files.

The Actions wrapper digest is separate from receipt.archive.sha256. The latter identifies the exact runtime archive to accept and promote. Root must verify the originating repository, accepted workflow revision, run/attempt and inputs through GitHub, then verify all sidecars and archive bytes. A JSON receipt or SHA list alone is not an authenticated signature. This patch adds no attestation/signing permissions.

The official actions/upload-artifact v7.0.2 is pinned to cf430e030ddbb5b0abf93d22962f4752f3646cd9. It uses the artifact service with contents:read; it does not need repository contents write permission.

## Runtime selection and deterministic packing

deploy/artifact/runtime-policy.json selects only committed runtime paths: PHP application/bootstrap/config/routes/views/translations/database source, public assets, and the bot's runtime modules/assets/translations/images/migrations and package metadata. The required bot/scripts/release-preflight.js gate preserves package release:preflight/release:smoke and systemd ExecStartPre; its relative modules already belong to the runtime selection. Database factories/seeders remain present because Composer explicitly autoloads those namespaces; they are not executed. Bot legacy migration modules remain available without running a legacy migration. Top-level SQL/CSV utilities, tests, other scripts, documentation and frontend source/build dependencies are not shipped.

The generated roots are the freshly built public/build, production vendor and production node_modules trees. Dependency runtime/autoload files are retained byte for byte. Six exact path+SHA exclusions omit non-executable dotenv/gtoken README files and googleapis AppEngine type declarations containing public private-key placeholders. They are listed in policy and receipt; changes to their bytes fail packaging. The omission mechanism accepts only dependency .md/.d.ts files, never JS/JSON/PHP, and does not exempt credentials in shipped files. Package licenses and other dependency files remain present. The packer verifies Composer's installed production package names/versions against composer.lock and Node's installed package metadata against package-lock.json; npm ls and platform checks must also pass in the job.

All paths are validated; environment/credential files, database exports, application storage/cache, devices and unsupported native binaries are rejected. ELF files must be Linux ARM64. Credential-shaped content is rejected across extensions, including any public certificate exception. Public .pem files require an exact dependency path+SHA256 entry in public_certificates and certificate markers. This list is currently empty: no CA-bundle package was found in the current locks. The first native package run must inspect the actual dependency bytes and will reject any unreviewed .pem file. If a locked package needs a public trust bundle, review its actual bytes and add a precise entry; never permit arbitrary .pem files or private-key markers.

Internal relative package-file symlinks are preserved, including .bin links. Flattening a CLI script into .bin can change its dirname and break dependency resolution. A link must resolve to a regular file included under the same dependency root; absolute, escaping, missing, chained and directory targets are rejected. No archived path may have a symlink ancestor. Source symlinks are rejected.

The archive sorts paths, fixes owners to 0/0, normalizes modes to 0644/0755 (links0777), uses the reviewed commit timestamp and a gzip header with no filename and mtime0. Repacking identical prepared runtime bytes twice must yield the same archive SHA. This is packing determinism, not a claim that external font downloads, changing runner images or different compiler tool versions are bit-identical across independent builds; the reviewed manifest gate detects differing build output. Both archives are made on the native runner. The packer's production CLI refuses other platforms.

The local focused tests cover path/private/secret rejection, precise public CA exceptions, architecture, dependency-file symlinks, size limits, graph completeness, package lock/development boundaries, tracked-source selection and repeatability. A Windows host may skip actual symlink creation due to OS privileges. Linux CI must execute that test; it cannot skip there. Existing backend CI runs these tests alongside its unchanged checks.

## Activation contract — design only

No extraction, target installer, activation command, SSH key, secret, environment, sudo rule or deployment account is introduced. Existing deploy-release.sh builds on the host and uses older generic service defaults; it is not the consumer of this artifact.

A separately reviewed activator should accept only a request with this identity:

- schema/version, a fixed target ID (isolated TEST or production), accepted source commit/tag, GitHub run/attempt and artifact ID.
- archive SHA256, receipt SHA256, graph SHA256, expected previous target release/state hash, and a unique request ID.
- production additionally requires the exact successful TEST acceptance receipt and an explicit production approval bound to the same archive digest.

The target ID maps through root-owned host configuration to fixed paths, service names, private configuration, storage and probe origins. Requests must not supply arbitrary paths, shell commands, units, hosts or environment text. The delivery account may write only bounded incoming files; the root-owned activator owns validation and has no reusable developer key. Host identity and the final identity/permissions are a separate root decision.

Before any activation:

1. Verify the approved GitHub run and complete artifact identity. Bound file count/bytes, inventory and architecture. Use a fresh private incoming namespace, reject duplicate/absolute/traversal paths, hardlinks/devices, unlisted entries and symlink ancestors. Extract regular files with exclusive no-follow writes before creating the validated internal file symlinks. Never extract an arbitrary tar directly over a release or shared state.
2. Acquire the existing target deployment lock and check expected previous state. Validate root-owned private config and preserved APP_KEY; obtain a verified backup and explicit forward-only migration/rollback compatibility decision. No automatic seeding, provider call or legacy bot migration is implied by packaging.
3. Build target-specific config/routes/package/view caches outside the immutable archive, using the target's actual domain and private environment. Bind only the explicitly reviewed shared storage/writable paths. No TEST cache, BasicAuth value, route domain or private config may be promoted to production.
4. Stage under an immutable release namespace, run bounded FPM/route/asset/storage/auth probes with outbound reviews/calendar/bot disabled on TEST, and keep production mail/provider capabilities governed by its existing private policy. Root/operator must review the exact current service/path mapping before implementation.
5. Produce a TEST acceptance receipt containing the unchanged archive digest, resulting file/state/cache/config hashes, source identity and probe results. Production requires its own manual environment approval and an expected-state check before atomic pointer/proxy changes. Preserve maintenance/rollback behavior and never rebuild dependencies or frontend on production.

Failures before cutover leave the old release active. Post-cutover recovery follows the reviewed compatibility policy; a database rollback is never inferred from a symlink rollback. Concurrent live migration work must complete independently before this consumer is wired.

Branch protection, environment reviewers, delivery permissions and any credentials remain separate root-owned settings decisions. The default origin branch was unprotected and had no environments in the read-only 2026-12-03 07:00UTC snapshot; this patch does not change that. Keep CD blocked until this activation contract has a reviewed implementation and isolated TEST evidence.
