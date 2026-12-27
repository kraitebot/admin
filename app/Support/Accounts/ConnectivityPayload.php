<?php

declare(strict_types=1);

namespace App\Support\Accounts;

/**
 * What the browser is told about a connectivity run: progress per server and
 * nothing about the engine behind it.
 */
final class ConnectivityPayload
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function forBrowser(array $payload): array
    {
        $servers = collect($payload['servers'] ?? [])
            ->map(static fn (array $server): array => [
                'id' => $server['id'] ?? null,
                'hostname' => $server['hostname'] ?? null,
                'ip_address' => $server['ip_address'] ?? null,
                'status' => $server['status'] ?? 'testing',
            ])
            ->values();
        $connected = $servers->where('status', 'connected')->count();
        $failed = $servers->where('status', 'not_connected')->count();
        $total = (int) ($payload['total_servers'] ?? $servers->count());
        $isComplete = (bool) ($payload['is_complete'] ?? false);

        return [
            'block_uuid' => $payload['block_uuid'] ?? null,
            'is_complete' => $isComplete,
            'total_servers' => $total,
            'servers' => $servers->all(),
            'connected_servers' => $connected,
            'failed_servers' => $failed,
            'all_connected' => $isComplete && $total > 0 && $failed === 0 && $connected === $total,
        ];
    }
}
