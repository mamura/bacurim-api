#!/usr/bin/env python3
"""Rehearse additive migration with legacy manual financial facts in a new staging-only DB."""
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import uuid

root = Path(__file__).resolve().parent.parent
state = Path(sys.argv[1]).resolve()
env = os.environ.copy()
env.update(API_IMAGE="bacurim-api:0.8.0-rc.1", RELEASE_ENV=str(state/"runtime.env"), RELEASE_CERTS=str(state/"certs"), RELEASE_METRICS_TOKEN=str(state/"metrics-token"))
compose = ["docker","compose","-f",str(root/"deploy/compose.homologation.yml")]
database = "bacurim_upgrade_"+uuid.uuid4().hex[:8]
def run(args, data=None):
    p = subprocess.run(compose+args, input=data, stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=env, cwd=root)
    if p.returncode:
        raise RuntimeError("Isolated upgrade rehearsal failed: "+p.stderr.decode(errors="replace")[-1000:])
    return p.stdout
def sql(query):
    return run(["exec","-T","postgres","psql","-U","bacurim","-d",database,"-At","-c",query]).decode().strip()
run(["exec","-T","postgres","psql","-U","bacurim","-d","postgres","-c","CREATE DATABASE "+database+" OWNER bacurim"])
api = ["exec","-T","-e","DB_DATABASE="+database,"api","php"]
paths = [str(p.relative_to(root)) for p in sorted((root/"database/migrations").glob("*.php")) if not p.name.startswith("2026_12_09_")]
run(api+["artisan","migrate","--force"]+["--path="+path for path in paths])
seed = (root/"deploy/seed-homologation.php").read_text()
seed = seed.replace("echo json_encode($results, JSON_THROW_ON_ERROR);", r"""
$owner = $results['owner'];
app(\App\Modules\IdentityAccess\Application\Contracts\PublicApi\TenantJobRunner::class)->run(
    new \App\Modules\IdentityAccess\Application\Contracts\PublicApi\TenantJobIdentity($owner['organization'], $owner['user']),
    \App\Modules\IdentityAccess\Application\Contracts\PublicApi\TenantCapability::WriteFinancial,
    function ($context) {
        $category = app(\App\Modules\Financial\Application\UseCases\ManageFinancialCategories::class)->create($context, 'Legacy income', \App\Modules\Financial\Domain\EconomicNature::Income);
        $account = app(\App\Modules\Financial\Application\UseCases\ManageFinancialAccounts::class)->create($context, 'Legacy account', \App\Modules\Financial\Domain\AccountType::Bank);
        app(\App\Modules\Financial\Application\UseCases\ManageEconomicEvents::class)->create($context, new \App\Modules\Financial\Application\Data\CreateEconomicEventInput('Legacy manual event', \App\Modules\Financial\Domain\EconomicNature::Income, '123.45', '2026-11-01', $category->identity->publicId, '2026-12-15'));
    }
);
echo "Legacy manual financial facts created.";
""")
run(api, seed.encode())
tables = sql("SELECT tablename FROM pg_tables WHERE schemaname='public' AND tablename<>'migrations' ORDER BY tablename").splitlines()
def fingerprint():
    digest=hashlib.sha256()
    for table in tables:
        rows=sql("SELECT row_to_json(t)::text FROM "+table+" t ORDER BY row_to_json(t)::text")
        digest.update((table+"\n"+rows+"\n").encode())
    return digest.hexdigest()
before=fingerprint()
run(api+["artisan","migrate","--force"])
assert fingerprint()==before
assert sql("SELECT count(*) FROM economic_events WHERE origin='manual'")=="1"
result={"database_scope":"new isolated staging database","legacy_tables":len(tables),"existing_facts_fingerprint":before,"additive_migrations":"passed; existing rows unchanged"}
(state/"upgrade-evidence.json").write_text(json.dumps(result,indent=2)+"\n")
print(json.dumps(result))
