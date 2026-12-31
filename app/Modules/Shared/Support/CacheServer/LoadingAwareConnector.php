<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\CacheServer;

use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connectors\PhpRedisConnector;

/**
 * Laravel's own connector; a connection whose settings carry `loading_wait` (seconds, config/database.php)
 * waits for a server that is still loading. Without that setting, or with 0, the connection is Laravel's own.
 *
 * Connecting needs no wait: the server accepts the sign-in, the choice of the database and the name of the
 * connection while it loads.
 */
final class LoadingAwareConnector extends PhpRedisConnector
{
    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $options
     */
    #[\Override]
    public function connect(array $config, array $options): PhpRedisConnection
    {
        $connection = parent::connect($config, $options);
        $seconds = $config['loading_wait'] ?? 0;

        return is_numeric($seconds) && $seconds > 0
            ? LoadingAwareConnection::from($connection, (float) $seconds)
            : $connection;
    }
}
