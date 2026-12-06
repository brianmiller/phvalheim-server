# Unraid and Kubernetes

Prefer an app template or Helm chart? These are alternatives to the [Docker Compose guide](install.md).

For Portainer on Linux x86-64 Docker Standalone, see the dedicated
[Portainer stack guide](portainer.md) for deployment and private admin access.

## Unraid

<img src="https://raw.githubusercontent.com/brianmiller/phvalheim-server/master/container/nginx/www/images/phvalheim_unraid_icon.svg" alt="PhValheim Unraid Icon" width="48" style="vertical-align:middle;"> Search for **PhValheim** in the Community Apps store.

> [!IMPORTANT]
> **Pin the `appdata` share to your pool, or Mover can empty PhValheim out from under it.**
>
> `/mnt/user/appdata/...` is the *user share* — a view that aggregates your pool **and** the
> array. `/mnt/cache/...` or `/mnt/<pool>/...` is the pool device itself. If the `appdata`
> share is allowed to move off the pool, Unraid's **Mover** relocates it to the array on its
> schedule. A container bind-mounted to the pool path is then pointing at an empty directory.
>
> Because `/opt/stateful` holds PhValheim's **database** as well as its worlds, the symptom is
> alarming and misleading: the admin dashboard comes up with **no worlds at all**, exactly as
> though it were a fresh install. Nothing has been deleted — the files are still on the array,
> visible under `/mnt/user/appdata/...`.
>
> Set **Shares → appdata → Primary storage: your pool, Secondary storage: None** (on older
> Unraid, *Use cache: Only*). This is Unraid's own recommendation for all `appdata`; databases
> do not survive being relocated mid-write. To check whether anything is currently stranded on
> the array, list `/mnt/user0/appdata/phvalheim-server/` — `/mnt/user0` is the array-only view,
> so anything it shows is **not** on your pool.

See Unraid's [cache pool guidance](https://docs.unraid.net/unraid-os/using-unraid-to/manage-storage/cache-pools/)
for keeping a share exclusively on a pool.

## Kubernetes / K3s

Clone the server repository first. Its Helm chart is in `helm/phvalheim/`.

```bash
git clone https://github.com/brianmiller/phvalheim-server.git
cd phvalheim-server
```

```bash
# Minimal install
helm install phvalheim ./helm/phvalheim/

# With Ingress for the public UI
helm install phvalheim ./helm/phvalheim/ \
  --set ingress.public.enabled=true \
  --set ingress.public.hosts[0].host=phvalheim.example.com \
  --set ingress.public.hosts[0].paths[0].path=/ \
  --set ingress.public.hosts[0].paths[0].pathType=Prefix

# With an existing PVC
helm install phvalheim ./helm/phvalheim/ \
  --set persistence.data.existingClaim=my-phvalheim-pvc
```

**How it works:**

- The pod runs with `hostNetwork: true` by default so Valheim's UDP game ports (25000-26000) bind directly to the node — no NodePort or LoadBalancer gymnastics required.
- Two ClusterIP Services are created: one for the **public UI** (8080) and one for the **admin UI** (8081). Each has an optional Ingress resource (disabled by default).
- With the default host networking, both web ports also listen directly on the node. Keep
  port **8081** private using the node's firewall or trusted network; a ClusterIP Service
  does not isolate a host-networked listener.
- A 20Gi PersistentVolumeClaim is created for `/opt/stateful`. An optional separate PVC for backups can be enabled with `persistence.backups.enabled=true`.
- Without Ingress enabled, access the admin UI via port-forward to run the Setup Wizard:

  ```bash
  kubectl port-forward svc/phvalheim-admin 8081:8081
  # Then open http://localhost:8081
  ```

See [Helm values](https://github.com/brianmiller/phvalheim-server/blob/master/helm/phvalheim/values.yaml) for the full set of configurable values.

### Upgrading to 2.63

Chart `0.1.0` retains `appVersion: latest`, `image.tag: latest` and
`image.pullPolicy: IfNotPresent` for compatibility. Moving `latest` does not roll
running pods, and `IfNotPresent` can reuse a node's cached image when a pod starts.

After the stable `2.63` image has been published and verified, schedule downtime
with players and take a consistent full-data backup. Retain the existing data PVC
for `/opt/stateful` and any separate backups PVC for `/opt/stateful/backups`, along
with compatible backups for recovery. Do not uninstall the release or replace its
claims as part of the upgrade.

From the server checkout, use the existing release name (shown here as `phvalheim`)
and its existing namespace. Add `--namespace <existing-namespace>` if that namespace
is not your current Helm namespace:

```bash
helm upgrade phvalheim ./helm/phvalheim/ --reuse-values --set image.tag=2.63 --set image.pullPolicy=Always
```

`--reuse-values` retains the release's operator settings, including
`persistence.data.existingClaim`, `persistence.backups.enabled` and
`persistence.backups.existingClaim`. Changing the image tag updates the pod template;
`Always` makes newly started pods resolve the image through the registry. Check the
rollout, running image digest, admin release, worlds, settings and backups afterward.

[Issue #163](https://github.com/brianmiller/phvalheim-server/issues/163) tracks the
2.63 publication and catalog follow-up, owned by Brian Miller (@brianmiller).
Native Kubernetes image pulling, rollout and upgrade/persistence validation have
not been run for this documentation change.
