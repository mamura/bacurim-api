# Financial Intelligence — API-M6

Reporting consulta somente FinancialReadModel, contrato público de fatos autorizados. Não lê tabelas privadas de Financial. Uma transação de leitura segura mantém o lock empresarial durante resultado, comparação e composições; não há cópia autoritativa de indicadores.

Prefixo /api/v1/organizations/{organization}/reports:

| GET | Consulta |
| --- | --- |
| /financial-result | from, through; category_public_id/nature opcionais; compare_from/compare_through opcionais e pareados |
| /financial-result/sources | Mesmo recorte, page/per_page |
| /cash-flow | from, through; account_public_id opcional |
| /cash-flow/sources | Mesmo recorte, page/per_page |

Datas civis são inclusivas. A referência usa o calendário empresarial. O período corrente é observado somente até reference_date e recebe period_not_finished; períodos inteiramente futuros usam API-M7. Resultado usa competência de eventos válidos e exclui eventos cancelados. Recebimentos posteriores, pagamentos e transferências não mudam a competência. Composição por UUID/natureza da categoria reconcilia com os totais e expõe as origens, inclusive lote/linha importada e recorrência; nomes de categoria são rótulos atuais da identidade preservada.

Resultado = income − cost − expense. Não são inventadas margens, probabilidades ou recomendações. Valores e deltas são strings BRL calculadas com aritmética decimal exata, inclusive além da precisão de um movimento. Comparações usam períodos explícitos com a mesma política de elegibilidade.

Caixa usa data efetiva, movimentos originais e compensatórios, sem dupla exclusão do original. Transferências aparecem em internal_inflows/internal_outflows e não inflam external_inflows/external_outflows consolidados. Abertura na data inicial compõe initial_balance; aberturas posteriores são opening_adjustments e explicitam ausência de base inicial. Início + entradas − saídas + líquido interno + ajustes de abertura = fechamento quando todas as bases são conhecidas. Contas inativas continuam no histórico. Posições incompletas retornam null, known_* e UUIDs de contas sem abertura; nunca somam ausência como zero.

Qualidade é contextual: availability no_data/available/partial, coverage not_verified, source_count e reasons observáveis (no_economic_records, no_accounts, missing_opening_position, period_not_finished). Ausência de registros econômicos produz totais null; um resultado realmente equilibrado produz "0.00". Existência de registros não prova completude da base. Cada conjunto de fatos limita a leitura a 20 mil origens; exceder o limite exige recorte menor, sem truncar totais silenciosamente.

## Empresa e proprietário — MVP Features §15

Para sustentar a comparação prevista no Blueprint, o núcleo financeiro oferece POST/GET /financial-distributions, GET /financial-distributions/{id} e POST /financial-distributions/{id}/reversal. Registro: account_public_id, amount, effective_date, recipient e reason; devolução: effective_date e reason. Mutações exigem Idempotency-Key, papéis financeiros existentes e conta autorizada. Retirada cria somente saída distribution, sem evento econômico/despesa. Devolução integral cria entrada distribution_return vinculada ao original, única e imutável. Não se infere destinatário do perfil nem se reescreve um fato.

owner_view do resultado sem filtros econômicos compara resultado por competência, retiradas líquidas por caixa e retained_result_indicator. Esse último é uma comparação explicativa, não saldo bancário ou determinação legal/contábil de lucro distribuível. Pró-labore continua despesa; o sistema não recomenda remuneração ou distribuição. Filtros econômicos desligam owner_view para não comparar subconjunto com retiradas empresariais totais.

Retiradas e devoluções são pares rastreáveis entre operação e caixa, com FKs compostas e verificações adiadas, sem alterações físicas de originais. O indicador líquido considera devoluções no período em que ocorreram.
