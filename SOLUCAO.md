# Solução

Ambiente: Docker (WSL2), seed padrão — 5.000 clientes, 3.000 produtos,
200.000 pedidos, ~500.000 itens, 60.000 avaliações.

## Problema 1 — Relatório de Top Clientes

**Causa raiz:** N+1 clássico em `ReportController::topClientes()` — 1 query
buscava os 5.000 clientes e o loop rodava 1 agregação por cliente (5.001
queries). Sem índice em `orders.customer_id`, cada uma fazia seq scan em
`orders` e `order_items`: ~65ms × 5.000 ≈ os 161s medidos. O ranking (top 20)
ainda era ordenado em PHP.

**O que foi feito:**

1. **Uma única query agregada** substitui as 5.001: uma subquery soma os itens
   da janela de 12 meses **direto por cliente** (5.000 grupos), outra conta os
   pedidos por cliente numa passada em `orders`, e o `ORDER BY ... LIMIT 20` e
   o join com `customers` rodam no banco, só para os 20 vencedores. O
   `COUNT(*)` em `orders` equivale ao `COUNT(DISTINCT o.id)` original porque
   todo pedido tem ≥ 1 item (verificado no seed e no banco). Uma versão
   intermediária agrupando por pedido (100 mil grupos) foi descartada: caía em
   sort externo em disco (`work_mem` default de 4MB), ~500ms só nessa etapa.
2. **Soma em `float8`** em vez de `NUMERIC` — era o item mais caro do plano
   (~150ms em ~250 mil linhas). O PHP já convertia o total para `float` e a
   página exibe 2 casas; validei com `EXCEPT` que os 20 clientes, valores e
   contagens são idênticos.
3. **Ajustes de sessão do planner:** `parallel_setup_cost = 0`,
   `parallel_tuple_cost = 0` (default evitava plano paralelo),
   `max_parallel_workers_per_gather = 4` e `min_parallel_table_scan_size = 0`
   (o tamanho das tabelas limitava a 2 workers; com 4, ~250ms → ~150ms).
4. **Índices versionados** em [`db/indexes.sql`](db/indexes.sql):
   `orders (customer_id, created_at)` e `order_items (order_id)`.

| Métrica | Antes | Depois |
|---|---|---|
| Tempo da página | **161.104 ms** (~2,7 min) | **149–274 ms** (mediana ~170ms) |
| Queries por request | 5.001 | 1 |
| Plano | 5.000 × (seq scans + hash join) | 1 × parallel hash join + hash aggregate, 4 workers, sem sort em disco |

**Transparência:** com a query reescrita, o filtro de 12 meses pega ~50% de
`orders` e o planner corretamente prefere seq scan paralelo — os índices novos
não aparecem neste plano; o ganho vem da reescrita. Mantive-os porque o
Postgres não indexa FKs, eles atendem acessos naturais do domínio e a versão
N+1 cairia de 161s para poucos segundos só com eles. Custo: escrita um pouco
mais cara.

## Problema 2 — Cache do Catálogo

**Estratégia:** Cache-Aside com invalidação direcionada.

- **Leitura** (`fetchCatalog`): `GET` no Redis; no *miss*, consulta o banco e
  popula com `SETEX`. Badge `cache: HIT/MISS` na página para verificação.
- **Chaves:** uma por visão — `catalog:list:all` e
  `catalog:list:cat:<categoria>` (com `rawurlencode` para espaços/acentos);
  `catalog:categories` separada.
- **TTL:** 300s nas listagens (os agregados mudam esporadicamente; preço e
  estoque nunca dependem do TTL — ver invalidação) e 1h nas categorias (só
  mudariam com produto novo, fluxo que não existe).
- **Invalidação** (`update()`): `UPDATE ... RETURNING category` devolve a
  categoria alterada e o controller deleta só as chaves que podem conter o
  produto (`all` + a da categoria). Depois de um "Salvar", a próxima leitura é
  um *miss* com dados novos — sem esperar TTL; as demais categorias seguem
  quentes.
- **Resiliência:** Redis inteiro em `try/catch` — se cair, a página degrada
  para o banco e a invalidação vira no-op (cache é otimização, não
  dependência).

| Cenário | Tempo |
|---|---|
| Miss (recalcula e popula) | ~190–570 ms |
| Hit — lista completa (~470KB) | 7–13 ms |
| Hit — por categoria | 1–2 ms |
| Após `POST /produtos/{id}` | próxima leitura é miss e já exibe o valor novo |

**Trade-offs e suposições:**

- **DEL direcionado vs. versionamento de namespace** (`INCR catalog:ver` nas
  chaves): preferi o DEL porque o conjunto afetado é pequeno e conhecido
  (2 chaves) e preserva o cache das outras categorias.
- **Cache dos dados (JSON) vs. HTML:** o array sobrevive a mudanças de layout
  e serviria uma futura API.
- **Suposição:** produtos não são criados/removidos nem trocam de categoria
  pela aplicação; esses fluxos, se surgirem, devem invalidar as mesmas chaves.

## Extras — Frontend

- **Responsivo:** `meta viewport`, tabelas com scroll horizontal
  (`.table-wrap`), topbar/filtros/paginação empilhados abaixo de 720px.
- **Busca por nome** combinável com o filtro de categoria, com estado vazio e
  contador "Mostrando X–Y de Z"; **paginação server-side** (20/página).
- **Integração com o cache:** busca e paginação rodam **depois** do cache,
  sobre o array em memória — chaves e invalidação não mudam (sem explosão de
  chaves por termo/página; filtrar 3.000 itens em PHP custa microssegundos).
  Por isso o `LIMIT 200` original saiu da query: o catálogo inteiro fica no
  cache e a página pagina sobre ele.
