<?php

declare(strict_types=1);

namespace DatabaseLayer\Config;

use RuntimeException;

/**
 * Environment Configuration Handler
 */
class Environment
{
    private static ?self $instance = null;
    private array $config = [];
    private string $environment = 'production';

    protected function __construct()
    {
        $this->loadEnvironment();
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->config[$key] = $value;
    }

    public function getEnvironment(): string
    {
        return $this->environment;
    }

    public function isDevelopment(): bool
    {
        return in_array($this->environment, ['development', 'dev', 'local']);
    }

    public function isProduction(): bool
    {
        return in_array($this->environment, ['production', 'prod']);
    }

    public function isTesting(): bool
    {
        return in_array($this->environment, ['testing', 'test']);
    }

    private function loadEnvironment(): void
    {
        // Load .env first
        $envFile = $this->findEnvFile();
        if ($envFile && is_readable($envFile)) {
            $this->loadEnvFile($envFile);
        }

        // Load from $_ENV and $_SERVER (overrides .env)
        $this->loadFromGlobals();

        // Set environment after all sources are loaded
        $this->environment = $this->config['APP_ENV']
            ?? $_ENV['APP_ENV']
            ?? $_SERVER['APP_ENV']
            ?? 'production';
    }

    private function findEnvFile(): ?string
    {
        // Allow override via ENV_FILE_PATH
        $customPath = getenv('ENV_FILE_PATH') ?: ($_ENV['ENV_FILE_PATH'] ?? $_SERVER['ENV_FILE_PATH'] ?? null);
        if ($customPath && file_exists($customPath)) {
            return $customPath;
        }

        $paths = [
            getcwd() . '/.env',
            __DIR__ . '/../../.env',
            dirname(__DIR__, 2) . '/.env',
            dirname(__DIR__, 3) . '/.env'
        ];

        foreach ($paths as $path) {
            if (file_exists($path)) {
                return $path;
            }
        }

        return null;
    }


    private function loadEnvFile(string $file): void
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            throw new RuntimeException("Cannot read .env file: {$file}");
        }

        foreach ($lines as $line) {
            $line = trim($line);

            // Skip comments and empty lines
            if (empty($line) || strpos($line, '#') === 0) {
                continue;
            }

            if (strpos($line, '=') !== false) {
                [$key, $value] = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value);

                // Remove quotes
                if (preg_match('/^(["\'])(.*)\\1$/', $value, $matches)) {
                    $value = $matches[2];
                }

                // Convert boolean strings
                $value = $this->convertValue($value);

                $this->config[$key] = $value;
            }
        }
    }

    private function loadFromGlobals(): void
    {
        foreach ($_ENV as $key => $value) {
            $this->config[$key] = $this->convertValue($value);
        }

        foreach ($_SERVER as $key => $value) {
            if (!isset($this->config[$key])) {
                $this->config[$key] = $this->convertValue($value);
            }
        }
    }

    private function convertValue(mixed $value): mixed
    {
        // Handle non-string values
        if (!is_string($value)) {
            return $value;
        }

        $lower = strtolower($value);

        if ($lower === 'true') return true;
        if ($lower === 'false') return false;
        if ($lower === 'null') return null;

        if (is_numeric($value)) {
            return strpos($value, '.') !== false ? (float)$value : (int)$value;
        }

        return $value;
    }

    public function getSecurityConfig(): array
    {
        return [
            'rate_limiting' => $this->get('SECURITY_RATE_LIMITING', true),
            'query_validation' => $this->get('SECURITY_QUERY_VALIDATION', true),
            'connection_encryption' => $this->get('SECURITY_CONNECTION_ENCRYPTION', true),
            'max_query_length' => (int) $this->get('SECURITY_MAX_QUERY_LENGTH', 10000),
            'allowed_file_types' => explode(',', $this->get('SECURITY_ALLOWED_FILE_TYPES', 'jpg,png,pdf')),
        ];
    }

    public function isDatabaseEncryptionRequired(): bool
    {
        return $this->get('DB_SSL_REQUIRED', false);
    }
}
