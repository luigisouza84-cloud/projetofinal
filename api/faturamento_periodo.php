<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../includes/autenticacao.php';
require_once __DIR__ . '/../includes/conexao.php';
if (!estaLogado()) { http_response_code(401); echo json_encode(['ok'=>false,'erro'=>'Sessão expirada.']); exit; }
$inicio = (string)($_GET['inicio'] ?? '');
$fim = (string)($_GET['fim'] ?? '');
$validar = static fn($v) => preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $v) === 1 && strtotime($v) !== false && date('Y-m-d', strtotime($v)) === $v;
if (!$validar($inicio) || !$validar($fim) || $inicio > $fim) { http_response_code(400); echo json_encode(['ok'=>false,'erro'=>'Informe um período válido (data inicial até data final).']); exit; }
$stmt = $pdo->prepare('SELECT fn_total_periodo(:inicio, :fim) AS faturamento');
$stmt->execute([':inicio'=>$inicio.' 00:00:00', ':fim'=>$fim.' 23:59:59']);
echo json_encode(['ok'=>true,'inicio'=>$inicio,'fim'=>$fim,'faturamento'=>(float)$stmt->fetchColumn()], JSON_UNESCAPED_UNICODE);
