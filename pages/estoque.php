<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/autenticacao.php';
require_once __DIR__ . '/../includes/conexao.php';

exigirLogin('/Projeto_final_pasta/login.php');
$usuario = usuarioAtual();

$stmt = $pdo->prepare('SELECT * FROM vw_estoque_produtos ORDER BY produto ASC');
$stmt->execute();
$produtos = $stmt->fetchAll();

// FUNCTION fn_status_estoque: contagem de produtos ativos por nível de estoque
$stmtNiveis = $pdo->prepare(
    'SELECT fn_status_estoque(quantidade_estoque, estoque_minimo) AS nivel, COUNT(*) AS total
     FROM produtos
     WHERE ativo = 1
     GROUP BY nivel
     ORDER BY nivel ASC'
);
$stmtNiveis->execute();
$niveis = $stmtNiveis->fetchAll();

// FUNCTION fn_total_periodo: total movimentado (FINALIZADAS) em um intervalo de datas
function dataValida(string $valor, string $padrao): string
{
    $d = DateTime::createFromFormat('Y-m-d', $valor);
    return ($d && $d->format('Y-m-d') === $valor) ? $valor : $padrao;
}

$dataIni = dataValida((string) ($_GET['data_ini'] ?? ''), date('Y-m-01'));
$dataFim = dataValida((string) ($_GET['data_fim'] ?? ''), date('Y-m-t'));

$stmtPeriodo = $pdo->prepare('SELECT fn_total_periodo(:ini, :fim) AS total');
$stmtPeriodo->execute([
    ':ini' => $dataIni . ' 00:00:00',
    ':fim' => $dataFim . ' 23:59:59',
]);
$totalPeriodo = (float) $stmtPeriodo->fetchColumn();

function badgeClass(string $status): string
{
    return 'badge badge-' . strtolower(trim($status));
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Estoque - Controle de Estoque</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <header>
        <h1>Estoque</h1>
        <p>
            Usuário: <strong><?= htmlspecialchars((string) $usuario['nome'], ENT_QUOTES, 'UTF-8') ?></strong>
            (<?= htmlspecialchars((string) $usuario['perfil'], ENT_QUOTES, 'UTF-8') ?>)
        </p>
        <nav>
            <a href="estoque.php">Estoque</a>
            <a href="movimenta.php">Vendas / Movimentações</a>
            <a href="produtos.php">Produtos e Reposição</a>
            <a href="testes.php">Testes do Banco</a>
            <a href="../logout.php">Sair</a>
        </nav>
    </header>

    <main>
        <section>
            <h2>Resumo por Nível de Estoque</h2>
            <ul>
                <?php foreach ($niveis as $n): ?>
                    <li>
                        <span class="<?= htmlspecialchars(badgeClass((string) $n['nivel']), ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars((string) $n['nivel'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <?= (int) $n['total'] ?> produto(s)
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>

        <section>
            <h2>Total Movimentado no Período</h2>
            <form method="GET" action="">
                <label for="data_ini">De:
                    <input type="date" name="data_ini" id="data_ini" value="<?= htmlspecialchars($dataIni, ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label for="data_fim">Até:
                    <input type="date" name="data_fim" id="data_fim" value="<?= htmlspecialchars($dataFim, ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <button type="submit">Calcular</button>
            </form>
            <p>Vendas finalizadas no período: <strong>R$ <?= number_format($totalPeriodo, 2, ',', '.') ?></strong></p>
        </section>

        <section>
            <h2>Visão Geral do Estoque</h2>
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Produto</th>
                        <th>Categoria</th>
                        <th>Preço</th>
                        <th>Qtd. Estoque</th>
                        <th>Est. Mínimo</th>
                        <th>Status</th>
                        <th>Valor em Estoque</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($produtos as $item): ?>
                        <?php $status = (string) $item['status_estoque']; ?>
                        <tr>
                            <td><?= (int) $item['produto_id'] ?></td>
                            <td><?= htmlspecialchars((string) $item['produto'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string) $item['categoria'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td>R$ <?= number_format((float) $item['preco'], 2, ',', '.') ?></td>
                            <td><?= (int) $item['quantidade_estoque'] ?></td>
                            <td><?= (int) $item['estoque_minimo'] ?></td>
                            <td>
                                <span class="<?= htmlspecialchars(badgeClass($status), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                            <td>R$ <?= number_format((float) $item['valor_em_estoque'], 2, ',', '.') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>

        <section>
            <h2>Assistente de IA</h2>
            <div id="chat-historico" style="max-height: 280px; overflow-y: auto; margin-bottom: 14px; padding: 10px; border: 1px solid var(--border); border-radius: 8px; background: var(--surface-alt);">
                <p><strong>Assistente:</strong> Posso consultar seu estoque, produtos, vendas e movimentações, além de pesquisar na internet quando necessário.</p>
            </div>

            <form id="form-chat-ia">
                <label for="mensagem-ia" style="flex: 1;">
                    Mensagem
                    <input type="text" id="mensagem-ia" name="mensagem" placeholder="Ex.: quanto temos de SSD em estoque?" required style="width: 100%;">
                </label>
                <button type="submit" id="btn-enviar-ia">Enviar</button>
            </form>
        </section>
    </main>

<script src="../js/app.js"></script>
</body>
</html>