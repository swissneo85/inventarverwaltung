<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UploadLink extends Model
{
    protected $fillable = ['token_hash', 'item_id', 'user_id', 'expires_at', 'max_files', 'files_uploaded'];

    protected $casts = [
        'expires_at' => 'datetime',
        'max_files' => 'integer',
        'files_uploaded' => 'integer',
    ];

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Gültiger Link zum Token oder null (unbekannt, abgelaufen oder aufgebraucht). */
    public static function gueltig(string $token): ?self
    {
        return static::query()->gueltige()->where('token_hash', self::hash($token))->first();
    }

    public function scopeGueltige(Builder $query): Builder
    {
        return $query->where('expires_at', '>', now())->whereColumn('files_uploaded', '<', 'max_files');
    }

    public function verbleibend(): int
    {
        return max(0, $this->max_files - $this->files_uploaded);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
