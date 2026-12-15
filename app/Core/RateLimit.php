<?php

/**
 * Counts how often something happens inside a time window and says when it is too often.
 * Used for login steps, webhooks, address look-ups and other places a robot could hammer.
 * One database row per key, updated in a single statement, so two requests at the same moment
 * cannot both slip under the limit.
 */
class RateLimit
{
    /** Records one attempt. Returns true if it is allowed, false if the limit for this window is used up. */
    public static function hit(string $key, int $max, int $seconds): bool
    {
        $db     = getConnection();
        $bucket = hash('sha256', $key);

        $db->prepare(
            'INSERT INTO rate_limits (bucket, hits, window_start) VALUES (?, 1, NOW())
             ON DUPLICATE KEY UPDATE
                hits = IF(window_start < (NOW() - INTERVAL ? SECOND), 1, hits + 1),
                window_start = IF(window_start < (NOW() - INTERVAL ? SECOND), NOW(), window_start)'
        )->execute([$bucket, $seconds, $seconds]);

        $count = $db->prepare('SELECT hits FROM rate_limits WHERE bucket = ?');
        $count->execute([$bucket]);

        return (int) $count->fetchColumn() <= $max;
    }

    /** Stops the request with a "slow down" page if the limit is used up. */
    public static function guard(string $key, int $max, int $seconds): void
    {
        if (!self::hit($key, $max, $seconds)) {
            header('Retry-After: ' . $seconds);
            errorPage(429, 'Too many requests', 'Please wait a little and try again.');
        }
    }

    /** Forgets a key (for example after a successful login). */
    public static function clear(string $key): void
    {
        getConnection()->prepare('DELETE FROM rate_limits WHERE bucket = ?')->execute([hash('sha256', $key)]);
    }
}
