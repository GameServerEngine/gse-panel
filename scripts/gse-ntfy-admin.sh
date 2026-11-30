#!/usr/bin/env bash
# gse-ntfy-admin: the small helper the panel runs (through sudo) on the ntfy host.
# scripts/install-ntfy.sh installs it as /usr/local/sbin/gse-ntfy-admin.
#
#   gse-ntfy-admin make-reader USER TOPIC   create USER (or re-create it, which kills the old token) with
#                                           READ-ONLY access to TOPIC; prints token=... and password=...
#   gse-ntfy-admin remove USER              delete USER and its token
#
# Why a helper and not ntfy's HTTP API: the open-source ntfy server has no HTTP call that creates users or
# access rules, only the "ntfy user", "ntfy access" and "ntfy token" commands. This helper wraps them and
# accepts only names that start with "gse-", so the panel can never touch the publish or API accounts.
set -Eeuo pipefail

NTFY_SYSTEM_USER="ntfy"

die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

# Runs the ntfy command as the user that owns the ntfy database.
ntfy_cmd() { runuser -u "$NTFY_SYSTEM_USER" -- ntfy "$@"; }

check_user_name() { [[ "$1" =~ ^gse-[a-z0-9-]{1,40}$ ]] || die "Bad user name: $1"; }
# No wildcard here: a reader may only get one exact topic.
check_topic_name() { [[ "$1" =~ ^gse-[A-Za-z0-9-]{1,80}$ ]] || die "Bad topic name: $1"; }

user_exists() { ntfy_cmd user list 2>/dev/null | grep -q "^user $1 "; }

remove_user() {
  if user_exists "$1"; then
    ntfy_cmd user del "$1"
  fi
}

make_reader() {
  local user="$1" topic="$2" password token_line token
  check_user_name "$user"
  check_topic_name "$topic"
  remove_user "$user"
  password="$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)"
  NTFY_PASSWORD="$password" ntfy_cmd user add --role=user "$user" >/dev/null
  ntfy_cmd access "$user" "$topic" read-only >/dev/null
  token_line="$(ntfy_cmd token add --label="$user" "$user")"
  token="$(printf '%s\n' "$token_line" | grep -o 'tk_[A-Za-z0-9]*' | head -n 1)"
  [[ -n "$token" ]] || die "ntfy did not return a token."
  printf 'token=%s\n' "$token"
  printf 'password=%s\n' "$password"
}

case "${1:-}" in
  make-reader) [[ $# -eq 3 ]] || die "Usage: make-reader USER TOPIC"; make_reader "$2" "$3" ;;
  remove) [[ $# -eq 2 ]] || die "Usage: remove USER"; check_user_name "$2"; remove_user "$2" ;;
  *) die "Usage: gse-ntfy-admin make-reader USER TOPIC | remove USER" ;;
esac
