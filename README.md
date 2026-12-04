# freshrss-buildpack

A [Scalingo](https://scalingo.com) buildpack that deploys [FreshRSS](https://freshrss.org), the self-hosted RSS feed aggregator.

The buildpack downloads a FreshRSS release into the build directory and ships boot-time scripts that rebuild FreshRSS's configuration from environment variables at every boot. It is designed for the [multi-buildpacks](https://doc.scalingo.com/platform/deployment/buildpacks/multi) feature together with the official [Scalingo php-buildpack](https://github.com/Scalingo/php-buildpack), which provides the PHP runtime and serves the application with nginx.

## Repository layout

```
bin/detect               # opts in via a freshrss.buildpack marker file
bin/compile              # download + extract FreshRSS, install boot support
bin/release              # minimal metadata (web process comes from php-buildpack)
bin/common.sh            # shared helpers (status/warn/error/export_env_dir), same conventions as Scalingo/php-buildpack
support/20-freshrss.sh   # .profile.d script: auto-install on boot
support/freshrss-setup.php # env-driven installer delegating to cli/do-install.php + cli/create-user.php
example/                 # thin application repository to deploy FreshRSS
test/smoke.sh            # local smoke test (shellcheck when available + detect/compile/release)
```

## How it works

**Build time** (`bin/compile`):

1. Resolves the release to install: `FRESHRSS_VERSION` (a release tag, or `latest`, the default, resolved against the GitHub API) or `FRESHRSS_ARCHIVE_URL`.
2. Downloads the release tarball, cached across deploys in the build cache.
3. Extracts it to `FreshRSS/` in the build directory (`FRESHRSS_TARGET_DIR`).
4. Copies optional third-party extensions from `freshrss-extensions/` into `FreshRSS/extensions/`.
5. Installs the boot-time auto-install scripts into `.profile.d/` and `bin/`.

**Boot time** (`.profile.d/20-freshrss.sh` then `bin/freshrss-setup.php`):

Scalingo containers have an ephemeral filesystem: `FreshRSS/data/config.php` is rebuilt from environment variables at every boot, delegating to FreshRSS's own `cli/do-install.php` and `cli/create-user.php`. This is idempotent: after the first boot the database already exists and only the local configuration is regenerated. All persistent state (users, feeds, articles) lives in the database add-on.

Auto-install is opt-in with `FRESHRSS_AUTOINSTALL=1`. Without it, complete FreshRSS's web installation wizard on first visit.

## Quick start

Create a thin application repository like [example/](example/):

```
.
├── .buildpacks          # this buildpack first, then the php-buildpack
├── Procfile             # optional feed-refresh worker
├── composer.json        # PHP runtime wiring for the php-buildpack
└── freshrss.buildpack   # marker file: opts in to this buildpack
```

`composer.json` sets `extra.paas.document-root` to `FreshRSS/p` (FreshRSS's recommended public document root) and requires the PHP extensions FreshRSS needs.

```bash
scalingo create freshrss
scalingo addons:create postgresql
scalingo env-set \
  FRESHRSS_AUTOINSTALL=1 \
  FRESHRSS_DEFAULT_USER=alice \
  FRESHRSS_DEFAULT_USER_PASSWORD='choose-a-good-password' \
  FRESHRSS_API_ENABLED=true
git push scalingo main
scalingo scale worker=1   # optional: periodic feed refresh
```

## Environment variables

| Variable | Default | Description |
| --- | --- | --- |
| `FRESHRSS_VERSION` | `latest` | FreshRSS release tag to deploy, or `latest` to resolve the newest release at build time |
| `FRESHRSS_ARCHIVE_URL` | *(unset)* | Full URL of a FreshRSS source archive; overrides `FRESHRSS_VERSION` |
| `FRESHRSS_TARGET_DIR` | `FreshRSS` | Directory receiving FreshRSS in the build dir |
| `FRESHRSS_EXTENSIONS_DIR` | `freshrss-extensions` | App-repo directory copied into `FreshRSS/extensions/` |
| `FRESHRSS_AUTOINSTALL` | `0` | `1` enables the boot-time install |
| `FRESHRSS_DEFAULT_USER` | *(unset)* | Default FreshRSS username (required by auto-install) |
| `FRESHRSS_DEFAULT_USER_PASSWORD` | *(unset)* | Default user's password (applied at first boot only) |
| `FRESHRSS_DEFAULT_USER_API_PASSWORD` | *(unset)* | Default user's API (GReader) password |
| `FRESHRSS_DEFAULT_USER_EMAIL` | *(unset)* | Default user's email |
| `FRESHRSS_DEFAULT_USER_NO_DEFAULT_FEEDS` | *(unset)* | `true` to create the user without the default feeds |
| `FRESHRSS_AUTH_TYPE` | `form` | `form`, `http_auth` or `none` |
| `FRESHRSS_API_ENABLED` | *(unset)* | `true` to enable the Google Reader-compatible API |
| `FRESHRSS_BASE_URL` | *(unset)* | Public base URL, e.g. `https://freshrss.example.com` |
| `FRESHRSS_TITLE` | *(unset)* | Instance title |
| `FRESHRSS_LANGUAGE` | *(unset)* | Default language, e.g. `en` or `fr` |
| `FRESHRSS_ENV` | `production` | FreshRSS environment (`development`, `production`, `silent`) |
| `FRESHRSS_DB_URL` | *(unset)* | Database URL; falls back to `DATABASE_URL`, then `SCALINGO_POSTGRESQL_URL`, then `SCALINGO_MYSQL_URL` |
| `FRESHRSS_DB_PREFIX` | `freshrss_` | Database table prefix |
| `FRESHRSS_REFRESH_INTERVAL` | `600` | Seconds between feed refreshes in the example worker |

## Feed refresh

The [example Procfile](example/Procfile) declares the `web` process (the same `bin/run` the php-buildpack uses as its default) plus a worker that refreshes the feeds in a loop:

```
web: bin/run
worker: cd FreshRSS && while true; do php app/actualize_script.php; sleep "${FRESHRSS_REFRESH_INTERVAL:-600}"; done
```

Scale it with `scalingo scale worker=1`, or trigger refreshes with a scheduled one-off instead: `scalingo run php FreshRSS/app/actualize_script.php`.

## Administration one-offs

```bash
scalingo run php FreshRSS/cli/list-users.php
scalingo run php FreshRSS/cli/actualize-user.php --user alice
scalingo run php FreshRSS/cli/import-for-user.php --user alice --filename feeds.opml
scalingo run php FreshRSS/cli/db-optimize.php
```

See the upstream `cli/` documentation for the exact flags of each command.

## Third-party extensions

Commit extensions into `freshrss-extensions/` in the application repository: they are copied into `FreshRSS/extensions/` at build time. (FreshRSS re-downloads on every deploy, so extensions must live in your repo, not in the container.)

## Test the buildpack locally

```bash
docker run --pull always --rm -it \
  --volume "$(pwd)":/buildpack \
  --volume "$(pwd)/example":/build \
  scalingo/scalingo-26:latest bash

mkdir -p /tmp/cache /tmp/env
/buildpack/bin/detect /build
/buildpack/bin/compile /build /tmp/cache /tmp/env
```

Without Docker, a smoke test exercises detect/compile/release locally (it
downloads the pinned FreshRSS release):

```bash
./test/smoke.sh
```

## Caveats

- Requires a database add-on: nothing on the container filesystem survives redeploys.
- Designed for the nginx + PHP-FPM stack of `Scalingo/php-buildpack`. The public document root is `FreshRSS/p`; everything else stays out of it.
- The `bin/*` scripts are committed with the executable bit.
