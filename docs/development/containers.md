# Container environments

`compose.yaml` is the production service layout. `compose.dev.yaml` changes the application environment for local development. Both use the same locked application dependencies, PHP 8.5.12 FPM image, MariaDB 11.4 LTS image, and nginx reverse proxy. Image references include immutable digests.

Set a unique `COMPOSE_PROJECT_NAME`, an instance `APP_KEY`, a public `APP_URL`, and container-local database credentials through your instance environment. No shared passwords are supplied. The database and application storage are persistent volumes owned by that project. Application processes run as UID 65534; nginx runs as UID 101. MariaDB's entrypoint initializes its own volume and then runs its database process as its container-local user.

The network is internal. No service publishes host ports. An authorized deployment may add its own HTTP ingress override; ordinary development and CI do not expose one. Containers never mount Docker's socket, use host networking, run privileged, or access hardware. The project-owned proxy image includes nginx configuration, so startup does not require the Docker daemon to share the checkout filesystem.

PHP-FPM listens only on `/run/testbench-fpm/php-fpm.sock`, with mode `0660` and UID/GID `65534`. The `fpm-socket` volume is mounted only by web and proxy. Proxy mounts it read-only and receives supplementary group `65534`; worker, scheduler, database, miner agent and disabled firmware worker do not receive the volume. Both runtime images initialize its directory with owner `65534:65534` and mode `0770`, so either service may initialize a fresh named volume. There is no FastCGI TCP listener for another container to bypass nginx request construction. Application storage remains a separate volume.

```sh
APP_REVISION="$(git rev-parse HEAD)" docker compose --env-file /path/to/instance.env -f compose.yaml --profile coordination build
docker compose --env-file /path/to/instance.env -f compose.yaml up -d --wait database web proxy
docker compose --env-file /path/to/instance.env -f compose.yaml exec web php artisan migrate --force
docker compose --env-file /path/to/instance.env -f compose.yaml --profile coordination up -d worker scheduler
docker compose --env-file /path/to/instance.env -f compose.yaml --profile coordination stop
docker compose --env-file /path/to/instance.env -f compose.yaml --profile coordination up -d --wait
```

The coordination profile stays active for lifecycle operations: use `COMPOSE_PROFILES=coordination docker compose --env-file /path/to/instance.env -f compose.yaml stop` and the same setting on the restart command. Production web, proxy, and database services restart after a daemon or host restart.

For development, add `-f compose.dev.yaml`. The test image includes development tools. The application, replay agent and test images pin the same PHP FPM base. The application's build stage and the test image copy Composer from its pinned image, so Composer's embedded PHP does not select their PHP runtime. The test image also retains Composer's UTC timezone and `memory_limit=-1` setting for CLI tools. Source edits require an image rebuild. Dependency layers are cached independently of application code.

The application build argument `APP_REVISION` supplies the source commit shown in
the page footer. Build from a clean checkout to identify that exact commit. Direct
Docker builds accept `--build-arg APP_REVISION="$(git rev-parse HEAD)"`. Without the
argument, the footer identifies a development build. The runtime does not need Git
or a checkout, and restarting an image keeps its baked revision.

The application Dockerfile separates its build and runtime stages. Only compiled PDO MySQL/PCNTL extensions, their configuration and production Composer dependencies pass from the build stage into runtime. Runtime source copies are limited to the application, bootstrap, configuration, migrations, routes, resources, public assets, Artisan, Composer metadata and the approved synthetic healthy-miner fixture used by replay discovery/telemetry. Project tests, CI scripts, documentation, Composer, standalone unzip and installed compiler tools do not enter the final payload. The pinned PHP base retains its BusyBox utilities, including unzip. Upstream base-image contents still require complete OS/SBOM and release review; this source allowlist does not prove reproducibility or complete sanitization. Compiler package versions and build-input retention remain #49 requirements.

The `coordination` profile defines the bounded queue worker and scheduler commands. Enable it after running the database coordination migrations, with `docker compose --env-file /path/to/instance.env -f compose.yaml --profile coordination up -d worker scheduler`. The `replay-agent` profile starts the [authenticated read-only miner-agent](miner-agent.md) against the approved synthetic corpus. The `disabled-adapters` profile still names the firmware-worker boundary, which reuses the built web image and exits with code 78 if started. It receives no application environment or storage/socket volumes. Neither service includes vendor tools or live miner access.

The scheduler uses Docker's minimal init process and an explicit `SIGTERM` stop
signal. This forwards shutdown to Artisan and reaps child processes instead of
leaving PHP as PID 1 with the FPM image's `SIGQUIT` default. The persistence probe
requires a running scheduler before shutdown and accepts exit 0 or 143 after its
existing two-second stop grace. A forced kill fails the probe. Cleanup must still
remove and verify all owned resources within its existing deadline.

## DHCP discovery default

On an appliance using systemd-networkd, include `-f compose.dhcp.yaml` after `-f compose.yaml` in the deployment commands above. This optional override mounts only `/run/systemd/netif/leases` into web, read-only. It does not give containers host networking or start discovery. The host directory must already exist and its lease files must be readable by application UID 65534. The mount refuses to create a missing host directory. Keep the override on subsequent Compose commands for that deployment.

Other deployment layouts can mount the same lease directory at a different container path and set web's `DISCOVERY_DHCP_LEASE_DIRECTORY` environment variable to that path. The base Compose bundle does not forward this variable. Ordinary development and CI do not mount host leases. Browser tests use a labeled synthetic networkd lease inside the test image. Without supported lease data, operators enter the discovery range manually. See [discovery](discovery.md) for supported ranges and fallback behavior.

## PHP security updates

PHP 8.5.12 is the minimum patched baseline for [CVE-2026-109618 and CVE-2026-109619](https://www.php.net/archive/2026.php#2026-10-21-5). A dependency update alone does not replace the PHP engine. Rebuild application, agent, and test images after updating their base-image pins.

The project owner confirmed that there are no deployments for issue #135. Replacing deployed containers and collecting running-image evidence are therefore not applicable to that issue.

## Disposable lifecycle verification

```sh
./scripts/testing/containers.sh
./scripts/testing/containers.sh --fail-after-start
```

The first command runs only `tests/Unit/TestDatabaseGuardTest.php` without MariaDB. That focused guard must pass before the production project's database starts; it does not run the full unit suite. Full unit and feature coverage runs in the application task against disposable MariaDB. The container command builds FPM, migrates a fresh disposable MariaDB volume, verifies HTTP health through nginx, writes a container-local probe, shuts down, restarts, and verifies persistence. It then deletes that project's containers, networks, volumes, and local image tags. The second command deliberately fails after startup and must return exit 1 with the same cleanup.

The `runtime`, `proxy-recovery`, and `backup-restore` modes use `compose.runtime-test.yaml`
to replace only their disposable MariaDB data mount with tmpfs. This reduces startup
and migration I/O within the existing CI budget while retaining the production images,
migrations, queue-timeout, proxy, scheduler, and isolated restore checks. The `all`,
`persistence`, and `--fail-after-start` modes retain volume-backed storage. Persistence
must pass using that storage; tmpfs mode success does not establish disk durability.

The lifecycle probe verifies the socket's type, owner, group and permissions. A disposable application peer must resolve the owned web service while failing to connect to FastCGI TCP port 9000 and must not see the socket. The `proxy-recovery` mode recreates web while retaining proxy, verifies HTTP recovery over the replacement socket and repeats the peer-isolation check. It no longer depends on a changed container IP or DNS-cache expiry. The socket volume is disposable in these tests and must be removed with the rest of the owned project. No probe contacts a miner or other external address.

Lifecycle and agent probes are streamed over standard input to `php /dev/stdin` in the owned container at `/workspace`. They are not copied into production images and need no host bind mount. Database probes still require `APP_ENV=testing` and the existing disposable-database guard. The runtime shard checks the actual filesystem for forbidden project development files, Composer, compiler tools and standalone unzip. BusyBox utilities from the pinned PHP base remain available. It verifies PDO MySQL/PCNTL availability and runs all six replay-agent reads without a network transport.

These scripts never accept an existing database address or project name. Cancellation and cleanup retain project labels. An uncatchable kill still requires targeted removal of that abandoned project.

Podman with a Compose-compatible provider may use the same service layout. Podman lifecycle parity is not claimed until tested with a supported provider. Verification requires Compose `--wait`, project-label resource queries, and `docker image rm --no-prune`. Cleanup removes the disposable project's image tags and retains shared build parents.

Application services in each disposable project share its built image. Composer generates the vendor class map before application files are copied. PSR-4 fallback loads application and test classes, so source changes reuse the locked dependency layer. Each project still creates fresh containers, networks, volumes, and database credentials.

Long-lived web, proxy, and database services use `restart: unless-stopped` so the container runtime can recover them after a daemon or host restart. The runtime builds the package-discovery manifest after copying application source.
