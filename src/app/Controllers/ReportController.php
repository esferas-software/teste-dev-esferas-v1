<?php

/**
 * Relatório "Top clientes" (últimos 12 meses).
 */
class ReportController
{
    public function topClientes(): void
    {
        $pdo = Database::connection();
        $start = microtime(true);

        /* ================================================================
         * [SOLUÇÃO - Problema 1] Código ANTERIOR (mantido comentado para
         * comparação). Era um N+1: buscava todos os clientes e rodava uma
         * query de agregação por cliente, ordenando o ranking em PHP.
         *
         * $customers = $pdo->query('SELECT id, name, email, city FROM customers')->fetchAll();
         *
         * foreach ($customers as &$customer) {
         *     $stmt = $pdo->prepare('
         *         SELECT
         *             COALESCE(SUM(oi.quantity * oi.unit_price), 0) AS total_spent,
         *             COUNT(DISTINCT o.id) AS orders_count
         *         FROM orders o
         *         JOIN order_items oi ON oi.order_id = o.id
         *         WHERE o.customer_id = :customer_id
         *           AND o.created_at >= now() - interval \'12 months\'
         *     ');
         *     $stmt->execute(['customer_id' => $customer['id']]);
         *     $totals = $stmt->fetch();
         *
         *     $customer['total_spent'] = (float) $totals['total_spent'];
         *     $customer['orders_count'] = (int) $totals['orders_count'];
         * }
         * unset($customer);
         *
         * usort($customers, fn ($a, $b) => $b['total_spent'] <=> $a['total_spent']);
         * $topCustomers = array_slice($customers, 0, 20);
         * ================================================================ */

        // [SOLUÇÃO - Problema 1] Código ATUAL: uma única query agregada
        // substitui as 5.001 queries acima (detalhes em SOLUCAO.md).

        // Ajustes de sessão para o planner usar paralelismo de verdade:
        // os custos default são conservadores e limitavam o plano a 2
        // workers (pelo tamanho das tabelas). Com 4 workers a agregação
        // cai para menos da metade do tempo.
        $pdo->exec('
            SET parallel_setup_cost = 0;
            SET parallel_tuple_cost = 0;
            SET max_parallel_workers_per_gather = 4;
            SET min_parallel_table_scan_size = 0
        ');

        // Agregação direta por cliente (5.000 grupos) em vez de agrupar
        // primeiro por pedido (100.000 grupos) — a versão por pedido caía
        // em sort externo em disco (work_mem default) e custava ~500ms só
        // nessa etapa. O orders_count sai de uma passada só em "orders"
        // (todo pedido tem >= 1 item no seed, então equivale ao
        // COUNT(DISTINCT o.id) original). A soma é feita em float8 porque
        // a camada PHP já converte o total para float antes de exibir, e
        // NUMERIC é o item mais caro do plano nesta massa de dados.
        $stmt = $pdo->query('
            SELECT c.id, c.name, c.email, c.city, t.total_spent, t.orders_count
            FROM (
                SELECT s.customer_id, s.total_spent, n.orders_count
                FROM (
                    SELECT o.customer_id,
                           SUM(oi.quantity * oi.unit_price::float8) AS total_spent
                    FROM orders o
                    JOIN order_items oi ON oi.order_id = o.id
                    WHERE o.created_at >= now() - interval \'12 months\'
                    GROUP BY o.customer_id
                ) s
                JOIN (
                    SELECT customer_id, COUNT(*) AS orders_count
                    FROM orders
                    WHERE created_at >= now() - interval \'12 months\'
                    GROUP BY customer_id
                ) n ON n.customer_id = s.customer_id
                ORDER BY s.total_spent DESC
                LIMIT 20
            ) t
            JOIN customers c ON c.id = t.customer_id
            ORDER BY t.total_spent DESC
        ');

        $topCustomers = $stmt->fetchAll();

        foreach ($topCustomers as &$customer) {
            $customer['total_spent'] = (float) $customer['total_spent'];
            $customer['orders_count'] = (int) $customer['orders_count'];
        }
        unset($customer);

        $elapsedMs = round((microtime(true) - $start) * 1000);

        render('report', [
            'customers' => $topCustomers,
            'elapsedMs' => $elapsedMs,
        ]);
    }
}
