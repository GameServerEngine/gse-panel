#!/usr/bin/env python3
"""Compare a freshly fetched LinuxGSM website list with XMLs and an optional read-only DB snapshot.

python3 tools/lgsm_xml/audit_catalog.py [--snapshot HOST-CATALOG.json] [--reference SAVED-LIST.json]
Default: retrieve https://linuxgsm.com/servers/ now. --reference is explicitly an offline dated audit.
Never silently substitute the local import mapping when the website cannot be reached.
"""
import argparse
from datetime import datetime, timezone
from html.parser import HTMLParser
import json
from pathlib import Path
import re
import sys
from urllib.request import Request, urlopen
import xml.etree.ElementTree as ET

from game_list import EXISTING, NEW


class ServerLinks(HTMLParser):
    def __init__(self):
        super().__init__()
        self.href = None
        self.parts = []
        self.games = {}

    def handle_starttag(self, tag, attrs):
        if tag == "a":
            self.href = dict(attrs).get("href", "")
            self.parts = []

    def handle_data(self, data):
        if self.href is not None:
            self.parts.append(data)

    def handle_endtag(self, tag):
        if tag != "a" or self.href is None:
            return
        match = re.search(r"/servers/([a-z0-9]+)server/?(?:[?#].*)?$", self.href)
        if match:
            short = match.group(1)
            title = " ".join(" ".join(self.parts).split())
            title = re.sub(r"\s*" + re.escape(short) + r"server\s*$", "", title).strip()
            self.games[short] = title
        self.href = None


def fetch_reference():
    request = Request("https://linuxgsm.com/servers/", headers={"User-Agent": "Game-catalog-audit/1.0"})
    with urlopen(request, timeout=30) as response:
        html = response.read(4 * 1024 * 1024).decode("utf-8")
    parser = ServerLinks()
    parser.feed(html)
    advertised = re.search(r"(\d+)\s+game servers", html, re.I)
    if not parser.games or (advertised and len(parser.games) != int(advertised.group(1))):
        raise ValueError("Website list could not be fully parsed; no catalog-completeness claim is possible")
    return {"source": "https://linuxgsm.com/servers/", "retrieved_at": datetime.now(timezone.utc).isoformat(), "games": parser.games}


def audit(reference, root, snapshot=None):
    mapping = dict(EXISTING)
    mapping.update({key: [value[0]] for key, value in NEW.items()})
    configs = {}
    invalid = {}
    for file in sorted((root / "modules/config_games/server_configs").glob("*.xml")):
        try:
            xml = ET.parse(file).getroot()
            key = xml.findtext("game_key")
            configs[key] = (file, xml)
        except ET.ParseError as error:
            invalid[file.name] = str(error)
    verified = bool(snapshot and snapshot.get("database_verified"))
    database = snapshot.get("database", {}) if verified else {}
    admin_ids = {int(i) for row in snapshot.get("admin_catalog", []) for i in row.get("variant_ids", [row["home_cfg_id"]])} if verified else set()
    storefront_ids = {int(i) for row in snapshot.get("storefront", []) for i in row.get("variant_ids", [row["home_cfg_id"]])} if verified else set()
    artwork = {row["xml_file"]: row for row in snapshot.get("artwork", {}).get("configurations", [])} if snapshot else {}
    xml_states = {row["xml_file"]: row for row in snapshot.get("xml", [])} if snapshot else {}
    rows = []
    for short, name in sorted(reference["games"].items()):
        keys = mapping.get(short, [])
        if not keys:
            rows.append({"linuxgsm_id": short, "linuxgsm_name": name, "game_key": None, "xml_file": None, "missing_mapping": True})
        for key in keys:
            found = configs.get(key)
            file, xml = found if found else (None, None)
            dbrows = database.get(file.name, []) if file else []
            ids = {int(row["home_cfg_id"]) for row in dbrows}
            offers = [row for row in snapshot.get("offers", []) if int(row["home_cfg_id"]) in ids] if verified else []
            decisions = [row for row in snapshot.get("availability", []) if int(row["home_cfg_id"]) in ids] if verified else []
            linux = xml.find("os/linux") if xml is not None else None
            windows = xml.find("os/windows") if xml is not None else None
            rows.append({"linuxgsm_id": short, "linuxgsm_name": name, "game_key": key,
                         "xml_file": file.name if file else None,
                         "linux_block": linux is not None,
                         "linux_executable": (linux.findtext("exe") or xml.findtext("server_exec_name")) if linux is not None else None,
                         "windows_block": windows is not None,
                         "xml_schema_valid": (xml_states[file.name]["error"] == "") if file and file.name in xml_states else None,
                         "imported": bool(ids) if verified else None,
                         "database_ids": sorted(ids) if verified else None,
                         "admin_catalog": bool(ids & admin_ids) if verified else None,
                         "image": artwork.get(file.name, {}).get("matched_image") if file else None,
                         "valid_image": artwork.get(file.name, {}).get("valid") if file else None,
                         "commercial_offer": bool(offers) if verified else None,
                         "enabled_offer": any(int(row["enabled"]) for row in offers) if verified else None,
                         "storefront": bool(ids & storefront_ids) if verified else None,
                         "purchasable": any(row["orderable"] for row in decisions) if verified else None,
                         "availability_reasons": decisions if verified else None,
                         "installation_tested": "no verified installation evidence recorded",
                         "runtime_tested": "no verified runtime evidence recorded"})
    missing = sorted({row["linuxgsm_id"] for row in rows if not row.get("xml_file") or not row.get("linux_block") or not row.get("linux_executable") or row.get("xml_schema_valid") is False})
    summary = {"linuxgsm_games": len(reference["games"]), "matching_linuxgsm_games": len(reference["games"]) - len(missing),
               "missing_or_no_linux": missing, "mapped_xml_rows": len(rows), "database_verified": verified}
    for field in ["imported", "admin_catalog", "commercial_offer", "enabled_offer", "storefront", "purchasable", "valid_image"]:
        summary["missing_" + field] = (sorted({row["linuxgsm_id"] for row in rows if row.get(field) is False})
                                             if (snapshot if field == "valid_image" else verified) else None)
    return {"reference": {k: v for k, v in reference.items() if k != "games"}, "summary": summary, "games": rows,
            "invalid_xml": invalid, "mapping_not_currently_listed": sorted(set(mapping) - set(reference["games"]))}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--reference", type=Path)
    parser.add_argument("--snapshot", type=Path)
    parser.add_argument("--save-reference", type=Path)
    args = parser.parse_args()
    try:
        reference = json.loads(args.reference.read_text()) if args.reference else fetch_reference()
        reference["audit_mode"] = "offline dated reference" if args.reference else "live website retrieval"
        if args.save_reference:
            args.save_reference.write_text(json.dumps(reference, indent=2) + "\n")
        snapshot = json.loads(args.snapshot.read_text()) if args.snapshot else None
        report = audit(reference, Path(__file__).resolve().parents[2], snapshot)
        print(json.dumps(report, indent=2))
        return 1 if report["summary"]["missing_or_no_linux"] else 0
    except (OSError, ValueError) as error:
        print(json.dumps({"verified": False, "error": str(error), "source": "https://linuxgsm.com/servers/"}), file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main())
