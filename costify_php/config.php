<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Makassar');
const DB_HOST = 'mysql-1a53d81c-mismullazam-1.h.aivencloud.com';
const DB_PORT = '10292';
const DB_NAME = 'defaultdb';
const DB_USER = 'avnadmin';
const DB_PASS = 'AVNS_IUafDqXMiwWyaCVUq3y';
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
