<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Makassar');
const DB_HOST = '127.0.0.1';
const DB_NAME = 'costify';
const DB_USER = 'root';
const DB_PASS = '';
const APP_NAME = 'Costify';

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4',
            DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
             PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
             PDO::ATTR_EMULATE_PREPARES => false]
        );
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}
