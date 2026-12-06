<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ein Eintrag im MCP-Protokoll (siehe App\Mcp\Support\Protokoll).
 */
class McpLog extends Model
{
    public const UPDATED_AT = null;

    public const AUFBEWAHRUNG_TAGE = 180;

    protected $fillable = [
        'user_id', 'username', 'werkzeug', 'aendernd', 'status',
        'objekte', 'zusammenfassung', 'eingaben', 'client', 'ip_address',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'aendernd' => 'boolean',
        'eingaben' => 'array',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
