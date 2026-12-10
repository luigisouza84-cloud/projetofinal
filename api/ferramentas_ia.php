<?php
declare(strict_types=1);

/**
 * Ferramentas somente leitura disponibilizadas ao assistente.
 * Nenhuma função executa INSERT, UPDATE, DELETE, DDL ou SQL recebido do modelo.
 */

function executarFerramentaIA(PDO $pdo, string $nome, array $args): array
{
    switch ($nome) {
        case 'consultar_estoque':
            $termo = trim((string)($args['termo'] ?? ''));
            if ($termo === '') {
                return ['erro' => 'Informe o nome ou parte do nome do produto.'];
            }
            $stmt = $pdo->prepare(
                "SELECT produto_id, produto, categoria, preco, quantidade_estoque,
                        estoque_minimo, status_estoque, valor_em_estoque
                 FROM vw_estoque_produtos
                 WHERE ativo = 1 AND (produto LIKE :termo_produto OR categoria LIKE :termo_categoria)
                 ORDER BY produto ASC LIMIT 30"
            );
            $stmt->execute([':termo_produto' => '%' . $termo . '%', ':termo_categoria' => '%' . $termo . '%']);
            $linhas = $stmt->fetchAll();
            return ['quantidade_resultados' => count($linhas), 'produtos' => $linhas];

        case 'buscar_produtos':
            $termo = trim((string)($args['termo'] ?? ''));
            if ($termo === '') {
                return ['erro' => 'Informe o termo de pesquisa.'];
            }
            $stmt = $pdo->prepare(
                "SELECT produto_id, produto, categoria, preco, quantidade_estoque,
                        estoque_minimo, status_estoque
                 FROM vw_estoque_produtos
                 WHERE ativo = 1 AND (produto LIKE :termo_produto OR categoria LIKE :termo_categoria)
                 ORDER BY produto ASC LIMIT 30"
            );
            $stmt->execute([':termo_produto' => '%' . $termo . '%', ':termo_categoria' => '%' . $termo . '%']);
            $resultados = $stmt->fetchAll();
            return ['quantidade_resultados' => count($resultados), 'resultados' => $resultados];

        case 'listar_reposicao':
            $stmt = $pdo->query(
                "SELECT produto_id, produto, categoria, quantidade_estoque, estoque_minimo,
                        sugestao_reposicao, status_estoque, preco
                 FROM vw_produtos_reposicao
                 ORDER BY quantidade_estoque ASC, produto ASC LIMIT 100"
            );
            return ['produtos_para_reposicao' => $stmt->fetchAll()];

        case 'ranking_saidas':
            $limite = max(1, min(20, (int)($args['limite'] ?? 10)));
            $stmt = $pdo->prepare(
                "SELECT produto_id, produto, categoria, unidades_saidas, valor_total_saidas
                 FROM vw_ranking_saidas
                 ORDER BY unidades_saidas DESC, valor_total_saidas DESC LIMIT :limite"
            );
            $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
            $stmt->execute();
            return ['ranking_de_produtos' => $stmt->fetchAll()];

        case 'resumo_vendas':
            $inicio = validarDataIA((string)($args['data_inicio'] ?? ''));
            $fim = validarDataIA((string)($args['data_fim'] ?? ''));
            if (!$inicio || !$fim || $inicio > $fim) {
                return ['erro' => 'Informe data_inicio e data_fim válidas no formato AAAA-MM-DD, com início anterior ao fim.'];
            }
            $fimInclusivo = $fim . ' 23:59:59';
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) AS quantidade_vendas,
                        COALESCE(SUM(valor_total), 0) AS faturamento_total,
                        COALESCE(AVG(valor_total), 0) AS ticket_medio
                 FROM movimentacoes_estoque
                 WHERE status = 'FINALIZADA'
                   AND data_movimentacao BETWEEN :inicio AND :fim"
            );
            $stmt->execute([':inicio' => $inicio . ' 00:00:00', ':fim' => $fimInclusivo]);
            $resumo = $stmt->fetch() ?: [];
            $stmtItens = $pdo->prepare(
                "SELECT COALESCE(SUM(im.quantidade), 0) AS unidades_vendidas
                 FROM itens_movimentacao im
                 INNER JOIN movimentacoes_estoque m ON m.id = im.movimentacao_id
                 WHERE m.status = 'FINALIZADA'
                   AND m.data_movimentacao BETWEEN :inicio AND :fim"
            );
            $stmtItens->execute([':inicio' => $inicio . ' 00:00:00', ':fim' => $fimInclusivo]);
            $resumo['unidades_vendidas'] = (int)$stmtItens->fetchColumn();
            $resumo['periodo'] = ['inicio' => $inicio, 'fim' => $fim];
            return $resumo;

        case 'buscar_movimentacoes':
            $status = strtoupper(trim((string)($args['status'] ?? '')));
            $permitidos = ['', 'ABERTA', 'FINALIZADA', 'CANCELADA'];
            if (!in_array($status, $permitidos, true)) {
                return ['erro' => 'Status inválido. Use ABERTA, FINALIZADA ou CANCELADA.'];
            }
            $inicio = trim((string)($args['data_inicio'] ?? ''));
            $fim = trim((string)($args['data_fim'] ?? ''));
            $sql = "SELECT movimentacao_id, data_movimentacao, status, responsavel,
                           perfil, total_linhas_itens, total_unidades, valor_total
                    FROM vw_resumo_movimentacoes WHERE 1=1";
            $params = [];
            if ($status !== '') {
                $sql .= " AND status = :status";
                $params[':status'] = $status;
            }
            if ($inicio !== '') {
                $d = validarDataIA($inicio);
                if (!$d) return ['erro' => 'data_inicio inválida. Use AAAA-MM-DD.'];
                $sql .= " AND data_movimentacao >= :inicio";
                $params[':inicio'] = $d . ' 00:00:00';
            }
            if ($fim !== '') {
                $d = validarDataIA($fim);
                if (!$d) return ['erro' => 'data_fim inválida. Use AAAA-MM-DD.'];
                $sql .= " AND data_movimentacao <= :fim";
                $params[':fim'] = $d . ' 23:59:59';
            }
            $sql .= " ORDER BY data_movimentacao DESC LIMIT 50";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return ['movimentacoes' => $stmt->fetchAll()];

        case 'resumo_geral_estoque':
            $stmt = $pdo->query(
                "SELECT COUNT(*) AS total_produtos,
                        COALESCE(SUM(quantidade_estoque), 0) AS total_unidades,
                        COALESCE(SUM(valor_em_estoque), 0) AS valor_total_estoque,
                        SUM(CASE WHEN status_estoque = 'ZERADO' THEN 1 ELSE 0 END) AS produtos_zerados,
                        SUM(CASE WHEN status_estoque = 'CRITICO' THEN 1 ELSE 0 END) AS produtos_criticos
                 FROM vw_estoque_produtos WHERE ativo = 1"
            );
            return ['resumo_estoque' => $stmt->fetch() ?: []];

        case 'buscar_historico_precos':
            $termo = trim((string)($args['termo'] ?? ''));
            if ($termo === '') return ['erro' => 'Informe o nome do produto.'];
            $stmt = $pdo->prepare(
                "SELECT p.nome AS produto, hp.preco_antigo, hp.preco_novo, hp.alterado_em
                 FROM historico_precos hp
                 INNER JOIN produtos p ON p.id = hp.produto_id
                 WHERE p.nome LIKE :termo
                 ORDER BY hp.alterado_em DESC LIMIT 30"
            );
            $stmt->execute([':termo' => '%' . $termo . '%']);
            return ['historico_de_precos' => $stmt->fetchAll()];

        default:
            return ['erro' => 'Ferramenta não reconhecida.'];
    }
}

function validarDataIA(string $data): ?string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $data);
    return $dt && $dt->format('Y-m-d') === $data ? $data : null;
}

/** Definições de ferramentas permitidas; todas são exclusivamente de leitura. */
function ferramentasDisponiveisIA(): array
{
    return [
        ['type' => 'function', 'function' => [
            'name' => 'consultar_estoque',
            'description' => 'Consulta quantidade, preço, categoria, estoque mínimo e situação de um produto ou categoria no banco real.',
            'parameters' => ['type' => 'object', 'properties' => [
                'termo' => ['type' => 'string', 'description' => 'Nome ou parte do nome do produto ou categoria, por exemplo SSD.']
            ], 'required' => ['termo']]
        ]],
        ['type' => 'function', 'function' => [
            'name' => 'buscar_produtos',
            'description' => 'Pesquisa produtos ativos pelo nome ou categoria no catálogo do sistema.',
            'parameters' => ['type' => 'object', 'properties' => [
                'termo' => ['type' => 'string', 'description' => 'Termo a pesquisar.']
            ], 'required' => ['termo']]
        ]],
        ['type' => 'function', 'function' => [
            'name' => 'listar_reposicao',
            'description' => 'Lista produtos zerados ou abaixo do estoque mínimo e a quantidade sugerida para reposição.',
            'parameters' => ['type' => 'object', 'properties' => new stdClass()]
        ]],
        ['type' => 'function', 'function' => [
            'name' => 'ranking_saidas',
            'description' => 'Consulta ranking de produtos por unidades vendidas em movimentações finalizadas.',
            'parameters' => ['type' => 'object', 'properties' => [
                'limite' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'description' => 'Quantidade de posições do ranking.']
            ]]
        ]],
        ['type' => 'function', 'function' => [
            'name' => 'resumo_vendas',
            'description' => 'Calcula vendas finalizadas, faturamento, ticket médio e unidades vendidas em um período.',
            'parameters' => ['type' => 'object', 'properties' => [
                'data_inicio' => ['type' => 'string', 'description' => 'Data inicial AAAA-MM-DD.'],
                'data_fim' => ['type' => 'string', 'description' => 'Data final AAAA-MM-DD.']
            ], 'required' => ['data_inicio', 'data_fim']]
        ]],
        ['type' => 'function', 'function' => [
            'name' => 'buscar_movimentacoes',
            'description' => 'Pesquisa movimentações do sistema, com responsável, data, status, unidades e valor. Filtros são opcionais.',
            'parameters' => ['type' => 'object', 'properties' => [
                'status' => ['type' => 'string', 'enum' => ['ABERTA', 'FINALIZADA', 'CANCELADA']],
                'data_inicio' => ['type' => 'string', 'description' => 'Data inicial opcional AAAA-MM-DD.'],
                'data_fim' => ['type' => 'string', 'description' => 'Data final opcional AAAA-MM-DD.']
            ]]
        ]],
        ['type' => 'function', 'function' => [
            'name' => 'resumo_geral_estoque',
            'description' => 'Retorna quantidade de produtos ativos, unidades em estoque, valor total e contagem de produtos zerados/críticos.',
            'parameters' => ['type' => 'object', 'properties' => new stdClass()]
        ]],
        ['type' => 'function', 'function' => [
            'name' => 'buscar_historico_precos',
            'description' => 'Consulta alterações históricas de preço de um produto.',
            'parameters' => ['type' => 'object', 'properties' => [
                'termo' => ['type' => 'string', 'description' => 'Nome ou parte do nome do produto.']
            ], 'required' => ['termo']]
        ]],
    ];
}
