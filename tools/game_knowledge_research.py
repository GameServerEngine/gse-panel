#!/usr/bin/env python3
"""Inventory, coverage and safe research bookkeeping for GSE game knowledge.

This tool never executes downloaded content.  Network acquisition is deliberately
opt-in and limited to HTTPS URLs in the checked-in source manifest.  The checked-in
facts remain the customer-facing source; raw downloads belong in an operator supplied
directory outside the web root.
"""
from __future__ import annotations
import argparse, hashlib, json, re, sys, time
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urlparse
from urllib.request import Request, urlopen
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
XML_DIR = ROOT / "modules/config_games/server_configs"
FACT_DIR = ROOT / "knowledge/games"
DOC_DIR = ROOT / "modules/billing/docs"
STATE_DIR = ROOT / "knowledge/research"
REPORT = ROOT / "knowledge/coverage.json"
MANIFEST = ROOT / "knowledge/research/sources.json"
PLACEHOLDER = {"", "unknown", "unverified", "todo", "tbd", "example", "placeholder"}

def now(): return datetime.now(timezone.utc).replace(microsecond=0).isoformat()
def load_json(path, default):
    try: return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError): return default
def save_json(path, value):
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(path.suffix + ".tmp")
    tmp.write_text(json.dumps(value, indent=2, sort_keys=True) + "\n", encoding="utf-8")
    tmp.replace(path)

def xml_inventory():
    out = {}
    errors = []
    for path in sorted(XML_DIR.glob("*.xml")):
        try:
            root = ET.parse(path).getroot()
            key = (root.findtext("game_key") or "").strip()
            if not key: errors.append({"file": path.name, "error": "missing game_key"}); continue
            base = re.sub(r"_(?:win|linux)(?:32|64)?$", "", key)
            platforms = []
            os_node = root.find("os")
            if os_node is None: platforms = ["linux", "windows"]
            else: platforms = sorted({n.tag for n in os_node if n.tag in {"linux", "windows"}})
            item = out.setdefault(base, {"game_key": base, "variants": [], "source_files": []})
            item["variants"].append({"game_key": key, "platforms": platforms, "source_file": path.name})
            item["source_files"].append(path.name)
        except ET.ParseError as exc: errors.append({"file": path.name, "error": str(exc)})
    return out, errors

def evidence_count(value):
    if isinstance(value, dict):
        return sum(evidence_count(v) for v in value.values())
    if isinstance(value, list): return sum(evidence_count(v) for v in value)
    return 0

def fact_quality(facts):
    fields = ["ports", "parameters", "config_files", "logs", "scripting", "players", "admin", "known_problems", "resources"]
    populated = sum(bool(facts.get(f)) for f in fields)
    sources = [s for s in facts.get("sources", []) if isinstance(s, dict) and s.get("url") and s.get("checked")]
    placeholder = facts.get("name", "").strip().lower() in PLACEHOLDER
    schema2 = facts.get("schema") == 2
    return {"populated_categories": populated, "category_total": len(fields), "source_count": len(sources),
            "evidence_items": evidence_count({f: facts.get(f) for f in fields}), "placeholder": placeholder,
            "complete": schema2 and bool(sources) and populated >= 3 and not placeholder}

def coverage():
    inventory, errors = xml_inventory()
    rows, facts_keys = [], set()
    for path in sorted(FACT_DIR.glob("*/facts.json")):
        facts = load_json(path, {})
        key = facts.get("game_key", path.parent.name); facts_keys.add(key)
        if key not in inventory: inventory.setdefault(key, {"game_key": key, "variants": [], "source_files": []})
        q = fact_quality(facts)
        rows.append({"game_key": key, "name": facts.get("name", key), "xml_variants": len(inventory.get(key, {}).get("variants", [])), **q})
    for key, item in sorted(inventory.items()):
        if key not in facts_keys:
            rows.append({"game_key": key, "name": key, "xml_variants": len(item["variants"]), "populated_categories": 0, "category_total": 9, "source_count": 0, "evidence_items": 0, "placeholder": False, "complete": False})
    rows.sort(key=lambda r: r["game_key"])
    return {"schema": 1, "generated_at": now(), "inventory": {"xml_files": len(list(XML_DIR.glob("*.xml"))), "game_families": len(inventory), "facts_files": len(facts_keys), "xml_errors": errors},
            "summary": {"complete": sum(r["complete"] for r in rows), "partial_or_missing": sum(not r["complete"] for r in rows), "placeholder": sum(r["placeholder"] for r in rows), "source_records": sum(r["source_count"] for r in rows)}, "games": rows}

def fetch_source(url, raw_dir):
    parsed = urlparse(url)
    if parsed.scheme != "https" or not parsed.hostname: raise ValueError("only HTTPS sources are allowed")
    manifest = load_json(MANIFEST, {"sources": []})
    allowed = {urlparse(x.get("url", "")).hostname for x in manifest.get("sources", [])}
    if parsed.hostname not in allowed: raise ValueError("host is not in sources.json")
    request = Request(url, headers={"User-Agent": "GSE-knowledge-research/1.0"})
    with urlopen(request, timeout=15) as response:
        body = response.read(2_000_001)
    if len(body) > 2_000_000: raise ValueError("source exceeds 2 MB limit")
    digest = hashlib.sha256(body).hexdigest()
    target = Path(raw_dir).resolve() / digest
    target.parent.mkdir(parents=True, exist_ok=True); target.write_bytes(body)
    return {"url": url, "sha256": digest, "retrieved_at": now(), "bytes": len(body), "path": str(target)}

def main():
    p = argparse.ArgumentParser(description=__doc__); sub = p.add_subparsers(dest="cmd", required=True)
    for name in ("coverage", "validate", "index", "all", "resume"): sub.add_parser(name)
    r = sub.add_parser("research"); r.add_argument("game_key"); r.add_argument("--refresh", action="store_true"); r.add_argument("--raw-dir", default="/var/lib/gse-knowledge/raw")
    imp = sub.add_parser("offline-import", help="validate an operator-provided normalized JSON facts file"); imp.add_argument("path")
    args = p.parse_args()
    if args.cmd == "offline-import":
        data = load_json(Path(args.path), {})
        if not isinstance(data, dict) or data.get("schema") != 1 or not data.get("game_key"):
            print("offline import requires schema 1 and game_key", file=sys.stderr); return 2
        print(json.dumps({"ok": True, "game_key": data["game_key"], "source_count": len(data.get("sources", []))})); return 0
    if args.cmd in {"coverage", "validate", "index", "all", "resume"}:
        report = coverage(); save_json(REPORT, report); print(json.dumps(report["summary"], sort_keys=True)); return 0 if not report["inventory"]["xml_errors"] else 1
    inventory, _ = xml_inventory(); state_path = STATE_DIR / (args.game_key + ".json"); state = load_json(state_path, {"game_key": args.game_key, "status": "pending", "sources": [], "updated_at": None})
    if args.game_key not in inventory and not (FACT_DIR / args.game_key / "facts.json").is_file(): print("unknown game key", file=sys.stderr); return 2
    state.update({"status": "ready_for_research", "updated_at": now(), "inventory": inventory.get(args.game_key, {})})
    if args.refresh: state["refresh_requested_at"] = now()
    save_json(state_path, state); print(json.dumps(state, indent=2)); return 0
if __name__ == "__main__": sys.exit(main())
