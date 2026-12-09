#!/usr/bin/env python3
"""Real rsync installs from the files server, one after another, through the agent's own installer (GSE/Installation.pm).

For every games/, mods/ and tools/ folder on the files server that has an <os>/ folder it installs into a scratch home
exactly as the panel's start_rsync_install_v2 call does (blank exec paths, source rsync://.../<area>/<key>/<os>/) and checks
the agent's record says completed and the bytes transferred equal the size the server lists. Folders with no <os>/ folder
are reported as NO <OS> FOLDER. Run it as an unprivileged user; nothing outside --work-dir is touched.

  python3 tools/rsync_install_matrix.py --agent-dir ~/projects/gse-agent-linux --os linux --max-mb 600
  python3 tools/rsync_install_matrix.py --agent-dir ... --os linux --only mods/metamod,tools/spunkybot
  python3 tools/rsync_install_matrix.py --agent-dir ... --os linux --list-only      (no downloads, just the folder matrix)
"""
import argparse, json, os, re, shutil, subprocess, sys, tempfile, time

REPO = "rsync://files.vpn.isaserver.net/repository/"
PERL = r'''
use strict; use warnings; use JSON::PP ();
my ($lib, $run_dir, $home_id, $mgmt, $key, $source) = @ARGV;
unshift @INC, $lib;
require GSE::Installation; require GSE::InstallationAdapter;
GSE::InstallationAdapter::configure(run_dir => $run_dir);
my %request = (home_id => $home_id, management_home => $mgmt, game_key => $key, rsync_source => $source,
  exec_folder_path => '', exec_path => '', precmd => '', postcmd => '', files_to_lock_unlock => '', protected_files => '', install_mode => 'install');
my ($job, $code, $msg) = GSE::Installation::accept_job(%request);
if (!$job) { print JSON::PP->new->encode({ state => 'rejected', error_code => $code, error => $msg }); exit 0; }
GSE::Installation::run_job($job);
my ($rec) = GSE::Installation::read_status($home_id, $job->{id});
print JSON::PP->new->encode({ state => $rec->{state}, error_code => $rec->{error_code}, error => $rec->{error_message}, bytes => $rec->{bytes_transferred} });
'''

def rsync_list(path):
    r = subprocess.run(["timeout", "60", "rsync", "--list-only", REPO + path], capture_output=True, text=True)
    return r.returncode == 0, [l.split(None, 4) for l in r.stdout.splitlines()]

def folders(path):
    ok, rows = rsync_list(path)
    return [r[4] for r in rows if ok and len(r) == 5 and r[0].startswith("d") and r[4] != "."]

def total_size(path):
    r = subprocess.run(["timeout", "120", "rsync", "-r", "--stats", "--list-only", REPO + path], capture_output=True, text=True)
    m = re.search(r"Total file size: ([\d,]+)", r.stdout)
    return int(m.group(1).replace(",", "")) if m else None

def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--agent-dir", required=True, help="folder that holds GSE/Installation.pm (AgentScripts/ for the Windows agent)")
    ap.add_argument("--os", choices=("linux", "windows"), default="linux")
    ap.add_argument("--max-mb", type=int, default=600, help="skip folders bigger than this (default 600)")
    ap.add_argument("--only", default="", help="comma list of area/key, e.g. mods/metamod,tools/spunkybot")
    ap.add_argument("--list-only", action="store_true")
    ap.add_argument("--work-dir", default="")
    a = ap.parse_args()
    lib = a.agent_dir
    if not os.path.isfile(os.path.join(lib, "GSE", "Installation.pm")):
        sys.exit("no GSE/Installation.pm under " + lib)
    work = a.work_dir or tempfile.mkdtemp(prefix="rsync_matrix_")
    only = {x for x in a.only.split(",") if x}
    items = [(area, key) for area in ("games", "mods", "tools") for key in folders(area + "/")]
    if only:
        items = [i for i in items if "%s/%s" % i in only]
    results, n = [], 20000
    for area, key in items:
        path = "%s/%s/%s/" % (area, key, a.os)
        has_os = bool(folders("%s/%s/" % (area, key)) and a.os in folders("%s/%s/" % (area, key)))
        if not has_os:
            results.append((area, key, "NO %s FOLDER" % a.os.upper(), None, None)); continue
        size = total_size(path)
        if a.list_only:
            results.append((area, key, "LISTED", size, None)); continue
        if size is not None and size > a.max_mb * 1e6:
            results.append((area, key, "SKIPPED (over %d MB)" % a.max_mb, size, None)); continue
        n += 1
        home, run = os.path.join(work, "home%d" % n), os.path.join(work, "run%d" % n)
        os.makedirs(home); os.makedirs(run)
        t = time.time()
        r = subprocess.run(["timeout", "900", "perl", "-e", PERL, lib, run, str(n), home, key, REPO + path], capture_output=True, text=True)
        try:
            rec = json.loads(r.stdout.strip().splitlines()[-1])
        except Exception:
            rec = {"state": "no result", "error": (r.stderr or r.stdout)[-120:]}
        good = rec.get("state") == "completed" and size is not None and int(rec.get("bytes") or 0) == size
        verdict = "OK" if good else ("%s %s %s" % (rec.get("state"), rec.get("error_code") or "", rec.get("error") or "")).strip()
        results.append((area, key, verdict, size, round(time.time() - t, 1)))
        shutil.rmtree(home, ignore_errors=True)
    width = max([len("%s/%s" % (r[0], r[1])) for r in results] + [10])
    for area, key, verdict, size, secs in results:
        print("%-*s %-8s %s%s" % (width, "%s/%s" % (area, key), a.os, verdict, "" if size is None else "   (%.1f MB%s)" % (size / 1e6, "" if secs is None else ", %.1fs" % secs)))
    bad = [r for r in results if r[2] not in ("OK", "LISTED") and not r[2].startswith(("NO ", "SKIPPED"))]
    print("\n%d ok, %d failed, %d skipped, %d without a %s folder" % (
        sum(r[2] == "OK" for r in results), len(bad), sum(r[2].startswith("SKIPPED") for r in results),
        sum(r[2].startswith("NO ") for r in results), a.os))
    if not a.work_dir:
        shutil.rmtree(work, ignore_errors=True)
    sys.exit(1 if bad else 0)

if __name__ == "__main__":
    main()
