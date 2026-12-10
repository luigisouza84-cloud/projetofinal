<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/autenticacao.php';
require_once __DIR__ . '/../includes/conexao.php';

exigirLogin('/Projeto_final_pasta/login.php');
$usuario = usuarioAtual();

$mensagemSucesso = '';
$mensagemErro = '';

// Movimentação ativa na sessão para facilitar o fluxo de venda/saída
if (!isset($_SESSION['movimentacao_ativa_id'])) {
    $_SESSION['movimentacao_ativa_id'] = null;
}

/**
 * Extrai a mensagem legível quando o MySQL dispara SIGNAL SQLSTATE '45000'.
 */
function formatarErroBanco(Throwable $e): string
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
        if ($acao === 'nova_venda') {
            $stmtAbrir = $pdo->prepare('CALL sp_abrir_movimentacao(:usuario_id, @novo_mov_id)');
            $stmtAbrir->execute([':usuario_id' => (int) $usuario['id']]);

            $novoId = (int) $pdo->query('SELECT @novo_mov_id AS id')->fetchColumn();
            if ($novoId <= 0) {
                throw new RuntimeException('Não foi possível abrir uma nova venda.');
            }

            $_SESSION['movimentacao_ativa_id'] = $novoId;
            $mensagemSucesso = "Nova venda #{$novoId} iniciada! Adicione os itens e finalize quando terminar.";
        } elseif ($acao === 'selecionar_movimentacao') {
            $movId = (int) ($_POST['movimentacao_id'] ?? 0);
            if ($movId > 0) {
                $stmtCheck = $pdo->prepare(
                    "SELECT id FROM movimentacoes_estoque WHERE id = :id AND status = 'ABERTA' LIMIT 1"
                );
                $stmtCheck->execute([':id' => $movId]);
                if (!$stmtCheck->fetchColumn()) {
                    throw new RuntimeException('Essa movimentação não está ABERTA.');
                }
                $_SESSION['movimentacao_ativa_id'] = $movId;
                $mensagemSucesso = "Movimentação #{$movId} selecionada como venda ativa.";
            } else {
                $_SESSION['movimentacao_ativa_id'] = null;
            }
        } elseif ($acao === 'adicionar_item') {
            $produtoId = (int) ($_POST['produto_id'] ?? 0);
            $quantidade = (int) ($_POST['quantidade'] ?? 0);
            $movId = (int) ($_SESSION['movimentacao_ativa_id'] ?? 0);

            if ($produtoId <= 0 || $quantidade <= 0) {
                throw new RuntimeException('Selecione um produto e informe uma quantidade maior que zero.');
            }

            // Se ainda não há venda aberta na sessão, abre uma automaticamente
            if ($movId <= 0) {
                $stmtAbrir = $pdo->prepare('CALL sp_abrir_movimentacao(:usuario_id, @novo_mov_id)');
                $stmtAbrir->execute([':usuario_id' => (int) $usuario['id']]);

                $movId = (int) $pdo->query('SELECT @novo_mov_id AS id')->fetchColumn();
                if ($movId <= 0) {
                    throw new RuntimeException('Não foi possível abrir a venda.');
                }
                $_SESSION['movimentacao_ativa_id'] = $movId;
            }

            $stmtAdd = $pdo->prepare(
                'CALL sp_adicionar_item_movimentacao(:mov_id, :produto_id, :quantidade)'
            );
            $stmtAdd->execute([
                ':mov_id'     => $movId,
                ':produto_id' => $produtoId,
                ':quantidade' => $quantidade,
            ]);

            $mensagemSucesso = "Item adicionado na venda #{$movId}.";
        } elseif ($acao === 'finalizar_venda') {
            $movId = (int) ($_POST['movimentacao_id'] ?? ($_SESSION['movimentacao_ativa_id'] ?? 0));
            if ($movId <= 0) {
                throw new RuntimeException('Nenhuma venda ABERTA selecionada para finalizar.');
            }

            $stmtFin = $pdo->prepare('CALL sp_finalizar_movimentacao(:mov_id)');
            $stmtFin->execute([':mov_id' => $movId]);

            if ((int) ($_SESSION['movimentacao_ativa_id'] ?? 0) === $movId) {
                $_SESSION['movimentacao_ativa_id'] = null;
            }

            $mensagemSucesso = "Venda #{$movId} finalizada com sucesso! Pronta para iniciar uma nova.";
        } elseif ($acao === 'entrada_estoque') {
            $produtoId = (int) ($_POST['produto_id'] ?? 0);
            $quantidadeEntrada = (int) ($_POST['quantidade_entrada'] ?? 0);

            if ($produtoId <= 0 || $quantidadeEntrada <= 0) {
                throw new RuntimeException('Escolha um produto e informe uma quantidade de entrada maior que zero.');
            }

            $stmtUpd = $pdo->prepare(
                'UPDATE produtos
                 SET quantidade_estoque = quantidade_estoque + :qtd
                 WHERE id = :id AND ativo = 1'
            );
            $stmtUpd->execute([
                ':qtd' => $quantidadeEntrada,
                ':id'  => $produtoId,
            ]);

            if ($stmtUpd->rowCount() === 0) {
                throw new RuntimeException('Produto não encontrado ou inativo.');
            }

            $mensagemSucesso = "Entrada de +{$quantidadeEntrada} unidade(s) registrada no estoque.";
        }
    } catch (PDOException $e) {
        $mensagemErro = formatarErroBanco($e);
    } catch (Throwable $e) {
        $mensagemErro = $e->getMessage();
    }
}

// Garante que a movimentação ativa da sessão ainda existe e está ABERTA
$movAtivaId = (int) ($_SESSION['movimentacao_ativa_id'] ?? 0);
$vendaAtiva = null;
$itensVendaAtiva = [];

if ($movAtivaId > 0) {
    $stmtAtiva = $pdo->prepare(
        "SELECT id, data_movimentacao, status, valor_total,
                fn_total_movimentacao(id) AS total_calculado
         FROM movimentacoes_estoque
         WHERE id = :id AND status = 'ABERTA'
         LIMIT 1"
    );
    $stmtAtiva->execute([':id' => $movAtivaId]);
    $vendaAtiva = $stmtAtiva->fetch();

    if (!$vendaAtiva) {
        $_SESSION['movimentacao_ativa_id'] = null;
        $movAtivaId = 0;
    } else {
        $stmtItens = $pdo->prepare(
            'SELECT im.id, p.nome AS produto, im.quantidade, im.preco_unitario,
                    fn_calcular_subtotal(im.quantidade, im.preco_unitario) AS subtotal
             FROM itens_movimentacao im
             INNER JOIN produtos p ON p.id = im.produto_id
             WHERE im.movimentacao_id = :mov_id
             ORDER BY im.id ASC'
        );
        $stmtItens->execute([':mov_id' => $movAtivaId]);
        $itensVendaAtiva = $stmtItens->fetchAll();
    }
}

// Produtos ativos
$stmtProdutos = $pdo->prepare(
    'SELECT id, nome, preco, quantidade_estoque,
            fn_status_estoque(quantidade_estoque, estoque_minimo) AS status_estoque
     FROM produtos
     WHERE ativo = 1
     ORDER BY nome ASC'
);
$stmtProdutos->execute();
$produtos = $stmtProdutos->fetchAll();

// Outras movimentações ABERTAS (caso queira retomar alguma)
$stmtAbertas = $pdo->prepare(
    "SELECT id, data_movimentacao, valor_total
     FROM movimentacoes_estoque
     WHERE status = 'ABERTA'
     ORDER BY id DESC"
);
$stmtAbertas->execute();
$movimentacoesAbertas = $stmtAbertas->fetchAll();

// Resumo das movimentações via View V3
$stmtResumo = $pdo->prepare(
    'SELECT
        movimentacao_id,
        data_movimentacao,
        status,
        responsavel,
        perfil,
        total_linhas_itens,
        total_unidades,
        valor_total,
        fn_total_movimentacao(movimentacao_id) AS soma_itens
     FROM vw_resumo_movimentacoes
     ORDER BY movimentacao_id DESC'
);
$stmtResumo->execute();
$resumoMovimentacoes = $stmtResumo->fetchAll();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Vendas e Movimentações de Estoque</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <header>
        <h1>Vendas e Movimentações de Estoque</h1>
        <p>
            Usuário: <strong><?= htmlspecialchars((string) $usuario['nome'], ENT_QUOTES, 'UTF-8') ?></strong>
            (<?= htmlspecialchars((string) $usuario['perfil'], ENT_QUOTES, 'UTF-8') ?>)
        </p>
        <nav>
            <a href="estoque.php">Ver Estoque</a> |
            <a href="produtos.php">Produtos e Reposição</a> |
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

        <!-- 1. FLUXO DE VENDA / SAÍDA -->
        <section>
            <h2>Venda / Saída de Estoque</h2>

            <form method="POST" action="" style="display:inline;">
                <input type="hidden" name="acao" value="nova_venda">
                <button type="submit">Iniciar Nova Venda</button>
            </form>

            <?php if (count($movimentacoesAbertas) > 0): ?>
                <form method="POST" action="" style="display:inline; margin-left: 12px;">
                    <input type="hidden" name="acao" value="selecionar_movimentacao">
                    <label for="movimentacao_id">Venda ABERTA:</label>
                    <select name="movimentacao_id" id="movimentacao_id">
                        <?php foreach ($movimentacoesAbertas as $aberta): ?>
                            <option value="<?= (int) $aberta['id'] ?>" <?= (int) $aberta['id'] === $movAtivaId ? 'selected' : '' ?>>
                                #<?= (int) $aberta['id'] ?> (R$ <?= number_format((float) $aberta['valor_total'], 2, ',', '.') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit">Usar Esta</button>
                </form>
            <?php endif; ?>

            <?php if ($vendaAtiva): ?>
                <p>
                    Venda ativa: <strong>#<?= (int) $vendaAtiva['id'] ?></strong> |
                    Status: <strong><?= htmlspecialchars((string) $vendaAtiva['status'], ENT_QUOTES, 'UTF-8') ?></strong> |
                    Total atual: <strong>R$ <?= number_format((float) $vendaAtiva['total_calculado'], 2, ',', '.') ?></strong>
                </p>

                <?php if (count($itensVendaAtiva) > 0): ?>
                    <table border="1" cellpadding="6" cellspacing="0">
                        <thead>
                            <tr>
                                <th>Produto</th>
                                <th>Qtd</th>
                                <th>Preço Unit.</th>
                                <th>Subtotal</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($itensVendaAtiva as $item): ?>
                                <tr>
                                    <td><?= htmlspecialchars((string) $item['produto'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= (int) $item['quantidade'] ?></td>
                                    <td>R$ <?= number_format((float) $item['preco_unitario'], 2, ',', '.') ?></td>
                                    <td>R$ <?= number_format((float) $item['subtotal'], 2, ',', '.') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <br>
                    <form method="POST" action="">
                        <input type="hidden" name="acao" value="finalizar_venda">
                        <input type="hidden" name="movimentacao_id" value="<?= (int) $vendaAtiva['id'] ?>">
                        <button type="submit">Finalizar Venda #<?= (int) $vendaAtiva['id'] ?></button>
                    </form>
                <?php else: ?>
                    <p>Adicione pelo menos 1 item abaixo para poder finalizar esta venda.</p>
                <?php endif; ?>
            <?php else: ?>
                <p>Nenhuma venda aberta no momento. Clique em <strong>Iniciar Nova Venda</strong> ou adicione um item abaixo.</p>
            <?php endif; ?>

            <h3>Adicionar Item à Venda</h3>
            <form method="POST" action="">
                <input type="hidden" name="acao" value="adicionar_item">

                <label for="produto_venda">Produto:</label>
                <select name="produto_id" id="produto_venda" required>
                    <option value="">Selecione...</option>
                    <?php foreach ($produtos as $p): ?>
                        <option value="<?= (int) $p['id'] ?>">
                            <?= htmlspecialchars((string) $p['nome'], ENT_QUOTES, 'UTF-8') ?>
                            | R$ <?= number_format((float) $p['preco'], 2, ',', '.') ?>
                            | Disp.: <?= (int) $p['quantidade_estoque'] ?>
                            | <?= htmlspecialchars((string) $p['status_estoque'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label for="quantidade_venda">Quantidade:</label>
                <input type="number" name="quantidade" id="quantidade_venda" min="1" required>

                <button type="submit">Adicionar à Venda</button>
            </form>
        </section>

        <hr>

        <!-- 2. FLUXO DE ENTRADA DE ESTOQUE -->
        <section>
            <h2>Entrada de Estoque (Reposição)</h2>
            <form method="POST" action="">
                <input type="hidden" name="acao" value="entrada_estoque">

                <label for="produto_entrada">Produto:</label>
                <select name="produto_id" id="produto_entrada" required>
                    <option value="">Selecione...</option>
                    <?php foreach ($produtos as $p): ?>
                        <option value="<?= (int) $p['id'] ?>">
                            <?= htmlspecialchars((string) $p['nome'], ENT_QUOTES, 'UTF-8') ?>
                            (Atual: <?= (int) $p['quantidade_estoque'] ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label for="quantidade_entrada">Quantidade a adicionar:</label>
                <input type="number" name="quantidade_entrada" id="quantidade_entrada" min="1" required>

                <button type="submit">Registrar Entrada</button>
            </form>
        </section>

        <hr>

        <!-- 3. HISTÓRICO / RESUMO -->
        <section>
            <h2>Histórico de Movimentações</h2>
            <table border="1" cellpadding="6" cellspacing="0">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Data</th>
                        <th>Status</th>
                        <th>Responsável</th>
                        <th>Itens</th>
                        <th>Unidades</th>
                        <th>Valor Total</th>
                        <th>Soma dos Itens</th>
                        <th>Ação</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($resumoMovimentacoes as $mov): ?>
                        <tr>
                            <td><?= (int) $mov['movimentacao_id'] ?></td>
                            <td><?= htmlspecialchars((string) $mov['data_movimentacao'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string) $mov['status'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string) $mov['responsavel'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= (int) $mov['total_linhas_itens'] ?></td>
                            <td><?= (int) $mov['total_unidades'] ?></td>
                            <td>R$ <?= number_format((float) $mov['valor_total'], 2, ',', '.') ?></td>
                            <td>R$ <?= number_format((float) $mov['soma_itens'], 2, ',', '.') ?></td>
                            <td>
                                <?php if ($mov['status'] === 'ABERTA'): ?>
                                    <form method="POST" action="" style="display:inline;">
                                        <input type="hidden" name="acao" value="finalizar_venda">
                                        <input type="hidden" name="movimentacao_id" value="<?= (int) $mov['movimentacao_id'] ?>">
                                        <button type="submit">Finalizar</button>
                                    </form>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    </main>

<script src="../js/app.js"></script>
</body>
</html>