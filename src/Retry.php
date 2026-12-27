<?php

namespace Ace;

/**
 * Retry — Execute flaky operations with configurable attempts and optional backoff.
 */
class Retry
{
    /**
     * Run $callback up to $attempts times until it succeeds without throwing.
     *
     * @template T
     * @param int $attempts Total attempts (minimum 1)
     * @param callable(int): T $callback Receives the 1-based attempt number
     * @param int $sleepMs Delay between retries in milliseconds
     * @param bool $exponential Double delay on each subsequent retry
     * @param (callable(\Throwable, int): bool)|null $when Optional predicate to decide if exception is retryable
     * @return T
     * @throws \Throwable
     */
    public static function times(
        int $attempts,
        callable $callback,
        int $sleepMs = 0,
        bool $exponential = false,
        ?callable $when = null
    ): mixed {
        $max = max(1, $attempts);
        $attempt = 0;

        beginning:
        $attempt++;
        try {
            return $callback($attempt);
        } catch (\Throwable $e) {
            if ($attempt >= $max || ($when !== null && !$when($e, $attempt))) {
                throw $e;
            }
            if ($sleepMs > 0) {
                $delay = $exponential ? $sleepMs * (2 ** ($attempt - 1)) : $sleepMs;
                usleep($delay * 1000);
            }
            goto beginning;
        }
    }
}
