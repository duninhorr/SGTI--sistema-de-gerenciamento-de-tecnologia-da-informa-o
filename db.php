<?php
declare(strict_types=1);

$host = getenv('SGTI_DB_HOST') ?: 'localhost';
$dbname = getenv('SGTI_DB_NAME') ?: 'sistema_manutencao';
$username = getenv('SGTI_DB_USER') ?: 'root';
$password = getenv('SGTI_DB_PASS') !== false ? (string)getenv('SGTI_DB_PASS') : '';

try {
    $pdo = new PDO(
        "mysql:host={$host};dbname={$dbname};charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    error_log('SGTI DB Connection Error: ' . $e->getMessage());
    http_response_code(500);
    die('Erro interno ao conectar ao banco de dados. Contate o administrador de TI.');
}
