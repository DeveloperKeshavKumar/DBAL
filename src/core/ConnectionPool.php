<?php

declare(strict_types=1);

namespace DatabaseLayer;

use PDO;
use PDOException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Database Connection Pool Manager
 * Handles connection reuse to minimize DB connections
 */
class ConnectionPool
{
    private array $connections = [];
    private array $config;
    private int $maxConnections;
    private int $activeConnections = 0;
    
    public function __construct(array $config, int $maxConnections = 10)
    {
        $this->config = $config;
        $this->maxConnections = $maxConnections;
        
        // Validate required config
        $required = ['host', 'database', 'username', 'password'];
        foreach ($required as $key) {
            if (!isset($config[$key])) {
                throw new InvalidArgumentException("Missing required config: {$key}");
            }
        }
    }
    
    public function getConnection(): PDO
    {
        // Return existing available connection
        if (!empty($this->connections)) {
            return array_pop($this->connections);
        }
        
        // Create new connection if under limit
        if ($this->activeConnections < $this->maxConnections) {
            return $this->createConnection();
        }
        
        // Wait briefly and retry (simple backpressure)
        usleep(10000); // 10ms
        if (!empty($this->connections)) {
            return array_pop($this->connections);
        }
        
        throw new RuntimeException('Connection pool exhausted');
    }
    
    public function releaseConnection(PDO $connection): void
    {
        if (count($this->connections) < $this->maxConnections) {
            $this->connections[] = $connection;
        }
    }
    
    private function createConnection(): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $this->config['host'],
            $this->config['port'] ?? 3306,
            $this->config['database']
        );
        
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
            PDO::ATTR_TIMEOUT => $this->config['timeout'] ?? 5,
            PDO::ATTR_PERSISTENT => false, // We handle pooling ourselves
        ];
        
        try {
            $pdo = new PDO($dsn, $this->config['username'], $this->config['password'], $options);
            $this->activeConnections++;
            return $pdo;
        } catch (PDOException $e) {
            throw new RuntimeException('Database connection failed: ' . $e->getMessage());
        }
    }
    
    public function getStats(): array
    {
        return [
            'available_connections' => count($this->connections),
            'active_connections' => $this->activeConnections,
            'max_connections' => $this->maxConnections
        ];
    }
}