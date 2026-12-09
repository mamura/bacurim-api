# Future Commitments — API-M4

Parcelamento divide a expectativa do mesmo evento; recorrência gera eventos independentes. Valores BRL em string, datas civis, TenantContext, autorização, CSRF e Idempotency-Key da API-M3 continuam obrigatórios.

Prefixo /api/v1/organizations/{organization}:

| Método | Caminho | Contrato |
| --- | --- | --- |
| POST | /economic-events/{event}/installment-schedule | version + parts[{amount,due_date}] ou count + first_due_date |
| GET | /installment-schedules/{id} | Estrutura original e compromissos atuais |
| POST | /installment-schedules/{id}/changes | reason + parts[{commitment_public_id,version,valid_amount,due_date?}] |
| POST/GET | /recurrences | Criar/listar regras |
| GET | /recurrences/{id} | Regra e ocorrências correlacionadas |
| POST | /recurrences/{id}/generation | Estender o horizonte de forma repetível |
| POST | /recurrences/{id}/changes | version, from_date, reason, template |
| POST | /recurrences/{id}/termination | version |

São aceitas 2 a 120 parcelas positivas. A distribuição uniforme trabalha em centavos e atribui o resto à última parcela; datas mensais preservam o dia âncora com clamp no fim de cada mês, sem deriva. Distribuições personalizadas devem somar exatamente o valor econômico. A conversão inicial exige evento não realizado, sem ajuste/cancelamento ou parcelamento anterior, e preserva a identidade do compromisso inicial. Mudanças posteriores alteram somente valor válido/vencimento por operação controlada, sem reescrever o plano original. Parcela com qualquer realização histórica, inclusive estornada, é protegida. O lote inteiro é revertido se uma alteração falhar.

Criação de recorrência: starts_on, frequency (daily/weekly/monthly/yearly), interval (1–12), template {description,nature,amount,category_public_id,due_days}. A competência de cada evento é a data da ocorrência; vencimento usa o deslocamento explícito due_days (0–366). O calendário empresarial define 12 meses, do primeiro dia do mês atual ao último do mês +11. Regras com início além desse horizonte aguardam a próxima extensão. Há limite defensivo de 500 ocorrências por janela. A chave única empresa/regra/data e a transação autorizada impedem duplicação sob concorrência.

Uma ocorrência individual usa as operações econômicas e corretivas existentes. Mudanças atuais/futuras usam from_date e atualizam somente ocorrências elegíveis; se houver fato protegido no intervalo, toda a alteração é recusada. O chamador escolhe um corte posterior ou corrige individualmente por operação histórica. Terminação impede novas gerações e preserva todas as ocorrências já materializadas; não cancela compromissos silenciosamente.

Rotina: financial:extend-recurrences ORGANIZATION_UUID ACTOR_UUID, com reautorização da identidade no momento da execução. A implantação configura financial.recurrence_runners para o scheduler diário; ator revogado não recebe privilégio de sistema implícito. A criação de regra já materializa a janela inicial atomicamente.

Testes PostgreSQL cobrem arredondamento, mês bissexto, plano personalizado, rollback, histórico, janela, término, tenant e duas conexões disputando criação/extensão. Migrations são aditivas e não modificam realizações antigas.
