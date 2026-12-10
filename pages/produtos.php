<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/autenticacao.php';
require_once __DIR__ . '/../includes/conexao.php';

exigirLogin('/Projeto_final_pasta/login.php');
$usuario = usuarioAtual();

$mensagemSucesso = '';
$mensagemErro = '';

function extrairErroSql(Throwable $e): string
{
    $msg = $e->getMessage();
    if (preg_match('/1644\s+\(45000\):\s*(.+)$/', $msg, $matches)) {
        return trim($matches[1]);
    }
    return $msg;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string) ($_POST['acao'] ?? '');

    try {
        if ($acao === 'cadastrar_produto') {
            $categoriaId = (int) ($_POST['categoria_id'] ?? 0);
            $nome = trim((string) ($_POST['nome'] ?? ''));
            $preco = (float) ($_POST['preco'] ?? -1);
            $quantidadeEstoque = (int) ($_POST['quantidade_estoque'] ?? 0);
            $estoqueMinimo = (int) ($_POST['estoque_minimo'] ?? 5);

            if ($nome === '' || $categoriaId <= 0 || $preco < 0 || $quantidadeEstoque < 0 || $estoqueMinimo < 0) {
                throw new RuntimeException('Preencha nome, categoria e valores válidos (não negativos).');
            }

            $stmtCad = $pdo->prepare(
                'CALL sp_cadastrar_produto(
                    :usuario_id,
                    :categoria_id,
                    :nome,
                    :preco,
                    :quantidade_estoque,
                    :estoque_minimo
                )'
            );
            $stmtCad->execute([
                ':usuario_id'         => (int) $usuario['id'],
                ':categoria_id'       => $categoriaId,
                ':nome'               => $nome,
                ':preco'              => $preco,
                ':quantidade_estoque' => $quantidadeEstoque,
                ':estoque_minimo'     => $estoqueMinimo,
            ]);

            $novoId = (int) $stmtCad->fetchColumn();
            $stmtCad->closeCursor();

            $mensagemSucesso = "Produto #{$novoId} (\"{$nome}\") cadastrado com sucesso!";
        } elseif ($acao === 'atualizar_preco') {
            $produtoId = (int) ($_POST['produto_id'] ?? 0);
            $novoPreco = (float) ($_POST['novo_preco'] ?? -1);

            if ($produtoId <= 0 || $novoPreco < 0) {
                throw new RuntimeException('Selecione um produto e informe um preço válido.');
            }

            $stmtPreco = $pdo->prepare('SELECT preco FROM produtos WHERE id = :id LIMIT 1');
            $stmtPreco->execute([':id' => $produtoId]);
            $precoAtual = $stmtPreco->fetchColumn();

            if ($precoAtual === false) {
                throw new RuntimeException('Produto não encontrado.');
            }

            if ((float) $precoAtual === $novoPreco) {
                throw new RuntimeException('O novo preço é igual ao preço atual; nenhuma alteração registrada.');
            }

            // Dispara o trigger trg_au_produtos_preco -> grava em historico_precos
            $stmtUpd = $pdo->prepare('UPDATE produtos SET preco = :preco WHERE id = :id');
            $stmtUpd->execute([
                ':preco' => $novoPreco,
                ':id'    => $produtoId,
            ]);

            $mensagemSucesso = 'Preço atualizado com sucesso (registrado em histórico de preços).';
        }
    } catch (PDOException $e) {
        $mensagemErro = extrairErroSql($e);
    } catch (Throwable $e) {
        $mensagemErro = $e->getMessage();
    }
}

// Categorias para o cadastro
$stmtCats = $pdo->prepare('SELECT id, nome FROM categorias ORDER BY nome ASC');
$stmtCats->execute();
$categorias = $stmtCats->fetchAll();

// Produtos ativos para alteração de preço
$stmtProds = $pdo->prepare(
    'SELECT id, nome, preco, quantidade_estoque
     FROM produtos
     WHERE ativo = 1
     ORDER BY nome ASC'
);
$stmtProds->execute();
$produtos = $stmtProds->fetchAll();

// View V2: Produtos que precisam de reposição
$stmtRep = $pdo->prepare(
    'SELECT
        produto_id,
        produto,
        categoria,
        quantidade_estoque,
        estoque_minimo,
        sugestao_reposicao,
        status_estoque,
        preco
     FROM vw_produtos_reposicao
     ORDER BY quantidade_estoque ASC, produto ASC'
);
$stmtRep->execute();
$reposicao = $stmtRep->fetchAll();

// View V4: Ranking de saídas
$stmtRank = $pdo->prepare(
    'SELECT
        produto_id,
        produto,
        categoria,
        unidades_saidas,
        valor_total_saidas
     FROM vw_ranking_saidas
     LIMIT 10'
);
$stmtRank->execute();
$ranking = $stmtRank->fetchAll();

// Histórico de preços
$stmtHistPreco = $pdo->prepare(
    'SELECT
        hp.id,
        p.nome AS produto,
        hp.preco_antigo,
        hp.preco_novo,
        hp.alterado_em
     FROM historico_precos hp
     INNER JOIN produtos p ON p.id = hp.produto_id
     ORDER BY hp.id DESC
     LIMIT 15'
);
$stmtHistPreco->execute();
$historicoPrecos = $stmtHistPreco->fetchAll();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Produtos, Reposição e Preços</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <header>
        <h1>Produtos, Reposição e Preços</h1>
        <p>
            Usuário: <strong><?= htmlspecialchars((string) $usuario['nome'], ENT_QUOTES, 'UTF-8') ?></strong>
            (<?= htmlspecialchars((string) $usuario['perfil'], ENT_QUOTES, 'UTF-8') ?>)
        </p>
        <nav>
            <a href="estoque.php">Estoque</a> |
            <a href="movimenta.php">Vendas / Movimentações</a> |
            <a href="testes.php">Testes do Banco</a> |
            <a href="../logout.php">Sair</a>
        </nav>
    </header>

    <main>
        <?php if ($mensagemSucesso !== ''): ?>
            <p><strong><?= htmlspecialchars($mensagemSucesso, ENT_QUOTES, 'UTF-8') ?></strong></p>
        <?php endif; ?>

        <?php if ($mensagemErro !== ''): ?>
            <p><strong><?= htmlspecialchars($mensagemErro, ENT_QUOTES, 'UTF-8') ?></strong></p>
        <?php endif; ?>

        <!-- CADASTRAR NOVO PRODUTO -->
        <section>
            <h2>Cadastrar Novo Produto</h2>
            <form method="POST" action="">
                <input type="hidden" name="acao" value="cadastrar_produto">

                <label for="nome">Nome do produto:</label>
                <input type="text" name="nome" id="nome" maxlength="120" required>

                <label for="categoria_id">Categoria:</label>
                <select name="categoria_id" id="categoria_id" required>
                    <option value="">Selecione...</option>
                    <?php foreach ($categorias as $cat): ?>
                        <option value="<?= (int) $cat['id'] ?>">
                            <?= htmlspecialchars((string) $cat['nome'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label for="preco">Preço (R$):</label>
                <input type="number" name="preco" id="preco" step="0.01" min="0" required>

                <label for="quantidade_estoque">Estoque inicial:</label>
                <input type="number" name="quantidade_estoque" id="quantidade_estoque" min="0" value="0" required>

                <label for="estoque_minimo">Estoque mínimo:</label>
                <input type="number" name="estoque_minimo" id="estoque_minimo" min="0" value="5" required>

                <button type="submit">Cadastrar Produto</button>
            </form>
        </section>

        <hr>

        <!-- ALTERAR PREÇO -->
        <section>
            <h2>Alterar Preço de Produto</h2>
            <form method="POST" action="">
                <input type="hidden" name="acao" value="atualizar_preco">

                <label for="produto_preco">Produto:</label>
                <select name="produto_id" id="produto_preco" required>
                    <option value="">Selecione...</option>
                    <?php foreach ($produtos as $prod): ?>
                        <option value="<?= (int) $prod['id'] ?>">
                            <?= htmlspecialchars((string) $prod['nome'], ENT_QUOTES, 'UTF-8') ?>
                            (Atual: R$ <?= number_format((float) $prod['preco'], 2, ',', '.') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label for="novo_preco">Novo preço (R$):</label>
                <input type="number" name="novo_preco" id="novo_preco" step="0.01" min="0" required>

                <button type="submit">Salvar Novo Preço</button>
            </form>
        </section>

        <hr>

        <!-- REPOSIÇÃO -->
        <section>
            <h2>Produtos para Reposição (ZERADO / CRITICO)</h2>
            <table border="1" cellpadding="6" cellspacing="0">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Produto</th>
                        <th>Categoria</th>
                        <th>Estoque</th>
                        <th>Mínimo</th>
                        <th>Sugestão</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($reposicao as $item): ?>
                        <tr>
                            <td><?= (int) $item['produto_id'] ?></td>
                            <td><?= htmlspecialchars((string) $item['produto'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string) $item['categoria'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= (int) $item['quantidade_estoque'] ?></td>
                            <td><?= (int) $item['estoque_minimo'] ?></td>
                            <td><?= (int) $item['sugestao_reposicao'] ?></td>
                            <td><?= htmlspecialchars((string) $item['status_estoque'], ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>

        <hr>

        <!-- RANKING DE SAÍDAS -->
        <section>
            <h2>Ranking de Produtos por Saída</h2>
            <table border="1" cellpadding="6" cellspacing="0">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Produto</th>
                        <th>Categoria</th>
                        <th>Unidades Saídas</th>
                        <th>Valor Total Saídas</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($ranking as $row): ?>
                        <tr>
                            <td><?= (int) $row['produto_id'] ?></td>
                            <td><?= htmlspecialchars((string) $row['produto'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string) $row['categoria'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= (int) $row['unidades_saidas'] ?></td>
                            <td>R$ <?= number_format((float) $row['valor_total_saidas'], 2, ',', '.') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>

        <hr>

        <!-- HISTÓRICO DE PREÇOS -->
        <section>
            <h2>Histórico de Alteração de Preços</h2>
            <table border="1" cellpadding="6" cellspacing="0">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Produto</th>
                        <th>Preço Antigo</th>
                        <th>Preço Novo</th>
                        <th>Data/Hora</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($historicoPrecos as $hist): ?>
                        <tr>
                            <td><?= (int) $hist['id'] ?></td>
                            <td><?= htmlspecialchars((string) $hist['produto'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td>R$ <?= number_format((float) $hist['preco_antigo'], 2, ',', '.') ?></td>
                            <td>R$ <?= number_format((float) $hist['preco_novo'], 2, ',', '.') ?></td>
                            <td><?= htmlspecialchars((string) $hist['alterado_em'], ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    </main>
</body>
</html>