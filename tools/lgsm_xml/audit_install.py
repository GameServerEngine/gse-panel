#!/usr/bin/env python3
"""Audit how every game XML is installed (SteamCMD, rsync, manual, legacy) for each platform.

python3 tools/lgsm_xml/audit_install.py --listing LISTING [--lgsm /tmp/LinuxGSM] \
    [--json docs/audits/unified-install-catalog.json] [--markdown docs/audits/unified-install-catalog-DATE.md]

LISTING is a saved `rsync --list-only -r` of rsync://files.vpn.isaserver.net/repository/games/
(plain text or .gz). `--fetch-listing FILE` writes a fresh one. That is the ONLY contact this tool
has with the file server: a read-only listing. It never downloads or writes a file there.

For every XML in modules/config_games/server_configs/ and every platform the effective
configuration is built the way the panel does it (a platform block replaces the root value), then
one class is given:

  Valid SteamCMD, Valid rsync, Manual installation, Legacy compatibility required,
  Invalid or incomplete installer, Missing repository package, Missing platform support.

A directory in the repository is NOT proof that a game is installable: a package counts only
when the expected executable is in the listing.
"""
import argparse
import collections
import gzip
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import xml.etree.ElementTree as ET

sys.path.insert(0, str(Path(__file__).resolve().parent))  # python3 -I does not add the script folder
from game_list import EXISTING, NEW  # noqa: E402

ROOT = Path(__file__).resolve().parents[2]
CONFIG_DIR = ROOT / "modules/config_games/server_configs"
RSYNC_HOST = "files.vpn.isaserver.net"
RSYNC_BASE = "rsync://" + RSYNC_HOST + "/repository/games/"
PLATFORMS = ("linux", "windows")

VALID_STEAM = "Valid SteamCMD"
VALID_RSYNC = "Valid rsync"
MANUAL = "Manual installation"
LEGACY = "Legacy compatibility required"
INVALID = "Invalid or incomplete installer"
NO_PACKAGE = "Missing repository package"
NO_PLATFORM = "Missing platform support"
CLASSES = (VALID_STEAM, VALID_RSYNC, MANUAL, LEGACY, INVALID, NO_PACKAGE, NO_PLATFORM)

# The XML game key and the repository key are not always the same (spec 22.1).
REPO_KEY_ALIASES = {"unreal_tournament": "unreal_tournament_99"}

# Spec 22.1/22.2 decided these by name. Everything else gets a batch from its audit result.
SPEC_BATCH = {"urban_terror_4": "1", "factorio": "1", "etlegacy": "1", "quakeworld": "1",
              "teeworlds": "1", "unreal_tournament": "2", "teamspeak3": "2", "murmur": "2"}

# Games the spec names as having an invalid or fake Steam application ID (spec 21).
KNOWN_INVALID_STEAM_XML = ("factorio", "sinusbot", "minecraft", "spunkybot", "fivem",
                           "urban_terror_4", "bigbrotherbot", "ut3", "terraria")

# Short notes only; "owner to confirm" means nobody checked the redistribution or hosting terms.
LICENSE_NOTES = {
    "urban_terror_4": "Urban Terror 4.3 is freeware (ioquake3 based); the old script downloaded the same full release. Owner to confirm redistribution from the private repository.",
    "factorio": "Factorio headless is a free download from factorio.com but the Factorio EULA applies; owner to confirm redistribution from the private repository.",
    "etlegacy": "ET: Legacy is GPLv3. etmain/pak0.pk3 is the original Wolfenstein: Enemy Territory data (Activision freeware release); owner to confirm hosting terms.",
    "quakeworld": "mvdsv, KTX and QTV are GPL. Only loose id1 files are in the package; no commercial pak files seen in the listing.",
    "teeworlds": "Teeworlds is open source (zlib-style licence); the data folder is under its own free licences.",
    "teamspeak3": "TeamSpeak 3 server: the customer accepts the TeamSpeak licence (license_accepted); commercial hosting may need a TeamSpeak hosting licence. Owner to confirm.",
    "murmur": "Mumble server is BSD licensed.",
    "unreal_tournament": "Unreal Tournament 99 game data is commercial (Epic/Atari); the package carries Maps, Textures, Sounds and Music. Owner to confirm the right to host and redistribute.",
}

DOWNLOAD_WORDS = re.compile(
    r"\b(wget|curl|steamcmd|rsync|git\s+clone|unzip|gunzip|bunzip2|7z|Invoke-WebRequest|certutil)\b"
    r"|\btar\s+-?[a-z]*[xz][a-z]*\b|\bexpand-archive\b", re.I)
HTTP_WORDS = re.compile(r"https?://|ftp://", re.I)


# ---------------------------------------------------------------- repository listing

LISTING_LINE = re.compile(r"^(\S{10})\s+([\d,]+)\s+\d{4}/\d\d/\d\d\s+\d\d:\d\d:\d\d (.*)$")


def read_text(path):
    path = Path(path)
    if path.suffix == ".gz":
        return gzip.open(path, "rt", encoding="utf-8", errors="replace").read()
    return path.read_text(encoding="utf-8", errors="replace")


def fetch_listing(destination):
    """Writes a fresh read-only listing. The arguments are fixed: nothing here can download a file."""
    command = ["rsync", "--list-only", "-r", "rsync://" + RSYNC_HOST + "/repository/games/"]
    result = subprocess.run(command, capture_output=True, text=True, timeout=600, check=False)
    if result.returncode != 0:
        raise ValueError("rsync --list-only failed: " + result.stderr.strip()[:200])
    Path(destination).write_text(result.stdout, encoding="utf-8")


class Repository:
    """The file repository seen only through a listing of games/."""

    def __init__(self, listing_text):
        self.entries = {}
        for line in listing_text.splitlines():
            match = LISTING_LINE.match(line)
            if not match:
                continue
            name = match.group(3).split(" -> ")[0]
            if name == ".":
                continue
            self.entries[name] = match.group(1)[0]  # d directory, - file, l symlink
        self.keys = sorted({name.split("/")[0] for name in self.entries})

    def has_package(self, key, os_name):
        return self.entries.get(key + "/" + os_name) == "d"

    def has_file(self, key, os_name, relative):
        return self.entries.get(key + "/" + os_name + "/" + relative) in ("-", "l")

    def find_by_name(self, key, os_name, filename, depth=3):
        """Files with this name within `depth` folders of the package (to explain a wrong exe path)."""
        prefix = key + "/" + os_name + "/"
        found = []
        for name, kind in self.entries.items():
            inside = name[len(prefix):]
            if name.startswith(prefix) and kind in ("-", "l") and inside.count("/") < depth and inside.split("/")[-1] == filename:
                found.append(inside)
        return sorted(found)


def listing_digest(text):
    return hashlib.sha256(text.encode("utf-8")).hexdigest()


# ---------------------------------------------------------------- rsync source rules (mirror of includes/game_installation.php)

def validate_rsync_source(source, os_name):
    """Returns '' when the source is valid for the OS, otherwise what is wrong."""
    if not source:
        return "rsync_source is missing."
    if not re.fullmatch(r"[\x21-\x7e]+", source) or "%" in source:
        return "rsync_source has spaces, control characters or encoded characters."
    if not source.startswith(RSYNC_BASE):
        return "rsync_source is not on " + RSYNC_HOST + " under games/."
    match = re.fullmatch(r"([A-Za-z0-9][A-Za-z0-9_-]*)/(linux|windows)/", source[len(RSYNC_BASE):])
    if not match:
        return "rsync_source must end with <repository-key>/<linux|windows>/."
    if match.group(2) != os_name:
        return "rsync_source points at the " + match.group(2) + " files but the platform is " + os_name + "."
    return ""


def source_key(source):
    match = re.fullmatch(r"([A-Za-z0-9][A-Za-z0-9_-]*)/(?:linux|windows)/", source[len(RSYNC_BASE):]) if source.startswith(RSYNC_BASE) else None
    return match.group(1) if match else ""


# ---------------------------------------------------------------- effective XML configuration

def text_of(parent, tag):
    node = parent.find(tag) if parent is not None else None
    return None if node is None else (node.text or "").strip()


def pick(root, platform, tag):
    """Platform value if the platform block has the tag, otherwise the root value (like apply_os_block)."""
    if platform is not None and platform.find(tag) is not None:
        return text_of(platform, tag)
    return text_of(root, tag)


def platform_blocks(root):
    """Returns (has_os_section, {os_name: element}) for the platforms the XML supports."""
    section = root.find("os")
    blocks = {}
    if section is not None:
        for name in PLATFORMS:
            if section.find(name) is not None:
                blocks[name] = section.find(name)
    return (section is not None and len(section) > 0), blocks


def effective_mods(root, platform):
    mods_node = platform.find("mods") if platform is not None and platform.find("mods") is not None else root.find("mods")
    mods = []
    for mod in (mods_node.findall("mod") if mods_node is not None else []):
        mods.append({"mod": mod.get("key") or text_of(mod, "name") or "",
                     "installer_name": text_of(mod, "installer_name"),
                     "installer_login": text_of(mod, "installer_login")})
    return mods


def is_steam_app_id(value):
    return bool(value) and re.fullmatch(r"[1-9][0-9]{0,9}", value) is not None


def protected_candidates(root, platform):
    """Paths that look like customer data: config files, text-replace and custom-field targets, console log."""
    paths = []
    # configuration_files exists only inside the <os> platform blocks; the other tags may also be set at the root.
    targets = [(platform, "configuration_files/file")] if platform is not None else []
    for tag in ("replace_texts/text/filepath", "custom_fields/field/filepath", "console_log"):
        targets += [(scope, tag) for scope in [root] + ([platform] if platform is not None else [])]
    for scope, tag in targets:
        for node in scope.findall(tag):
            value = (node.text or "").strip()
            if value and "%" not in value and not value.startswith("/") and value not in paths:
                paths.append(value)
    return paths


def script_summary(root, platform):
    summary = {}
    for tag in ("pre_install", "post_install"):
        text = pick(root, platform, tag) or ""
        words = sorted({m.group(0).lower() for m in DOWNLOAD_WORDS.finditer(text)})
        summary[tag] = {"present": bool(text.strip()), "download_or_extract": bool(words) or bool(HTTP_WORDS.search(text)), "commands": words}
    return summary


def lgsm_names():
    names = {}
    for short, keys in EXISTING.items():
        for key in keys:
            names[key] = short
    for short, value in NEW.items():
        names[value[0]] = short
    return names


def lgsm_appid(lgsm_dir, short):
    """appid from a LinuxGSM checkout, '' when LinuxGSM lists the game without a Steam app."""
    if not lgsm_dir or not short:
        return None
    config = Path(lgsm_dir) / "lgsm/config-default/config-lgsm" / (short + "server") / "_default.cfg"
    if not config.is_file():
        return None
    match = re.search(r'^appid="?(\d*)"?', config.read_text(encoding="utf-8", errors="replace"), re.M)
    return match.group(1) if match else ""


# ---------------------------------------------------------------- one platform row

def expected_executable(root, platform):
    if platform is not None and platform.find("exe") is not None:
        exe = text_of(platform, "exe")
    else:
        exe = text_of(root, "server_exec_name")
    exe = (exe or "").strip()
    if exe.startswith("./"):
        exe = exe[2:]
    location = (pick(root, platform, "exe_location") or "").strip("/")
    relative = (location + "/" + exe) if location else exe
    return exe, re.sub(r"/+", "/", relative)


def repository_status(repo, keys, os_name, relative, exe):
    """Which repository key has a package for this OS, and whether the executable is really in it."""
    for key in keys:
        if repo.has_package(key, os_name):
            found = repo.has_file(key, os_name, relative) if relative else False
            return {"key": key, "package": True, "executable_verified": found,
                    "executable_elsewhere": [] if found or not exe else repo.find_by_name(key, os_name, exe.split("/")[-1])}
    return {"key": None, "package": False, "executable_verified": False, "executable_elsewhere": []}


def classify(installer, source, os_name, mods, scripts, repo_state):
    """Returns (class, reasons)."""
    if installer == "rsync":
        problem = validate_rsync_source(source, os_name)
        if problem:
            return INVALID, [problem]
        return _classify_declared_rsync(source_key(source), repo_state)
    if installer in ("steamcmd", "steam"):
        bad = [m["mod"] or "(unnamed)" for m in mods if not is_steam_app_id(m["installer_name"])]
        if not mods:
            return INVALID, ["No mod entries, so there is no Steam application ID."]
        if bad:
            return INVALID, ["Mod(s) without a positive numeric Steam application ID: " + ", ".join(bad)]
        return VALID_STEAM, []
    if installer:
        return LEGACY, ["Custom installer value '" + installer + "' runs the old script path."]
    if scripts["pre_install"]["download_or_extract"] or scripts["post_install"]["download_or_extract"]:
        return LEGACY, ["No installer tag; the game files come from a pre/post-install script download."]
    return MANUAL, ["No installer tag and no script that downloads game files."]


def _classify_declared_rsync(key, repo_state):
    if not repo_state["package"]:
        return NO_PACKAGE, ["No games/" + key + "/<os>/ folder in the repository listing."]
    if not repo_state["executable_verified"]:
        return INVALID, ["The expected executable is not in the repository package listing."]
    return VALID_RSYNC, []


def proposal(installer_class, row, repo_state, os_name):
    """Proposed method (text) and the source it would use. Never applied by this tool."""
    key = repo_state["key"]
    source = RSYNC_BASE + key + "/" + os_name + "/" if key else ""
    if installer_class in (VALID_STEAM, VALID_RSYNC):
        return "keep", ""
    if key and repo_state["executable_verified"]:
        return "rsync", source
    if key and repo_state["package"]:
        return "package exists but the XML executable is not in it; fix the XML exe or the package", ""
    if installer_class == INVALID and row["installer"] in ("steamcmd", "steam"):
        return "find the official Steam dedicated-server ID or obtain a repository package", ""
    if installer_class == NO_PACKAGE:
        return "obtain the repository package, or remove the rsync declaration", ""
    if installer_class == LEGACY:
        return "keep the legacy script until a repository package or official Steam ID exists", ""
    return "manual installation; needs a repository package to automate", ""


def batch_for(game_key, installer_class, row, repo_state):
    if game_key in SPEC_BATCH:
        return SPEC_BATCH[game_key]
    if installer_class in (VALID_STEAM, VALID_RSYNC):
        return "-" if not row["steam_mismatch"] else "5"
    if row["installer"] == "rsync":
        return "2"
    if row["installer"] in ("steamcmd", "steam"):
        return "3"
    if repo_state["executable_verified"]:
        return "4"
    return "6"


def steam_differs(installer, lgsm_id, ids):
    """True when LinuxGSM knows the game with another Steam app ID, or as a game without Steam."""
    if installer not in ("steamcmd", "steam") or lgsm_id is None or not ids:
        return False
    return lgsm_id == "" or lgsm_id not in ids


def platform_row(xml_name, root, os_name, has_os, blocks, repo, lgsm_dir):
    game_key = text_of(root, "game_key")
    platform = blocks.get(os_name)
    supported = platform is not None or not has_os
    base = {"xml": xml_name, "game_key": game_key, "game_name": text_of(root, "game_name"), "platform": os_name}
    if not supported:
        base.update({"supported": False, "class": NO_PLATFORM, "reasons": ["The XML has no " + os_name + " block."]})
        return base
    installer = pick(root, platform, "installer") or ""
    source = pick(root, platform, "rsync_source") or ""
    exe, relative = expected_executable(root, platform)
    keys = [source_key(source)] if source_key(source) else [REPO_KEY_ALIASES.get(game_key, game_key)]
    state = repository_status(repo, [k for k in keys if k], os_name, relative, exe)
    mods = effective_mods(root, platform)
    scripts = script_summary(root, platform)
    short = lgsm_names().get(game_key)
    agent_appid = lgsm_appid(lgsm_dir, short)
    ids = sorted({m["installer_name"] for m in mods if m["installer_name"]})
    base.update({
        "supported": True,
        "architecture": (platform.get("arch") if platform is not None else None) or "unspecified",
        "installer": installer or "none",
        "rsync_source": source, "rsync_protect": pick(root, platform, "rsync_protect") or "",
        "steam_app_ids": ids, "steam_login": sorted({m["installer_login"] for m in mods if m["installer_login"]}),
        "steam_mods": mods,
        "linuxgsm_id": short, "linuxgsm_appid": agent_appid,
        "steam_mismatch": steam_differs(installer, agent_appid, ids),
        "expected_executable": relative, "executable_name": exe,
        "repository": state, "scripts": scripts, "lock_files": (pick(root, platform, "lock_files") or "").split(),
        "protect_candidates": protected_candidates(root, platform),
        "license_note": LICENSE_NOTES.get(game_key, "not assessed"),
    })
    base["class"], base["reasons"] = classify(installer, source, os_name, mods, scripts, state)
    base["effective"] = True
    base["proposed_method"], base["proposed_source"] = proposal(base["class"], base, state, os_name)
    base["batch"] = batch_for(game_key, base["class"], base, state)
    base["known_invalid_steam_xml"] = xml_name[:-4] in KNOWN_INVALID_STEAM_XML
    return base


# ---------------------------------------------------------------- whole catalog

def audit_catalog(repo, lgsm_dir=None, config_dir=CONFIG_DIR):
    rows = []
    files = sorted(Path(config_dir).glob("*.xml"))
    for file in files:
        root = ET.parse(file).getroot()
        has_os, blocks = platform_blocks(root)
        for os_name in PLATFORMS:
            rows.append(platform_row(file.name, root, os_name, has_os, blocks, repo, lgsm_dir))
    return files, rows


def summarize(files, rows):
    effective = [r for r in rows if r["supported"]]
    by_class = collections.Counter(r["class"] for r in rows)
    installers = collections.Counter(r["installer"] for r in effective)
    return {"xml_files": len(files), "effective_configurations": len(effective),
            "platform_rows": len(rows), "missing_platform_support": by_class[NO_PLATFORM],
            "effective_installers": dict(sorted(installers.items())),
            "classification": {name: by_class[name] for name in CLASSES},
            "batches": dict(sorted(collections.Counter(r["batch"] for r in effective).items())),
            "known_invalid_steam_xml": list(KNOWN_INVALID_STEAM_XML)}


def unused_packages(repo, rows):
    """Repository packages (key/os) that no supported XML platform uses."""
    used = {(r["repository"]["key"], r["platform"]) for r in rows if r["supported"] and r["repository"]["package"]}
    return [key + "/" + os_name for key in repo.keys for os_name in PLATFORMS
            if repo.has_package(key, os_name) and (key, os_name) not in used]


def build_report(listing_text, listing_name, captured, lgsm_dir=None, config_dir=CONFIG_DIR):
    repo = Repository(listing_text)
    files, rows = audit_catalog(repo, lgsm_dir, config_dir)
    unused = unused_packages(repo, rows)
    return {"listing": {"file": listing_name, "captured": captured, "sha256": listing_digest(listing_text), "repository_keys": len(repo.keys)},
            "summary": summarize(files, rows), "repository_packages_not_used": unused, "rows": rows}


# ---------------------------------------------------------------- human summary

def markdown(report):
    summary, rows = report["summary"], report["rows"]
    out = ["# Unified installation catalog audit", "",
           "Generated by `tools/lgsm_xml/audit_install.py` from the repository listing captured " + report["listing"]["captured"] +
           " (`" + report["listing"]["file"] + "`, sha256 `" + report["listing"]["sha256"][:16] + "`). Machine-readable data: `unified-install-catalog.json`.",
           "A repository folder is not proof of installability: a package counts only when the expected executable is in the listing.",
           "Steam IDs are cross-checked against a LinuxGSM checkout where LinuxGSM covers the game; they are NOT verified against SteamCMD.", "",
           "## Counts", "",
           "- XML files: %d" % summary["xml_files"],
           "- Effective platform configurations: %d (spec: 339). Platforms the XML does not support: %d." % (summary["effective_configurations"], summary["missing_platform_support"]),
           "- Effective installers: " + ", ".join("%s %d" % kv for kv in summary["effective_installers"].items()),
           "", "| Classification | Platforms |", "|---|---:|"]
    out += ["| %s | %d |" % kv for kv in summary["classification"].items()]
    out += ["", "## Batches (spec 22.2)", "", "| Batch | Effective configurations |", "|---|---:|"]
    out += ["| %s | %d |" % kv for kv in summary["batches"].items()]
    out += ["", "## The nine XMLs with invalid Steam IDs (spec 21)", "", "| XML | Platform | Class | Installer | Steam ID(s) | Repository package | Proposal |", "|---|---|---|---|---|---|---|"]
    for row in rows:
        if row.get("known_invalid_steam_xml") and row["supported"]:
            out.append("| %s | %s | %s | %s | %s | %s | %s |" % (row["xml"], row["platform"], row["class"], row["installer"], ", ".join(row["steam_app_ids"]) or "-",
                                                             _package_text(row), row["proposed_method"]))
    out += ["", "## Steam IDs that differ from LinuxGSM (to review, an empty LinuxGSM appid means LinuxGSM does not use Steam for it)", "", "| XML | Platform | Catalog ID | LinuxGSM appid |", "|---|---|---|---|"]
    out += ["| %s | %s | %s | %s |" % (r["xml"], r["platform"], ", ".join(r["steam_app_ids"]), r["linuxgsm_appid"])
            for r in rows if r.get("steam_mismatch")]
    out += ["", "## Every configuration that is not a plain valid SteamCMD or rsync definition", "",
            "| XML | Platform | Class | Installer | Batch | Package | Proposal |", "|---|---|---|---|---|---|---|"]
    for row in rows:
        if row["supported"] and row["class"] not in (VALID_STEAM, VALID_RSYNC):
            out.append("| %s | %s | %s | %s | %s | %s | %s |" % (row["xml"], row["platform"], row["class"], row["installer"], row["batch"], _package_text(row), row["proposed_method"]))
    out += ["", "## Repository packages no XML platform uses", "", ", ".join(report["repository_packages_not_used"]) or "none", ""]
    return "\n".join(out)


def _package_text(row):
    state = row["repository"]
    if not state["package"]:
        return "none"
    return state["key"] + (" (exe verified)" if state["executable_verified"] else " (exe NOT in package)")


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--listing", type=Path, help="saved rsync --list-only -r listing of games/ (.txt or .gz)")
    parser.add_argument("--fetch-listing", type=Path, help="write a fresh listing to this file (read-only rsync --list-only) and exit")
    parser.add_argument("--captured", default="unknown", help="date the listing was captured")
    parser.add_argument("--lgsm", type=Path, help="LinuxGSM checkout for the Steam ID cross-check")
    parser.add_argument("--json", type=Path)
    parser.add_argument("--markdown", type=Path)
    args = parser.parse_args()
    try:
        if args.fetch_listing:
            fetch_listing(args.fetch_listing)
            return 0
        if not args.listing:
            raise ValueError("--listing is required (use --fetch-listing first to capture one)")
        report = build_report(read_text(args.listing), args.listing.name, args.captured, args.lgsm)
        if args.json:
            args.json.write_text(json.dumps(report, indent=1, sort_keys=True) + "\n")
        if args.markdown:
            args.markdown.write_text(markdown(report) + "\n")
        print(json.dumps(report["summary"], indent=2))
        return 0
    except (OSError, ValueError, ET.ParseError, subprocess.SubprocessError) as error:
        print(json.dumps({"verified": False, "error": str(error)}), file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main())
