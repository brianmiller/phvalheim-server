# PhValheim TrueNAS updates

The TrueNAS catalog uses stable version tags pinned to image digests. Verified on
2026-12-06, upstream [`app.yaml`](https://github.com/truenas/apps/blob/master/ix-dev/community/phvalheim-server/app.yaml)
selects app `2.62`, catalog `1.0.3`, and
[`ix_values.yaml`](https://github.com/truenas/apps/blob/master/ix-dev/community/phvalheim-server/ix_values.yaml)
pins `theoriginalbrian/phvalheim-server:2.62@sha256:925c68966570452658a22eeda3d1aa74a7eddabd27a6ee7d5ac5e73d15842009`.
The initial [TrueNAS PR #6264](https://github.com/truenas/apps/pull/6264) merged on
2026-11-10. General Docker installations can continue using `:latest`.

The final stable 2.63 image was published and verified at
**2026-12-06 20:08:37 UTC**. At that time, tags `rc`, `2.63` and `latest`
resolved to the same manifest. The stable reference for catalog discovery is:

`theoriginalbrian/phvalheim-server:2.63@sha256:061494f1de9128447f74b31dfdf593941c1120ca65d054bbdd94a0ae59ffbff9`

The detached builder completed with **IMAGE VERIFY OK**, and Docker Scout assessed
**0 critical / 0 high** findings. See the [2.63 release notes](../release-notes-2.63.md)
for the image identity, validation evidence and limitations.

Brian Miller approved revision `9e09d310aebc860b6eb8403275dff59c59e78923`
(the `v2.63` tag) of [PR #162](https://github.com/brianmiller/phvalheim-server/pull/162).
It merged into `master` on **2026-12-06 at 20:25:34 UTC** as
`0187a87737a9fa03461eef69979c982651eb9180`. The published image was built
earlier from `5c11b1df`.

[Documentation workflow 47697565134](https://github.com/brianmiller/phvalheim-server/actions/runs/47697565134)
built and link-checked that merge commit and deployed the docs to GitHub Pages
on **2026-12-06 at 20:26:15 UTC**. [Issue #163](https://github.com/brianmiller/phvalheim-server/issues/163)
records checks of the served 2.63 landing, updating, Portainer, Helm and Vibes setup pages.

At approximately **20:27 UTC on 2026-12-06**, the TrueNAS catalog still selected
app `2.62` at catalog revision `1.0.3`, and the upstream search found no 2.63
update PR. Brian Miller (@brianmiller) tracks the Renovate PR in
[issue #163](https://github.com/brianmiller/phvalheim-server/issues/163). If it
has not appeared by **2026-12-08 20:08:37 UTC**, he will open a discovery issue
and link it there. TrueNAS maintainers control catalog acceptance and publication.

## Stable release checklist

1. Follow the existing PhValheim build and release gates. Publish a numeric release tag such as `2.60` only for a release intended for stable users. Confirm that tag and the authorized `latest` promotion resolve to the verified release image. Pre-release testing uses `dev`, `rc` or an explicitly suffixed pre-release tag; do not publish a plain numeric tag for a release candidate.
2. TrueNAS's standard Renovate Docker versioning recognizes two-component tags such as `2.59` and `2.60`; no PhValheim-specific version rule is needed. It keeps the current tag's numeric precision and compatibility suffix, so rolling tags and suffixed release candidates do not replace a plain numeric stable tag. The catalog's normal digest-pinning and post-upgrade tasks remain enabled. Renovate can propose the new version/digest and bump the catalog revision automatically; a rebuilt version tag can also produce a digest update PR.
3. Check the TrueNAS catalog for the resulting update PR. Include release notes and migration or backup requirements when review needs them. Run or inspect the catalog render/install checks and perform an upgrade/persistence test when startup or application data changes.
4. After TrueNAS maintainers review, merge and publish the catalog change, installed apps receive the normal **Update** action. A bot-created PR is not an automatic production deployment.
5. If Renovate has not picked up a new upstream tag after the contribution guide's two-day window, open an issue so maintainers can investigate discovery. For an urgent fix, coordinate a manual catalog PR using the same version-plus-digest pin, catalog revision bump and validation. Avoid duplicating an existing bot PR.

With the initial app merged, start maintenance branches from current upstream
`master`. Keep `app_version` equal to the upstream numeric release and increment
the catalog `version` for image or wrapper changes. These are separate version
numbers. For 2.63, Brian follows up on discovery and links the actual update PR in
issue #163; use the two-day discovery issue or coordinated urgent manual fallback
above without duplicating a bot PR.

## Operator updates

Use TrueNAS's normal [application update workflow](https://apps.truenas.com/managing-apps/managing-installed-apps/#updating-apps). Schedule downtime with players, take a consistent full-data backup and apply the available catalog update. Check PhValheim's admin interface for the running release and verify world status and required player syncs.

Pulling the currently installed pinned reference fetches that exact image; it does not move the app to a newer release. To advance to a newer PhValheim release, install the catalog revision that selects it. Publishing `latest` continues to serve ordinary Docker users independently of the TrueNAS catalog's review and publication cycle.

## Recovery

Retain versioned images, their pinned manifests and compatible full-data backups. Each catalog revision selects its own image digest, including during rollback. Database or world changes can still require restoring compatible data. TrueNAS snapshot rollback covers managed app storage; mounted host paths need their own backup and restore procedure.

## Validation and maintenance scope

The `2.60` tag and its digest were independently verified against Docker Hub. The catalog supplies its UDP start/end values directly through the supported container environment variables; operators do not enter a second Base Port in PhValheim. Existing world ports remain unchanged and conflicting ranges are reported. The standard Docker versioning implementation was checked with stable, rolling and suffixed release-candidate examples, and the catalog's regular update/pinning tasks remain enabled. Actual future bot discovery depends on TrueNAS's service and maintainer review; no future PR or deployment is claimed as already tested.

References: [TrueNAS contribution guide](https://github.com/truenas/apps/blob/master/CONTRIBUTIONS.md), [catalog Renovate configuration](https://github.com/truenas/apps/blob/master/.github/renovate-config.js), [Renovate Docker versioning](https://docs.renovatebot.com/modules/versioning/docker/).

Final stable image checks passed in disposable Docker fixtures: general component
smoke validation recorded 20 passing records (including two metadata/cleanup
records), Portainer integration passed 80 checks with no failures, and a direct
2.62-to-2.63 upgrade plus restart preserved selected SQL data and filesystem
markers. The upgrade fixture used a synthetic world, with no actual save or
gameplay. These results are not native TrueNAS installation or upgrade evidence.
No native TrueNAS, Unraid or Kubernetes deployment was tested, and no operator
container was deployed. Image, source and PR checks do not establish 2.63 catalog
availability or successful native deployment.
