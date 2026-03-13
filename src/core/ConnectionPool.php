<?php

namespace DatabaseLayer\Core;

use PDO;
use PDOException;
use RuntimeException;
use InvalidArgumentException;
use DatabaseLayer\Logging\Logger;

class ConnectionPool
{
    private array $availableConnections = [];
    private array $activeConnections = [];
    private array $config;
    private int $maxConnections;
    private Logger $logger;
    private int $connectionTimeout;
    private int $idleTimeout = 300; // 5 minutes

    public function __construct(array $config, int $maxConnections = 25)
    {
        $this->config = $config;
        $this->maxConnections = $maxConnections;
        $this->connectionTimeout = $config['timeout'] ?? 5;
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
            // Clean up expired connections first
            $this->cleanupExpiredConnections();

            // Try to reuse an available connection
            if (!empty($this->availableConnections)) {
                $connectionId = array_key_first($this->availableConnections);
                $connectionData = $this->availableConnections[$connectionId];

                // Validate connection is still alive
                if ($this->isConnectionAlive($connectionData['connection'])) {
                    unset($this->availableConnections[$connectionId]);
                    $this->activeConnections[$connectionId] = $connectionData;
                    $this->logger->debug('Reusing connection from pool', ['id' => $connectionId]);
                    return $connectionData['connection'];
                } else {
                    // Remove dead connection
                    unset($this->availableConnections[$connectionId]);
                }
            }

            // Create new connection if under limit
            if (count($this->activeConnections) < $this->maxConnections) {
                return $this->createConnection();
            }

            // Wait briefly for a connection to become available
            $waitTime = 0;
            $maxWaitTime = 5000000; // 5 seconds in microseconds

            while ($waitTime < $maxWaitTime) {
                usleep(10000); // 10ms
                $waitTime += 10000;

                if (!empty($this->availableConnections)) {
                    $connectionId = array_key_first($this->availableConnections);
                    $connectionData = $this->availableConnections[$connectionId];

                    if ($this->isConnectionAlive($connectionData['connection'])) {
                        unset($this->availableConnections[$connectionId]);
                        $this->activeConnections[$connectionId] = $connectionData;
                        return $connectionData['connection'];
                    } else {
                        unset($this->availableConnections[$connectionId]);
                    }
                }
            }

            throw new RuntimeException('Connection pool exhausted and no connections available after timeout');
        } catch (RuntimeException $e) {
            $this->logger->critical('Connection pool error', [
                'error' => $e->getMessage(),
                'active_connections' => count($this->activeConnections),
                'available_connections' => count($this->availableConnections),
                'max_connections' => $this->maxConnections
            ]);
            throw $e;
        }
    }

    public function releaseConnection(PDO $connection): void
    {
        // Find the connection in active connections
        $connectionId = null;
        foreach ($this->activeConnections as $id => $data) {
            if ($data['connection'] === $connection) {
                $connectionId = $id;
                break;
            }
        }

        if ($connectionId === null) {
            $this->logger->warning('Attempted to release unknown connection');
            return;
        }

        // Move from active to available - THIS WAS MISSING
        $connectionData = $this->activeConnections[$connectionId];
        $connectionData['last_used'] = time();

        unset($this->activeConnections[$connectionId]);
        $this->availableConnections[$connectionId] = $connectionData;

        $this->logger->debug('Connection released to pool', ['id' => $connectionId]);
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
            PDO::ATTR_TIMEOUT => $this->connectionTimeout,
            PDO::ATTR_PERSISTENT => false,
            PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => true
        ];

        try {
            $pdo = new PDO($dsn, $this->config['username'], $this->config['password'], $options);

            $connectionId = uniqid('conn_', true);
            $connectionData = [
                'connection' => $pdo,
                'created_at' => time(),
                'last_used' => time()
            ];

            $this->activeConnections[$connectionId] = $connectionData;
            $this->logger->info('New database connection established', ['id' => $connectionId]);

            return $pdo;
        } catch (PDOException $e) {
            $this->logger->error('Connection failed', ['error' => $e->getMessage()]);
            throw new RuntimeException('Database connection failed: ' . $e->getMessage());
        }
    }

    private function isConnectionAlive(PDO $connection): bool
    {
        try {
            $connection->query('SELECT 1');
            return true;
        } catch (PDOException $e) {
            return false;
        }
    }

    private function cleanupExpiredConnections(): void
    {
        $currentTime = time();

        foreach ($this->availableConnections as $id => $data) {
            if (($currentTime - $data['last_used']) > $this->idleTimeout) {
                unset($this->availableConnections[$id]);
                $this->logger->debug('Removed expired connection', ['id' => $id]);
            }
        }
    }

    public function getStats(): array
    {
        return [
            'available_connections' => count($this->availableConnections),
            'active_connections' => count($this->activeConnections),
            'max_connections' => $this->maxConnections,
            'total_connections' => count($this->availableConnections) + count($this->activeConnections)
        ];
    }

    public function closeAllConnections(): void
    {
        $this->availableConnections = [];
        $this->activeConnections = [];
        $this->logger->info('All connections closed');
    }
}
