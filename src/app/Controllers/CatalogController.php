<?php

/**
 * Catálogo de produtos.
 *
 * A listagem usa cache-aside no Redis: a leitura tenta o cache primeiro e,
 * em caso de miss, consulta o banco e popula a chave com TTL. Cada filtro
 * de categoria tem sua própria chave. A atualização de um produto em
 * update() invalida apenas as chaves afetadas (lista completa + lista da
 * categoria do produto); as demais categorias permanecem em cache.
 *
 * Se o Redis estiver indisponível, a página continua funcionando com a
 * consulta direta ao banco (o cache é otimização, não dependência).
 */
class CatalogController
{
    /**
     * TTL da listagem: os agregados (média de avaliação, total vendido)
     * mudam de forma esporádica, então 5 minutos de defasagem máxima é
     * aceitável. Preço/estoque nunca ficam defasados porque update()
     * invalida as chaves explicitamente.
     */
    private const CATALOG_TTL = 300;

    /**
     * A lista de categorias só muda quando um produto novo é cadastrado
     * (não existe esse fluxo na aplicação), então pode viver mais.
     */
    private const CATEGORIES_TTL = 3600;

    /**
     * [MELHORIA - Front] Itens por página da listagem paginada.
     */
    private const PER_PAGE = 20;

    public function index(): void
    {
        $category = !empty($_GET['category']) ? $_GET['category'] : null;
        $search = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $start = microtime(true);

        /* [SOLUÇÃO - Problema 2] ANTES (sem indicação de cache):
         *
         * $products = $this->fetchCatalog($category);
         */

        // ATUAL: fetchCatalog agora passa pelo cache e informa HIT/MISS
        // para exibição na página.
        $cacheStatus = 'MISS';
        $products = $this->fetchCatalog($category, $cacheStatus);

        // [MELHORIA - Front] Busca e paginação são aplicadas DEPOIS do
        // cache, sobre o array já carregado: as chaves do Redis continuam
        // uma por categoria e a invalidação do update() não muda. Filtrar
        // 3.000 itens em PHP custa microssegundos — não justifica uma
        // chave de cache por termo de busca/página.
        if ($search !== '') {
            $products = array_values(array_filter(
                $products,
                fn ($p) => mb_stripos($p['name'], $search) !== false
            ));
        }

        $totalProducts = count($products);
        $totalPages = max(1, (int) ceil($totalProducts / self::PER_PAGE));
        $page = min($page, $totalPages);
        $products = array_slice($products, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        $elapsedMs = round((microtime(true) - $start) * 1000);

        render('catalog', [
            'products' => $products,
            'category' => $category,
            'search' => $search,
            'page' => $page,
            'perPage' => self::PER_PAGE,
            'totalPages' => $totalPages,
            'totalProducts' => $totalProducts,
            'elapsedMs' => $elapsedMs,
            'categories' => $this->categories(),
            'cacheStatus' => $cacheStatus,
        ]);
    }

    public function update(int $id): void
    {
        $pdo = Database::connection();

        $price = isset($_POST['price']) && $_POST['price'] !== '' ? (float) $_POST['price'] : null;
        $stock = isset($_POST['stock']) && $_POST['stock'] !== '' ? (int) $_POST['stock'] : null;

        /* [SOLUÇÃO - Problema 2] ANTES: o UPDATE não devolvia a categoria
         * e nenhuma chave de cache era invalidada — o catálogo continuava
         * mostrando dado antigo até o TTL expirar.
         *
         * $stmt = $pdo->prepare('
         *     UPDATE products
         *     SET price = COALESCE(:price, price),
         *         stock = COALESCE(:stock, stock)
         *     WHERE id = :id
         * ');
         * $stmt->execute(['price' => $price, 'stock' => $stock, 'id' => $id]);
         */

        // ATUAL: RETURNING category identifica quais chaves de cache
        // podem conter este produto, para invalidação direcionada abaixo.
        $stmt = $pdo->prepare('
            UPDATE products
            SET price = COALESCE(:price, price),
                stock = COALESCE(:stock, stock)
            WHERE id = :id
            RETURNING category
        ');
        $stmt->execute(['price' => $price, 'stock' => $stock, 'id' => $id]);
        $category = $stmt->fetchColumn();

        // Invalidação: a lista completa e a lista da categoria do produto
        // são as únicas visões que podem conter este produto.
        $keys = [$this->catalogKey(null)];
        if ($category !== false) {
            $keys[] = $this->catalogKey($category);
        }

        try {
            RedisClient::connection()->del($keys);
        } catch (RedisException $e) {
            // Sem Redis a invalidação é desnecessária: não há cache a limpar.
        }

        header('Content-Type: application/json');
        echo json_encode([
            'message' => 'Produto atualizado e cache do catálogo invalidado.',
        ]);
    }

    /* [SOLUÇÃO - Problema 2] ANTES: fetchCatalog() ia direto ao banco a
     * cada request, recalculando os agregados sobre as tabelas inteiras.
     * O SQL original foi preservado em queryCatalog(); a mudança é a
     * camada cache-aside adicionada aqui.
     *
     * private function fetchCatalog(?string $category): array
     * {
     *     // ... (corpo idêntico ao atual queryCatalog(), sem cache;
     *     //      o original terminava com LIMIT 200 — removido depois
     *     //      para a paginação cobrir o catálogo inteiro, já que com
     *     //      cache o custo da consulta é pago uma vez por TTL)
     * }
     */
    private function fetchCatalog(?string $category, string &$cacheStatus): array
    {
        $key = $this->catalogKey($category);
        $redis = null;

        try {
            $redis = RedisClient::connection();
            $cached = $redis->get($key);
            if (is_string($cached)) {
                $products = json_decode($cached, true);
                if (is_array($products)) {
                    $cacheStatus = 'HIT';
                    return $products;
                }
            }
        } catch (RedisException $e) {
            $redis = null;
        }

        $products = $this->queryCatalog($category);

        if ($redis !== null) {
            try {
                $redis->setEx($key, self::CATALOG_TTL, json_encode($products));
            } catch (RedisException $e) {
                // Falha ao popular o cache não pode derrubar a página.
            }
        }

        return $products;
    }

    private function catalogKey(?string $category): string
    {
        // rawurlencode evita problemas com espaços/acentos no nome da
        // categoria dentro da chave.
        return $category === null || $category === ''
            ? 'catalog:list:all'
            : 'catalog:list:cat:' . rawurlencode($category);
    }

    private function queryCatalog(?string $category): array
    {
        $pdo = Database::connection();

        $sql = '
            SELECT
                p.id,
                p.name,
                p.category,
                p.price,
                p.stock,
                COALESCE(rv.avg_rating, 0) AS avg_rating,
                COALESCE(rv.reviews_count, 0) AS reviews_count,
                COALESCE(sales.total_sold, 0) AS total_sold
            FROM products p
            LEFT JOIN (
                SELECT product_id, AVG(rating) AS avg_rating, COUNT(*) AS reviews_count
                FROM product_reviews
                GROUP BY product_id
            ) rv ON rv.product_id = p.id
            LEFT JOIN (
                SELECT product_id, SUM(quantity) AS total_sold
                FROM order_items
                GROUP BY product_id
            ) sales ON sales.product_id = p.id
        ';

        $params = [];
        if ($category) {
            $sql .= ' WHERE p.category = :category';
            $params['category'] = $category;
        }

        // [MELHORIA - Front] O LIMIT 200 original foi removido: a listagem
        // agora é paginada na aplicação e o resultado completo fica no cache.
        $sql .= ' ORDER BY p.name';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /* [SOLUÇÃO - Problema 2] ANTES: consulta direta a cada request.
     *
     * private function categories(): array
     * {
     *     $pdo = Database::connection();
     *
     *     return $pdo->query('SELECT DISTINCT category FROM products ORDER BY category')->fetchAll(PDO::FETCH_COLUMN);
     * }
     */
    private function categories(): array
    {
        $key = 'catalog:categories';

        try {
            $redis = RedisClient::connection();
            $cached = $redis->get($key);
            if (is_string($cached)) {
                $categories = json_decode($cached, true);
                if (is_array($categories)) {
                    return $categories;
                }
            }
        } catch (RedisException $e) {
            $redis = null;
        }

        $pdo = Database::connection();
        $categories = $pdo->query('SELECT DISTINCT category FROM products ORDER BY category')->fetchAll(PDO::FETCH_COLUMN);

        if ($redis !== null) {
            try {
                $redis->setEx($key, self::CATEGORIES_TTL, json_encode($categories));
            } catch (RedisException $e) {
            }
        }

        return $categories;
    }
}
