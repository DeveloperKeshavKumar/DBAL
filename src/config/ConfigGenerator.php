<?php

declare(strict_types=1);

namespace DatabaseLayer\Config;

class ConfigGenerator
{
    public static function generateEnvExample(): string
    {
        return <<<ENV
            # Database Configuration
            DB_HOST=localhost
            DB_PORT=3306
            DB_DATABASE=testdb
            DB_USERNAME=root
            DB_PASSWORD=""
            DB_CHARSET=utf8mb4
            DB_COLLATION=utf8mb4_unicode_ci
            DB_TIMEOUT=5
            DB_MAX_CONNECTIONS=25
            DB_RETRY_ATTEMPTS=3
            DB_RETRY_DELAY=1000

            # Application Environment
            APP_ENV=development

            # Logging
            LOG_LEVEL=INFO
            LOG_ENABLED=true

            # Security
            RATE_LIMIT_ENABLED=true
            RATE_LIMIT_REQUESTS=100
            RATE_LIMIT_WINDOW=3600

            # Cache
            CACHE_ENABLED=false
            CACHE_TTL=3600
            ENV;
    }

    public static function generateConfigPhp(): string
    {
        return <<<PHP
            <?php

            /**
             * Database Layer Configuration
             * Generated automatically - modify .env instead
             */

            use DatabaseLayer\Config\DatabaseConfig;

            return [
                'database' => (function() {
                    \$config = new DatabaseConfig();
                    return [
                        'connection' => \$config->getDatabaseConfig(),
                        'max_connections' => \$config->getMaxConnections(),
                        'retry' => \$config->getRetryConfig(),
                    ];
                })(),
                
                'logging' => [
                    'enabled' => true,
                    'min_level' => 'INFO',
                    'directory' => 'logs/'
                ],
                
                'security' => [
                    'rate_limiting' => true,
                    'query_validation' => true,
                    'connection_encryption' => true
                ],
                
                'performance' => [
                    'query_cache' => false,
                    'slow_query_threshold' => 1.0, // seconds
                    'connection_timeout' => 5
                ]
            ];
            PHP;
    }
}
