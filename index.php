<?php
// index.php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!empty($_SESSION['usuario_id'])) {
    header('Location: pages/estoque.php');
} else {
    header('Location: login.php');
}
exit;