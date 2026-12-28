<?php
declare(strict_types=1);

namespace Wapm;

use PDO;

final class Database {
    public static function connect(array $config): PDO {
        $db = $config['db'];
        $port = (int)($db['port'] ?? 3306);
        if ($port < 1 || $port > 65535) throw new \InvalidArgumentException('Invalid database port.');
        $pdo = new PDO('mysql:host=' . $db['host'] . ';port=' . $port . ';dbname=' . $db['name'] . ';charset=utf8mb4',
            $db['user'], $db['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    public static function one(PDO $db, string $sql, array $params = []): ?array {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch() ?: null;
    }

    public static function all(PDO $db, string $sql, array $params = []): array {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function run(PDO $db, string $sql, array $params = []): int {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }
}
