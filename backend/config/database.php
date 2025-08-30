<?php
/**
 * JeepNi Database Configuration
 * Handles multiple database connection types
 */

function getDB() {
    static $db = null;
    
    if ($db !== null) {
        return $db;
    }
    
    try {
        // Check for PostgreSQL (Replit default)
        if (!empty($_SERVER['DATABASE_URL']) || !empty(getenv('DATABASE_URL'))) {
            $databaseUrl = $_SERVER['DATABASE_URL'] ?? getenv('DATABASE_URL');
            $db = new PDO($databaseUrl);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            return $db;
        }
        
        // Check for MySQL configuration
        $mysqlHost = getenv('MYSQL_HOST') ?: 'localhost';
        $mysqlPort = getenv('MYSQL_PORT') ?: '3306';
        $mysqlUser = getenv('MYSQL_USER') ?: 'jeepni_user';
        $mysqlPass = getenv('MYSQL_PASSWORD') ?: '';
        $mysqlDb = getenv('MYSQL_DATABASE') ?: 'jeepni_db';
        
        if ($mysqlPass) {
            $dsn = "mysql:host={$mysqlHost};port={$mysqlPort};dbname={$mysqlDb};charset=utf8mb4";
            $db = new PDO($dsn, $mysqlUser, $mysqlPass);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            return $db;
        }
        
    } catch (PDOException $e) {
        error_log("Database connection failed: " . $e->getMessage());
    }
    
    // No database available, return null (will fallback to JSON)
    return null;
}

class DatabaseConnection {
    private $pdo;
    
    public function __construct() {
        $this->pdo = getDB();
    }
    
    public function prepare($query) {
        if ($this->pdo) {
            return $this->pdo->prepare($query);
        }
        throw new Exception('No database connection available');
    }
    
    public function query($query) {
        if ($this->pdo) {
            return $this->pdo->query($query);
        }
        throw new Exception('No database connection available');
    }
    
    public function lastInsertId() {
        if ($this->pdo) {
            return $this->pdo->lastInsertId();
        }
        return null;
    }
    
    public function isConnected() {
        return $this->pdo !== null;
    }
}

?>