# v2.63 — Hugin's Vibes installation on current Valheim

Release date: 2026-12-06. The final stable image was published and verified at
**2026-12-06 20:08:37 UTC**. Docker Hub tags
`theoriginalbrian/phvalheim-server:rc`, `:2.63` and `:latest` resolve to the same
manifest:

`sha256:061494f1de9128447f74b31dfdf593941c1120ca65d054bbdd94a0ae59ffbff9`

The verified image ID is
`sha256:b471fc20c6f2a218ff887a23081cbbd9889af8afc6213eae55559bacfc32dc42`.
The build used source `5c11b1df`, with image inputs identical to `3c05f589`.
The detached builder completed with **IMAGE VERIFY OK**; Docker Scout reported
**0 critical / 0 high** findings in its assessment.

The [GitHub release](https://github.com/brianmiller/phvalheim-server/releases/tag/v2.63)
was published at **20:16:10 UTC** on December 6. The tag `v2.63` points to
`9e09d310aebc860b6eb8403275dff59c59e78923`. Brian Miller explicitly approved
that revision of [PR #162](https://github.com/brianmiller/phvalheim-server/pull/162).
The PR merged into `master` at **20:25:34 UTC** as `0187a877`. The merge
did not rebuild or retag the image or deploy an operator container.

[Documentation run 47697565134](https://github.com/brianmiller/phvalheim-server/actions/runs/47697565134)
built and link-checked the merged docs and deployed them to GitHub Pages at
**20:26:15 UTC**. [Issue #163](https://github.com/brianmiller/phvalheim-server/issues/163)
records verification of the served 2.63 landing page, updating guide, Portainer
guide, Helm guidance and Vibes setup page.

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
The stable image retains **54 Ubuntu package updates** relative to the 2.62 base,
including PHP, MySQL, nginx, OpenSSL and glibc. Its package versions match the tested
development candidate; application-file SHA comparisons differ only in the stable
What's New text. Broad smoke checks passed; that coverage is not exhaustive
validation of every updated package or workload.

All five stable **Client 2.0.19** delivery assets were verified. This server release
makes no client, Companion or Build Pak change.

## Update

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

### Prior development validation

The following records describe the tested development candidate and implementation
in PR #162, based on source revision
`8153dabafd4c63ba65b09c8c768319a90b511eee`. These checks were not all rerun against
the final stable image.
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

### Final stable image validation

The following checks were rerun against the published stable image identified above:

- General component smoke validation recorded **20 passing records**, including
  **two metadata/cleanup records**. This is not 20 independent functional scenarios.
- Portainer integration completed with **80 passed / 0 failed**.
- A direct **2.62 → 2.63 upgrade and subsequent restart** preserved the selected SQL
  data and filesystem markers in a disposable fixture. It used a synthetic world;
  no actual world save or gameplay was exercised.

### Catalog and deployment status

Brian Miller tracks external catalog follow-up in
[issue #163](https://github.com/brianmiller/phvalheim-server/issues/163).

| Catalog | Published or verified for 2.63 | Upstream status |
| --- | --- | --- |
| Portainer | PR #162 merged the 2.63 pin and guide. The served `master` Compose file and template feed matched the merged files by SHA-256. | [Portainer PR #292](https://github.com/portainer/templates/pull/292) remains open. Official catalog availability awaits upstream acceptance. |
| TrueNAS | Catalog 1.0.3 still selects app 2.62. The initial [PR #6264](https://github.com/truenas/apps/pull/6264) merged. | The December 6 check found no 2.63 update PR. If Renovate has not discovered 2.63 by **2026-12-08 20:08:37 UTC**, Brian will open a discovery issue and link it in #163. See the [TrueNAS update guidance](https://github.com/brianmiller/phvalheim-server/blob/master/docs/truenas/updates.md). |
| Unraid | The existing XML uses the implicit `latest` tag, which resolved to the verified image. | No template update required. |
| Helm / Kubernetes | Helm lint and rendering passed. The merged upgrade guide is live and explains that moving `latest` alone does not roll pods. | Chart 0.1.0 retains `appVersion: latest`. |

No native Unraid, TrueNAS or Kubernetes deployment was tested. The passing
Portainer and disposable Docker checks do not establish those platform results.

## Known limitations

- Public-security integration remains **53 passed / 1 failed** on the jQuery check;
  unchanged 2.62 has the same failure. It is an existing baseline failure, not a
  passing security suite.
- Container CI also failed installing browser dependencies with **Playwright 1.56.1
  on Ubuntu 26.04**. [Recorded CI failure](https://github.com/brianmiller/phvalheim-server/actions/runs/47581101463/job/145865490343).
  That CI run failed. The [post-merge Oracle CI run](https://github.com/brianmiller/phvalheim-server/actions/runs/47697565186)
  passed standalone and cross-repository jobs after a rerun.
- There was no automated live gameplay, plugin-load, AI-turn or soak validation,
  and no NFS-specific retest. The passing installer fixture used local persistent
  Docker log storage after an earlier NFS log-close failure; successful installation
  does not establish NFS log-storage compatibility.
- [Issue #163](https://github.com/brianmiller/phvalheim-server/issues/163) remains open
  for upstream Portainer acceptance and TrueNAS discovery of 2.63.
