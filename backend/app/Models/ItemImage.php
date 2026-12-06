<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage; // benötigt für Storage::disk()->delete() im booted()

class ItemImage extends Model
{
    protected $fillable = [
        'imageable_type',
        'imageable_id',
        'filename',
        'path',
        'mime_type',
        'size',
        'sort_order',
        'herkunft',
        'quelle',
        'quelle_url',
    ];

    public const HERKUNFT_EIGENES = 'eigenes';

    public const HERKUNFT_PRODUKTBILD = 'produktbild';

    protected $appends = ['url'];

    public function getUrlAttribute(): string
    {
        return '/storage/' . $this->path;
    }

    public function imageable()
    {
        return $this->morphTo();
    }

    protected static function booted(): void
    {
        static::deleting(function (ItemImage $image) {
            // Produktbilder können sich eine Datei teilen: erst das letzte Foto löscht sie.
            $geteilt = static::where('path', $image->path)->whereKeyNot($image->getKey())->exists();
            if (! $geteilt) {
                Storage::disk('public')->delete($image->path);
            }
            \App\Support\ResizedImage::forget($image->id);
        });
    }
}
