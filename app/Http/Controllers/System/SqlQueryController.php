<?php

declare(strict_types=1);

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\System\ExecuteSqlQueryRequest;
use App\Services\ReadOnlySqlBrowser;
use App\Services\SecretRedaction;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class SqlQueryController extends Controller
{
    public function index(): View
    {
        $tables = $this->tableNames();

        return view('system.sql-query', compact('tables'));
    }

    public function execute(
        ExecuteSqlQueryRequest $request,
        ReadOnlySqlBrowser $sqlBrowser,
    ): JsonResponse {
        $validated = $request->validated();

        $audit = [
            'user_id' => $request->user()?->getAuthIdentifier(),
            'query' => SecretRedaction::text($validated['query']),
        ];

        try {
            $page = $sqlBrowser->execute(
                query: $validated['query'],
                page: (int) ($validated['page'] ?? 1),
                perPage: (int) ($validated['per_page'] ?? 10),
                filters: $validated['filters'] ?? [],
            );
        } catch (Throwable $exception) {
            Log::info('[SQL workbench] query refused or failed', $audit);

            return response()->json([
                'error' => $sqlBrowser->explain($exception),
            ], 422);
        }

        Log::info('[SQL workbench] query', [...$audit, 'total' => $page['total'], 'duration_ms' => $page['duration']]);

        return response()->json($page);
    }

    /**
     * @return array<int, string>
     */
    private function tableNames(): array
    {
        $tables = Schema::getTableListing(
            Schema::getCurrentSchemaName(),
            schemaQualified: false,
        );
        sort($tables, SORT_NATURAL | SORT_FLAG_CASE);

        return array_values($tables);
    }
}
