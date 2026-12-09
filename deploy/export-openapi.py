#!/usr/bin/env python3
"""Generate the versioned route index from artisan route:list --json (stdin)."""
import json
import re
import sys
from pathlib import Path
root = Path(__file__).resolve().parent.parent
routes = json.load(sys.stdin)
money = {"type":"string", "pattern":r"^(0|[1-9][0-9]{0,15})(\.[0-9]{1,2})?$", "example":"120.30", "description":"BRL; decimal string, never a JSON float; at most two decimal places."}
date = {"type":"string","format":"date"}
uid = {"type":"string","format":"uuid"}
version = {"type":"integer","minimum":1}
def obj(properties, required=()):
    return {"type":"object","properties":properties,"required":list(required),"additionalProperties":False}
template = obj({"description":{"type":"string","maxLength":255},"nature":{"type":"string","enum":["income","cost","expense"]},"amount":money,"category_public_id":uid,"due_days":{"type":"integer","minimum":0,"maximum":366}},["description","nature","amount","category_public_id","due_days"])
candidate = obj({"description":{"type":"string"},"nature":{"type":"string","enum":["income","cost","expense"]},"amount":money,"currency":{"type":"string","enum":["BRL"]},"competence_date":date,"due_date":date,"category_public_id":uid,"account_public_id":uid,"effective_date":date},["description","nature","amount","competence_date","due_date","category_public_id"])
mapping = obj({"columns":{"type":"object","additionalProperties":{"type":"string"}},"defaults":{"type":"object","additionalProperties":{"type":"string"}},"date_format":{"type":"string","enum":["Y-m-d","d/m/Y","excel"]},"amount_format":{"type":"string","enum":["decimal_dot","decimal_comma"]},"category_map":{"type":"object","additionalProperties":uid},"account_map":{"type":"object","additionalProperties":uid}},["columns","date_format","amount_format"])
problem = {"type":"object","required":["type","title","status","detail","instance"],"properties":{"type":{"type":"string"},"title":{"type":"string"},"status":{"type":"integer"},"detail":{"type":"string"},"instance":{"type":"string"},"code":{"type":"string"},"errors":{"type":"object"}}}
schemas = {"Money":money,"Problem":problem,"RecurrenceTemplate":template,"ImportCandidate":candidate,"ImportMapping":mapping}
paths={}
for route in routes:
    path="/"+route["uri"]
    if not(path.startswith("/api/v1/") or path=="/sanctum/csrf-cookie"):
        continue
    methods=[x.lower() for x in route["method"].split("|") if x!="HEAD"]
    for method in methods:
        write=method not in ("get","head")
        authenticated="{organization}" in path or path.endswith(("/me","/organizations","/logout"))
        doc="financial-core.md"
        if "/imports" in path: doc="data-import.md"
        elif "/reports/" in path or "/financial-distributions" in path: doc="financial-reporting.md"
        elif "/forecast" in path: doc="financial-forecast.md"
        elif "/recurrences" in path or "/installment-schedule" in path: doc="future-commitments.md"
        elif "/auth/" in path or "/members" in path: doc="authentication.md"
        operation={"operationId":method+"_"+re.sub(r"[^a-zA-Z0-9]+","_",path).strip("_"),"summary":method.upper()+" "+path,"description":"Tenant is resolved from the path and reauthorized for every request. Monetary values are exact BRL decimal strings. See versioned feature documentation for business rules and complete examples.","externalDocs":{"url":"https://github.com/mamura/bacurim-api/blob/feat/222-release-readiness/docs/"+doc},"parameters":[],"responses":{}}
        operation["security"]=[{"sessionCookie":[]}] if authenticated else []
        if "/operations/" in path:
            operation["security"]=[{"operationsBearer":[]}]
        for name in re.findall(r"{([^}]+)}",path):
            schema={"type":"string","pattern":r"^[0-9]{4}-[0-9]{2}$"} if name=="month" else {"type":"string","enum":["ready","metrics"]} if name=="operation" else uid
            operation["parameters"].append({"name":name,"in":"path","required":True,"schema":schema})
        if authenticated or write:
            operation["parameters"].append({"name":"Origin","in":"header","required":False,"schema":{"type":"string"},"description":"Configured frontend origin, required to establish the stateful SPA session."})
        if write and path!="/sanctum/csrf-cookie":
            operation["parameters"].append({"name":"X-XSRF-TOKEN","in":"header","required":True,"schema":{"type":"string"},"description":"URL-decoded XSRF-TOKEN cookie from GET /sanctum/csrf-cookie; send session cookies too."})
        command=write and any(x in path for x in ("/imports","/recurrences","/installment-schedule","/receipts","/payments","/immediate","/adjustments","/cancellation","/reversal","/opening-balance","/financial-transfers","/financial-distributions"))
        if command:
            operation["parameters"].append({"name":"Idempotency-Key","in":"header","required":True,"schema":uid,"description":"One UUID per logical command. Same key/payload replays; changed payload conflicts."})
        if method=="get" and "/reports/" in path:
            names=["from","through"]+(["account_public_id"] if "/cash-flow" in path else ["category_public_id","nature","compare_from","compare_through"])+["page","per_page"]
            for name in names:
                schema=date if name in ("from","through","compare_from","compare_through") else uid if name.endswith("public_id") else {"type":"integer","minimum":1,"maximum":100 if name=="per_page" else 1000000} if name in ("page","per_page") else {"type":"string","enum":["income","cost","expense"]}
                operation["parameters"].append({"name":name,"in":"query","required":name in ("from","through"),"schema":schema})
        elif method=="get" and (path.endswith("/sources") or path.endswith("/rows")):
            for name in ("page","per_page"):
                operation["parameters"].append({"name":name,"in":"query","schema":{"type":"integer","minimum":1,"maximum":100 if name=="per_page" else 1000000}})
        schema=None
        if write:
            if path.endswith("/login"):
                schema=obj({"email":{"type":"string","format":"email"},"password":{"type":"string","format":"password"}},["email","password"])
            elif path.endswith("/imports"):
                operation["requestBody"]={"required":True,"content":{"multipart/form-data":{"schema":obj({"file":{"type":"string","format":"binary","description":"UTF-8 CSV or XLSX; max 512 KiB, 1000 rows, no formulas/macros."}},["file"])}}}
            elif path.endswith("/mapping"):
                schema=obj({"version":version,"mapping":mapping},["version","mapping"])
            elif "/imports/" in path and method=="patch":
                schema=obj({"version":version,"candidate":candidate,"accept_duplicate":{"type":"boolean"}},["version","candidate"])
            elif path.endswith("/confirmation"):
                schema=obj({"version":version},["version"])
            elif path.endswith("/installment-schedule"):
                part=obj({"amount":money,"due_date":date},["amount","due_date"])
                schema=obj({"version":version,"count":{"type":"integer","minimum":2,"maximum":120},"first_due_date":date,"parts":{"type":"array","minItems":2,"maxItems":120,"items":part}},["version"])
                schema["oneOf"]=[{"required":["count","first_due_date"],"not":{"required":["parts"]}},{"required":["parts"],"not":{"required":["count"]}}]
            elif "/installment-schedules/" in path and path.endswith("/changes"):
                part=obj({"commitment_public_id":uid,"version":version,"valid_amount":money,"due_date":date},["commitment_public_id","version","valid_amount"])
                schema=obj({"parts":{"type":"array","minItems":1,"maxItems":120,"items":part},"reason":{"type":"string","maxLength":255}},["parts","reason"])
            elif path.endswith("/recurrences"):
                schema=obj({"template":template,"starts_on":date,"frequency":{"type":"string","enum":["daily","weekly","monthly","yearly"]},"interval":{"type":"integer","minimum":1,"maximum":12}},["template","starts_on","frequency","interval"])
            elif "/recurrences/" in path and path.endswith("/changes"):
                schema=obj({"version":version,"template":template,"from_date":date,"reason":{"type":"string","maxLength":255}},["version","template","from_date","reason"])
            elif path.endswith("/termination"):
                schema=obj({"version":version},["version"])
            if schema:
                operation["requestBody"]={"required":True,"content":{"application/json":{"schema":schema}}}
        statuses=["200"] if method=="get" else ["200","201","204"]
        for status in statuses:
            operation["responses"][status]={"description":"Successful operation; feature documentation specifies resource or paginated data/links/meta envelope."}
            if status!="204":
                operation["responses"][status]["content"]={"application/json":{"schema":{"type":"object"}}}
        for status in ("401","403","404","409","419","422","429","500","503"):
            operation["responses"][status]={"description":{"401":"Session required","403":"Insufficient active membership permission","404":"Resource not found in authorized scope","409":"Version/idempotency/invariant conflict","419":"CSRF/session expired","422":"Validation failure","429":"Rate limited","500":"Sanitized server failure","503":"Dependency unavailable"}[status],"content":{"application/problem+json":{"schema":{"$ref":"#/components/schemas/Problem"}}}}
        if "/operations/" in path:
            operation["responses"]["200"]["content"]["text/plain"]={"schema":{"type":"string","description":"Prometheus exposition for operation=metrics"}}
        paths.setdefault(path,{})[method]=operation
spec={"openapi":"3.0.3","info":{"title":"Bacurim API","version":"0.8.0-rc.1","description":"Versioned route index and contracts for future commitments, imports, reports and forecast. Existing financial/identity payload examples remain in the linked repository documents. Session authentication with CSRF, no bearer login token. Profiles standard/consultant are independent of membership roles. Read roles: owner/admin/member/viewer; writes require effective financial write capability."},"servers":[{"url":"http://api-bacurim.mamura.test"},{"url":"https://api-bacurim.homolog.test:8443"}],"paths":paths,"components":{"securitySchemes":{"sessionCookie":{"type":"apiKey","in":"cookie","name":"bacurim_api_session"},"operationsBearer":{"type":"http","scheme":"bearer","description":"Dedicated monitoring secret; never an end-user authentication token."}},"schemas":schemas}}
(root/"docs/openapi.json").write_text(json.dumps(spec,ensure_ascii=False,indent=2)+"\n")
print(str(len(paths))+" documented paths")
