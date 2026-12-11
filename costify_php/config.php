<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Makassar');
const DB_HOST = 'sqlXXX.infinityfree.com'; // Ganti dengan MySQL Hostname InfinityFree
const DB_PORT = '3306';
const DB_NAME = 'if0_43670456_costify';    // Ganti dengan MySQL Database Name InfinityFree
const DB_USER = 'if0_43670456';            // Ganti dengan MySQL Username InfinityFree
const DB_PASS = 'PASSWORD_HOSTING_KAMU';   // Ganti dengan Password akun InfinityFree
const APP_NAME = 'Costify';

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',
            DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
             PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
             PDO::ATTR_EMULATE_PREPARES => false]
        );
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}
