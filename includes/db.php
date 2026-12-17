<?php

require_once __DIR__ . '/seed.php';

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];

    $server = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', 'root', '', $options);
    $server->exec('CREATE DATABASE IF NOT EXISTS kinetic_assay CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

    $pdo = new PDO('mysql:host=127.0.0.1;dbname=kinetic_assay;charset=utf8mb4', 'root', '', $options);

    $exists = $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema = 'kinetic_assay' AND table_name = 'researcher'")->fetch();
    if (!$exists) {
        create_schema($pdo);
        seed_database($pdo);
    }
    ensure_lab_book_support($pdo);

    return $pdo;
}
