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

Starting with chart `0.1.1`, leave `image.tag` empty (the default) to use the stable
server image pinned by that chart revision. The chart takes the version from
`appVersion` and the SHA-256 digest from the `phvalheim.org/image-digest` annotation
in `helm/phvalheim/Chart.yaml`. The default pull policy is `IfNotPresent`, so a node
can reuse its cached copy of that exact image.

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

### Upgrade an existing Helm release

Check out the chart revision you want to deploy, schedule downtime and take a
consistent full-data backup. Keep the release's existing data and backup PVCs.
Run the following from the repository root, using your existing release name
(`phvalheim` below) and namespace for both Helm and kubectl.

An older release may have saved `image.tag=latest`, and `--reuse-values` alone can
carry the old tag forward. Clear it explicitly to adopt the chart's pin while
preserving your ingress hosts, storage settings and other release values.

```bash
helm upgrade phvalheim ./helm/phvalheim/ --reuse-values --set-string image.tag=
```

If you also maintain a values file, set `tag: ""` under the `image` mapping
there so future upgrades keep using the chart pin.

To choose your own image, replace the empty override in the same command with
`--set-string image.tag=2.63` for a tag, or
`--set-string "image.tag=${TAG}@${DIGEST}"` for a pin. Set `TAG` to the published
tag and `DIGEST` to its full `sha256:...` digest. Either override replaces the
chart's version and digest.

After upgrading, wait for the rollout and inspect the requested image and the
image ID reported by the running container.

```bash
kubectl rollout status deployment/phvalheim --timeout=5m
kubectl get pods -l app.kubernetes.io/instance=phvalheim \
  -o 'custom-columns=POD:.metadata.name,REQUESTED:.spec.containers[*].image,RUNNING-ID:.status.containerStatuses[*].imageID'
```

Use your Deployment's name if you customized it. Check the server version, worlds,
settings and backups in the admin UI before players reconnect.
