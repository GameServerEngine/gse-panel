#!/usr/bin/env bash
# Sets up ntfy for the GSE panel (design: docs/NTFY.md). Safe to run again.
#
# What it does:
#   - writes /etc/ntfy/server.yml: auth file, everything denied unless a user is allowed,
#     listening on 127.0.0.1 only (or the one address you give with --listen),
#     base-url = the public read address
#   - creates the publish user (WRITE-ONLY on the topics gse-*) and an admin user for ntfy's own API
#   - installs the helper /usr/local/sbin/gse-ntfy-admin (the panel makes read-only accounts with it)
#     and a sudo rule that lets only the web user run it
#   - writes an Apache vhost EXAMPLE for the public read address (it does not enable it)
#   - prints the publish token to paste into the panel
# Running it again makes a NEW publish token and a new admin password (old ones stop working).
# It needs the ntfy package already installed (https://docs.ntfy.sh/install/): it does not install software.
#
# Usage: sudo bash scripts/install-ntfy.sh [--public-url URL] [--listen HOST:PORT] [--web-user USER]
set -Eeuo pipefail

PUBLIC_URL="https://ntfy.gameserverengine.com"
LISTEN="127.0.0.1:2586"
WEB_USER="www-data"
CONFIG="/etc/ntfy/server.yml"
NTFY_SYSTEM_USER="ntfy"
HELPER_TARGET="/usr/local/sbin/gse-ntfy-admin"
SUDOERS_FILE="/etc/sudoers.d/gse-ntfy-admin"
VHOST_EXAMPLE="/etc/apache2/sites-available/ntfy-public.conf.example"
MARKER="# Managed by gse-panel scripts/install-ntfy.sh"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

log() { printf '%s\n' "$*"; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

while [[ $# -gt 0 ]]; do
  case "$1" in
    --public-url) PUBLIC_URL="${2:-}"; shift 2 ;;
    --listen) LISTEN="${2:-}"; shift 2 ;;
    --web-user) WEB_USER="${2:-}"; shift 2 ;;
    --help|-h) sed -n '2,17p' "$0"; exit 0 ;;
    *) die "Unknown argument: $1" ;;
  esac
done

[[ "$EUID" -eq 0 ]] || die "Run as root (sudo)."
command -v ntfy >/dev/null 2>&1 || die "The ntfy package is not installed. Install it first: https://docs.ntfy.sh/install/"
id "$NTFY_SYSTEM_USER" >/dev/null 2>&1 || die "The system user '$NTFY_SYSTEM_USER' does not exist (the ntfy package makes it)."
[[ "$PUBLIC_URL" =~ ^https?://[A-Za-z0-9.-]+(:[0-9]+)?$ ]] || die "--public-url must look like https://ntfy.example.com"
[[ "$LISTEN" =~ ^[0-9.]+:[0-9]+$ ]] || die "--listen must look like 127.0.0.1:2586"
PUBLIC_HOST="${PUBLIC_URL#*://}"
PUBLIC_HOST="${PUBLIC_HOST%%:*}"

ntfy_cmd() { runuser -u "$NTFY_SYSTEM_USER" -- ntfy "$@"; }
new_password() { head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24; }

write_server_config() {
  mkdir -p /etc/ntfy /var/lib/ntfy /var/cache/ntfy
  chown "$NTFY_SYSTEM_USER" /var/lib/ntfy /var/cache/ntfy
  # Keep a copy of a config somebody else wrote. Our own file is simply replaced.
  if [[ -f "$CONFIG" ]] && ! grep -qF "$MARKER" "$CONFIG"; then
    cp -a "$CONFIG" "$CONFIG.bak-$(date +%Y%m%d%H%M%S)"
    log "Saved your old config as $CONFIG.bak-*"
  fi
  cat > "$CONFIG" <<EOF
$MARKER
# ntfy has one HTTP listen address. It is local only: the panel (same machine) publishes to it,
# and Apache reads from it for the public address.
base-url: "$PUBLIC_URL"
listen-http: "$LISTEN"
behind-proxy: true
cache-file: "/var/cache/ntfy/cache.db"
auth-file: "/var/lib/ntfy/user.db"
# Nobody can read or write anything unless an account was given access.
auth-default-access: "deny-all"
EOF
  log "Wrote $CONFIG"
}

restart_ntfy() {
  systemctl restart ntfy
  local url="http://$LISTEN/v1/health"
  for _ in $(seq 1 15); do
    if curl -fsS --max-time 2 "$url" >/dev/null 2>&1; then
      log "ntfy answers at http://$LISTEN"
      return 0
    fi
    sleep 1
  done
  die "ntfy did not answer at $url within 15 seconds. Check: journalctl -u ntfy"
}

# Creates a user with a fresh password (an old one of the same name is removed first).
make_user() {
  local role="$1" name="$2" password="$3"
  if ntfy_cmd user list 2>/dev/null | grep -q "^user $name "; then
    ntfy_cmd user del "$name"
  fi
  NTFY_PASSWORD="$password" ntfy_cmd user add --role="$role" "$name" >/dev/null
}

make_publish_user() {
  make_user user gse-publisher "$(new_password)"
  ntfy_cmd access gse-publisher 'gse-*' write-only >/dev/null
  PUBLISH_TOKEN="$(ntfy_cmd token add --label=panel-publish gse-publisher | grep -o 'tk_[A-Za-z0-9]*' | head -n 1)"
  [[ -n "$PUBLISH_TOKEN" ]] || die "ntfy did not return a publish token."
}

make_api_admin() {
  API_ADMIN_PASSWORD="$(new_password)"
  make_user admin gse-api-admin "$API_ADMIN_PASSWORD"
}

install_helper() {
  [[ -f "$SCRIPT_DIR/gse-ntfy-admin.sh" ]] || die "gse-ntfy-admin.sh is missing next to this script."
  install -o root -g root -m 750 "$SCRIPT_DIR/gse-ntfy-admin.sh" "$HELPER_TARGET"
  local rule="$WEB_USER ALL=(root) NOPASSWD: $HELPER_TARGET"
  printf '%s\n' "$rule" > "$SUDOERS_FILE.new"
  chmod 440 "$SUDOERS_FILE.new"
  visudo -cf "$SUDOERS_FILE.new" >/dev/null || { rm -f "$SUDOERS_FILE.new"; die "The sudo rule did not pass visudo."; }
  mv "$SUDOERS_FILE.new" "$SUDOERS_FILE"
  log "Installed $HELPER_TARGET and the sudo rule for $WEB_USER"
}

write_vhost_example() {
  local template="$SCRIPT_DIR/../install/vhost-templates/ntfy-public.conf.tpl"
  if [[ ! -f "$template" || ! -d /etc/apache2/sites-available ]]; then
    log "Skipped the Apache example (no template or no /etc/apache2). See docs/NTFY.md."
    return 0
  fi
  sed -e "s|@@PUBLIC_HOST@@|$PUBLIC_HOST|g" -e "s|@@LISTEN@@|$LISTEN|g" "$template" > "$VHOST_EXAMPLE"
  log "Wrote the Apache example $VHOST_EXAMPLE (not enabled)"
}

write_server_config
restart_ntfy
make_publish_user
make_api_admin
install_helper
write_vhost_example

log ""
log "================ Paste into the panel (Notifications admin page) ================"
log "Enable ntfy:               on"
log "Internal publish address:  http://$LISTEN"
log "Public read address:       $PUBLIC_URL"
log "Publish token:             $PUBLISH_TOKEN"
log "=================================================================================="
log "ntfy API admin user:       gse-api-admin  password: $API_ADMIN_PASSWORD  (keep it in your password manager)"
log ""
log "Next: enable the Apache vhost for $PUBLIC_HOST (see docs/NTFY.md), press Check connection in the panel,"
log "then press Create token for the Blue, Yellow and Red admin levels."
