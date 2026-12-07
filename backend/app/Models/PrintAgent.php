<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Druck-Agent (druck-agent.exe auf einem Windows-PC, Quellcode in print-agent/).
 *
 * Kopplung: Die exe erzeugt beim ersten Start selbst ein zufälliges Token und meldet sich
 * damit an (POST /api/print-agent/pair). Gespeichert wird nur der SHA-256-Hash. Erst wenn ein
 * Admin den Agent in der Web-App zulässt, darf er mit diesem Token Aufträge holen.
 * Abgelehnte Agents bleiben gespeichert, damit dieselbe exe nicht wieder als neu erscheint.
 */
class PrintAgent extends Model
{
    protected $fillable = [
        'name', 'last_seen_at', 'bandbreite', 'druckerstatus', 'version', 'ip_address',
        'token_hash', 'drucker', 'bandbreite_eingestellt', 'zugelassen_am', 'zugelassen_von', 'abgelehnt_am',
    ];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'last_seen_at' => 'datetime',
        'zugelassen_am' => 'datetime',
        'abgelehnt_am' => 'datetime',
        'bandbreite' => 'integer',
        'bandbreite_eingestellt' => 'integer',
    ];

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function mitToken(string $token): ?self
    {
        return $token === '' ? null : self::where('token_hash', self::hash($token))->first();
    }

    public function scopeZugelassen(Builder $query): Builder
    {
        return $query->whereNotNull('zugelassen_am')->whereNull('abgelehnt_am');
    }

    public function scopeWartend(Builder $query): Builder
    {
        return $query->whereNull('zugelassen_am')->whereNull('abgelehnt_am');
    }

    public function istZugelassen(): bool
    {
        return $this->zugelassen_am !== null && $this->abgelehnt_am === null;
    }

    public function kopplung(): string
    {
        return match (true) {
            $this->abgelehnt_am !== null => 'abgelehnt',
            $this->zugelassen_am !== null => 'zugelassen',
            default => 'wartet',
        };
    }

    public function istOnline(): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->gt(now()->subSeconds(config('etiketten.agent_offline_nach_s')));
    }

    /** Eingelegtes Band: vom Drucker gemeldet, sonst in der Web-App eingestellt. */
    public function bandEffektiv(): ?int
    {
        return $this->bandbreite ?: $this->bandbreite_eingestellt;
    }

    /** Der zuletzt gesehene zugelassene Agent oder null. */
    public static function aktuell(): ?self
    {
        return self::query()->zugelassen()->whereNotNull('last_seen_at')->orderByDesc('last_seen_at')->first();
    }

    /** Status für Web-App und MCP. */
    public static function statusDaten(): array
    {
        $agent = self::aktuell();

        return [
            'id' => $agent?->id,
            'online' => (bool) $agent?->istOnline(),
            'name' => $agent?->name,
            'drucker' => $agent?->drucker,
            'bandbreite' => $agent?->bandEffektiv(),
            // drucker: vom Treiber gemeldet, eingestellt: in der Web-App gewählt, null: unbekannt
            'bandbreite_quelle' => $agent?->bandbreite ? 'drucker' : ($agent?->bandbreite_eingestellt ? 'eingestellt' : null),
            'druckerstatus' => $agent?->druckerstatus,
            'version' => $agent?->version,
            'zuletzt_gesehen' => $agent?->last_seen_at?->toIso8601String(),
        ];
    }

    /** Für die Verwaltung (Admin): Kopplungsanfragen und zugelassene Agents. */
    public function verwaltung(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'drucker' => $this->drucker,
            'ip_address' => $this->ip_address,
            'version' => $this->version,
            'kopplung' => $this->kopplung(),
            'online' => $this->istOnline(),
            'zuletzt_gesehen' => $this->last_seen_at?->toIso8601String(),
            'angefragt_am' => $this->created_at?->toIso8601String(),
            'zugelassen_am' => $this->zugelassen_am?->toIso8601String(),
        ];
    }
}
