<?php

namespace App\Http\Controllers\Api;

use App\Models\McpLog;
use Illuminate\Http\Request;

class McpLogController extends BaseApiController
{
    /**
     * MCP-Protokoll auflisten (Admin). Filter: user_id, werkzeug, nur_aenderungen, status, days.
     */
    public function index(Request $request)
    {
        if (! $request->user()->isAdmin()) {
            return $this->error('Keine Berechtigung', 403);
        }

        $query = McpLog::query()->orderByDesc('created_at')->orderByDesc('id');

        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->user_id);
        }
        if ($request->filled('werkzeug')) {
            $query->where('werkzeug', $request->werkzeug);
        }
        if ($request->boolean('nur_aenderungen')) {
            $query->where('aendernd', true);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('days')) {
            $query->where('created_at', '>=', now()->subDays((int) $request->days));
        }

        $perPage = min(max((int) $request->get('per_page', 100), 1), 500);

        return $this->success($query->paginate($perPage));
    }

    /**
     * Werte für die Filter: Werkzeuge und Benutzer, die im Protokoll vorkommen (Admin).
     */
    public function filter(Request $request)
    {
        if (! $request->user()->isAdmin()) {
            return $this->error('Keine Berechtigung', 403);
        }

        return $this->success([
            'werkzeuge' => McpLog::query()->distinct()->orderBy('werkzeug')->pluck('werkzeug'),
            'benutzer' => McpLog::query()->whereNotNull('user_id')
                ->select('user_id', 'username')->distinct()->orderBy('username')->get(),
            'aufbewahrung_tage' => McpLog::AUFBEWAHRUNG_TAGE,
        ]);
    }
}
