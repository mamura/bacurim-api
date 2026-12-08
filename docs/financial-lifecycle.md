# Financial Lifecycle — API-M3

## Contratos e arquitetura (#175–#181)

API-M2 mantém EconomicEvent (competência), FinancialCommitment (expectativa) e FinancialAccount (local dos recursos). API-M3 acrescenta FinancialRealization (cumprimento) e FinancialMovement (efeito de caixa), sem entidade Transaction paralela. Money BRL escala 2, datas civis estritas e UUIDs públicos são reutilizados.

Valor original do compromisso continua ligado ao reconhecimento econômico. Valor válido pode mudar por ajuste explícito, com motivo/ator/instante, sem reduzir a parcela reconhecida. Saldo pendente = valor válido − realizações válidas; cancelamento zera expectativa pendente sem apagar caixa. Estados: pending, partially_realized, realized, cancelled. Temporal overdue/upcoming só existe com saldo pendente ativo. Competência, vencimento e data efetiva permanecem independentes.

Realização gera exatamente um movimento receipt/in ou payment/out. Os dois registros e a revisão do compromisso/evento são atômicos. Primeira consequência financeira bloqueia PATCH direto do agregado; estorno não remove essa barreira histórica. Estorno cria movimento oposto vinculado ao original, com motivo, ator e data próprios. Realização estornada deixa de compor o realizado válido, mas permanece no histórico. Não há PATCH/DELETE de fatos realizados. Substituição é estorno explícito seguido de nova realização; não há substituição silenciosa.

Cancelamento de compromisso preserva realizações, elimina somente o pendente e registra motivo. Cancelamento do evento com fatos realizados exige estorno explícito prévio; sem realizações válidas, cancela seus compromissos na mesma transação. Transferência exige contas ativas distintas da mesma organização, duas pernas iguais/opostas, sem evento econômico. Tarifas são despesas separadas.

Todas as operações revalidam TenantContext e capacidade pela API-M1; perfil global não amplia papel empresarial. Lock organizacional existente serializa mutações, seguido de leitura/versão do compromisso. Repositórios recebem contexto obrigatório e aplicam escopo SQL e FKs compostas.

## Idempotência e erros

Mutações de caixa/correção exigem Idempotency-Key (UUID) e, quando alteram recurso versionado, version no payload. Chave reservada por organização, ator e impressão canônica da operação; reenvio idêntico retorna a resposta original, mesmo com versão antiga, após reautorizar o ator. Reutilização com conteúdo/ator/operação diferente retorna 409 financial.idempotency_conflict. Rejeições não reservam chave. Resposta e efeitos são confirmados no mesmo commit; sem cache Redis como autoridade.

Erros seguem Problem Details: 404 financial.not_found para referências inexistentes/externas; 409 financial.concurrent_update, financial.balance_exceeded, financial.commitment_cancelled, financial.account_inactive, financial.direction, financial.history_locked e financial.idempotency_conflict. Entrada inválida: 422 financial.invalid ou validação HTTP existente. SQL e bindings não são expostos. Sem retries automáticos que alterem chaves.

## Evolução e limites

Migrations são aditivas; compromissos API-M2 continuam sem realizações e com valor válido igual ao original. Saldo de conta é derivado apenas do ledger, nunca de compromissos. Abertura deve ser explícita, identificável e não pode sobrescrever movimentos históricos; não inferir saldo bancário de ausência de movimentos. Calendário de referência deve ser explícito e preservar o fallback UTC da API-M2 até configuração empresarial.

Não há regras de parcelas/recorrência (API-M4), conciliação, distribuição ao proprietário, tarifa implícita, frontend ou edição arbitrária de saldo.

## Gate de dependências em 08/12/2026

A auditoria detectou 18 advisories novos no Laravel 12.71.0. Atualização corretiva restrita a laravel/framework 12.74.0, sem alterar composer.json ou ignorar avisos. Os demais pacotes/metadados foram preservados; a auditoria e as regressões são executadas novamente.

## Persistência (#182–#186)

financial_realizations e financial_movements possuem FKs compostas por empresa, par verificado no commit e proteção PostgreSQL contra UPDATE/DELETE. Índices cobrem compromisso e conta/data. A transação autorizada envolve também o commit para converter falhas SQL inesperadas sem encadear bindings. Migrations aditivas mantêm compromissos e eventos API-M2 consultáveis. Valor válido é separado do valor original; realizado é derivado de realizações sem movimento compensatório. financial_operations conserva o resultado confirmado por chave/ator/organização no mesmo commit, sem expiração automática.

## Pagamentos e recebimentos REST (#187–#191)

Prefixo: /api/v1/organizations/{organization}. Mesma sessão, Origin e CSRF da API-M1. POSTs exigem Idempotency-Key UUID; owner/admin/member escrevem, viewer somente consulta.

| Método | Caminho | Contrato |
| --- | --- | --- |
| POST | /financial-commitments/{commitment}/receipts | Receivable; entrada |
| POST | /financial-commitments/{commitment}/payments | Payable; saída |
| GET | /financial-realizations | Lista paginada |
| GET | /financial-realizations/{realization} | Histórico, inclusive reversed |
| GET | /financial-commitments/{commitment}/realizations | Histórico do compromisso |
| POST | /economic-events/immediate | Evento + compromisso + realização integral atômicos |

Payload de realização: {"account_public_id":"UUID","amount":"40.00","effective_date":"2026-12-08","version":1}. Resposta 201 com public_id, commitment_public_id, movement_public_id, amount, currency, effective_date, autoria e instante; commitment contém o saldo/estado/versão resultantes daquela operação. Replay devolve esse snapshot, não um estado posterior.

Listagens usam data/links/meta, filter[commitment_public_id], filter[effective_from/to], sort=effective_date,amount,created_at (prefixo - descendente), page/per_page; desempate por ID interno não exposto. Compromissos preservam expected_amount e acrescentam valid_amount/realized_amount; status e temporal_status são derivados, podendo temporal_status ser null quando quitado/cancelado.

Operação à vista usa os campos normais de criação do evento e acrescenta settlement: {"account_public_id":"UUID","effective_date":"2026-12-08"}. Retorna event_public_id, commitment_public_id e realization. O endpoint POST /economic-events existente conserva seu contrato de expectativa sem efeitos de caixa.

## Correções, estados e calendário (#192–#197)

| Método | Caminho | Payload |
| --- | --- | --- |
| POST | /financial-commitments/{id}/adjustments | version, valid_amount, due_date opcional, reason |
| POST | /financial-commitments/{id}/cancellation | version, reason |
| POST | /economic-events/{id}/cancellation | version, reason |
| POST | /financial-movements/{id}/reversal | effective_date, reason |
| GET | /financial-commitments/{id}/history | paginação padrão |
| GET | /economic-events/{id}/history | paginação padrão |

Todos os POSTs exigem Idempotency-Key. Ajustes/cancelamentos retornam 200; estorno retorna 201. O valor original e o evento econômico não são reescritos pelo ajuste do valor válido. O novo valor precisa ser positivo e não inferior às realizações reconhecidas. Cancelar compromisso parcialmente realizado elimina o restante previsto e conserva o caixa. Cancelar evento com realizações válidas retorna 409 financial.realizations_require_reversal; o usuário deve estornar explicitamente antes de cancelar o evento e suas dependências.

Estorno integral de receipt/payment cria movimento oposto de mesmo valor/conta, ligado por reverses_public_id; motivo/ator/data próprios. Não se estorna um estorno nem se compensa duas vezes o mesmo original. A leitura da realização acrescenta reversed; a barreira histórica do evento permanece após estorno. Substituição exige estorno e nova realização explícitos, sem API genérica de edição do ledger.

O calendário empresarial usa financial.organization_timezones[organization_public_id], configuração confiável de implantação, sem aceitar fuso no payload financeiro. O fallback UTC preserva o comportamento API-M2; reference_date explicita o dia utilizado. Não existe cadastro de preferências empresariais presumido. Quitados/cancelados retornam temporal_status null. Histórico paginado preserva motivo e autoria e remove IDs internos das revisões publicadas.

## Transferências, abertura e saldo (#198–#202)

| Método | Caminho | Contrato |
| --- | --- | --- |
| POST | /financial-transfers | source_account_public_id, destination_account_public_id, amount, effective_date |
| GET | /financial-transfers | Lista paginada por contas/período |
| GET | /financial-transfers/{id} | Identidade e duas pernas correlacionadas |
| GET | /financial-movements | Lista paginada e filtrada |
| GET | /financial-movements/{id} | Fato original/compensatório |
| GET | /financial-accounts/{id}/movements | Histórico da conta, inclusive inativa |
| GET | /financial-accounts/{id}/balance | Saldo e reference_date empresarial |
| POST | /financial-accounts/{id}/opening-balance | amount, direction in/out, effective_date, reason |

POSTs exigem Idempotency-Key e retornam 201. Transferências exigem contas ativas distintas do mesmo tenant e montante positivo; as pernas são verificadas por constraints adiadas. Não criam evento econômico e não embutem tarifa. Não há bloqueio presumido por saldo negativo: o domínio não aprovou uma regra de cheque especial.

A API-M2 não possuía saldo de abertura. Foi acrescentada inicialização explícita, única e imutável, inclusive com amount "0". Direction out representa abertura negativa; ausência de abertura mantém balance null/source unavailable, sem presumir saldo bancário zero. A data de abertura não pode ser posterior ao primeiro movimento já registrado. Montante não nulo gera um único movimento opening; zero registra a confirmação sem movimento fictício. Não é um endpoint de edição arbitrária do saldo.

Saldo disponível = soma exata de entradas − saídas com data efetiva até reference_date. Inclui abertura uma vez e todos os movimentos compensatórios; não exclui o original e soma estorno simultaneamente, evitando compensação dupla. Movimentos futuros ficam no histórico, mas não no saldo atual. Saldos são strings assinadas, inclusive negativos e totais maiores que o limite de um movimento. Compromissos pendentes não alteram saldo.

Movimentos: filter[account_public_id], filter[source_public_id], filter[direction], filter[origin], filter[effective_from/to]. Transferências: filter[source_account_public_id], filter[destination_account_public_id], filter[effective_from/to]. Ambas aceitam sort=effective_date,amount,created_at, prefixo -, desempate determinístico e paginação data/links/meta. Origin distingue receipt, payment, transfer, reversal e opening. A correção de uma transferência é feita por uma nova transferência explícita; o endpoint de reversal é reservado a receipt/payment, sem apagar as duas pernas.

## Validação integrada e rollout (#203–#207)

A suíte utiliza o PostgreSQL exclusivo bacurim_test, sem fixtures de produção. LifecycleConcurrencyTest usa duas conexões/processos reais esperando o mesmo lock organizacional, com barreira observada em pg_stat_activity. Cobre duas realizações, mesma chave, ajuste/cancelamento contra realização, estorno contra realização e replay de transferência. LifecycleCommitFailureTest injeta falha adiada no commit real, fora do wrapper de RefreshDatabase: nenhuma gravação, revisão ou chave permanece e a exceção não contém cadeia SQL. As classes que reconstruem esquema validam explicitamente o banco exclusivo antes de migrate:fresh; não removem fatos imutáveis pelo caminho da aplicação.

LifecycleAuthorizationTest cobre owner/admin/member/viewer nas novas operações, Consultant entre empresas, UUIDs externos, FK cruzada, revogação antes de replay, chave conhecida por outro ator e CSRF. Os cenários integrados preservam competência e histórico, incluem rollback da segunda perna de transferência, estorno e auditoria, e somas monetárias sem float. A suíte completa mantém regressões API-M0/M1/M2, PHPStan e regras arquiteturais.

Rollout local: migrations aditivas de lifecycle e transfers; nenhum registro API-M2 recebe realização ou abertura presumida. É preciso confirmar opening-balance explicitamente para obter saldo disponível. Nenhum catálogo adicional ou movimentação de dados existentes é criado pelo deploy. Não usar migrate:fresh no ambiente local de desenvolvimento ou produção.

WEB-M3 deve preservar a mesma chave enquanto resolve uma resposta incerta e renovar version após conflito com nova decisão do usuário. Reenvio precisa repetir payload/ator/operação; alterações exigem chave nova. Desabilitar edição direta de eventos com editable=false; usar operações explícitas e mostrar original/estorno, motivo, saldo válido, realizado, pendente e referência temporal separadamente. Não somar saldos null como zero nem interpretar vencimento como pagamento.

Limites: configuração de fuso ainda é confiável por implantação; não há editor de preferências da empresa. Saldo depende da abertura informada e não é conciliação bancária. O lock por organização prioriza consistência e pode limitar paralelismo; testes não medem carga. Consultas por agregado ainda podem gerar consultas adicionais. Idempotência é retida no banco sem expiração automática e requer estratégia operacional de retenção compatível com o histórico. Não houve pentest externo, frontend, filas de produção, parcela/recorrência da API-M4 ou publicação em produção.

Integração por navegador: CORS permite explicitamente Idempotency-Key, preservando a lista exata de origens e credenciais da API-M1. O preflight não cria sessão e não autoriza origens semelhantes.
