#!/usr/bin/env python3
"""Isolated local release rehearsal; never connects to development/production databases."""
import argparse
import datetime
import hashlib
import http.cookiejar
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import ssl
import subprocess
import tarfile
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

REPO = Path(__file__).resolve().parent.parent
BASE = "https://api-bacurim.homolog.test:8443"
ORIGIN = "https://web-bacurim.homolog.test:8443"
CANDIDATE = "bacurim-api:0.8.0-rc.1"
BASELINE = "bacurim-api:0.7.0-rehearsal"
BASELINE_SHA = "0c39884b2d548869689ac8774fb0da2352b18092"
parser = argparse.ArgumentParser()
parser.add_argument("--state", type=Path, help="Existing state only for non-destructive final verification")
parser.add_argument("--verify-only", action="store_true")
parser.add_argument("--exercise-recovery", action="store_true", help="Repeat non-destructive backup/restore and compatible artifact rollback")
parser.add_argument("--resume-provisioning", action="store_true", help="Resume infrastructure before any identities have been created")
args = parser.parse_args()
state = args.state.resolve() if args.state else Path(tempfile.mkdtemp(prefix="bacurim-homologation-"))
state.mkdir(mode=0o700, parents=True, exist_ok=True)
os.chmod(state, 0o700)
env_path = state / "runtime.env"
certs = state / "certs"
certs.mkdir(mode=0o700, exist_ok=True)
environment = os.environ.copy()
environment.update(API_IMAGE=CANDIDATE, RELEASE_ENV=str(env_path), RELEASE_CERTS=str(certs))
token_file = state/"metrics-token"
environment["RELEASE_METRICS_TOKEN"] = str(token_file)
compose = ["docker", "compose", "-f", str(REPO / "deploy/compose.homologation.yml")]
evidence = {"release": "v0.8.0-rc.1", "scope": "isolated local Docker", "baseline_source": BASELINE_SHA, "checks": {}}

def run(command, *, data=None, capture=True):
    result = subprocess.run(command, input=data, stdout=subprocess.PIPE if capture else None, stderr=subprocess.PIPE, env=environment, cwd=REPO)
    if result.returncode:
        # No environment or HTTP credentials in diagnostics.
        raise RuntimeError("Command failed: " + " ".join(command[:4]) + "\n" + result.stderr.decode(errors="replace")[-1500:])
    return result.stdout if capture else b""

def dc(*command, data=None):
    return run(compose + list(command), data=data)

def sql(query, database="bacurim"):
    return dc("exec", "-T", "postgres", "psql", "-U", "bacurim", "-d", database, "-At", "-c", query).decode().strip()

if not args.verify_only and not args.resume_provisioning:
    if env_path.exists():
        raise RuntimeError("Use a fresh state directory; rehearsal never resets an existing database.")
    # This project must never reuse an existing installation.
    existing = run(["docker", "ps", "-a", "--filter", "label=com.docker.compose.project=bacurim-homologation", "--format", "{{.ID}}"]).strip()
    if existing:
        raise RuntimeError("Existing homologation detected. Use --state PATH --verify-only; no data was reset.")
    password = secrets.token_urlsafe(32)
    token = secrets.token_urlsafe(48)
    import base64
    values = {
        "APP_NAME": "Bacurim", "APP_ENV": "staging", "APP_DEBUG": "false",
        "APP_KEY": "base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
        "APP_URL": BASE, "DB_CONNECTION": "pgsql", "DB_HOST": "postgres", "DB_PORT": "5432",
        "DB_DATABASE": "bacurim", "DB_USERNAME": "bacurim", "DB_PASSWORD": password,
        "POSTGRES_DB": "bacurim", "POSTGRES_USER": "bacurim", "POSTGRES_PASSWORD": password,
        "REDIS_HOST": "redis", "REDIS_PORT": "6379", "REDIS_PREFIX": "homologation_",
        "SESSION_DRIVER": "redis", "SESSION_DOMAIN": ".homolog.test", "SESSION_ENCRYPT": "true",
        "SESSION_SAME_SITE": "lax", "CACHE_STORE": "redis", "CACHE_LIMITER": "auth_limits",
        "CORS_ALLOWED_ORIGINS": ORIGIN, "SANCTUM_STATEFUL_DOMAINS": "web-bacurim.homolog.test:8443,api-bacurim.homolog.test:8443",
        "TRUSTED_PROXIES": "10.89.76.2", "OPERATIONS_TOKEN": token,
        "LOG_CHANNEL": "stderr", "LOG_LEVEL": "warning", "HOMOLOGATION_PASSWORD": secrets.token_urlsafe(32),
    }
    env_path.write_text("".join(k+"="+v+"\n" for k,v in values.items()))
    os.chmod(env_path, 0o600)
    run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "14", "-subj", "/CN=api-bacurim.homolog.test", "-addext", "subjectAltName=DNS:api-bacurim.homolog.test", "-keyout", str(certs/"tls.key"), "-out", str(certs/"tls.crt")])
    os.chmod(certs/"tls.key", 0o600)
    # Build the previous source revision with the same packaging recipe, not a retagged candidate.
    context = state / "baseline"
    context.mkdir()
    archive = run(["git", "archive", BASELINE_SHA])
    archive_file = state/"baseline.tar"
    archive_file.write_bytes(archive)
    with tarfile.open(archive_file) as handle:
        handle.extractall(context, filter="data")
    shutil.copytree(REPO/"deploy", context/"deploy", dirs_exist_ok=True)
    shutil.copyfile(REPO/".dockerignore", context/".dockerignore")
    run(["docker", "build", "-f", str(context/"deploy/Dockerfile"), "--build-arg", "RELEASE_VERSION=v0.7.0-rehearsal", "-t", BASELINE, str(context)])
    run(["docker", "build", "-f", "deploy/Dockerfile", "--build-arg", "RELEASE_VERSION=v0.8.0-rc.1", "-t", CANDIDATE, "."])
else:
    values = dict(line.split("=",1) for line in env_path.read_text().splitlines() if "=" in line)
if not args.verify_only:
    if (state/"identities.json").exists():
        raise RuntimeError("Identities already provisioned; use --verify-only.")
    token_file.write_text(values["OPERATIONS_TOKEN"])
    os.chmod(token_file, 0o644)
    dc("up", "-d", "--wait", "--wait-timeout", "90")
    dc("exec", "-T", "api", "php", "deploy/check-runtime.php")
    dc("exec", "-T", "api", "php", "artisan", "migrate", "--force")
    seeded = json.loads(dc("exec", "-T", "api", "php", data=(REPO/"deploy/seed-homologation.php").read_bytes()))
    (state/"identities.json").write_text(json.dumps(seeded))
else:
    seeded = json.loads((state/"identities.json").read_text())

token_file.write_text(values["OPERATIONS_TOKEN"])
os.chmod(token_file, 0o644)

# Resolve only this synthetic hostname; preserve Host, SNI and certificate verification.
original_getaddrinfo = socket.getaddrinfo
def local_resolve(host, *a, **kw):
    return original_getaddrinfo("127.0.0.1" if host == "api-bacurim.homolog.test" else host, *a, **kw)
socket.getaddrinfo = local_resolve
cookies = http.cookiejar.CookieJar()
client = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPSHandler(context=ssl.create_default_context(cafile=str(certs/"tls.crt"))), urllib.request.HTTPCookieProcessor(cookies))
timings = []

def request(method, path, body=None, expected=200, raw=None, content_type=None, operational=False):
    headers = {"Accept": "application/json", "Origin": ORIGIN}
    if method not in ("GET", "HEAD"):
        headers["Idempotency-Key"] = str(uuid.uuid4())
        for cookie in cookies:
            if cookie.name == "XSRF-TOKEN":
                headers["X-XSRF-TOKEN"] = urllib.parse.unquote(cookie.value)
    if operational:
        headers["Authorization"] = "Bearer " + values["OPERATIONS_TOKEN"]
    data = raw if raw is not None else json.dumps(body).encode() if body is not None else None
    if data is not None:
        headers["Content-Type"] = content_type or "application/json"
    req = urllib.request.Request(BASE+path, data=data, headers=headers, method=method)
    start = time.monotonic()
    try:
        response = client.open(req, timeout=15)
    except urllib.error.HTTPError as failure:
        response = failure
    payload = response.read()
    timings.append(round(time.monotonic()-start, 4))
    if response.code != expected:
        # Problem codes are safe; payloads/headers and request bodies are not logged.
        try:
            code = json.loads(payload).get("code", "")
        except Exception:
            code = ""
        raise RuntimeError(f"{method} {path} returned {response.code}, expected {expected}; code={code}")
    if response.headers.get("Content-Type", "").startswith("application/json") or response.headers.get("Content-Type", "").startswith("application/problem+json"):
        return json.loads(payload) if payload else {}
    return payload.decode()

def login():
    request("GET", "/sanctum/csrf-cookie", expected=204)
    assert all(c.secure for c in cookies), "Cookies must be Secure over TLS"
    request("POST", "/api/v1/auth/login", {"email":"owner@homolog.test","password":values["HOMOLOGATION_PASSWORD"]})
    request("GET", "/api/v1/auth/me")

login()
org = seeded["owner"]["organization"]
base = "/api/v1/organizations/"+org
request("GET", "/api/v1/auth/organizations")
if not args.verify_only:
    categories = request("POST", base+"/financial-categories/initialize", {})["data"]
    category = next(x["public_id"] for x in categories if x["nature"]=="income")
    account = request("POST", base+"/financial-accounts", {"name":"Synthetic bank","type":"bank"}, expected=201)["data"]["public_id"]
    today = datetime.date.today()
    day = today.isoformat()
    request("POST", base+"/financial-accounts/"+account+"/opening-balance", {"amount":"1000.00","direction":"in","effective_date":day,"reason":"Verified synthetic opening"}, expected=201)
    event = request("POST", base+"/economic-events", {"description":"Synthetic scheduled sale","nature":"income","amount":"100.00","competence_date":day,"category_public_id":category,"commitment":{"due_date":day}}, expected=201)["data"]
    request("POST", base+"/economic-events/"+event["public_id"]+"/installment-schedule", {"version":event["version"],"count":2,"first_due_date":day}, expected=201)
    csv = "Description,Amount\nSynthetic import,20.00\n"
    boundary = "bacurim-"+uuid.uuid4().hex
    multipart = ("--"+boundary+'\r\nContent-Disposition: form-data; name="file"; filename="release.csv"\r\nContent-Type: text/csv\r\n\r\n'+csv+"\r\n--"+boundary+"--\r\n").encode()
    batch = request("POST", base+"/imports", raw=multipart, content_type="multipart/form-data; boundary="+boundary, expected=201)["data"]
    mapping = {"columns":{"description":"Description","amount":"Amount"},"defaults":{"nature":"income","category_public_id":category,"competence_date":day,"due_date":day,"account_public_id":account,"effective_date":day},"date_format":"Y-m-d","amount_format":"decimal_dot"}
    request("POST", base+"/imports/"+batch["public_id"]+"/mapping", {"version":1,"mapping":mapping})
    confirmed = request("POST", base+"/imports/"+batch["public_id"]+"/confirmation", {"version":2})["data"]
    assert confirmed["counts"]["confirmed"]==1
    request("POST", base+"/financial-accounts", {"name":"Invalid","type":"invalid"}, expected=422)
request("GET", "/api/v1/organizations/"+seeded["other"]["organization"]+"/forecast", expected=403)
request("GET", base+"/forecast")
month = datetime.date.today().strftime("%Y-%m")
request("GET", base+"/forecast/"+month+"/sources")
start_month = datetime.date.today().replace(day=1).isoformat()
query = "?from="+start_month+"&through="+datetime.date.today().isoformat()
request("GET", base+"/reports/financial-result"+query)
request("GET", base+"/reports/cash-flow"+query)
request("GET", base+"/operations/unknown", expected=404)
request("GET", "/api/v1/operations/ready", operational=True)
metrics = request("GET", "/api/v1/operations/metrics", operational=True)
assert "bacurim_requests_total" in metrics
assert "owner@homolog.test" not in metrics and org not in metrics
evidence["checks"]["https_session_csrf_financial_smoke"] = "passed"
evidence["checks"]["validation_and_tenant_isolation"] = "passed"
evidence["smoke_max_seconds"] = max(timings)

def fingerprint(database="bacurim"):
    # Data-only pg_dump ordering is deterministic for unchanged rows.
    tables = ["users","organizations","organization_memberships","economic_events","financial_commitments","financial_movements","financial_realizations","financial_installment_schedules","financial_import_sources"]
    digest = hashlib.sha256()
    for table in tables:
        rows = sql("SELECT row_to_json(t)::text FROM "+table+" t ORDER BY id", database)
        digest.update((table+"\n"+rows+"\n").encode())
    return digest.hexdigest()

if not args.verify_only or args.exercise_recovery:
    before = fingerprint()
    backup = dc("exec", "-T", "postgres", "pg_dump", "-U", "bacurim", "-d", "bacurim", "-Fc")
    (state/"backup.dump").write_bytes(backup)
    os.chmod(state/"backup.dump", 0o600)
    restore_db = "bacurim_restore_" + uuid.uuid4().hex[:8]
    sql("CREATE DATABASE "+restore_db+" OWNER bacurim")
    dc("exec", "-T", "postgres", "pg_restore", "-U", "bacurim", "-d", restore_db, "--exit-on-error", "--no-owner", data=backup)
    assert fingerprint(restore_db)==before
    evidence["checks"]["backup_restore_data_fingerprint"] = before
    for image in [BASELINE, CANDIDATE]:
        environment["API_IMAGE"] = image
        dc("up", "-d", "--no-deps", "--wait", "--wait-timeout", "90", "api")
        # Nginx gateway points to stable internal API address across recreation.
        request("GET", "/api/v1/health")
        login()
        request("GET", base+"/forecast")
        request("GET", base+"/reports/financial-result"+query)
        assert fingerprint()==before
    evidence["checks"]["rollback_previous_source_and_repromotion"] = "passed; fingerprints unchanged"
    evidence["candidate_image_id"] = run(["docker","image","inspect",CANDIDATE,"--format","{{.Id}}"]).decode().strip()
    evidence["baseline_image_id"] = run(["docker","image","inspect",BASELINE,"--format","{{.Id}}"]).decode().strip()
    # Verify immutable image has no environment files or source control.
    dc("exec","-T","api","sh","-c","test ! -e .env && test ! -d .git && test ! -d tests && test ! -w app")
    evidence["checks"]["artifact_secrets_and_readonly_runtime"] = "passed"
    (state/"evidence.json").write_text(json.dumps(evidence, indent=2)+"\n")
print(json.dumps({"state": str(state), "evidence": evidence}, indent=2))
