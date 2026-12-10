#!/usr/bin/env bash
# Shared helpers for the freshrss-buildpack entrypoints, following the
# conventions of the official Scalingo/php-buildpack (bin/common.sh).

status() {
  echo "-----> $*"
}

warn() {
  echo " !     $*" >&2
}

error() {
  echo " !     $*" >&2
  exit 1
}

indent() {
  c='s/^/       /'
  case $(uname) in
    Darwin) sed -l "$c" ;;
    *)      sed -u "$c" ;;
  esac
}

export_env_dir() {
  local env_dir="$1"
  local blacklist_regex=${2:-'^(PATH|GIT_DIR|CPATH|CPPATH|LD_PRELOAD|LIBRARY_PATH|LD_LIBRARY_PATH)$'}
  if [ -d "$env_dir" ]; then
    for e in "$env_dir"/*; do
      [ -f "$e" ] || continue
      e=$(basename "$e")
      echo "$e" | grep -qvE "$blacklist_regex" && export "$e=$(cat "$env_dir/$e")"
      :
    done
  fi
}
