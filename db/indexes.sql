-- Índices de performance para o relatório de top clientes.
--
-- orders (customer_id, created_at): atende o filtro por cliente + janela de
-- 12 meses sem seq scan na tabela inteira de pedidos.
-- order_items (order_id): permite buscar os itens de um pedido por índice
-- em vez de varrer order_items inteira a cada junção.

CREATE INDEX IF NOT EXISTS idx_orders_customer_id_created_at
    ON orders (customer_id, created_at);

CREATE INDEX IF NOT EXISTS idx_order_items_order_id
    ON order_items (order_id);
