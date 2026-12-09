# Assisted Financial Data Import — API-M5

DataImport mantém arquivo interpretado, mapeamento, revisão e lote; somente a API pública FinancialImportGateway cria eventos/realizações. Nenhuma gravação financeira ocorre antes de confirmação. O contexto, sessão/CSRF, papéis e Idempotency-Key da API-M3 continuam obrigatórios.

Prefixo /api/v1/organizations/{organization}/imports:

| Método | Caminho | Entrada |
| --- | --- | --- |
| POST | / | multipart file CSV/XLSX |
| GET | /{batch} | Estado, versão, colunas e contagens |
| GET | /{batch}/rows | Prévia paginada, page/per_page |
| POST | /{batch}/mapping | version, mapping |
| PATCH | /{batch}/rows/{row} | version, candidate, accept_duplicate opcional |
| POST | /{batch}/confirmation | version |

Cada mutação exige Idempotency-Key UUID. O POST de upload retorna 201; demais comandos, 200. Chave é vinculada à organização, ator e payload; reenvio idêntico retorna snapshot anterior. Nova decisão exige nova chave e versão atual.

Limites: 512 KiB por arquivo, 1000 registros, 64 cabeçalhos distintos de até 120 caracteres, células de até 2048 bytes. CSV UTF-8 com vírgula ou ponto e vírgula; XLSX lê a primeira folha, strings compartilhadas/inline e números como texto XML exato. Não há conversão monetária por float. Não são aceitos macros, fórmulas, células de erro/booleanas, entidades XML, vínculos externos de folha, contêineres com mais de 300 partes ou expansão acima de 10 MiB. O arquivo original não é retido: lote guarda SHA-256 e linhas interpretadas. Número físico da linha é preservado, inclusive após linhas vazias.

Formato XLSX de referência: [Shared String Table — Microsoft](https://learn.microsoft.com/en-us/office/open-xml/spreadsheet/working-with-the-shared-string-table). A leitura é restrita, não um editor de planilhas; fórmulas devem ser substituídas por valores antes do upload.

mapping contém columns (campo→cabeçalho), defaults, date_format (Y-m-d, d/m/Y, excel), amount_format (decimal_dot/decimal_comma), category_map/account_map opcionais (rótulo→UUID). Campos: description, nature, amount, currency, competence_date, due_date, category_public_id, account_public_id, effective_date. BRL é a moeda padrão e única suportada; outras moedas mapeadas são recusadas. Datas Excel usam calendário 1900, sem a data fictícia serial 60 e sem arredondar horários. Competência e vencimento são explícitos. Data efetiva exige conta, e conta exige data efetiva; somente esse par solicita realização integral. Valores/categorias desconhecidos geram diagnósticos por linha.

Prévia distingue unmapped/ready/invalid/confirmed, preserva raw/candidate e sinaliza possible_duplicate. Duplicidades potenciais na base ou no arquivo exigem accept_duplicate explícito. Confirmação revalida referências e permissões no momento da escrita; linhas inválidas permanecem para correção e o resultado informa cada sucesso/falha. Falhas inesperadas de infraestrutura revertem toda a confirmação. Cada linha confirmada tem vínculo imutável lote/linha/evento e chave financeira própria; reenvios e concorrência não duplicam efeitos. Linhas confirmadas não podem ser reeditadas nem remapeadas como outro fato; correções financeiras usam API-M3.

Erros seguem RFC 9457: import.not_found (404), import.concurrent_update/import.idempotency_conflict/import.confirmed_row (409), import.invalid_file (422). A prévia usa códigos financeiros estáveis sem SQL, caminhos de servidor ou conteúdo sensível em logs. Consultas e confirmações permanecem no tenant, inclusive conhecendo UUIDs externos.
