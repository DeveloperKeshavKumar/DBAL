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
        // Load from environment variables first
        $this->environment = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? 'production';

        // Load .env file if exists
        $envFile = $this->findEnvFile();
        if ($envFile && is_readable($envFile)) {
            $this->loadEnvFile($envFile);
        }

        // Load from $_ENV and $_SERVER (overrides .env)
        $this->loadFromGlobals();
    }

    private function findEnvFile(): ?string
    {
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
}
