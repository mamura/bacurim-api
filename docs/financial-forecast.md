# Rolling Financial Forecast — API-M7

Forecasting deriva o horizonte pelo contrato público FinancialReadModel; não grava compromissos nem lê tabelas de outro módulo. GET /api/v1/organizations/{organization}/forecast retorna 12 janelas mensais e GET /forecast/{YYYY-MM}/sources retorna origens paginadas (page/per_page). Mesma sessão, contexto e papéis de leitura. Não são aceitos horizonte arbitrário, tenant por query ou dados de cenário desconhecidos.

A data de referência é capturada uma vez no calendário da empresa, inclusive se a requisição atravessar meia-noite. O primeiro período começa nessa data e termina no fim do mês; os demais são meses civis completos até mês +11. A base é a soma das posições efetivas autorizadas na referência, com cada abertura identificável. Sem todas as aberturas necessárias, initial_balance/closing_balance permanecem null; known_initial_balance e motivos explicam a parte conhecida.

Entradas e saídas previstas usam saldo pendente válido, não valor original nem montante já realizado. Compromissos cancelados ou totalmente realizados não entram novamente. Parcelas são origens individuais. Vencidos ainda ativos entram na primeira janela, preservam o vencimento real no detalhamento e expõem overdue_inflows/outflows e motivo observável; isso não constitui previsão certa de recebimento.

Recorrências materializadas são compromissos normais. Quando a rotina de extensão ainda não materializou uma data elegível, a leitura expõe recurrence_preview com UUID da regra/data, sem gravar e sem duplicar datas já vinculadas. Essa origem é explicitamente prevista, não um fato realizado. Usuários viewer podem consultar sem receber privilégios de escrita. Terminar regra impede novas prévias, mas ocorrências materializadas seguem suas próprias operações de cancelamento.

Movimentos já registrados com data efetiva futura são posted_movement: não fazem parte do saldo atual e entram uma única vez no mês efetivo. Isso evita perder caixa de um compromisso que já esteja marcado realizado. Transferências futuras internas não inflam entradas/saídas consolidadas; aberturas futuras não são presumidas como base atual.

Fechamento = abertura + entradas conhecidas − saídas conhecidas, com aritmética decimal exata. O fechamento de um mês encadeia a abertura do seguinte. Cada mês expõe composição, source_count, qualidade e origens commitment/recurrence_preview/posted_movement. A soma das origens concilia com os valores mensais. Valores não dependem de float.

Não há cache autoritativo de projeção: cada leitura adquire a transação autorizada e deriva um snapshot consistente. Uma leitura iniciada após confirmação reflete liquidação, ajuste, estorno, cancelamento e mudanças de recorrência, sem publicação intermediária. Coverage known_records_only deixa explícito que fatos desconhecidos não foram inventados; no_data difere de zero com base conhecida. O limite defensivo de 20 mil origens recusa a consulta em vez de truncar silenciosamente.

Testes cobrem 12 meses/virada, referência imutável, atraso, parcial, ajuste, cancelamento, estorno, recorrência ainda não materializada, caixa futuro, transferências internas, ausência de abertura, paginação e duas empresas.
