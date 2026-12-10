<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/autenticacao.php';
require_once __DIR__ . '/../includes/conexao.php';

exigirLogin('/Projeto_final_pasta/login.php');
$usuario = usuarioAtual();

function h(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** Extrai a mensagem legível de um SIGNAL SQLSTATE '45000'. */
function msgErro(Throwable $e): string
{
    $msg = $e->getMessage();
    if (preg_match('/1644\s+\(45000\):\s*(.+)$/', $msg, $m)) {
        return trim($m[1]);
    }
    return $msg;
}

/** Executa uma consulta preparada e devolve a primeira coluna da primeira linha. */
function escalar(PDO $pdo, string $sql, array $params = []): mixed
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $v = $st->fetchColumn();
    $st->closeCursor();
    return $v;
}

function linha(PDO $pdo, string $sql, array $params = []): array|false
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $r = $st->fetch();
    $st->closeCursor();
    return $r;
}

function dataValida(string $valor, string $padrao): string
{
    $d = DateTime::createFromFormat('Y-m-d', $valor);
    return ($d && $d->format('Y-m-d') === $valor) ? $valor : $padrao;
}

function brl(mixed $v): string
{
    return 'R$ ' . number_format((float) $v, 2, ',', '.');
}

function tabelaHtml(array $linhas): string
{
    if (count($linhas) === 0) {
        return '<p>Nenhum registro.</p>';
    }
    $html = '<div style="overflow-x:auto"><table><thead><tr>';
    foreach (array_keys($linhas[0]) as $col) {
        $html .= '<th>' . h($col) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($linhas as $l) {
        $html .= '<tr>';
        foreach ($l as $v) {
            $html .= '<td>' . h($v ?? '—') . '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}

/**
 * TESTE INTEGRADO de Procedures e Triggers.
 * Tudo roda dentro de uma transação que termina em ROLLBACK:
 * os dados do sistema NÃO são alterados.
 */
function executarTesteIntegrado(PDO $pdo, int $usuarioId, int $produtoId, int $qtd): array
{
    $passos = [];
    $add = function (string $objeto, string $teste, string $esperado, bool $ok, string $obtido) use (&$passos): void {
        $passos[] = ['objeto' => $objeto, 'teste' => $teste, 'esperado' => $esperado, 'ok' => $ok, 'obtido' => $obtido];
    };
    // Executa algo que DEVE ser bloqueado pelo banco; devolve [bloqueou, mensagem]
    $esperaErro = function (callable $acao): array {
        try {
            $acao();
            return [false, 'Nenhum erro foi disparado.'];
        } catch (PDOException $e) {
            return [true, msgErro($e)];
        }
    };

    $prod = linha($pdo, 'SELECT categoria_id, preco, quantidade_estoque FROM produtos WHERE id = :id AND ativo = 1', [':id' => $produtoId]);
    if (!$prod) {
        throw new RuntimeException('Produto não encontrado ou inativo.');
    }
    $estoqueIni = (int) $prod['quantidade_estoque'];
    $precoIni   = (float) $prod['preco'];
    $categoria  = (int) $prod['categoria_id'];

    if ($qtd < 1 || $qtd > $estoqueIni) {
        throw new RuntimeException("Escolha uma quantidade entre 1 e {$estoqueIni} (estoque atual do produto selecionado).");
    }

    $pdo->beginTransaction();
    try {
        // P2 - abrir movimentação
        $st = $pdo->prepare('CALL sp_abrir_movimentacao(:u, @teste_mov_id)');
        $st->execute([':u' => $usuarioId]);
        $st->closeCursor();
        $movId = (int) escalar($pdo, 'SELECT @teste_mov_id');
        $add('Procedure sp_abrir_movimentacao', 'Abrir uma movimentação para o usuário logado', 'Movimentação ABERTA criada',
            $movId > 0, "Movimentação #{$movId} criada");

        // P3 - adicionar item (aciona Function e Triggers T1 e T2)
        $st = $pdo->prepare('CALL sp_adicionar_item_movimentacao(:m, :p, :q)');
        $st->execute([':m' => $movId, ':p' => $produtoId, ':q' => $qtd]);
        $st->closeCursor();

        $item = linha($pdo, 'SELECT quantidade, preco_unitario, subtotal FROM itens_movimentacao WHERE movimentacao_id = :m', [':m' => $movId]);
        $subEsperado = round($qtd * $precoIni, 2);
        $subObtido = $item ? (float) $item['subtotal'] : -1.0;
        $add('Procedure sp_adicionar_item_movimentacao', "Adicionar {$qtd} unidade(s) do produto #{$produtoId}", 'Item gravado com preço atual do produto',
            $item !== false, $item ? "Item gravado: {$item['quantidade']} x " . brl($item['preco_unitario']) : 'Item não encontrado');
        $add('Function fn_calcular_subtotal (via trigger trg_bi_itens_movimentacao)', 'Subtotal do item = quantidade x preço', brl($subEsperado),
            abs($subObtido - $subEsperado) < 0.005, brl($subObtido));

        $estoqueApos = (int) escalar($pdo, 'SELECT quantidade_estoque FROM produtos WHERE id = :id', [':id' => $produtoId]);
        $add('Trigger trg_ai_itens_movimentacao', 'Baixa automática no estoque após inserir o item', "Estoque de {$estoqueIni} para " . ($estoqueIni - $qtd),
            $estoqueApos === $estoqueIni - $qtd, "Estoque de {$estoqueIni} para {$estoqueApos}");

        $valorMov = (float) escalar($pdo, 'SELECT valor_total FROM movimentacoes_estoque WHERE id = :m', [':m' => $movId]);
        $add('Trigger trg_ai_itens_movimentacao + Function fn_total_movimentacao', 'valor_total da movimentação atualizado automaticamente', brl($subEsperado),
            abs($valorMov - $subEsperado) < 0.005, brl($valorMov));

        // T1 - bloqueio de saída maior que o estoque (INSERT direto, sem passar pela procedure)
        [$bloqueou, $msg] = $esperaErro(function () use ($pdo, $movId, $produtoId, $estoqueApos, $precoIni): void {
            $st = $pdo->prepare('INSERT INTO itens_movimentacao (movimentacao_id, produto_id, quantidade, preco_unitario) VALUES (:m, :p, :q, :pr)');
            $st->execute([':m' => $movId, ':p' => $produtoId, ':q' => $estoqueApos + 1, ':pr' => number_format($precoIni, 2, '.', '')]);
        });
        $add('Trigger trg_bi_itens_movimentacao', 'INSERT direto de quantidade maior que o estoque', 'Bloqueado com mensagem de erro', $bloqueou, $msg);

        // P3 - validação de estoque na procedure
        [$bloqueou, $msg] = $esperaErro(function () use ($pdo, $movId, $produtoId, $estoqueApos): void {
            $st = $pdo->prepare('CALL sp_adicionar_item_movimentacao(:m, :p, :q)');
            $st->execute([':m' => $movId, ':p' => $produtoId, ':q' => $estoqueApos + 1]);
            $st->closeCursor();
        });
        $add('Procedure sp_adicionar_item_movimentacao', 'Adicionar quantidade maior que o estoque disponível', 'Bloqueado com mensagem de erro', $bloqueou, $msg);

        // P4 - finalizar movimentação (aciona T4 em caso de sucesso)
        $st = $pdo->prepare('CALL sp_finalizar_movimentacao(:m)');
        $st->execute([':m' => $movId]);
        $st->closeCursor();
        $mov = linha($pdo, 'SELECT status, valor_total, fn_total_movimentacao(id) AS soma FROM movimentacoes_estoque WHERE id = :m', [':m' => $movId]);
        $add('Procedure sp_finalizar_movimentacao', 'Finalizar a movimentação com 1 item', 'Status FINALIZADA e valor_total = soma dos itens',
            $mov && $mov['status'] === 'FINALIZADA' && abs((float) $mov['valor_total'] - (float) $mov['soma']) < 0.005,
            $mov ? "Status {$mov['status']}, total " . brl($mov['valor_total']) : 'Movimentação não encontrada');

        // Movimentação vazia para testar as regras de finalização
        $st = $pdo->prepare('CALL sp_abrir_movimentacao(:u, @teste_mov_vazia)');
        $st->execute([':u' => $usuarioId]);
        $st->closeCursor();
        $movVazia = (int) escalar($pdo, 'SELECT @teste_mov_vazia');

        [$bloqueou, $msg] = $esperaErro(function () use ($pdo, $movVazia): void {
            $st = $pdo->prepare('CALL sp_finalizar_movimentacao(:m)');
            $st->execute([':m' => $movVazia]);
            $st->closeCursor();
        });
        $add('Procedure sp_finalizar_movimentacao', "Finalizar movimentação #{$movVazia} sem itens", 'Bloqueado com mensagem de erro', $bloqueou, $msg);

        [$bloqueou, $msg] = $esperaErro(function () use ($pdo, $movVazia): void {
            $st = $pdo->prepare("UPDATE movimentacoes_estoque SET status = 'FINALIZADA' WHERE id = :m");
            $st->execute([':m' => $movVazia]);
        });
        $add('Trigger trg_bu_movimentacoes_finalizar', 'UPDATE direto para FINALIZADA sem itens', 'Bloqueado com mensagem de erro', $bloqueou, $msg);

        // T3 - histórico de preços
        $precoNovo = round($precoIni + 1, 2);
        $st = $pdo->prepare('UPDATE produtos SET preco = :n WHERE id = :id');
        $st->execute([':n' => number_format($precoNovo, 2, '.', ''), ':id' => $produtoId]);
        $hist = linha($pdo, 'SELECT preco_antigo, preco_novo FROM historico_precos WHERE produto_id = :p ORDER BY id DESC LIMIT 1', [':p' => $produtoId]);
        $add('Trigger trg_au_produtos_preco', 'Alterar o preço do produto de ' . brl($precoIni) . ' para ' . brl($precoNovo), 'Linha criada em historico_precos',
            $hist && abs((float) $hist['preco_antigo'] - $precoIni) < 0.005 && abs((float) $hist['preco_novo'] - $precoNovo) < 0.005,
            $hist ? brl($hist['preco_antigo']) . ' → ' . brl($hist['preco_novo']) : 'Nenhum registro no histórico');

        // P1 - cadastrar produto
        $st = $pdo->prepare('CALL sp_cadastrar_produto(:u, :c, :n, :p, :q, :m)');
        $st->execute([':u' => $usuarioId, ':c' => $categoria, ':n' => 'Produto de Teste (será desfeito)', ':p' => '9.99', ':q' => 3, ':m' => 1]);
        $novoId = (int) $st->fetchColumn();
        $st->closeCursor();
        $existe = (int) escalar($pdo, 'SELECT COUNT(*) FROM produtos WHERE id = :id', [':id' => $novoId]);
        $add('Procedure sp_cadastrar_produto', 'Cadastrar um produto de teste', 'Produto criado e id retornado', $novoId > 0 && $existe === 1, "Produto #{$novoId} criado");

        [$bloqueou, $msg] = $esperaErro(function () use ($pdo, $usuarioId): void {
            $st = $pdo->prepare('CALL sp_cadastrar_produto(:u, 999999, :n, :p, 1, 1)');
            $st->execute([':u' => $usuarioId, ':n' => 'Produto inválido', ':p' => '1.00']);
            $st->closeCursor();
        });
        $add('Procedure sp_cadastrar_produto', 'Cadastrar produto com categoria inexistente', 'Bloqueado com mensagem de erro', $bloqueou, $msg);
    } catch (Throwable $e) {
        $add('Erro inesperado', 'Execução interrompida', 'Sem erros', false, msgErro($e));
    }

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $estoqueFinal = (int) escalar($pdo, 'SELECT quantidade_estoque FROM produtos WHERE id = :id', [':id' => $produtoId]);
    $precoFinal   = (float) escalar($pdo, 'SELECT preco FROM produtos WHERE id = :id', [':id' => $produtoId]);
    $add('ROLLBACK', 'Desfazer todas as alterações do teste', "Estoque {$estoqueIni} e preço " . brl($precoIni) . ' preservados',
        $estoqueFinal === $estoqueIni && abs($precoFinal - $precoIni) < 0.005, "Estoque {$estoqueFinal}, preço " . brl($precoFinal));

    return $passos;
}

// ------------------------------------------------------------------
// Processamento dos formulários
// ------------------------------------------------------------------
$acao = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) ($_POST['acao'] ?? '') : '';
$fnRes = [];
$passosTeste = null;
$erroTeste = '';

try {
    if ($acao === 'fn_subtotal') {
        $q = (int) ($_POST['quantidade'] ?? 0);
        $p = str_replace(',', '.', trim((string) ($_POST['preco'] ?? '')));
        if (!is_numeric($p)) {
            throw new RuntimeException('Informe um preço numérico.');
        }
        $r = escalar($pdo, 'SELECT fn_calcular_subtotal(:q, :p)', [':q' => $q, ':p' => $p]);
        $fnRes['fn_subtotal'] = ['chamada' => "fn_calcular_subtotal({$q}, {$p})", 'resultado' => brl($r)];
    } elseif ($acao === 'fn_status') {
        $q = (int) ($_POST['quantidade'] ?? 0);
        $m = (int) ($_POST['minimo'] ?? 0);
        $r = escalar($pdo, 'SELECT fn_status_estoque(:q, :m)', [':q' => $q, ':m' => $m]);
        $fnRes['fn_status'] = ['chamada' => "fn_status_estoque({$q}, {$m})", 'resultado' => (string) $r];
    } elseif ($acao === 'fn_total_mov') {
        $id = (int) ($_POST['movimentacao_id'] ?? 0);
        $r = escalar($pdo, 'SELECT fn_total_movimentacao(:id)', [':id' => $id]);
        $fnRes['fn_total_mov'] = ['chamada' => "fn_total_movimentacao({$id})", 'resultado' => brl($r)];
    } elseif ($acao === 'fn_periodo') {
        $ini = dataValida((string) ($_POST['data_ini'] ?? ''), date('Y-m-01'));
        $fim = dataValida((string) ($_POST['data_fim'] ?? ''), date('Y-m-t'));
        $r = escalar($pdo, 'SELECT fn_total_periodo(:i, :f)', [':i' => $ini . ' 00:00:00', ':f' => $fim . ' 23:59:59']);
        $fnRes['fn_periodo'] = ['chamada' => "fn_total_periodo('{$ini}', '{$fim}')", 'resultado' => brl($r)];
    } elseif ($acao === 'teste_integrado') {
        $passosTeste = executarTesteIntegrado(
            $pdo,
            (int) $usuario['id'],
            (int) ($_POST['produto_id'] ?? 0),
            (int) ($_POST['quantidade'] ?? 0)
        );
    }
} catch (PDOException $e) {
    $erroTeste = msgErro($e);
} catch (Throwable $e) {
    $erroTeste = $e->getMessage();
}

// ------------------------------------------------------------------
// Dados exibidos na página
// ------------------------------------------------------------------
$inventario = [
    'Functions'  => $pdo->query("SELECT ROUTINE_NAME AS nome FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'FUNCTION' ORDER BY ROUTINE_NAME")->fetchAll(PDO::FETCH_COLUMN),
    'Procedures' => $pdo->query("SELECT ROUTINE_NAME AS nome FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE' ORDER BY ROUTINE_NAME")->fetchAll(PDO::FETCH_COLUMN),
    'Views'      => $pdo->query('SELECT TABLE_NAME AS nome FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_COLUMN),
    'Triggers'   => $pdo->query('SELECT TRIGGER_NAME AS nome FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME')->fetchAll(PDO::FETCH_COLUMN),
];

$views = [
    'vw_estoque_produtos'        => 'SELECT produto_id, produto, categoria, preco, quantidade_estoque, estoque_minimo, status_estoque, valor_em_estoque FROM vw_estoque_produtos ORDER BY produto_id LIMIT 5',
    'vw_produtos_reposicao'      => 'SELECT produto_id, produto, quantidade_estoque, estoque_minimo, sugestao_reposicao, status_estoque FROM vw_produtos_reposicao ORDER BY produto_id LIMIT 5',
    'vw_resumo_movimentacoes'    => 'SELECT movimentacao_id, data_movimentacao, status, responsavel, total_linhas_itens, total_unidades, valor_total FROM vw_resumo_movimentacoes ORDER BY movimentacao_id DESC LIMIT 5',
    'vw_ranking_saidas'          => 'SELECT produto_id, produto, categoria, unidades_saidas, valor_total_saidas FROM vw_ranking_saidas LIMIT 5',
];

$produtos = $pdo->query('SELECT id, nome, quantidade_estoque FROM produtos WHERE ativo = 1 AND quantidade_estoque > 0 ORDER BY nome ASC')->fetchAll();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Testes do Banco - Controle de Estoque</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <header>
        <h1>Testes do Banco de Dados</h1>
        <p>
            Usuário: <strong><?= h($usuario['nome']) ?></strong> (<?= h($usuario['perfil']) ?>)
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
        <?php if ($erroTeste !== ''): ?>
            <div class="alerta alerta-erro"><?= h($erroTeste) ?></div>
        <?php endif; ?>

        <section>
            <h2>1. Objetos existentes no banco</h2>
            <p>Lidos diretamente do banco neste momento (esperado: 4 de cada).</p>
            <table>
                <thead><tr><th>Tipo</th><th>Quantidade</th><th>Nomes</th></tr></thead>
                <tbody>
                    <?php foreach ($inventario as $tipo => $nomes): ?>
                        <tr>
                            <td><?= h($tipo) ?></td>
                            <td>
                                <span class="badge <?= count($nomes) === 4 ? 'badge-normal' : 'badge-critico' ?>"><?= count($nomes) ?></span>
                            </td>
                            <td><?= h(implode(', ', $nomes)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>

        <section>
            <h2>2. Testar as Functions</h2>
            <p>Cada formulário executa um <code>SELECT fn_...</code> no banco e mostra o retorno.</p>

            <h3>fn_calcular_subtotal(quantidade, preço)</h3>
            <form method="POST" action="">
                <input type="hidden" name="acao" value="fn_subtotal">
                <label>Quantidade <input type="number" name="quantidade" value="3" required></label>
                <label>Preço unitário <input type="text" name="preco" value="35.00" required></label>
                <button type="submit">Executar</button>
            </form>
            <?php if (isset($fnRes['fn_subtotal'])): ?>
                <div class="alerta alerta-sucesso"><code><?= h($fnRes['fn_subtotal']['chamada']) ?></code> → <strong><?= h($fnRes['fn_subtotal']['resultado']) ?></strong></div>
            <?php endif; ?>

            <h3>fn_status_estoque(quantidade, estoque mínimo)</h3>
            <form method="POST" action="">
                <input type="hidden" name="acao" value="fn_status">
                <label>Quantidade <input type="number" name="quantidade" value="2" required></label>
                <label>Estoque mínimo <input type="number" name="minimo" value="5" required></label>
                <button type="submit">Executar</button>
            </form>
            <?php if (isset($fnRes['fn_status'])): ?>
                <div class="alerta alerta-sucesso"><code><?= h($fnRes['fn_status']['chamada']) ?></code> → <strong><?= h($fnRes['fn_status']['resultado']) ?></strong></div>
            <?php endif; ?>

            <h3>fn_total_movimentacao(id da movimentação)</h3>
            <form method="POST" action="">
                <input type="hidden" name="acao" value="fn_total_mov">
                <label>Movimentação # <input type="number" name="movimentacao_id" value="1" min="1" required></label>
                <button type="submit">Executar</button>
            </form>
            <?php if (isset($fnRes['fn_total_mov'])): ?>
                <div class="alerta alerta-sucesso"><code><?= h($fnRes['fn_total_mov']['chamada']) ?></code> → <strong><?= h($fnRes['fn_total_mov']['resultado']) ?></strong></div>
            <?php endif; ?>

            <h3>fn_total_periodo(data inicial, data final)</h3>
            <form method="POST" action="">
                <input type="hidden" name="acao" value="fn_periodo">
                <label>De <input type="date" name="data_ini" value="<?= h(date('Y-m-01')) ?>" required></label>
                <label>Até <input type="date" name="data_fim" value="<?= h(date('Y-m-t')) ?>" required></label>
                <button type="submit">Executar</button>
            </form>
            <?php if (isset($fnRes['fn_periodo'])): ?>
                <div class="alerta alerta-sucesso"><code><?= h($fnRes['fn_periodo']['chamada']) ?></code> → <strong><?= h($fnRes['fn_periodo']['resultado']) ?></strong></div>
            <?php endif; ?>
        </section>

        <section>
            <h2>3. Testar as Views</h2>
            <p>Primeiras linhas de cada View, consultadas ao carregar a página.</p>
            <?php foreach ($views as $nomeView => $sqlView): ?>
                <h3><?= h($nomeView) ?></h3>
                <?php
                try {
                    echo tabelaHtml($pdo->query($sqlView)->fetchAll());
                } catch (Throwable $e) {
                    echo '<div class="alerta alerta-erro">' . h($e->getMessage()) . '</div>';
                }
                ?>
            <?php endforeach; ?>
        </section>

        <section>
            <h2>4. Testar Procedures e Triggers</h2>
            <p>
                Executa um fluxo completo (abrir movimentação, adicionar item, finalizar, alterar preço, cadastrar produto)
                e também tenta violar as regras para provar que os Triggers e as Procedures bloqueiam.
                <strong>Tudo é desfeito com ROLLBACK ao final: nenhum dado do sistema é alterado.</strong>
            </p>
            <form method="POST" action="">
                <input type="hidden" name="acao" value="teste_integrado">
                <label>Produto
                    <select name="produto_id" required>
                        <?php foreach ($produtos as $p): ?>
                            <option value="<?= (int) $p['id'] ?>" <?= (int) ($_POST['produto_id'] ?? 0) === (int) $p['id'] ? 'selected' : '' ?>>
                                <?= h($p['nome']) ?> (estoque: <?= (int) $p['quantidade_estoque'] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Quantidade
                    <input type="number" name="quantidade" min="1" value="<?= h($_POST['quantidade'] ?? 1) ?>" required>
                </label>
                <button type="submit">Executar teste completo</button>
            </form>

            <?php if ($passosTeste !== null): ?>
                <?php
                $total = count($passosTeste);
                $aprovados = count(array_filter($passosTeste, static fn(array $p): bool => $p['ok']));
                ?>
                <div class="alerta <?= $aprovados === $total ? 'alerta-sucesso' : 'alerta-erro' ?>">
                    <?= $aprovados ?> de <?= $total ?> verificações aprovadas.
                </div>
                <div style="overflow-x:auto">
                    <table>
                        <thead>
                            <tr><th>#</th><th>Objeto</th><th>Teste</th><th>Esperado</th><th>Obtido</th><th>Resultado</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($passosTeste as $i => $p): ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td><?= h($p['objeto']) ?></td>
                                    <td><?= h($p['teste']) ?></td>
                                    <td><?= h($p['esperado']) ?></td>
                                    <td><?= h($p['obtido']) ?></td>
                                    <td><span class="badge <?= $p['ok'] ? 'badge-normal' : 'badge-zerado' ?>"><?= $p['ok'] ? 'APROVADO' : 'FALHOU' ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>

<script src="../js/app.js"></script>
</body>
</html>
