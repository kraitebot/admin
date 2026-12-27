<?php

declare(strict_types=1);

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use Kraite\Core\Support\Fleet\FleetMetricsRepository;
use Kraite\Core\Models\Server;

final class InfraController extends Controller
{
    /**
     * Infrastructure surface — the server layer beneath the fleet: the
     * egress-IP allowlist (server-rendered from the real roster) plus live node
     * reachability and control-plane vitals (the fleet from this page's own feed,
     * the vitals from the dashboard health feed).
     */
    public function index(): View
    {
        return view('system.infra', [
            'egressIps' => $this->egressIps(),
            // Seeds the first paint, so the page does not open empty.
            'initial' => [
                'fleet' => $this->fleet(),
                'control' => app(DashboardController::class)->health()->getData(true),
            ],
        ]);
    }

    /** The poll feed: fleet heartbeats only, none of the overview's queries. */
    public function data(): JsonResponse
    {
        return response()->json(['fleet' => $this->fleet()]);
    }

    /**
     * Null when the heartbeat store cannot be read: unknown, not "no servers".
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function fleet(): ?array
    {
        return rescue(fn (): array => app(FleetMetricsRepository::class)->all(), null);
    }

    /**
     * Real Kraite egress IPs traders allowlist on the exchange side: every
     * `servers` row flagged `is_apiable` (the boxes that make outbound exchange
     * API calls). Non-apiable hosts (DB, web) never touch an exchange, so they
     * are not part of the allowlist. The `servers` table is the runtime fleet
     * roster — environment-scoped by the seeder — so a local box shows just
     * itself while production shows the full apiable fleet.
     *
     * @return array<int, array{id: string, ip: string, type: string|null}>
     */
    private function egressIps(): array
    {
        return Server::query()
            ->where('is_apiable', true)
            ->orderBy('id')
            ->get(['hostname', 'ip_address', 'type'])
            ->map(fn (Server $server): array => [
                'id' => $server->hostname,
                'ip' => (string) $server->ip_address,
                'type' => $server->type,
            ])
            ->filter(fn (array $row): bool => $row['ip'] !== '')
            ->values()
            ->all();
    }
}
