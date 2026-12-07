<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Druckauftrag: ein Streifen Etiketten mit einer Bandbreite und einer Vorlage.
 * Ablauf: pending → printing (Agent hat ihn geholt) → done | failed.
 */
class PrintJob extends Model
{
    public const PENDING = 'pending';
    public const PRINTING = 'printing';
    public const DONE = 'done';
    public const FAILED = 'failed';

    /** kette: Halbschnitt zwischen den Etiketten, Vollschnitt am Schluss. einzeln: Vollschnitt nach jedem. */
    public const SCHNITTE = ['kette', 'einzeln'];

    protected $fillable = [
        'status', 'quelle', 'bandbreite', 'vorlage', 'schnitt', 'fehler', 'versuche',
        'print_agent_id', 'user_id', 'claimed_at', 'finished_at',
    ];

    protected $attributes = [
        'status' => self::PENDING,
        'schnitt' => 'kette',
        'versuche' => 0,
    ];

    protected $casts = [
        'bandbreite' => 'integer',
        'versuche' => 'integer',
        'claimed_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(PrintJobItem::class)->orderBy('position');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function agent()
    {
        return $this->belongsTo(PrintAgent::class, 'print_agent_id');
    }

    /** Kurzform für Web-App und MCP (ohne PNGs). */
    public function kurz(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'quelle' => $this->quelle,
            'bandbreite' => $this->bandbreite,
            'vorlage' => $this->vorlage,
            'schnitt' => $this->schnitt,
            'anzahl' => $this->items_count ?? $this->items()->count(),
            'kennungen' => $this->relationLoaded('items') ? $this->items->pluck('kennung')->all() : null,
            'fehler' => $this->fehler,
            'erstellt_von' => $this->user?->name,
            'erstellt_am' => $this->created_at?->toIso8601String(),
            'erledigt_am' => $this->finished_at?->toIso8601String(),
        ];
    }
}
