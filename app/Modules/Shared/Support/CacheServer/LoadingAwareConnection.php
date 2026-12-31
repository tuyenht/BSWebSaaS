<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\CacheServer;

use Closure;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Redis;
use RedisException;

/**
 * A connection that waits a moment for a cache server that is still reading its data back after a
 * restart. Such a server takes connections and refuses every data command with «LOADING …». A command
 * refused this way was not run, so it is asked again, within the time LoadingWait leaves.
 *
 * - A single command is asked again, a blocking read or a script too: the server refuses the whole command.
 * - A pipeline or a transaction is never run twice, because the commands behind the first refusal may have
 *   run. The server is asked one harmless question before it opens, and that question waits. A server that restarts after that
 *   question still refuses what is in it: then it fails, and is never read as «nothing stored».
 * - Inside an open pipeline or transaction nothing waits: a refused command has already ended the transaction.
 * - scan, hscan, sscan, zscan and subscribe do not pass here (Laravel calls the client directly).
 */
final class LoadingAwareConnection extends PhpRedisConnection
{
    private float $loadingWait = 0.0;

    public static function from(PhpRedisConnection $connection, float $loadingWait): self
    {
        $self = new self($connection->client, $connection->connector, $connection->config);
        $self->loadingWait = $loadingWait;

        return $self;
    }

    /**
     * @param  string  $method
     * @param  array<array-key, mixed>  $parameters
     */
    #[\Override]
    public function command($method, array $parameters = []): mixed
    {
        if ($this->client->getMode() !== Redis::ATOMIC) {
            return parent::command($method, $parameters);
        }

        while (true) {
            // The client keeps its last error until the next one: an old refusal is not this command's.
            if (self::isLoading($this->client->getLastError())) {
                $this->client->clearLastError();
            }

            try {
                $result = parent::command($method, $parameters);
                $error = $result === false ? $this->client->getLastError() : null;

                if (! self::isLoading($error)) {
                    return $result;
                }

                // The client throws a refusal, except for commands that answer with a list: those give
                // false, which reads as «nothing stored».
                $refusal = new RedisException((string) $error);
            } catch (RedisException $e) {
                if (! self::isLoading($e->getMessage())) {
                    throw $e;
                }

                $refusal = $e;
            }

            if (! app(LoadingWait::class)->pause($this->loadingWait)) {
                throw $refusal;
            }
        }
    }

    /**
     * Laravel opens every pipeline and transaction through here.
     */
    #[\Override]
    protected function retryOnceOnLostConnection(Closure $callback): mixed
    {
        if ($this->client->getMode() === Redis::ATOMIC) {
            $this->command('ping');
        }

        return parent::retryOnceOnLostConnection($callback);
    }

    /**
     * The client throws a refusal inside a pipeline, but not when all its commands answer with a list: each
     * of those gives false, which reads as «nothing stored».
     *
     * After any refusal the connection is opened anew: the client may have stopped reading in the middle of
     * the answers, and the next command would get the answer of another one.
     *
     * @param  Redis  $pipeline
     * @return array<array-key, mixed>|false
     */
    #[\Override]
    protected function executePipeline($pipeline, callable $callback): array|false
    {
        try {
            $results = parent::executePipeline($pipeline, $callback);

            if (is_array($results) && in_array(false, $results, true) && self::isLoading($error = $this->client->getLastError())) {
                throw new RedisException((string) $error);
            }

            return $results;
        } catch (RedisException $refusal) {
            if (! $this->causedByLostConnection($refusal)) {   // Laravel itself opens a lost one anew
                rescue(fn () => $this->rebuildClient(), null, false);
            }

            throw $refusal;
        }
    }

    private static function isLoading(?string $error): bool
    {
        return $error !== null && str_starts_with($error, 'LOADING ');
    }
}
