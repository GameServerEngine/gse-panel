#!/usr/bin/env python3
"""Read-only stdio MCP adapter for checked-in game knowledge."""
import json, sys
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
FACTS = ROOT / "knowledge/games"
REPORT = ROOT / "knowledge/coverage.json"
SOURCES = ROOT / "knowledge/research/sources.json"

def facts(key):
    path = FACTS / key / "facts.json"
    if not path.is_file(): return None
    try: return json.loads(path.read_text())
    except (OSError, ValueError): return None
def sources():
    try: return json.loads(SOURCES.read_text())
    except (OSError, ValueError): return {}
def valid(value):
    return isinstance(value, str) and 0 < len(value) <= 120 and all(ord(c) >= 32 for c in value)
def result(req, value=None, error=None):
    out = {"jsonrpc":"2.0", "id":req.get("id")}
    if error: out["error"] = {"code":-32602, "message":error}
    else: out["result"] = value
    return out
def main():
    for line in sys.stdin:
        try: req=json.loads(line); method=req.get("method","")
        except (ValueError, TypeError): continue
        if method == "initialize": value={"protocolVersion":"2024-11-05","capabilities":{"tools":{}},"serverInfo":{"name":"gse-knowledge","version":"2"}}
        elif method == "notifications/initialized": continue
        elif method == "tools/list": value={"tools":[
          {"name":"search_knowledge","inputSchema":{"type":"object","properties":{"query":{"type":"string"},"game_key":{"type":"string"}},"required":["query"]}},
          {"name":"get_game_profile","inputSchema":{"type":"object","properties":{"game_key":{"type":"string"}},"required":["game_key"]}},
          {"name":"list_game_frameworks","inputSchema":{"type":"object"}},
          {"name":"lookup_api_symbol","inputSchema":{"type":"object","properties":{"framework":{"type":"string"},"symbol":{"type":"string"}},"required":["framework","symbol"]}},
          {"name":"lookup_error","inputSchema":{"type":"object","properties":{"game_key":{"type":"string"},"error":{"type":"string"}},"required":["game_key","error"]}},
          {"name":"get_source","inputSchema":{"type":"object","properties":{"game_key":{"type":"string","maxLength":81},"source_id":{"type":"string","maxLength":120}},"required":["game_key","source_id"]}},
          {"name":"coverage","inputSchema":{"type":"object"}}]}
        elif method == "tools/call":
            name=(req.get("params") or {}).get("name"); args=(req.get("params") or {}).get("arguments") or {}
            if name == "get_game_profile": value=facts(str(args.get("game_key",""))) or {"error":"game not found"}
            elif name == "coverage": value=json.loads(REPORT.read_text()) if REPORT.is_file() else {"error":"run coverage first"}
            elif name == "get_source":
                profile=facts(str(args.get("game_key",""))); records=profile.get("source_records", {}) if profile else {}
                value=records.get(args.get("source_id"), {"error":"source not found"}) if valid(args.get("source_id")) and valid(args.get("game_key")) else {"error":"bounded game_key and source_id required"}
            elif name == "list_game_frameworks": value={"frameworks":[],"note":"No substantial framework corpus is checked in; existing MCP has no corpus acquisition."}
            elif name in ("lookup_api_symbol","lookup_error"): value={"error":"exact lookup not found"}
            elif name == "search_knowledge":
                needle=str(args.get("query","")).lower(); key=str(args.get("game_key","")); hits=[]
                for path in sorted(FACTS.glob("*/facts.json")):
                    if key and path.parent.name != key: continue
                    data=facts(path.parent.name); text=json.dumps(data,ensure_ascii=False).lower()
                    if needle and needle not in text: continue
                    hits.append({"game_key":data.get("game_key"),"name":data.get("name"),"profile":data})
                    if len(hits)>=10: break
                value={"hits":hits,"count":len(hits),"note":"Read-only and potentially incomplete."}
            else: print(json.dumps(result(req,error="unknown tool")),flush=True); continue
        else: print(json.dumps(result(req,error="unsupported method")),flush=True); continue
        print(json.dumps(result(req,value)),flush=True)
if __name__ == "__main__": main()
