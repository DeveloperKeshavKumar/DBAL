<?php

declare(strict_types=1);

namespace DatabaseLayer\Config;

use InvalidArgumentException;

/**
 * Database Configuration Manager
 */
class DatabaseConfig
{
    private Environment $env;
    private array $config = [];
    private array $defaults = [
        'DB_HOST' => 'localhost',
        'DB_PORT' => 3306,
        'DB_DATABASE' => 'testdb',
        'DB_USERNAME' => 'root',
        'DB_PASSWORD' => '',
        'DB_CHARSET' => 'utf8mb4',
        'DB_COLLATION' => 'utf8mb4_unicode_ci',
        'DB_TIMEOUT' => 5,
        'DB_MAX_CONNECTIONS' => 25,
        'DB_RETRY_ATTEMPTS' => 3,
        'DB_RETRY_DELAY' => 1000, // milliseconds
    ];
    
    public function __construct()
    {
        $this->env = Environment::getInstance();
        $this->loadConfig();
        $this->validateConfig();
    }
    
    public function getDatabaseConfig(): array
    {
        return [
            'host' => $this->config['DB_HOST'],
            'port' => (int)$this->config['DB_PORT'],
            'database' => $this->config['DB_DATABASE'],
            'username' => $this->config['DB_USERNAME'],
            'password' => $this->config['DB_PASSWORD'],
            'charset' => $this->config['DB_CHARSET'],
            'collation' => $this->config['DB_COLLATION'],
            'timeout' => (int)$this->config['DB_TIMEOUT'],
        ];
    }
    
    public function getMaxConnections(): int
    {
        return (int)$this->config['DB_MAX_CONNECTIONS'];
    }
    
    public function getRetryConfig(): array
    {
        return [
            'attempts' => (int)$this->config['DB_RETRY_ATTEMPTS'],
            'delay' => (int)$this->config['DB_RETRY_DELAY']
        ];
    }
    
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }
    
    private function loadConfig(): void
    {
        // Start with defaults
        $this->config = $this->defaults;
        
        // Override with environment values
        foreach ($this->defaults as $key => $default) {
            $envValue = $this->env->get($key);
            if ($envValue !== null) {
                $this->config[$key] = $envValue;
            }
        }
    }
    
    private function validateConfig(): void
    {
        $required = ['DB_HOST', 'DB_DATABASE', 'DB_USERNAME'];
        $missing = [];
        
        foreach ($required as $key) {
            if (empty($this->config[$key])) {
                $missing[] = $key;
            }
        }
        
        if (!empty($missing)) {
            throw new InvalidArgumentException('Missing required database config: ' . implode(', ', $missing));
        }
        
        // Validate numeric values
        $numeric = ['DB_PORT', 'DB_TIMEOUT', 'DB_MAX_CONNECTIONS', 'DB_RETRY_ATTEMPTS', 'DB_RETRY_DELAY'];
        foreach ($numeric as $key) {
            if (!is_numeric($this->config[$key]) || $this->config[$key] < 0) {
                throw new InvalidArgumentException("Invalid numeric value for {$key}: {$this->config[$key]}");
            }
        }
        
        // Validate ranges
        if ($this->config['DB_PORT'] < 1 || $this->config['DB_PORT'] > 65535) {
            throw new InvalidArgumentException('DB_PORT must be between 1 and 65535');
        }
        
        if ($this->config['DB_MAX_CONNECTIONS'] < 1 || $this->config['DB_MAX_CONNECTIONS'] > 1000) {
            throw new InvalidArgumentException('DB_MAX_CONNECTIONS must be between 1 and 1000');
        }
    }
}
