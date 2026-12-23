<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Journal des actions faites par l'assistant IA après le « oui » de l'utilisateur
// (qui, quelle action, quelles données, quel résultat) : en cas d'erreur, on sait qui a fait quoi.
class AiAction extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'action', 'data', 'result'];

    protected $casts = ['data' => 'array', 'result' => 'array'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
