# Releasing PhValheim Server

Brian Miller (`@brianmiller`) controls official releases. For a stable release, merge
the approved revision into canonical `master` first. Build from the merged commit,
verify that exact image, then publish only the authorized channels. The Git release
tag identifies the commit that supplied the Docker build context.

In 2.63 the image was built at `5c11b1df`, the Git tag pointed at `9e09d310`, and
the approved PR merged at `0187a877` after publication. The release issue preserves
those identities and the catalog results. [2.63 release record](https://github.com/brianmiller/phvalheim-server/issues/163)
and [release-order follow-up](https://github.com/brianmiller/phvalheim-server/issues/164).

## Prepare the release PR

1. Confirm the target version with Brian. Update the Dockerfile, the matching entry in
   `container/nginx/www/includes/whatsnew.php`, the changelog and release notes. Describe
   what operators will see in the finished revision. For stable, check that the rendered
   card and operator guidance describe the stable version and its upgrade steps.
   In 2.42 a missing entry left the upgrade modal empty. In 2.47 the draft changelog described internals that had already
   been replaced.
2. Review the README release callout, the landing page and release link
   (`website/docs/index.md`), and the example tag and version-specific operator note in
   `website/docs/host/updating.md`. In 2.61 the README and landing page still announced
   2.59. Check the portal, admin guidance and client-download fallbacks for affected
   instructions. Record reviewed paths, any updates and their reasons in the PR.
   [Documentation and status review](../CONTRIBUTING.md#always-review-dynamic-pages-and-status-content).
3. Add markers for this release to `dev_tools/buildRcDetached.sh`. Three 2.47 candidates
   passed only older releases' checks. Pair a positive control with a check that the old
   behavior is gone. Match executable code and specific modes so comments or unrelated
   callers cannot satisfy a marker. Keep older releases' assertions meaningful.
   Dry-run the probes against the source and check their installed paths. For example,
   `container/cron.d/` becomes `/etc/cron.d/` in the image. The verifier mounts a file
   written with a quoted heredoc. Reserve the standalone `PHVVERIFYEOF` line for its
   closing delimiter so the full payload reaches the container.
4. Run `bash dev_tools/run-oracles.sh --standalone` and the change-specific tests.
   Confirm a regression test fails with the bug present. Compare any unexpected failure
   with a clean baseline. Run `python3 dev_tools/check-client-delivery.py` with PHP,
   Python and authenticated GitHub CLI. It checks the five Windows/Linux package links
   against the published assets and checksums. Record macOS installer or gameplay tests
   separately when applicable.
5. Link the release issue and complete the catalog plan below for every stable version
   and same-version stable recut. Include the exact PR head SHA and requested image
   channels when seeking Brian's approval.

## Production release catalog checklist

Put **one four-column table in the body of the release GitHub issue**, using the row
names and headings below. The example uses 2.63 as a placeholder. Substitute the actual
target version, owners and evidence. Before building, the final registry manifest
digest is unknown. A concrete plan and an owner for each catalog are sufficient at
this stage. [Receipt format in issue #163](https://github.com/brianmiller/phvalheim-server/issues/163)
and [catalog inventory in issue #155](https://github.com/brianmiller/phvalheim-server/issues/155).

| Catalog | Target / final manifest | Owner | Evidence and remaining action |
| --- | --- | --- | --- |
| Portainer | 2.63 / Pending final digest | @brianmiller | Verify the served stack uses literal `:latest`, read back its registry digest and check the version-neutral upstream feed entry. |
| TrueNAS | 2.63 / Pending final digest | @brianmiller | Check the Renovate update against the published manifest and track catalog availability. |
| Unraid Community Apps | 2.63 / Pending final digest | @brianmiller | Inspect the XML repository, ports and mounts, then verify which image its rolling reference selects. |
| Helm / Kubernetes | 2.63 / Pending final digest | @brianmiller | After publication, review the Helm pin PR, lint and render the default image, and record the merged chart revision and digest. |

Use the same four receipts throughout the release. Plan source changes that can be
reviewed before the build and identify the pins and documentation that need the final
digest. Record a reason and supporting evidence for any catalog that needs no edit.

- **Portainer.** Check the [Compose stack](../portainer/docker-compose.yml), [v3 feed](../portainer/templates.json)
  and [install guide](../website/docs/start/portainer.md). The served stack must use the
  literal rolling stable image `theoriginalbrian/phvalheim-server:latest`. After publication,
  read back both `:latest` and the numeric tag and record their shared manifest digest in
  the receipt. Operators pull and redeploy when ready. Keep the upstream entry version-neutral
  and pointing to the maintained stack. Its feed `version` identifies the schema. A release
  or recut requires no Portainer pin edit. Track upstream acceptance in the receipt. [Portainer templates PR #292](https://github.com/portainer/templates/pull/292).
- **TrueNAS.** Check the actual Renovate PR and selected digest, including same-version
  recuts. Match `app_version` to the stable version and increment the catalog version
  when the image or wrapper changes. Follow the two-day discovery window and urgent
  update procedure. [TrueNAS updates](truenas/updates.md).
- **Unraid.** Inspect the template's `Repository`, ports, mounts and settings. For
  implicit `latest`, verify which digest a pull selects. Record any native store or
  upgrade checks still outstanding. [Template XML](https://github.com/brianmiller/docker-templates/blob/master/phvalheim-server/phvalheim-server.xml)
  and [Unraid guide](../website/docs/start/other-platforms.md#unraid).
- **Helm.** Plan a reviewed chart update after publication. With the default empty
  `image.tag`, the Deployment renders the chart's numeric `appVersion` and manifest
  digest together. Operators choose when to upgrade and can override the image tag.
  [Chart metadata](../helm/phvalheim/Chart.yaml), [defaults](../helm/phvalheim/values.yaml)
  and [Kubernetes guide](../website/docs/start/other-platforms.md#kubernetes--k3s).

## Merge and check the stable source

Brian must explicitly approve the precise PR revision before it enters
`brianmiller/phvalheim-server` on `master`. A change to the reviewed revision requires
renewed approval. Record the approval and the SHA produced by the merge in the release
issue. Brian may authorize the merge and publication to named channels together. An
existing authorization covering the exact revision and those channels is sufficient.
[Merge approval procedure](../CONTRIBUTING.md#brian-must-approve-every-merge).

Use a fresh, clean release checkout of the **recorded merged SHA** from the canonical
repository. Run release commands from its root. The stable builder rejects a dirty
checkout, including untracked files and ignored files in Docker build inputs. It clones
canonical `master` into a private checkout, requires its tip to equal the local HEAD,
compares the running builder with that copy and builds from the canonical source.
If `master` has advanced, stop and reconcile the intended release revision with Brian.
Send any source fix through review and merge, then repeat the checks on the new SHA.

Run the stable content and catalog checks before building. Set `PHV_RELEASE_ISSUE=<number>`
to the number of this release's issue in `brianmiller/phvalheim-server`. Set `version`
to the approved numeric version in the merged Dockerfile. The issue checker reads the
current issue body via GitHub CLI.

```bash
bash dev_tools/check-whatsnew.sh --stable &&
bash dev_tools/check-release-refs.sh &&
python3 dev_tools/check-release-catalog.py "${version:?}" "${PHV_RELEASE_ISSUE:?}"
```

## Build, verify and publish the authorized channels

Use `dev_tools/buildRcDetached.sh` from the release checkout. Keep it detached from
an interactive session because losing a session cancelled a 2.39 build. Select the
channels explicitly. `:dev` is the development channel. `:rc` is live for operators.
In 2.56 a work-in-progress build reached operators because RC was the default. Move
to RC only after Brian has watched the development image run and authorized RC.
For a dev-only or RC-only run, set `TAG=dev` or `TAG=rc` respectively and set
`EXTRA_TAGS=''`. For stable publication, use the example that matches Brian's
authorization. Set `version` and `PHV_RELEASE_ISSUE` as above.

When Brian authorizes only the numeric stable tag and `latest`, use the stable-only
form. This leaves `:rc` at its current digest.

```bash
PHV_BUILD_REPO="$PWD" PHV_RELEASE_ISSUE="${PHV_RELEASE_ISSUE:?}" \
  TAG=latest EXTRA_TAGS="${version:?}" \
  setsid --wait nohup dev_tools/buildRcDetached.sh >/dev/null 2>&1 &
build_pid=$!
```

When Brian also authorizes moving `:rc`, use the explicit RC form. Append
`dev` to `EXTRA_TAGS` only if Brian authorizes that channel too.

```bash
PHV_BUILD_REPO="$PWD" PHV_RELEASE_ISSUE="${PHV_RELEASE_ISSUE:?}" \
  TAG=rc EXTRA_TAGS="${version:?} latest" \
  setsid --wait nohup dev_tools/buildRcDetached.sh >/dev/null 2>&1 &
build_pid=$!
```

Follow the run's log (default `/tmp/phvalheim-rc-build.log`). To isolate the run
paths, export `TMPDIR` pointing to a dedicated writable directory before launch
and read `$TMPDIR/phvalheim-rc-build.log`. From the launching shell, run
`wait "$build_pid"` to collect the builder’s exit status.

1. Build one candidate from the selected checkout. Run the APT mitigation check,
   Docker Scout assessment and full in-image markers against the exact candidate
   before moving **any operator tag**, including RC. Check the expected version,
   marker results and `IMAGE VERIFY OK` for this run. A build exit or a successful
   check on an earlier RC gives no evidence for these bytes.
2. After verification succeeds, the builder pushes the unique candidate tag. It hashes
   the registry manifest and reads it back at that digest. The retrieved bytes must
   hash to the same digest, and the manifest's `config.digest` must equal the local
   image ID that passed verification. Record both values.
3. In both stable modes, immediately before the first live tag write, the builder
   rereads the release issue with `check-release-catalog.py` using
   `--digest "$digest"`, where `digest` is the verified candidate manifest digest.
   Pending receipts remain valid. Every existing pin must match that exact digest.
   On a mismatch, stop and correct the receipt before retrying publication.
4. The builder publishes each authorized tag from the immutable candidate manifest
   and immediately reads the tag back from the registry. The registry cannot update multiple
   live tags atomically. If a write or read-back fails, inspect every requested tag and report
   which ones moved to Brian before recovery. The historical bare-retag helper
   `dev_tools/promoteRCtoLatest.sh` is disabled.
5. Record success only when the builder returns `exit=0`, the log shows
   completed verifier output ending in `IMAGE VERIFY OK`, and the registry confirms
   the candidate digest for every requested tag. For independent
   inspection of the numeric and rolling stable tags, run both commands and compare
   each top-level `Digest` with the verified candidate manifest digest.

   ```bash
   docker buildx imagetools inspect "theoriginalbrian/phvalheim-server:${version:?}"
   docker buildx imagetools inspect theoriginalbrian/phvalheim-server:latest
   ```

## Git tag, release notes and catalog follow-up

After successful registry read-back, create the authorized annotated Git tag at the
**same merged source SHA** used to build. For a new release tag, set `merged_sha` to
the recorded full SHA and confirm that `origin` points to the canonical repository.

```bash
git tag -a "v${version:?}" "${merged_sha:?}" -m "PhValheim Server v${version}" &&
test "$(git rev-parse "v${version}^{commit}")" = "$merged_sha" &&
git push origin "refs/tags/v${version}"
```

For a same-version recut with an existing Git tag, record its target and the recut's
merged SHA and digest in the issue. Resolve any tag conflict with Brian. For an
authorized GitHub release, use `gh release create` with `--verify-tag` and
`--notes-file` so the release uses the existing tag and reviewed notes. Use the title
`vX.YZ — <plain-language summary>`. For prereleases, pass `--prerelease` and lead
with any risky paths still untested. Record deployment only with evidence from the target
environment.

After publication, replace each pending manifest in the release issue with the
registry digest. Link any resulting catalog PRs to the issue. Keep the merged
image source SHA and each later catalog revision in the receipt.

The [Helm pin workflow](../.github/workflows/update-helm-pin.yml) opens a pull
request for review when the stable image pin changes. The repository must allow
GitHub Actions to create pull requests. [Issue #166](https://github.com/brianmiller/phvalheim-server/issues/166).

1. A GitHub `release` event of type `published`, `released`, or `edited` triggers the workflow.
   The `released` event includes promotion of an existing prerelease to stable.
   For a retry or same-version recut, manually run `workflow_dispatch` from `master`. In either case,
   only the current latest published stable GitHub release qualifies. Confirm its
   numeric Docker tag and `:latest` both resolve to the verified release manifest
   digest before proposing a pin. If they disagree, resolve the discrepancy first.
2. The workflow invokes `python3 dev_tools/update-helm-pin.py VERSION DIGEST` with
   the numeric tag and full `sha256:` manifest digest. In `helm/phvalheim/Chart.yaml`
   the helper sets `appVersion` and the `phvalheim.org/image-digest` annotation and
   increments the chart patch version when the pin changes. A same-version recut
   keeps `appVersion` and updates the digest and chart patch. Retrying the same
   version and digest leaves the chart revision unchanged.
3. Review the generated PR. Run `helm lint helm/phvalheim` and
   `helm template phvalheim helm/phvalheim` from its revision and verify the
   Deployment image is `theoriginalbrian/phvalheim-server:VERSION@DIGEST` with
   `IfNotPresent`. Before merge, confirm the release is still current and read back
   both registry tags again. Obtain Brian's approval for that PR revision. After
   merge, render the merged chart and record the PR, chart version, source SHA and
   rendered image in the Helm receipt.

Validate the final references at their point of use. Check the served Compose/feed,
XML or rendered chart as applicable. For changed pins or wrappers, test isolated
installation and upgrade with the selected image, checking data and backup mounts,
worlds, database, ports and admin privacy. Record source revisions, commands, results,
and unverified platform checks in the corresponding receipt.

Report image publication and read-back, owned pin/docs PR and merge status, and
upstream submission, acceptance and availability separately. Link each pending
upstream item with an owner and next action. Upstream review can continue after
authorized publication. A published image or accepted catalog submission alone
does not establish an operator deployment.

## Lessons from release validation

**After `docker cp` into a container, `chown phvalheim:phvalheim`** — not root. The tools run
as the `phvalheim` user and root-owned files with no world-read bit give "Permission denied"
that looks like a product bug. Restart `php-fpm8` (not `php-fpm`) after copying any `.php`,
or OPcache serves the old compile.

**Test as the user the code runs as.** steamcmd failing for lack of a writable `HOME` passed
every test and every manual run because they were done as root.

**Absence of data is not a passing result.** A `0`/false default silently doubles as a real
answer. Anything that can fail to run needs three states, and the unknown one belongs in the
schema, not reconstructed in the UI. This shipped three separate times in one release.

**Migrations are object-by-object idempotent** (`addColumn`), because the RC ships first and
later revisions re-run the same file. Backfill nothing you cannot actually know — a guessed
value wearing the costume of a fact is worse than NULL.

**Never write a literal NUL byte into source.** grep then treats the whole file as binary and
silently reports nothing, so searches for code you just wrote come back empty.

## Secrets and safety

**This repository is public.** Everything below is enforced by `.gitignore`, but `.gitignore`
only helps for paths it already knows about.

- **Never commit `.claude/settings.local.json`.** It records approved shell commands verbatim,
  which routinely includes hostnames, usernames and plaintext passwords. It is gitignored, and
  the ignore rule lives in the repo rather than a global `~/.config/git/ignore` on purpose —
  a global rule does not travel with a clone, so it would protect you and nobody else.
- **API keys live in `secrets.cfg`, outside the repo**, sourced by `dev_tools/deployRc.sh`.
  Never inline a key into a script, a test, or a command you paste into an issue.
- **Scrub internal IPs, hostnames, container names and usernames** from code, comments, commit
  messages, test fixtures and release notes. Grep your own diff before committing:

  ```bash
  git diff --cached | grep -E '^\+' | grep -niE \
    'password|secret|api[_-]?key|token|bearer|([0-9]{1,3}\.){3}[0-9]{1,3}'
  ```

- **Logs and database dumps are not safe to paste.** World logs carry player SteamIDs.
- **A force-push does not unpublish anything.** Once a secret is pushed, treat it as disclosed
  and rotate it — old commits stay retrievable by SHA until GitHub garbage-collects them, and
  forks and caches may already have it.
