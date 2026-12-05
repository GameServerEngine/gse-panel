#!/usr/bin/env python3
"""Read-only stdio MCP-compatible adapter for the checked-in GSE facts.

The process has no shell, network, write, agent or RCON capability. Run it locally
under the Ask AI/LLM user's process supervisor; do not expose stdio through HTTP.
"""
import json, sys
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
FACTS = ROOT / "knowledge/games"
REPORT = ROOT / "knowledge/coverage.json"

def facts(key):
    path = FACTS / key / "facts.json"
    if not path.is_file(): return None
    try: return json.loads(path.read_text())
    except (OSError, ValueError): return None
def result(req, value=None, error=None):
    out = {"jsonrpc":"2.0", "id":req.get("id")}
    if error:
        out["error"] = {"code": -32602, "message": error}
    else:
        out["result"] = value
    return out
def main():
    for line in sys.stdin:
        try: req=json.loads(line); method=req.get("method", "")
        except ValueError: continue
        if method == "initialize": value={"protocolVersion":"2024-11-05", "capabilities":{"tools":{}}, "serverInfo":{"name":"gse-knowledge","version":"1"}}
        elif method == "tools/list": value={"tools":[
          {"name":"search_knowledge","description":"Search normalized facts by text and optional game key.","inputSchema":{"type":"object","properties":{"query":{"type":"string"},"game_key":{"type":"string"}},"required":["query"]}},
          {"name":"get_game_profile","description":"Return one game's evidence-aware profile.","inputSchema":{"type":"object","properties":{"game_key":{"type":"string"}},"required":["game_key"]}},
          {"name":"coverage","description":"Return measured inventory and completeness counts.","inputSchema":{"type":"object"}}]}
        elif method == "tools/call":
            name=(req.get("params") or {}).get("name"); args=(req.get("params") or {}).get("arguments") or {}
            if name == "get_game_profile": value=facts(str(args.get("game_key",""))) or {"error":"game not found"}
            elif name == "coverage": value=json.loads(REPORT.read_text()) if REPORT.is_file() else {"error":"run coverage first"}
            elif name == "search_knowledge":
                needle=str(args.get("query","" )).lower(); key=str(args.get("game_key","")); hits=[]
                for path in sorted(FACTS.glob("*/facts.json")):
                    if key and path.parent.name != key: continue
                    data=facts(path.parent.name); text=json.dumps(data, ensure_ascii=False).lower()
                    if needle and needle not in text: continue
                    hits.append({"game_key":data.get("game_key"),"name":data.get("name"),"sources":data.get("sources",[]),"profile":data})
                    if len(hits)>=10: break
                value={"hits":hits,"count":len(hits),"note":"Results are read-only and may be incomplete; use source records and evidence markers."}
            else: print(json.dumps(result(req,error="unknown tool")), flush=True); continue
        elif method == "notifications/initialized": continue
        else: print(json.dumps(result(req,error="unsupported method")), flush=True); continue
        print(json.dumps(result(req,value)), flush=True)
if __name__ == "__main__": main()
