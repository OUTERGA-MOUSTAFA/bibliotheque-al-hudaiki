<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

// Conversation de l'assistant IA d'un utilisateur (une seule par compte, « Nouvelle conversation » la vide)
class AiConversation extends Model
{
    use Prunable;

    protected $fillable = ['user_id', 'resume', 'resume_jusqua', 'livres_evoques', 'proposition'];

    protected $casts = [
        'livres_evoques' => 'array',
        'proposition' => 'array',
        'resume_jusqua' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function messages()
    {
        return $this->hasMany(AiMessage::class);
    }

    // Conversations sans activité depuis 90 jours : supprimées (minimisation des données, loi 09-08)
    public function prunable()
    {
        return static::where('updated_at', '<', now()->subDays(90));
    }

    // Vide la mémoire (bouton « Nouvelle conversation »)
    public function reinitialiser(): void
    {
        $this->messages()->delete();
        $this->update(['resume' => null, 'resume_jusqua' => 0, 'livres_evoques' => null, 'proposition' => null]);
    }

    // Retient les livres montrés (les plus récents d'abord, 20 au plus)
    public function retenirLivres(array $livres): void
    {
        if (! $livres) {
            return;
        }
        $nouveaux = array_map(fn($b) => ['id' => $b['id'], 'titre' => $b['titre']], $livres);
        $anciens = array_filter($this->livres_evoques ?? [], fn($b) => ! in_array($b['id'], array_column($nouveaux, 'id'), true));
        $this->livres_evoques = array_slice(array_merge($nouveaux, $anciens), 0, 20);
    }
}
