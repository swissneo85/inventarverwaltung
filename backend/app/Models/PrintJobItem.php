<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ein Etikett eines Auftrags, mit dem beim Erstellen gerenderten PNG. */
class PrintJobItem extends Model
{
    protected $fillable = [
        'print_job_id', 'position', 'art', 'ziel_id', 'kennung', 'override_text',
        'breite_px', 'hoehe_px', 'png_base64',
    ];

    protected $hidden = ['png_base64'];

    protected $casts = [
        'position' => 'integer',
        'ziel_id' => 'integer',
        'breite_px' => 'integer',
        'hoehe_px' => 'integer',
    ];

    public function job()
    {
        return $this->belongsTo(PrintJob::class, 'print_job_id');
    }
}
