#!/usr/bin/env bash
# Installs the local AI for AI Assist on this machine (the panel host, or a separate AI box):
# Ollama, the small triage model (dave:1.5b), the search model (nomic-embed-text) and, with --with-3b, dave:3b.
# Safe to run again. Run as root:  sudo bash tools/install_local_ai.sh [--with-3b] [--listen ADDR] [--upgrade] [--uninstall]
#   --upgrade      runs the official Ollama installer again to update Ollama, keeps the drop-in, re-pulls the models
#                  and re-creates the dave models (dave:3b too when qwen2.5:3b is installed)
#   --listen ADDR  address Ollama listens on, default 127.0.0.1:11434 (use this for a separate AI box)
#   --uninstall    removes the systemd drop-in and the preload script (the models stay)

set -u

DROPIN_DIR=/etc/systemd/system/ollama.service.d
DROPIN=$DROPIN_DIR/gse.conf
PRELOAD=/usr/local/bin/gse-ollama-preload
MODELFILES="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/modules/assistant/ollama"
LISTEN=127.0.0.1:11434
WITH_3B=0
UNINSTALL=0
UPGRADE=0

say() { printf '%s\n' "$*"; }
warn() { printf 'WARNING: %s\n' "$*" >&2; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

while [ $# -gt 0 ]; do
	case "$1" in
		--with-3b) WITH_3B=1 ;;
		--uninstall) UNINSTALL=1 ;;
		--upgrade) UPGRADE=1 ;;
		--listen) shift; [ $# -gt 0 ] || die "--listen needs an address"; LISTEN=$1 ;;
		-h|--help) sed -n '2,9p' "$0"; exit 0 ;;
		*) die "unknown option: $1" ;;
	esac
	shift
done
case "$LISTEN" in *:*) ;; *) LISTEN=$LISTEN:11434 ;; esac
# The address to call from this machine (0.0.0.0 means "all", so use the loopback)
CALL_HOST=${LISTEN%:*}
[ "$CALL_HOST" = 0.0.0.0 ] && CALL_HOST=127.0.0.1
BASE_URL=http://$CALL_HOST:${LISTEN##*:}

[ "$(id -u)" -eq 0 ] || die "run as root (sudo bash $0)"

uninstall() {
	rm -f "$DROPIN" "$PRELOAD"
	rmdir "$DROPIN_DIR" 2>/dev/null || true
	systemctl daemon-reload
	systemctl is-active --quiet ollama && systemctl restart ollama
	say "Removed $DROPIN and $PRELOAD. The models are still installed (ollama list)."
}

if [ "$UNINSTALL" -eq 1 ]; then
	uninstall
	exit 0
fi

check_machine() {
	[ "$(uname -m)" = x86_64 ] || warn "this is $(uname -m), not x86_64: the local models may be slow or unsupported"
	grep -qw avx2 /proc/cpuinfo || warn "no AVX2 in /proc/cpuinfo: Ollama will be very slow on this CPU"
	local free_kb free_disk_gb
	free_kb=$(awk '/MemAvailable/ {print $2}' /proc/meminfo)
	[ "${free_kb:-0}" -ge 3000000 ] || die "need at least 3 GB free RAM (have $(( ${free_kb:-0} / 1024 )) MB)"
	free_disk_gb=$(df -BG --output=avail "$( [ -d /usr/share/ollama ] && echo /usr/share/ollama || echo / )" | tail -1 | tr -dc '0-9')
	[ "${free_disk_gb:-0}" -ge 6 ] || die "need at least 6 GB free disk (have ${free_disk_gb:-0} GB)"
}

install_ollama() {
	if [ "$UPGRADE" -eq 0 ] && command -v ollama >/dev/null 2>&1; then
		say "Ollama is already installed: $(ollama --version 2>&1 | tail -1)"
		return
	fi
	say "$( [ "$UPGRADE" -eq 1 ] && echo Upgrading || echo Installing ) Ollama with the official script"
	curl -fsSL https://ollama.com/install.sh | sh || die "the Ollama install script failed"
}

# Writes the preload script: after Ollama starts it loads the models and keeps them in memory.
write_preload() {
	cat > "$PRELOAD" <<EOF
#!/usr/bin/env bash
# Loads the GSE local AI models into memory (keep_alive -1). Written by tools/install_local_ai.sh.
BASE=$BASE_URL
(
	for i in \$(seq 1 60); do curl -fs "\$BASE/api/version" >/dev/null 2>&1 && break; sleep 1; done
	installed=\$(curl -fs "\$BASE/api/tags" 2>/dev/null)
	for model in dave:1.5b dave:3b; do
		case "\$installed" in *"\"\$model\""*) curl -fs "\$BASE/api/generate" -d "{\"model\":\"\$model\",\"keep_alive\":-1}" >/dev/null 2>&1 ;; esac
	done
	case "\$installed" in *'"nomic-embed-text'*) curl -fs "\$BASE/api/embed" -d '{"model":"nomic-embed-text","input":"hello","keep_alive":-1}' >/dev/null 2>&1 ;; esac
) >/dev/null 2>&1 &
exit 0
EOF
	chmod 755 "$PRELOAD"
}

# Writes the systemd drop-in. Restarts Ollama only when something changed.
write_dropin() {
	local new changed=0
	mkdir -p "$DROPIN_DIR"
	new=$(mktemp)
	cat > "$new" <<EOF
[Service]
Environment="OLLAMA_HOST=$LISTEN"
Environment="OLLAMA_KEEP_ALIVE=-1"
Environment="OLLAMA_MAX_LOADED_MODELS=3"
ExecStartPost=-$PRELOAD
EOF
	cmp -s "$new" "$DROPIN" || { cp "$new" "$DROPIN"; changed=1; }
	rm -f "$new"
	chmod 644 "$DROPIN"
	systemctl daemon-reload
	systemctl enable ollama >/dev/null 2>&1
	if [ "$changed" -eq 1 ] || ! systemctl is-active --quiet ollama; then
		systemctl restart ollama || die "could not start the ollama service"
	fi
	case "$LISTEN" in 127.0.0.1:*|localhost:*) ;; *) warn "Ollama listens on $LISTEN and has no login. Limit the port to the panel host with a firewall or the VPN." ;; esac
}

wait_for_ollama() {
	local i
	for i in $(seq 1 60); do
		curl -fs "$BASE_URL/api/version" >/dev/null 2>&1 && return 0
		sleep 1
	done
	die "Ollama does not answer at $BASE_URL"
}

# ollama talks to the server named in OLLAMA_HOST
ollama_cmd() { OLLAMA_HOST=$CALL_HOST:${LISTEN##*:} ollama "$@"; }

make_model() { # name, Modelfile
	[ -f "$2" ] || die "missing $2"
	ollama_cmd create "$1" -f "$2" || die "could not create $1"
}

pull_models() {
	ollama_cmd pull qwen2.5:1.5b || die "could not pull qwen2.5:1.5b"
	ollama_cmd pull nomic-embed-text || die "could not pull nomic-embed-text"
	make_model dave:1.5b "$MODELFILES/Modelfile.dave-1.5b"
	if [ "$WITH_3B" -eq 1 ]; then
		say "Qwen2.5-3B uses the Qwen Research licence (non-commercial). It needs about 2.2 GB RAM when loaded."
		ollama_cmd pull qwen2.5:3b || die "could not pull qwen2.5:3b"
		make_model dave:3b "$MODELFILES/Modelfile.dave-3b"
	fi
}

test_models() {
	local chat embed
	chat=$(curl -fs --max-time 120 "$BASE_URL/api/chat" -d '{"model":"dave:1.5b","stream":false,"messages":[{"role":"user","content":"Say OK."}]}') || die "chat test failed: dave:1.5b did not answer"
	case "$chat" in *'"message"'*) say "Chat test OK (dave:1.5b)" ;; *) die "chat test failed: $chat" ;; esac
	embed=$(curl -fs --max-time 120 "$BASE_URL/api/embed" -d '{"model":"nomic-embed-text","input":["hello"]}') || die "embed test failed: nomic-embed-text did not answer"
	case "$embed" in *'"embeddings"'*) say "Embedding test OK (nomic-embed-text)" ;; *) die "embed test failed: $embed" ;; esac
}

# An upgrade keeps dave:3b when its base model is already installed
if [ "$UPGRADE" -eq 1 ] && command -v ollama >/dev/null 2>&1 && ollama_cmd list 2>/dev/null | grep -q '^qwen2.5:3b'; then
	WITH_3B=1
fi

check_machine
install_ollama
write_preload
write_dropin
wait_for_ollama
pull_models
test_models

say ""
say "Local AI is ready. In the panel: Admin > AI Assist > Settings"
say "  Local model address (Ollama): $( [ "$CALL_HOST" = 127.0.0.1 ] && echo http://127.0.0.1:11434 || echo "http://<this machine's address>:${LISTEN##*:}" )"
say "  Local fast model: dave:1.5b$( [ "$WITH_3B" -eq 1 ] && echo '   Local bigger model: dave:3b' )"
say "  Search (embedding) model: nomic-embed-text"
say "Then press \"Rebuild knowledge index\" there, or run: php tools/assistant_kb_index.php"
