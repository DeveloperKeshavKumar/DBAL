<?php

declare(strict_types=1);

namespace DatabaseLayer\Core;

use DatabaseLayer\Logging\Logger;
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
    private Logger $logger;

    public function __construct(array $config, int $maxConnections = 25)
    {
        $this->config = $config;
        $this->maxConnections = $maxConnections;
        $this->logger = Logger::getInstance();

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
        try {
            // Return existing available connection
            if (!empty($this->connections)) {
                $this->logger->debug('Reusing connection from pool');
                return array_pop($this->connections);
            }

            // Create new connection if under limit
            if ($this->activeConnections < $this->maxConnections) {
                $this->logger->debug('Creating new connection');
                return $this->createConnection();
            }

            // Wait briefly and retry (simple backpressure)
            usleep(10000); // 10ms
            if (!empty($this->connections)) {
                $this->logger->debug('Reusing connection after backoff');
                return array_pop($this->connections);
            }

            // If we get here, throw exception
            throw new RuntimeException('Connection pool exhausted and no connections available');
        } catch (RuntimeException $e) {
            $this->logger->critical('Connection pool error', [
                'error' => $e->getMessage(),
                'active_connections' => $this->activeConnections,
                'max_connections' => $this->maxConnections
            ]);
            throw $e;
        }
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
            $this->logger->info('New database connection established');
            return $pdo;
        } catch (PDOException $e) {
            $this->logger->error('Connection failed', ['error' => $e->getMessage()]);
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
