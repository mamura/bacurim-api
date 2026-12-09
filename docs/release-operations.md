# API-M8 — Release e operação

Artefato candidato: **v0.8.0-rc.1**. Contrato HTTP permanece /api/v1. PHP 8.3, PostgreSQL 18.6, Redis 7; dependências PHP travadas no composer.lock. O Dockerfile de release vive em deploy/, dentro do repositório da API, e não altera o Docker de desenvolvimento compartilhado. PHP-FPM e Nginx respondem no mesmo container na porta 80. O proxy termina TLS.

## Artefato e configuração

Build: docker build -f deploy/Dockerfile --build-arg RELEASE_VERSION=v0.8.0-rc.1 -t bacurim-api:0.8.0-rc.1 .
Promover por digest/ID conferido, nunca reconstruir silenciosamente uma tag já aprovada. Registrar revisão do código, ID de imagem e versão no registro de release. O ensaio local usa uma tag candidata mutável durante o desenvolvimento; o ID efetivamente ensaiado está em release-evidence.json.

A imagem não inclui .env, .git, testes, vendor do host, arquivos importados nem backups. composer install usa --no-dev e lock. Processo www-data, filesystem somente leitura, cap_drop ALL e no-new-privileges; somente /tmp, storage e bootstrap/cache são graváveis. Não há bind mount do código. Os logs de acesso omitem query string, corpo, cookies e headers. Mantêm método, caminho, status e tempo; UUIDs no caminho são identificadores, não credenciais. A aplicação mantém os redatores já existentes de log e Problem Details sanitizado.

Injetar somente em runtime: APP_KEY (base64 de 32 bytes), DB_PASSWORD, OPERATIONS_TOKEN (aleatório ≥32 caracteres), credenciais dos serviços externos e, onde aplicável, REDIS_PASSWORD. APP_ENV=staging/production; APP_DEBUG=false; APP_URL=https://...; DB_CONNECTION=pgsql/DB_PORT=5432; SESSION_DRIVER=redis, SESSION_ENCRYPT=true, SESSION_DOMAIN apropriado e cookie Secure. CORS_ALLOWED_ORIGINS e SANCTUM_STATEFUL_DOMAINS devem conter apenas frontends aprovados com porta correta. TRUSTED_PROXIES deve conter IP/CIDR explícito do proxy, nunca *. TLS 1.2/1.3; certificado válido e HSTS no proxy.

Executar php deploy/check-runtime.php antes de liberar tráfego; falha lista apenas nomes de configuração, nunca valores. O domínio e certificado de homologação local não são para produção. Em produção, usar secret manager e Redis/PG privados/autenticados; o compose isolado não substitui o provisionamento da infraestrutura produtiva.

## Ensaio reproduzível autorizado

Executar python3 deploy/rehearse.py no WSL com Docker. Gera diretório próprio /tmp/bacurim-homologation-* (0700), runtime.env/backup (0600), certificado local com SAN e senha sintética. Não altera .env, hosts, Traefik, compose ou bancos de desenvolvimento. Projeto Docker exclusivo bacurim-homologation, porta TLS somente 127.0.0.1:8443, PG/Redis sem portas publicadas. A subnet isolada 10.89.76.0/24 deve estar livre; todos os serviços têm endereço definido para evitar colisão com alocação automática.

O script recusa reutilizar uma instalação existente ou apagar dados. --resume-provisioning --state PATH só retoma infraestrutura antes do provisionamento de identidades; --verify-only --state PATH repete smoke de leitura/autenticação sem criar dados financeiros. Não executar provisionamento sintético contra produção. seed-homologation.php não é copiado para a imagem; só entra por stdin no ensaio e exige ambiente/URL/senha de homologação exatos.

O smoke verifica certificado (sem --insecure), sessão/cookies Secure, CSRF real, login, organizações, categorias, conta/abertura, evento/parcelas, upload/mapeamento/confirmação de importação com realização, relatórios e projeção, validação 422 e acesso estrangeiro 403. Usa dados sintéticos separados; nunca imprime senha, chave, token, cookie ou payload financeiro.

## Migração e recuperação

Antes: backup pg_dump -Fc, verificar espaço, PostgreSQL e locks, registrar versão atual/quantidades. Executar artisan migrate --force como etapa explícita, separada do processo web. Não usar migrate:fresh, migrate:refresh ou rollback destrutivo com dados reais. As quatro novas migrações desta rodada são aditivas de estruturas futuras/importação/distribuições; expansão de CHECK/origem é compatível com registros manuais existentes.

Rollback da aplicação: interromper novas escritas, apontar API_IMAGE ao digest anterior compatível e recriar somente api; verificar health/readiness, sessão, indicadores, origens e integridade. Manter schema expandido. A imagem anterior precisa entender origens já persistidas; o ensaio usa API-M7 (todas as novas origens conhecidas), não uma versão anterior ao M4. Não voltar ao código pré-importação após gravar origens import/recurrence.

Se houver corrupção ou alteração de schema incompatível: manter tráfego de escrita bloqueado, restaurar backup em banco novo, validar FKs/restrições e fingerprint de fatos, conferir o ponto de recuperação e só então trocar conexão. Recuperação de backup perde escritas posteriores; reconciliar antes de reabrir. Não apagar banco original. O ensaio restaura bacurim_restore e compara conteúdo ordenado das tabelas de identidade e fatos, depois troca candidato → código anterior → candidato e verifica fingerprint inalterado. Revisar retenção/criptografia/cópia externa e ensaiar restauração periodicamente; a cópia local do ensaio não oferece retenção produtiva.

## Operação e observabilidade

/api/v1/health é liveness sem detalhes. /api/v1/operations/ready e /metrics exigem Bearer de monitoramento dedicado; ausência/inválido/desabilitado retorna 404. Ready consulta PG e Redis de sessão/cache, responde 503 sanitizado se indisponível. Não usar esse Bearer para login de usuários. Restrinja também a rede do monitoramento.

Métricas Prometheus globais: bacurim_requests_total, bacurim_failures_total (5xx) e bacurim_request_duration_seconds_sum. Não há rótulo por pessoa, organização, URL ou dado financeiro. Contadores Redis podem reiniciar após limpeza/perda de cache; rate trata reset. Falha de telemetria não altera resultado de operação financeira. Duração é média observada, não percentil; o smoke local é validação funcional, não promessa de capacidade.

deploy/prometheus.yml coleta a API a cada 15s usando arquivo de token restrito; deploy/alerts.yml define indisponibilidade 2min, 5xx >1%/5min e duração média >1s/10min. Prometheus isolado publica somente 127.0.0.1:9099. Validar regras com promtool e conferir targets/rules. Destino de notificação externo e escala de plantão dependem da infraestrutura produtiva; não são inventados pelo ensaio. Alertas ficam visíveis no Prometheus local. Falha de ready/scrape impede go; perda de backup/restauração testada também.

## Checklist de liberação

Responsável pela decisão de promoção produtiva: mantenedor mamura. Execução automatizada local: Codex neste chat em 09/12/2026. Escopo aprovado: homologação Docker local isolada. Produção ainda requer domínio/certificado/infra e destino operacional aprovados.

- [x] Artefato candidato versionado; ID e revisão anterior identificados.
- [x] Testes de unidade, integração, arquitetura, segurança/tenant e concorrência com PG real.
- [x] Pint, PHPStan, composer validate e auditoria de dependências; CI obrigatório no head da PR.
- [x] Segredos fora do artefato, configuração segura, TLS/cookies e erros sanitizados.
- [x] Smoke integrado, backup/restauração e rollback/re-promoção com dados íntegros.
- [x] OpenAPI e documentação de M4/M5/M6/M7 versionados; origens/qualidade/valores sem arredondamento.
- [x] Métricas e regras de alerta configuradas e verificadas no ambiente isolado.
- [x] Critério go: todos os checks, smoke e fingerprints passam; no-go/rollback: readiness/CI falha, erro de tenant, divergência monetária, perda de dados ou regressão crítica.

Pós-deploy: conferir versão pronta e ID de imagem, login/CSRF e organização autorizada; consulta de caixa/resultado/projeção e paginação de origens; ausência de 5xx; coleta de métricas e backups. Se qualquer critério falhar, bloquear escritas e aplicar o procedimento acima.

Integração WEB: autenticação continua por sessão; organização deve vir da lista autorizada. WEB de parcelas/recorrências usa UUID por comando e version por entidade; importação exige revisão/confirmação explícita e mostra warnings; indicadores/projeção distinguem null de zero, disponibilidade parcial, competência de caixa e origens manuais/importadas/recorrentes/prévias. Não assumir que eventos cancelados apagam fatos realizados. Evitar recomputar dinheiro com float no frontend. Releases WEB correspondentes devem consumir contratos da API-M4 a API-M7 antes de expor seus fluxos; não há mudança incompatível de URL de login existente.

## Contratos

[OpenAPI 0.8.0-rc.1](openapi.json) é o inventário validado das rotas públicas, autenticação, erros e schemas das novas operações. Os documentos por módulo mantêm exemplos e regras completas, inclusive contratos anteriores. Para regenerar: docker compose exec -T api php artisan route:list --json | python3 bacurim-api/deploy/export-openapi.py a partir da raiz compartilhada.

## Evidência registrada em 09/12/2026

[Resultado do ensaio](release-evidence.json): 671 testes/3.893 asserções, auditoria sem advisories, smoke TLS e isolamento aprovados, backup restaurado com fingerprint idêntico, rollback/re-promoção aprovados e Prometheus coletando com três regras válidas. Migração adicional em banco novo com dados manuais legados preservou integralmente os registros das 20 tabelas anteriores. Reprodução: python3 deploy/verify-upgrade.py PATH_DO_ESTADO. O estado e o backup local ficam em /tmp/bacurim-homologation-8shfrm7j no WSL, fora do Git; contêm apenas dados sintéticos e segredos temporários. Evidência não constitui deploy produtivo nem ensaio de carga.
