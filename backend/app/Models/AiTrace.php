<?php

namespace App\Models;

use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Une trace par message de l'assistant (journal IA de l'admin). Gardée 90 jours.
class AiTrace extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'agent', 'intent', 'langue', 'outils', 'corrections', 'echecs', 'secours',
        'action_executee', 'erreur', 'temps', 'ms', 'created_at'];

    protected $casts = [
        'outils' => 'array',
        'corrections' => 'array',
        'echecs' => 'array',
        'secours' => 'boolean',
        'action_executee' => 'boolean',
        'temps' => 'array',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function prunable()
    {
        return static::where('created_at', '<', now()->subDays(90));
    }
}
