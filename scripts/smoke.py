"""Run after docker compose up --build -d. Tests the authorized local demo only."""
import json, time, urllib.request
BASE = "http://127.0.0.1:8088/api"
def api(path, method="GET", data=None):
    req=urllib.request.Request(BASE+path, data=json.dumps(data).encode() if data is not None else None, method=method, headers={"Accept":"application/json","Content-Type":"application/json"})
    with urllib.request.urlopen(req, timeout=10) as r: return json.load(r)
assert api("/health")["status"]=="ok"
apps=api("/apps")
demo=next(a for a in apps if a["mode"]=="real" and a["base_url"]=="http://demo-api:8080")
routes=api(f"/apps/{demo['id']}/discover","POST",{})["endpoints"]
assert any(x["path"]=="/api/products" and x["method"]=="GET" for x in routes)
demo=next(a for a in api("/apps") if a["id"]==demo["id"])
endpoint=next(e for e in demo["endpoints"] if e["path"]=="/api/products" and e["method"]=="GET")
test=api("/tests","POST",{"application_id":demo["id"],"endpoint_id":endpoint["id"],"vus":5,"duration":15,"profile":"constant","authorized":True})
for _ in range(70):
    item=next((x for x in api("/tests") if x["id"]==test["id"]),None)
    if item and item["status"] in ("completed","failed","cancelled"):
        print(item)
        assert item["status"]=="completed",item
        assert item["rps"] is not None and float(item["rps"])>0,item
        assert item["p95"] is not None,item
        break
    time.sleep(1)
else: raise AssertionError("k6 test timed out")
with urllib.request.urlopen("http://127.0.0.1:3000/api/health",timeout=10) as r:
    print("Grafana",json.load(r))
metrics=api("/metrics?minutes=3&app_id="+str(demo["id"]))
assert any(float(m["rps"] or 0)>0 for m in metrics["samples"]),"No real RPS measurements"
print("Smoke test passed")
