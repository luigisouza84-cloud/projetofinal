<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../includes/autenticacao.php';
require_once __DIR__ . '/../includes/conexao.php';

function responder(int $status, array $conteudo): never
{
    http_response_code($status);
    echo json_encode($conteudo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!estaLogado()) {
    responder(401, ['ok' => false, 'erro' => 'Sessão expirada. Faça login novamente.']);
}

$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) {
    responder(400, ['ok' => false, 'erro' => 'Informe um produto válido.']);
}

try {
    // View V1 (vw_estoque_produtos): o status vem da Function fn_status_estoque
    $stmt = $pdo->prepare(
        'SELECT produto_id, produto, categoria, preco, quantidade_estoque, estoque_minimo, status_estoque
         FROM vw_estoque_produtos
         WHERE produto_id = :id AND ativo = 1
         LIMIT 1'
    );
    $stmt->execute([':id' => $id]);
    $produto = $stmt->fetch();
} catch (Throwable $e) {
    responder(500, ['ok' => false, 'erro' => 'Erro ao consultar o produto.']);
}

if (!$produto) {
    responder(404, ['ok' => false, 'erro' => 'Produto não encontrado ou inativo.']);
}

responder(200, ['ok' => true, 'produto' => $produto]);
