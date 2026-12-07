<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Eintrag auf der persönlichen Druckliste (gesammelte Etiketten, noch nicht gedruckt). */
class PrintListItem extends Model
{
    protected $fillable = ['user_id', 'art', 'ziel_id', 'override_text'];

    protected $casts = [
        'ziel_id' => 'integer',
        'user_id' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
