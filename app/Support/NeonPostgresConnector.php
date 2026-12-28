<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Connectors\PostgresConnector;
use PDO;

final class NeonPostgresConnector extends PostgresConnector
{
    public function getOptions(array $config)
    {
        $options = parent::getOptions($config);
        // Send bound parameters with the query instead of creating a named statement.
        $attribute = defined('Pdo\\Pgsql::ATTR_DISABLE_PREPARES')
            ? \Pdo\Pgsql::ATTR_DISABLE_PREPARES : PDO::PGSQL_ATTR_DISABLE_PREPARES;
        $options[$attribute] = true;

        return $options;
    }

    protected function getDsn(array $config)
    {
        $dsn = parent::getDsn($config);
        // Older libpq builds on Windows do not send the TLS server name.
        if (preg_match('/\A(ep-[a-z0-9-]+)\.[a-z0-9.-]+\.neon\.tech\z/', (string) $config['host'], $match)) {
            return $dsn.";options='endpoint={$match[1]}'";
        }

        return $dsn;
    }
}
