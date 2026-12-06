# v2.63 — Hugin's Vibes installation on current Valheim

Release date: 2026-12-06. Prepared release documentation for stable publication;
this source does not establish that publication or deployment has occurred. The
final stable image digest is pending publication and verification.

## Changes

Fixes the Vibes installer failure tracked in
[issue #161](https://github.com/brianmiller/phvalheim-server/issues/161), implemented in
[PR #162](https://github.com/brianmiller/phvalheim-server/pull/162).
Current Valheim installations can omit `System.Memory.dll` and
`System.Runtime.CompilerServices.Unsafe.dll`. Only these two references become
optional; required Unity and game assemblies remain checked.

Reference refresh removes stale copies of those optional DLLs and their manifest
entries. An invalid selected source fails explicitly instead of silently choosing
another world. Incomplete harvests report failure and invalidate stale success
manifests rather than presenting the workshop as ready.

Build Pak **1.0.0** is unchanged. The PhValheim client and Companion are unchanged.
The tested candidate also contains **54 Ubuntu package updates** relative to the
2.62 base, including PHP, MySQL, nginx, OpenSSL and glibc. Broad smoke checks passed;
that coverage is not exhaustive validation of every updated package or workload.

## Update

After stable publication:

1. Pull `theoriginalbrian/phvalheim-server:2.63` (or `:latest` after verifying it
   identifies 2.63) and recreate the container with the same settings and persistent
   mounts. Preserve **both `/opt/stateful` data and `/opt/stateful/backups`**, including
   a separately mounted backups volume. Keep a consistent recovery copy of the full
   application data; world backups alone do not include the database, settings or
   Vibes projects.
2. Retry the normal Vibes installation. For an already installed workshop, use
   **Vibes Settings → Re-harvest**.
3. If the source world was removed or its game files are incomplete, select a valid
   installed world before retrying. Required game and Unity files must still exist.

Updating a world alone does not replace the server-side reference check. No Build
Pak, client or Companion upgrade is required for this fix. Operators skipping 2.62
should also follow its [world/client upgrade guidance](https://brianmiller.github.io/phvalheim-server/host/updating/),
including Client 2.0.18 for overlay controls and personal web settings.

## Validation evidence

The following records describe the tested development candidate and implementation
in PR #162, based on source revision
`8153dabafd4c63ba65b09c8c768319a90b511eee`; they do not certify a future stable image.
Brian confirmed that development works and authorized stable promotion. That report
does not identify a particular gameplay or AI test.

- **52 real installer end-to-end checks passed** with Steam build **27032955**:
  clean installation, reproduction of the original failure on unchanged 2.62, and
  successful normal retry after recreating with 2.63 and preserving fixture data.
  Required-reference failure controls and stale optional-reference cleanup passed.
- The normal installer downloaded and validated Build Pak 1.0.0, harvested real
  game references, publicized and decompiled them, compiled smoke/template projects,
  and packaged plugins. Package inspection found no bundled game/framework DLLs.
  Separate desktop (1600×1000) and mobile (390×844) browser checks passed for clean,
  failed and successful retry states.
- **129 targeted regression assertions passed**. The original-code negative control
  failed as expected (69 passed / 30 failed), detecting the bug.
- **94 standalone checks** and **34 game-port integration checks** passed.
- General component validation recorded **20 passing checks**, including **two
  nonfunctional metadata/cleanup checks**. Functional checks covered MySQL
  transactions, export/import and restart persistence, rsync/ZIP operations and SSL.
  These are broad smoke results, not 20 independent functional scenarios.

## Known limitations

- Public-security integration remains **53 passed / 1 failed** on the jQuery check;
  unchanged 2.62 has the same failure. It is an existing baseline failure, not a
  passing security suite.
- Container CI also failed installing browser dependencies with **Playwright 1.56.1
  on Ubuntu 26.04**. [Recorded CI failure](https://github.com/brianmiller/phvalheim-server/actions/runs/47581101463/job/145865490343).
  The overall CI run is not green.
- There was no automated live gameplay, plugin-load, AI-turn or soak validation,
  and no NFS-specific retest. The passing installer fixture used local persistent
  Docker log storage after an earlier NFS log-close failure; successful installation
  does not establish NFS log-storage compatibility.
- Stable image verification and production catalog reconciliation are separate
  publication work under [issue #155](https://github.com/brianmiller/phvalheim-server/issues/155).
  No final stable digest or catalog-completion claim is made here.
