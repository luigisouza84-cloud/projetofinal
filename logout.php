<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/autenticacao.php';

logoutUsuario();
header('Location: login.php');
exit;