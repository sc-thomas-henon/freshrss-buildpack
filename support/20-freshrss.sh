#!/usr/bin/env bash
# Sourced by the platform before each process type boots.
#
# The container filesystem is ephemeral: FreshRSS's data/config.php is
# regenerated from environment variables at every boot. Persistent state lives
# in the database add-on, so reinstalling on boot is idempotent.

FRESHRSS_TARGET_DIR="${FRESHRSS_TARGET_DIR:-FreshRSS}"

# The php-buildpack runtime is normally already on PATH via its own .profile.d
# script and release metadata; add the standard install locations defensively
# in case we run first.
if ! command -v php >/dev/null 2>&1; then
  if [ -x "${HOME}/vendor/php/bin/php" ]; then
    PATH="${HOME}/vendor/php/bin:${PATH}"
  elif [ -x "${HOME}/.heroku/php/bin/php" ]; then
    PATH="${HOME}/.heroku/php/bin:${PATH}"
  fi
  export PATH
fi

if [ "${FRESHRSS_AUTOINSTALL:-0}" = "1" ] && [ ! -f "${HOME}/${FRESHRSS_TARGET_DIR}/data/config.php" ]; then
  lock_dir="${TMPDIR:-/tmp}/freshrss-setup.lock"
  if mkdir "${lock_dir}" 2>/dev/null; then
    php "${HOME}/bin/freshrss-setup.php"
    status=$?
    rmdir "${lock_dir}" 2>/dev/null || true
    if [ "${status}" -ne 0 ]; then
      echo "FreshRSS buildpack: auto-install failed with exit code ${status}" >&2
      echo "FreshRSS buildpack: continuing anyway, complete the install from the web wizard" >&2
    fi
  fi
fi
