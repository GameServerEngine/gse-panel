#!/usr/bin/env bash
# GSE host benchmark for a Linux machine. Prints ONE JSON document (schema gse-benchmark-v1) on stdout and progress
# on stderr. It loads the machine for about two minutes: run it on an idle machine (a new server, or a quiet window),
# never while players are on. It refuses to run when the machine is busy unless --force is given.
#
#   sudo bash host_benchmark.sh [--path /home/gameserver] [--seconds 10] [--force] > result.json
#
# Needs sysbench, fio and python3 (apt-get install sysbench fio). The test file goes on the filesystem that holds --path
# (or its nearest existing parent) and is removed afterwards. Nothing else on the machine is changed.
set -euo pipefail

SECS=10
TARGET=/home/gameserver
FORCE=0
while [ $# -gt 0 ]; do
	case "$1" in
		--path) TARGET="$2"; shift 2 ;;
		--seconds) SECS="$2"; shift 2 ;;
		--force) FORCE=1; shift ;;
		-h|--help) sed -n '2,10p' "$0"; exit 0 ;;
		*) echo "Unknown option: $1" >&2; exit 2 ;;
	esac
done
[[ "$SECS" =~ ^[0-9]+$ ]] && [ "$SECS" -ge 3 ] && [ "$SECS" -le 120 ] || { echo "--seconds must be 3 to 120" >&2; exit 2; }
for t in sysbench fio python3; do command -v "$t" >/dev/null || { echo "Missing $t. Install it: apt-get install sysbench fio" >&2; exit 2; }; done

log() { echo "==> $*" >&2; }
THREADS=$(nproc)
LOAD=$(awk '{print $1}' /proc/loadavg)
if [ "$FORCE" != 1 ] && awk -v l="$LOAD" -v t="$THREADS" 'BEGIN { exit !(l > 0.25 * t) }'; then
	echo "The machine is busy (load $LOAD on $THREADS CPUs). Benchmark a quiet machine, or pass --force." >&2
	exit 3
fi

# the filesystem the game root lives on: the nearest existing parent of --path
DIR="$TARGET"
while [ ! -d "$DIR" ] && [ "$DIR" != / ]; do DIR=$(dirname "$DIR"); done
WORK=$(mktemp -d "$DIR/.gse-bench.XXXXXX")
trap 'rm -rf "$WORK"' EXIT
FILE="$WORK/fio.dat"
START=$(date -u +%FT%TZ)

log "cpu, one thread ($SECS s)"
CPU1=$(sysbench cpu --cpu-max-prime=20000 --threads=1 --time="$SECS" run)
log "cpu, all $THREADS threads ($SECS s)"
CPUN=$(sysbench cpu --cpu-max-prime=20000 --threads="$THREADS" --time="$SECS" run)
log "memory ($SECS s)"
MEM=$(sysbench memory --memory-block-size=1M --memory-total-size=4096G --threads=1 --time="$SECS" run)

FIO_COMMON=(--filename="$FILE" --size=2G --direct=1 --ioengine=libaio --time_based --runtime="$SECS" --group_reporting --output-format=json)
log "storage: random 4k, 70% read / 30% write, queue depth 16 x 4 jobs ($SECS s)"
fio --name=rand_mixed --rw=randrw --rwmixread=70 --bs=4k --iodepth=16 --numjobs=4 "${FIO_COMMON[@]}" > "$WORK/rand_mixed.json"
log "storage: random 4k read latency, queue depth 1 ($SECS s)"
fio --name=rand_qd1 --rw=randread --bs=4k --iodepth=1 --numjobs=1 "${FIO_COMMON[@]}" > "$WORK/rand_qd1.json"
log "storage: sequential 1M read ($SECS s)"
fio --name=seq_read --rw=read --bs=1M --iodepth=8 --numjobs=1 "${FIO_COMMON[@]}" > "$WORK/seq_read.json"
log "storage: sequential 1M write ($SECS s)"
fio --name=seq_write --rw=write --bs=1M --iodepth=8 --numjobs=1 "${FIO_COMMON[@]}" > "$WORK/seq_write.json"
rm -f "$FILE"

export CPU1 CPUN MEM WORK DIR SECS START THREADS TARGET
python3 - <<'PYEOF'
import json, os, re, subprocess, platform

def run(cmd):
    try:
        return subprocess.run(cmd, shell=True, capture_output=True, text=True, timeout=20).stdout.strip()
    except Exception:
        return ""

def eps(text):
    m = re.search(r"events per second:\s*([0-9.]+)", text)
    return float(m.group(1)) if m else None

def mibs(text):
    m = re.search(r"\(([0-9.]+) MiB/sec\)", text)
    return float(m.group(1)) if m else None

def fio(name):
    d = json.load(open(os.path.join(os.environ["WORK"], name + ".json")))["jobs"][0]
    out = {}
    for side in ("read", "write"):
        s = d.get(side, {})
        if s.get("io_bytes", 0) <= 0:
            continue
        pct = s.get("clat_ns", {}).get("percentile", {})
        out[side] = {
            "iops": round(s.get("iops", 0), 1),
            "mib_s": round(s.get("bw", 0) / 1024.0, 1),
            "lat_mean_us": round(s.get("clat_ns", {}).get("mean", 0) / 1000.0, 1),
            "lat_p99_us": round(pct.get("99.000000", 0) / 1000.0, 1) if pct else None,
        }
    return out

df = run("df -B1 --output=source,fstype,size,avail '%s' | tail -1" % os.environ["DIR"]).split()
dev = df[0] if df else ""
rota = run("lsblk -no ROTA %s 2>/dev/null | head -1" % dev) if dev.startswith("/dev/") else ""
cpu_model = re.sub(r"\s+", " ", run("lscpu | sed -n 's/^Model name:\\s*//p'"))
mem_kb = int(run("awk '/MemTotal/{print $2}' /proc/meminfo") or 0)
doc = {
    "schema": "gse-benchmark-v1",
    "started_at": os.environ["START"],
    "seconds_per_test": int(os.environ["SECS"]),
    "host": {
        "hostname": platform.node(),
        "os": run("sed -n 's/^PRETTY_NAME=//p' /etc/os-release").strip('"'),
        "kernel": platform.release(),
        "virtualization": run("systemd-detect-virt 2>/dev/null") or "unknown",
        "cpu_model": cpu_model,
        "threads": int(os.environ["THREADS"]),
        "memory_bytes": mem_kb * 1024,
        "game_path": os.environ["TARGET"],
        "tested_path": os.environ["DIR"],
        "filesystem": {"device": dev, "type": df[1] if len(df) > 1 else "", "total_bytes": int(df[2]) if len(df) > 2 else None,
                       "free_bytes": int(df[3]) if len(df) > 3 else None, "reports_rotational": (rota.strip() == "1") if rota.strip() in ("0", "1") else None},
    },
    "cpu": {
        "test": "sysbench cpu, prime limit 20000",
        "single_thread_events_per_s": eps(os.environ["CPU1"]),
        "all_threads_events_per_s": eps(os.environ["CPUN"]),
        "threads": int(os.environ["THREADS"]),
    },
    "memory": {"test": "sysbench memory, 1 MiB blocks, 1 thread", "mib_per_s": mibs(os.environ["MEM"])},
    "storage": {
        "test": "fio, direct I/O, libaio, 2 GiB file",
        "rand_4k_mixed_70r30w_qd16x4": fio("rand_mixed"),
        "rand_4k_read_qd1": fio("rand_qd1"),
        "seq_1m_read": fio("seq_read"),
        "seq_1m_write": fio("seq_write"),
    },
    "tools": {"sysbench": run("sysbench --version"), "fio": run("fio --version")},
    "note": "Measured on a machine that was idle when the run started. A benchmark, not an approved calibration.",
}
print(json.dumps(doc, indent=2))
PYEOF
