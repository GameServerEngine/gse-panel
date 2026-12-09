#!/usr/bin/env bash
set -Eeuo pipefail

# The installer installs one release ZIP. By default it asks GitHub for the newest
# stable release and falls back to the newest testing release if none exists.
# --channel stable|testing|working picks a channel, --release-zip-url picks an exact ZIP.
GITHUB_REPO="GameServerEngine/gse-panel"
DEFAULT_RELEASE_ZIP_URL="https://github.com/GameServerEngine/gse-panel/archive/refs/heads/stable.zip"
CHANNEL="${GSE_PANEL_CHANNEL:-stable}"
DEFAULT_WEB_GROUP="www-data"
# The web server user runs the panel update. It must own the backup directory.
DEFAULT_WEB_USER="www-data"
BACKUP_DIR="/var/lib/gse-panel/backups"
SCRIPT_PANEL_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEFAULT_INSTALL_PATH="$SCRIPT_PANEL_ROOT"
DRY_RUN=0
REPAIR_PERMISSIONS=0
PREREQS_ONLY=0
CONFIGURE_VHOSTS=0
CLI_INSTALL=0
NON_INTERACTIVE=0
VHOST_PANEL_DOMAIN=""
VHOST_STOREFRONT_DOMAIN=""
VHOST_HTTPS_MODE="http-only"
VHOST_CERT_FULLCHAIN=""
VHOST_CERT_PRIVKEY=""
VHOST_APACHE_SITES_DIR="/etc/apache2/sites-available"
# Existing-LAMP-first policy: never install apache2 / mysql-server unless the
# operator explicitly opts in.
INSTALL_WEBSERVER=0
INSTALL_DB_SERVER=0
HARDEN_APACHE=1
WANT_HTTPS=0
INSTALL_PATH_FOR_REQUIREMENTS=""
DOCROOT_OVERRIDE=""
INSTALL_SOURCE="${GSE_PANEL_SOURCE:-archive}"
RELEASE_ZIP_URL="${GSE_PANEL_RELEASE_ZIP_URL:-}"
REPO_URL_OVERRIDE="${GSE_PANEL_REPO_URL:-}"
BRANCH_OVERRIDE="${GSE_PANEL_REPO_BRANCH:-}"
RELEASE_URL_OVERRIDE_SET=0
[[ -n "${GSE_PANEL_RELEASE_ZIP_URL:-}" ]] && RELEASE_URL_OVERRIDE_SET=1
CLEANUP_PATHS=()

cleanup_on_exit() {
  local path
  for path in "${CLEANUP_PATHS[@]}"; do
    [[ -n "$path" && -e "$path" ]] && rm -rf "$path"
  done
}
trap cleanup_on_exit EXIT

usage() {
  cat <<'USAGE'
Usage:
  sudo bash scripts/install-panel.sh [--dry-run]
  sudo bash scripts/install-panel.sh [--release-zip-url URL] [--channel stable|testing|working]
  sudo bash scripts/install-panel.sh --source git --repo-url URL --branch BRANCH
  sudo bash scripts/install-panel.sh --repair-permissions [--path PATH] [--owner USER|www-data] [--group www-data]
  sudo bash scripts/install-panel.sh [--path PATH] [--docroot PATH]
  sudo bash scripts/install-panel.sh ... --no-harden-apache   skip the web server hardening step
  bash scripts/install-panel.sh --print-release-zip-url [URL]
  bash scripts/install-panel.sh --test-archive-copy URL TARGET

This installer targets Debian/Ubuntu first. It installs OS prerequisites,
downloads and extracts the selected Panel release ZIP, configures permissions,
and prints the browser installer URL. Database, admin, vhost, SSL, and install
options are completed in the web installer.

Web server hardening runs by default (skip with --no-harden-apache). It only adds
its own files: hides the Apache version, sets slow-client timeouts and browser safety
headers, enables per-address flood protection (mod_evasive, private networks exempt)
and fail2ban jails that read the Apache logs. See install/apache/.

Normal installs use one release ZIP. Default:
  https://github.com/GameServerEngine/gse-panel/archive/refs/heads/stable.zip

Git source mode is developer-only and must be requested with --source git.
For an existing installation, use --path PATH; use --docroot PATH when the web document root is non-standard.
and keep the deploy user dev in the www-data group.
USAGE
}

log() {
  printf '%s\n' "$*"
}

die() {
  printf 'ERROR: %s\n' "$*" >&2
  exit 1
}

run() {
  if [[ "$DRY_RUN" == "1" ]]; then
    printf '[dry-run] %s\n' "$*"
    return 0
  fi
  "$@"
}

prompt() {
  local label="$1"
  local default="${2:-}"
  local value
  if [[ -n "$default" ]]; then
    read -r -p "$label [$default]: " value
    printf '%s' "${value:-$default}"
  else
    read -r -p "$label: " value
    printf '%s' "$value"
  fi
}

# Print the .zip asset URLs of a GitHub API URL, one per line.
github_zip_urls() {
  curl -fsSL --retry 2 --connect-timeout 15 "$1" 2>/dev/null \
    | grep -o '"browser_download_url": *"[^"]*\.zip"' | sed 's/.*"\(http[^"]*\)"$/\1/'
}

# Pick the release ZIP: stable (non-prerelease) first, then newest testing-*.
resolve_release_zip_url() {
  local api="https://api.github.com/repos/$GITHUB_REPO/releases" url=""
  case "$CHANNEL" in
    stable)
      url="$(github_zip_urls "$api/latest" | head -n1 || true)"
      [[ -n "$url" ]] && { printf '%s' "$url"; return 0; }
      log "No stable release published yet; falling back to the newest testing release." >&2
      ;&
    testing)
      # The releases list is newest first; testing-<ver> tags only.
      url="$(github_zip_urls "$api?per_page=30" | grep '/testing-' | head -n1 || true)"
      ;;
    working) url="$(github_zip_urls "$api/tags/working-latest" | head -n1 || true)" ;;
    *) die "--channel must be stable, testing or working." ;;
  esac
  [[ -n "$url" ]] || return 1
  printf '%s' "$url"
}

# Verify the ZIP against its published .sha256 (release assets only).
verify_release_sha256() {
  local url="$1" file="$2" expect actual
  [[ "$url" =~ ^https://github\.com/.+/releases/download/ ]] || return 0
  expect="$(curl -fsSL --retry 2 --connect-timeout 15 "$url.sha256" 2>/dev/null | awk '{print $1; exit}')" || true
  [[ -n "$expect" ]] || die "Release checksum file is missing: $url.sha256"
  actual="$(sha256sum "$file" | awk '{print $1}')"
  [[ "$expect" == "$actual" ]] || die "Checksum mismatch for the downloaded ZIP (expected $expect, got $actual)."
  log "Checksum OK ($actual)."
}

validate_release_zip_url() {
  local url="$1"
  [[ "$url" =~ ^https?://[^[:space:]]+\.zip([?#][^[:space:]]*)?$ || "$url" =~ ^file:///.+\.zip$ ]] || die "Release ZIP URL must be an http(s) .zip URL. file:// URLs are accepted only for local validation."
}

detect_invoking_user() {
  if [[ -n "${SUDO_USER:-}" && "${SUDO_USER}" != "root" ]]; then
    printf '%s' "$SUDO_USER"
  else
    logname 2>/dev/null || printf 'root'
  fi
}

detect_os() {
  [[ -r /etc/os-release ]] || die "/etc/os-release not found. This installer supports Debian/Ubuntu first."
  # shellcheck disable=SC1091
  . /etc/os-release
  case "${ID:-}" in
    debian|ubuntu) return 0 ;;
  esac
  case " ${ID_LIKE:-} " in
    *" debian "*) return 0 ;;
  esac
  die "Unsupported OS '${ID:-unknown}'. This installer currently supports Debian/Ubuntu first."
}

# Resolve the panel source directory that holds install/requirements.json.
# During a fresh bootstrap the manifest lives next to this script; after the
# payload is copied it lives under the install path.
requirements_base() {
  local candidate
  for candidate in "$SCRIPT_PANEL_ROOT" "${INSTALL_PATH_FOR_REQUIREMENTS:-}"; do
    [[ -n "$candidate" && -r "$candidate/install/requirements.json" ]] && { printf '%s' "$candidate"; return 0; }
  done
  return 1
}

# Read a list out of install/requirements.json via the PHP reader helper.
# The manifest is the single source of truth; never hardcode package lists here.
read_requirements_list() {
  local list_name="$1"; shift
  local base
  base="$(requirements_base)" || die "install/requirements.json not found. Cannot resolve dependencies."
  command -v php >/dev/null 2>&1 || die "php CLI is required to read install/requirements.json. Install php-cli first."
  php "$base/install/read-requirements.php" --list="$list_name" "$@"
}

# Install only what is missing. This installer targets an EXISTING LAMP server:
# it must never install or replace apache2 or mysql-server unless explicitly
# asked with --install-webserver / --install-db-server.
install_packages() {
  local packages=()
  local reader_args=()

  [[ "$INSTALL_WEBSERVER" == "1" ]] && reader_args+=(--with-webserver)
  [[ "$INSTALL_DB_SERVER" == "1" ]] && reader_args+=(--with-db-server)
  [[ "$WANT_HTTPS" == "1" ]] && reader_args+=(--with-https)

  mapfile -t packages < <(read_requirements_list apt_packages "${reader_args[@]}")
  [[ "${#packages[@]}" -gt 0 ]] || die "Dependency manifest returned no packages."

  local missing=()
  local pkg
  for pkg in "${packages[@]}"; do
    [[ -z "$pkg" ]] && continue
    if ! dpkg-query -W -f='${Status}' "$pkg" 2>/dev/null | grep -q "ok installed"; then
      missing+=("$pkg")
    fi
  done

  if [[ "${#missing[@]}" -eq 0 ]]; then
    log "All required packages are already installed. Nothing to install."
    return 0
  fi

  log "Installing missing packages: ${missing[*]}"
  run apt-get update
  run apt-get install -y "${missing[@]}"
}

# Enable the Apache modules the generated vhosts depend on, then reload.
# Does not restart or reconfigure an existing Apache beyond enabling modules.
enable_apache_modules() {
  local reader_args=()
  [[ "$WANT_HTTPS" == "1" ]] && reader_args+=(--with-https)

  local mods=()
  mapfile -t mods < <(read_requirements_list apache_modules "${reader_args[@]}")

  if ! command -v a2enmod >/dev/null 2>&1; then
    log "a2enmod not found; skipping Apache module enablement. Enable manually: ${mods[*]}"
    return 0
  fi

  local mod
  for mod in "${mods[@]}"; do
    [[ -z "$mod" ]] && continue
    run a2enmod "$mod"
  done

  reload_apache
}

reload_apache() {
  if command -v apache2ctl >/dev/null 2>&1; then
    if [[ "$DRY_RUN" == "1" ]]; then
      log "[dry-run] apache2ctl configtest && systemctl reload apache2"
      return 0
    fi
    apache2ctl configtest || die "Apache configuration test failed. Not reloading."
  fi
  if command -v systemctl >/dev/null 2>&1; then
    run systemctl reload apache2 || log "Apache reload failed; reload manually."
  fi
}

# Web server hardening (default; --no-harden-apache skips it). Adds GSE's own files only:
# conf-available/zz-gse-hardening.conf, mods-available/evasive.conf, a PHP ini drop-in and fail2ban jails.
harden_apache() {
  local src="$1/install/apache"
  [[ "$HARDEN_APACHE" == "1" ]] || { log "Web server hardening skipped (--no-harden-apache)."; return 0; }
  command -v apache2ctl >/dev/null 2>&1 || { log "Apache not found; web server hardening skipped."; return 0; }
  [[ -f "$src/zz-gse-hardening.conf" ]] || { log "Hardening files not found in $src; skipped."; return 0; }
  log "Hardening the web server (version hidden, timeouts, safety headers, flood protection, fail2ban)."
  run env DEBIAN_FRONTEND=noninteractive apt-get install -y -q libapache2-mod-evasive fail2ban
  run install -m 644 "$src/zz-gse-hardening.conf" /etc/apache2/conf-available/zz-gse-hardening.conf
  if [[ "$DRY_RUN" == "1" ]]; then
    log "[dry-run] write /etc/apache2/mods-available/evasive.conf (private networks exempt)"
  else
    sed 's|    # @@WHITELIST@@|    DOSWhitelist        10.*.*.*\n    DOSWhitelist        192.168.*.*|' "$src/evasive.conf" > /etc/apache2/mods-available/evasive.conf
  fi
  run mkdir -p /var/log/mod_evasive
  run chown www-data:www-data /var/log/mod_evasive
  run a2enmod -q headers reqtimeout evasive
  run a2enconf -q zz-gse-hardening
  local ini
  for ini in /etc/php/*/apache2/conf.d; do
    [[ -d "$ini" ]] && run sh -c "echo 'expose_php = Off' > '$ini/99-gse-hardening.ini'"
  done
  if [[ -d /etc/fail2ban/jail.d ]]; then
    run install -m 644 "$src/fail2ban-gse.conf" /etc/fail2ban/jail.d/30-gse.local
    run install -m 644 "$src/fail2ban-filter-gse-evasive.conf" /etc/fail2ban/filter.d/gse-evasive.conf
    run systemctl enable --now fail2ban
    run fail2ban-client reload
  fi
  reload_apache
}

# Scheduled panel jobs (see cron/README.md). Written to /etc/cron.d so an update of the
# panel files never loses them; each job runs as the web server user.
install_cron_jobs() {
  local path="$1"
  local file=/etc/cron.d/gse-panel
  log "Installing the panel's scheduled jobs in $file"
  if [[ "$DRY_RUN" == "1" ]]; then
    return 0
  fi
  cat > "$file" <<CRON
# GSE panel scheduled jobs. Written by scripts/install-panel.sh; see cron/README.md.
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
# Backups (first backup after install, recording finished jobs) and game changes.
* * * * * $DEFAULT_WEB_USER flock -n /tmp/gse-cron-backups.lock php $path/cron/cron-backups.php >> /var/log/gse-backups.log 2>&1
# Server Content ordered with a game, installed once the game install has finished.
* * * * * $DEFAULT_WEB_USER flock -n /tmp/gse-cron-content.lock php $path/cron/cron-content.php >> /var/log/gse-content.log 2>&1
# Billing renewals, suspensions and deletions; does nothing while Billing > Automatic billing is off.
0 3 * * * $DEFAULT_WEB_USER flock -n /tmp/gse-cron-shop.lock php $path/cron/cron-shop.php >> /var/log/gse-cron-shop.log 2>&1
# Backups of deleted game servers, 7 days after deletion.
30 3 * * * $DEFAULT_WEB_USER php $path/cron/cron-purge.php >> /var/log/gse-restic-purge.log 2>&1
CRON
  chmod 644 "$file"
  touch /var/log/gse-backups.log /var/log/gse-content.log /var/log/gse-restic-purge.log
  chown "$DEFAULT_WEB_USER" /var/log/gse-backups.log /var/log/gse-content.log /var/log/gse-restic-purge.log
}

detect_browser_host() {
  local detected=""

  if command -v curl >/dev/null 2>&1; then
    detected="$(curl -fsS --max-time 4 https://api.ipify.org 2>/dev/null || true)"
    if [[ -z "$detected" ]]; then
      detected="$(curl -fsS --max-time 4 https://ifconfig.me/ip 2>/dev/null || true)"
    fi
  fi

  if [[ -z "$detected" ]] && command -v hostname >/dev/null 2>&1; then
    detected="$(hostname -I 2>/dev/null | awk '{print $1}' || true)"
  fi

  detected="${detected//$'\r'/}"
  detected="${detected//$'\n'/}"
  if [[ -z "$detected" || "$detected" =~ [[:space:]] ]]; then
    detected="localhost"
  fi

  printf '%s' "$detected"
}

installer_url_path_for_install_path() {
  local install_path="$1"
  local docroot="${DOCROOT_OVERRIDE:-$(printf '/%s/%s/%s' var www html)}"
  local suffix=""

  case "$install_path" in
    "$docroot") suffix="" ;;
    "$docroot"/)
      suffix="" ;;
    "$docroot"/*)
      suffix="${install_path#"$docroot"}"
      suffix="${suffix%/}"
      ;;
    *)
      suffix="/$(basename "$install_path")"
      ;;
  esac

  printf '%s/install.php' "$suffix"
}

print_completion_box() {
  local install_path="$1"
  local release_label="$2"
  local browser_host url

  browser_host="$(detect_browser_host)"
  url="http://${browser_host}$(installer_url_path_for_install_path "$install_path")"

  cat <<EOF

==============================================================================
|                                                                            |
|                 GSE PANEL BOOTSTRAP INSTALLATION COMPLETE                  |
|                                                                            |
|  Panel files and prerequisites are installed.                               |
|                                                                            |
|  Open this URL in a browser to finish setup:                                |
|                                                                            |
|      ${url}
|                                                                            |
|  The web installer will collect domain, SSL, database, admin account,       |
|  reinstall/recovery, and final installation options.                        |
|                                                                            |
|  Install path: ${install_path}
|  Release:      ${release_label}
|                                                                            |
==============================================================================

EOF
}

find_panel_payload_root() {
  local staging_dir="$1"
  local roots=()
  local install_file candidate

  while IFS= read -r -d '' install_file; do
    candidate="$(dirname "$install_file")"
    if [[ -f "$candidate/panel.sql" \
      && -f "$candidate/includes/install_engine.php" \
      && -f "$candidate/tools/install_panel_cli.php" ]]; then
      roots+=("$candidate")
    fi
  done < <(find "$staging_dir" -type f -name install.php -print0 | sort -z)

  if [[ "${#roots[@]}" -eq 0 ]]; then
    return 1
  fi
  if [[ "${#roots[@]}" -gt 1 ]]; then
    printf 'Multiple Panel payload roots found:\n' >&2
    printf '  %s\n' "${roots[@]}" >&2
    return 2
  fi
  printf '%s' "${roots[0]}"
}

# The installer runs as root. Never leave root-owned files behind:
# rsync does not copy owner or group, and the tree is handed to the web user afterwards.
copy_panel_payload() {
  local payload_root="$1"
  local install_path="$2"
  local owner="${3:-}"
  local group="${4:-}"

  run mkdir -p "$install_path"
  run rsync -a --no-owner --no-group \
    --exclude='.git/' \
    --exclude='.github/' \
    --exclude='.devplus/' \
    --exclude='.vscode/' \
    --exclude='node_modules/' \
    --exclude='vendor/' \
    --exclude='backups/' \
    --exclude='backup/' \
    --exclude='logs/' \
    --exclude='*.log' \
    --exclude='*.sql.gz' \
    --exclude='*.sql.bz2' \
    --exclude='*.sql.xz' \
    --exclude='includes/config.inc.php' \
    --exclude='upload/' \
    --exclude='uploads/' \
    --exclude='cache/' \
    --exclude='log/' \
    --exclude='temp/' \
    --exclude='tmp/' \
    "$payload_root"/ "$install_path"/

  run mkdir -p "$install_path/upload" "$install_path/cache" "$install_path/log" "$install_path/temp"
  if [[ -n "$owner" ]]; then
    run chown -R "$owner:$group" "$install_path" || die "Cannot give $install_path to $owner:$group."
  fi
}

install_release_archive() {
  local release_url="$1"
  local install_path="$2"
  local owner="${3:-}"
  local group="${4:-}"
  local work_dir archive_file staging_dir payload_root

  validate_release_zip_url "$release_url"

  if [[ "$DRY_RUN" == "1" ]]; then
    log "[dry-run] would download Panel release ZIP: $release_url"
    log "[dry-run] would extract, validate payload root, and copy files to: $install_path"
    return 0
  fi

  work_dir="$(mktemp -d)"
  CLEANUP_PATHS+=("$work_dir")
  archive_file="$work_dir/panel-release.zip"
  staging_dir="$work_dir/staging"
  mkdir -p "$staging_dir"

  log "Downloading Panel release ZIP: $release_url"
  curl -fL --retry 3 --connect-timeout 20 --output "$archive_file" "$release_url"
  [[ -s "$archive_file" ]] || die "Downloaded release ZIP is missing or empty."
  verify_release_sha256 "$release_url" "$archive_file"

  unzip -q "$archive_file" -d "$staging_dir" || die "Cannot unzip the release ZIP."
  # The extracted tree belongs to the web user, not root.
  if [[ -n "$owner" ]]; then
    chown -R "$owner:$group" "$staging_dir" || die "Cannot give the extracted release to $owner:$group."
  fi
  payload_root="$(find_panel_payload_root "$staging_dir")" || {
    case "$?" in
      1) die "Release ZIP does not contain a valid Panel payload root." ;;
      2) die "Release ZIP contains multiple Panel payload roots." ;;
      *) die "Unable to locate Panel payload root." ;;
    esac
  }

  log "Copying Panel files from archive payload: $payload_root"
  copy_panel_payload "$payload_root" "$install_path" "$owner" "$group"
  log "Panel release archive copied to $install_path. Existing config and runtime directories were preserved."
}

clone_or_update_repo() {
  local repo_url="$1"
  local branch="$2"
  local install_path="$3"

  if [[ -d "$install_path/.git" ]]; then
    log "Updating existing Git checkout at $install_path."
    run git -C "$install_path" fetch origin "$branch" \
      && run git -C "$install_path" checkout "$branch" \
      && run git -C "$install_path" pull --ff-only origin "$branch" \
      || die "Git update failed."
  elif [[ -e "$install_path" && -n "$(find "$install_path" -mindepth 1 -maxdepth 1 2>/dev/null)" ]]; then
    die "$install_path exists and is not an empty Git checkout."
  else
    run mkdir -p "$(dirname "$install_path")"
    log "Cloning Panel repository."
    run git clone --branch "$branch" "$repo_url" "$install_path" || die "Git clone failed."
  fi

  REPO_URL="$repo_url"
  REPO_BRANCH="$branch"
}

# The panel update writes its restore points here. Owner is the web user, mode 0750.
create_backup_directory() {
  local group="$1"
  id "$DEFAULT_WEB_USER" >/dev/null 2>&1 || die "Web user does not exist: $DEFAULT_WEB_USER"
  run mkdir -p "$BACKUP_DIR" || die "Cannot create $BACKUP_DIR"
  run chown "$DEFAULT_WEB_USER:$group" "$BACKUP_DIR" || die "Cannot set owner of $BACKUP_DIR"
  run chmod 0750 "$BACKUP_DIR" || die "Cannot set mode of $BACKUP_DIR"
}

# Required step. If it does not complete, the install fails: a half-owned tree
# makes the later web updates fail.
repair_permissions() {
  local install_path="$1"
  local owner="$2"
  local group="$3"
  local stray
  id "$owner" >/dev/null 2>&1 || die "Owner user does not exist: $owner"
  getent group "$group" >/dev/null 2>&1 || die "Web group does not exist: $group"

  run usermod -aG "$group" "$owner" || die "Cannot add $owner to group $group."
  run php "$install_path/tools/install_panel_cli.php" --repair-permissions --base "$install_path" --owner "$owner" --group "$group" \
    || die "Permission repair did not complete. Run: sudo bash scripts/install-panel.sh --repair-permissions --path '$install_path' --owner '$owner' --group '$group'"

  create_backup_directory "$group"

  if [[ "$DRY_RUN" != "1" ]]; then
    stray="$(find "$install_path" \( ! -user "$owner" -o ! -group "$group" \) -print -quit)"
    [[ -z "$stray" ]] || die "Permission repair left $stray with the wrong owner or group. Run: sudo bash scripts/install-panel.sh --repair-permissions --path '$install_path' --owner '$owner' --group '$group'"
  fi
}

OWNER_OVERRIDE=""
GROUP_OVERRIDE="$DEFAULT_WEB_GROUP"
PATH_OVERRIDE=""
PRINT_RELEASE_ZIP_URL=0
PRINT_RELEASE_CUSTOM_URL=""
TEST_ARCHIVE_COPY=0
TEST_ARCHIVE_URL=""
TEST_ARCHIVE_TARGET=""

while [[ $# -gt 0 ]]; do
  case "$1" in
    --dry-run) DRY_RUN=1; shift ;;
    --repair-permissions) REPAIR_PERMISSIONS=1; shift ;;
    --prereqs-only) PREREQS_ONLY=1; shift ;;
    --install-webserver) INSTALL_WEBSERVER=1; shift ;;
    --install-db-server) INSTALL_DB_SERVER=1; shift ;;
    --no-harden-apache) HARDEN_APACHE=0; shift ;;
    --https) WANT_HTTPS=1; shift ;;
    --source) INSTALL_SOURCE="${2:-}"; shift 2 ;;
    --channel) CHANNEL="${2:-}"; shift 2 ;;
    --release-zip-url) RELEASE_ZIP_URL="${2:-}"; RELEASE_URL_OVERRIDE_SET=1; shift 2 ;;
    --repo-url) REPO_URL_OVERRIDE="${2:-}"; shift 2 ;;
    --branch) BRANCH_OVERRIDE="${2:-}"; shift 2 ;;
    --path) PATH_OVERRIDE="${2:-}"; shift 2 ;;
    --docroot) DOCROOT_OVERRIDE="${2:-}"; shift 2 ;;
    --owner) OWNER_OVERRIDE="${2:-}"; shift 2 ;;
    --group) GROUP_OVERRIDE="${2:-}"; shift 2 ;;
    --print-release-zip-url)
      PRINT_RELEASE_ZIP_URL=1
      PRINT_RELEASE_CUSTOM_URL="${2:-}"
      shift
      [[ $# -gt 0 && "$1" != --* ]] && shift
      ;;
    --test-archive-copy)
      TEST_ARCHIVE_COPY=1
      TEST_ARCHIVE_URL="${2:-}"
      TEST_ARCHIVE_TARGET="${3:-}"
      shift
      [[ $# -gt 0 ]] && shift
      [[ $# -gt 0 ]] && shift
      ;;
    --help|-h) usage; exit 0 ;;
    *) die "Unknown argument: $1" ;;
  esac
done

case "$INSTALL_SOURCE" in
  archive|git) ;;
  *) die "--source must be archive or git." ;;
esac

if [[ "$PRINT_RELEASE_ZIP_URL" == "1" ]]; then
  PRINT_RELEASE_CUSTOM_URL="${PRINT_RELEASE_CUSTOM_URL:-$DEFAULT_RELEASE_ZIP_URL}"
  validate_release_zip_url "$PRINT_RELEASE_CUSTOM_URL"
  printf '%s\n' "$PRINT_RELEASE_CUSTOM_URL"
  exit 0
fi

if [[ "$TEST_ARCHIVE_COPY" == "1" ]]; then
  [[ -n "$TEST_ARCHIVE_URL" && -n "$TEST_ARCHIVE_TARGET" ]] || die "--test-archive-copy requires a ZIP URL and target path."
  install_release_archive "$TEST_ARCHIVE_URL" "$TEST_ARCHIVE_TARGET"
  exit 0
fi

if [[ "${EUID}" -ne 0 ]]; then
  if [[ "$DRY_RUN" == "1" ]]; then
    log "[dry-run] continuing without sudo/root for validation only."
  else
    die "Run this installer with sudo/root."
  fi
fi

INSTALLING_USER="${OWNER_OVERRIDE:-$(detect_invoking_user)}"
WEB_GROUP="$GROUP_OVERRIDE"

if [[ "$REPAIR_PERMISSIONS" == "1" ]]; then
  INSTALL_PATH="${PATH_OVERRIDE:-$(pwd)}"
  repair_permissions "$INSTALL_PATH" "$INSTALLING_USER" "$WEB_GROUP"
  log "Permission repair complete for $INSTALL_PATH."
  exit 0
fi

detect_os

# --prereqs-only: install OS dependencies and enable Apache modules, then stop.
# This replaces the former scripts/install-panel-prereqs.sh.
if [[ "$PREREQS_ONLY" == "1" ]]; then
  INSTALL_PATH_FOR_REQUIREMENTS="${PATH_OVERRIDE:-}"
  install_packages
  enable_apache_modules
  harden_apache "$(requirements_base)"
  log "Prerequisite installation complete. Panel files were not downloaded or modified."
  exit 0
fi

install_path="${PATH_OVERRIDE:-}"
repo_url="${REPO_URL_OVERRIDE:-}"
branch="${BRANCH_OVERRIDE:-}"
release_zip_url="$RELEASE_ZIP_URL"
release_label=""

if [[ "$INSTALL_SOURCE" == "git" ]]; then
  log "Developer Git source mode selected. Normal installs use release ZIP archives."
  [[ -n "$repo_url" ]] || die "--source git requires --repo-url."
  [[ -n "$branch" ]] || die "--source git requires --branch."
  release_label="git ${branch}"
else
  [[ -z "$branch" ]] || die "--branch is only for --source git. Use --release-zip-url URL to choose the release."
  if [[ -n "$repo_url" ]]; then
    if [[ "$repo_url" =~ \.zip([?#].*)?$ ]]; then
      release_zip_url="$repo_url"
      RELEASE_URL_OVERRIDE_SET=1
      log "Compatibility: --repo-url was treated as a release ZIP URL."
    else
      die "--repo-url is a Git source. Use --source git for developer Git installs, or --release-zip-url for archive installs."
    fi
  fi
  if [[ "$RELEASE_URL_OVERRIDE_SET" != "1" ]]; then
    if release_zip_url="$(resolve_release_zip_url)"; then
      log "Selected release: $release_zip_url"
    else
      log "Could not read GitHub releases; using the stable branch archive."
      release_zip_url="$DEFAULT_RELEASE_ZIP_URL"
    fi
  fi
  validate_release_zip_url "$release_zip_url"
  release_label="$release_zip_url"
fi

if [[ -z "$install_path" ]]; then
  install_path="$(prompt "Install path" "$DEFAULT_INSTALL_PATH")"
fi

install_packages
enable_apache_modules
if [[ "$INSTALL_SOURCE" == "git" ]]; then
  clone_or_update_repo "$repo_url" "$branch" "$install_path"
else
  install_release_archive "$release_zip_url" "$install_path" "$INSTALLING_USER" "$WEB_GROUP"
fi

repair_permissions "$install_path" "$INSTALLING_USER" "$WEB_GROUP"
harden_apache "$install_path"
install_cron_jobs "$install_path"

log "Permission repair mode: sudo bash scripts/install-panel.sh --repair-permissions --path '$install_path' --owner '$INSTALLING_USER' --group '$WEB_GROUP'"
print_completion_box "$install_path" "$release_label"
