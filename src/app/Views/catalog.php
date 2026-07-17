<?php
// [MELHORIA - Front] Monta URLs de paginação preservando categoria e busca.
$pageUrl = function (int $p) use ($category, $search): string {
    $params = array_filter([
        'category' => $category,
        'q' => $search !== '' ? $search : null,
        'page' => $p > 1 ? $p : null,
    ], fn ($v) => $v !== null && $v !== '');

    return '/catalogo' . ($params ? '?' . http_build_query($params) : '');
};
?>
<div class="card">
    <h1>Catálogo de Produtos</h1>
    <p>
        Tempo de geração:
        <span class="badge timing <?= $elapsedMs < 100 ? 'fast' : '' ?>"><?= $elapsedMs ?> ms</span>
        <?php /* [SOLUÇÃO - Problema 2] ANTES:
        <span class="muted">(agregados de avaliação e vendas recalculados a cada request)</span>
        ATUAL: badge de HIT/MISS para verificar o cache direto na página. */ ?>
        <span class="badge <?= ($cacheStatus ?? 'MISS') === 'HIT' ? 'fast' : '' ?>">cache: <?= htmlspecialchars($cacheStatus ?? 'MISS') ?></span>
        <span class="muted">(agregados de avaliação e vendas servidos do Redis quando em cache)</span>
    </p>

    <?php // [MELHORIA - Front] Filtros: categoria + busca por nome. ?>
    <form class="filters" method="get" action="/catalogo">
        <label for="category">Categoria:</label>
        <select name="category" id="category" onchange="this.form.submit()">
            <option value="">Todas</option>
            <?php foreach ($categories as $cat): ?>
                <option value="<?= htmlspecialchars($cat) ?>" <?= $category === $cat ? 'selected' : '' ?>>
                    <?= htmlspecialchars($cat) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Buscar por nome...">
        <button type="submit">Filtrar</button>
        <?php if ($category || $search !== ''): ?>
            <a class="clear-filters" href="/catalogo">Limpar filtros</a>
        <?php endif; ?>
    </form>

    <?php if ($totalProducts > 0): ?>
        <p class="muted results-info">
            Mostrando <?= ($page - 1) * $perPage + 1 ?>&ndash;<?= min($page * $perPage, $totalProducts) ?>
            de <?= $totalProducts ?> produto<?= $totalProducts > 1 ? 's' : '' ?>
            <?= $search !== '' ? 'para "' . htmlspecialchars($search) . '"' : '' ?>
        </p>
    <?php endif; ?>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Produto</th>
                    <th>Categoria</th>
                    <th>Preço</th>
                    <th>Estoque</th>
                    <th>Avaliação</th>
                    <th>Vendidos</th>
                    <th>Atualizar</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$products): ?>
                    <tr>
                        <td colspan="7" class="muted empty-state">
                            Nenhum produto encontrado<?= $search !== '' ? ' para "' . htmlspecialchars($search) . '"' : '' ?>.
                        </td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($products as $product): ?>
                    <tr>
                        <td><?= htmlspecialchars($product['name']) ?></td>
                        <td><?= htmlspecialchars($product['category']) ?></td>
                        <td><?= money((float) $product['price']) ?></td>
                        <td><?= $product['stock'] ?></td>
                        <td><?= number_format((float) $product['avg_rating'], 1) ?> (<?= $product['reviews_count'] ?>)</td>
                        <td><?= $product['total_sold'] ?></td>
                        <td>
                            <form class="product-actions" data-product-update method="post" action="/produtos/<?= $product['id'] ?>">
                                <input type="number" step="0.01" name="price" placeholder="Preço">
                                <input type="number" name="stock" placeholder="Estoque">
                                <button type="submit">Salvar</button>
                            </form>
                            <div class="muted update-feedback"></div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php // [MELHORIA - Front] Paginação: primeira/última página sempre visíveis, vizinhança da atual, reticências no meio. ?>
    <?php if ($totalPages > 1): ?>
        <nav class="pagination" aria-label="Paginação do catálogo">
            <a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>"
               href="<?= $page > 1 ? $pageUrl($page - 1) : '#' ?>">&laquo; Anterior</a>
            <?php
            $prev = 0;
            for ($p = 1; $p <= $totalPages; $p++):
                if ($p !== 1 && $p !== $totalPages && abs($p - $page) > 2) {
                    continue;
                }
            ?>
                <?php if ($p - $prev > 1): ?><span class="page-ellipsis">&hellip;</span><?php endif; ?>
                <a class="page-link <?= $p === $page ? 'current' : '' ?>" href="<?= $pageUrl($p) ?>"><?= $p ?></a>
            <?php $prev = $p; endfor; ?>
            <a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>"
               href="<?= $page < $totalPages ? $pageUrl($page + 1) : '#' ?>">Próxima &raquo;</a>
        </nav>
    <?php endif; ?>
</div>
