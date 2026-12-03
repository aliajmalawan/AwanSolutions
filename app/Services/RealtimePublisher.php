<?php
namespace App\Services;

/**
 * Server-side seam for live updates. Today the browser polls (see App.realtime in app.js), so no
 * driver is registered and publish() is a no-op. To add WebSockets later, register a driver that
 * forwards events to your socket server (Ratchet/Swoole/Pusher/Redis pub-sub) — no call site changes:
 *
 *     RealtimePublisher::useDriver(fn(string $topic, array $payload) => $redis->publish($topic, json_encode($payload)));
 *
 * Topics: "conversation.{id}" (message.created | message.status), "inbox" (conversation list changed).
 */
class RealtimePublisher
{
    /** @var callable|null */
    private static $driver = null;

    public static function useDriver(?callable $driver): void { self::$driver = $driver; }

    public static function publish(string $topic, array $payload = []): void
    {
        if (!self::$driver) return;
        try { (self::$driver)($topic, $payload); }
        catch (\Throwable $e) { log_error('realtime publish failed: ' . $e->getMessage()); } // never break the request
    }
}
