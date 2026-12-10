<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/autenticacao.php';
require_once __DIR__ . '/includes/conexao.php';

if (estaLogado()) {
    header('Location: pages/estoque.php');
    exit;
}

$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim((string) ($_POST['email'] ?? ''));
    $senha = (string) ($_POST['senha'] ?? '');

    if ($email === '' || $senha === '') {
        $erro = 'Preencha e-mail e senha.';
    } else {
        $stmt = $pdo->prepare(
            'SELECT id, nome, email, senha_hash, perfil, ativo
             FROM usuarios
             WHERE email = :email
             LIMIT 1'
        );
        $stmt->execute([':email' => $email]);
        $usuario = $stmt->fetch();

        if (!$usuario || (int) $usuario['ativo'] !== 1 || !password_verify($senha, (string) $usuario['senha_hash'])) {
            $erro = 'E-mail ou senha inválidos, ou usuário inativo.';
        } else {
            loginUsuario($usuario);
            header('Location: pages/estoque.php');
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Controle de Estoque</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
    <header>
        <h1>Controle de Estoque</h1>
        <p>Acesse sua conta para gerenciar produtos, vendas e movimentações.</p>
    </header>

    <main>
        <section>
            <h2>Entrar</h2>

            <?php if ($erro !== ''): ?>
                <div class="alerta alerta-erro"><?= htmlspecialchars($erro, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <form method="POST" action="">
                <label for="email">
                    E-mail
                    <input type="email" name="email" id="email" required autocomplete="username">
                </label>

                <label for="senha">
                    Senha
                    <input type="password" name="senha" id="senha" required autocomplete="current-password">
                </label>

                <button type="submit">Entrar</button>
            </form>
        </section>
    </main>
</body>
</html>