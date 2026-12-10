<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function estaLogado(): bool
{
    return !empty($_SESSION['usuario_id']);
}

function exigirLogin(string $redirectTo = '/login.php'): void
{
    if (!estaLogado()) {
        header("Location: {$redirectTo}");
        exit;
    }
}

function usuarioAtual(): ?array
{
    if (!estaLogado()) {
        return null;
    }

    return [
        'id'     => (int) $_SESSION['usuario_id'],
        'nome'   => (string) ($_SESSION['usuario_nome'] ?? ''),
        'email'  => (string) ($_SESSION['usuario_email'] ?? ''),
        'perfil' => (string) ($_SESSION['usuario_perfil'] ?? 'OPERADOR'),
    ];
}

function loginUsuario(array $usuario): void
{
    session_regenerate_id(true);
    $_SESSION['usuario_id']     = (int) ($usuario['id'] ?? 0);
    $_SESSION['usuario_nome']   = (string) ($usuario['nome'] ?? '');
    $_SESSION['usuario_email']  = (string) ($usuario['email'] ?? '');
    $_SESSION['usuario_perfil'] = (string) ($usuario['perfil'] ?? 'OPERADOR');
}

function logoutUsuario(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            (bool) $params['secure'],
            (bool) $params['httponly']
        );
    }

    session_destroy();
}