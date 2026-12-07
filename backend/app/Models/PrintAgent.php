<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Druck-Agent auf dem Windows-PC (print-agent/ im Repo). Meldet sich per Heartbeat
 * mit eingelegter Bandbreite und Druckerstatus. Normalerweise gibt es genau einen.
 */
class PrintAgent extends Model
{
    protected $fillable = ['name', 'last_seen_at', 'bandbreite', 'druckerstatus', 'version', 'ip_address'];

    protected $casts = [
        'last_seen_at' => 'datetime',
        'bandbreite' => 'integer',
    ];

    public function istOnline(): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->gt(now()->subSeconds(config('etiketten.agent_offline_nach_s')));
    }

    /** Der zuletzt gesehene Agent oder null. */
    public static function aktuell(): ?self
    {
        return self::query()->whereNotNull('last_seen_at')->orderByDesc('last_seen_at')->first();
    }

    /** Status für Web-App und MCP. */
    public static function statusDaten(): array
    {
        $agent = self::aktuell();

        return [
            'online' => (bool) $agent?->istOnline(),
            'name' => $agent?->name,
            'bandbreite' => $agent?->bandbreite,
            'druckerstatus' => $agent?->druckerstatus,
            'version' => $agent?->version,
            'zuletzt_gesehen' => $agent?->last_seen_at?->toIso8601String(),
        ];
    }
}
