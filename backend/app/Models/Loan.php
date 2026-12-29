<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Loan extends Model
{
    /** @use HasFactory<\Database\Factories\LoanFactory> */
    use HasFactory;

    protected $fillable = [
        'book_id',
        'user_id',
        'date_pret',
        'date_retour_prevue',
        'date_retour_reelle',
        'retire_at',
        'prolongations',
    ];

    protected $casts = [
        'date_pret' => 'date',
        'date_retour_prevue' => 'date',
        'date_retour_reelle' => 'date',
        'retire_at' => 'datetime',
        'prolongations' => 'integer',
    ];

    protected static function booted(): void
    {
        // Par défaut un prêt est retiré tout de suite (bouton « Emprunter », saisie de l'admin).
        // Seul un prêt issu d'une demande approuvée est créé avec retire_at = null (« à retirer »).
        static::creating(function (Loan $loan) {
            if (! array_key_exists('retire_at', $loan->getAttributes())) {
                $loan->retire_at = now();
            }
        });
    }

    public function book()
    {
        // withTrashed: un prêt doit rester lisible même si le livre a été supprimé (soft delete)
        return $this->belongsTo(Book::class)->withTrashed();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeEnCours($q)
    {
        return $q->whereNull('date_retour_reelle');
    }

    // Livre réellement retiré au comptoir (ou déjà rendu) : le lecteur l'a eu entre les mains
    public function scopeRetire($q)
    {
        return $q->where(fn($w) => $w->whereNotNull('retire_at')->orWhereNotNull('date_retour_reelle'));
    }

    // Prêt créé (exemplaire réservé) mais livre pas encore retiré à la bibliothèque
    public function scopeARetirer($q)
    {
        return $q->whereNull('date_retour_reelle')->whereNull('retire_at');
    }

    public function demande()
    {
        return $this->hasOne(LoanRequest::class);
    }

    public function scopeEnRetard($q)
    {
        return $q->whereNull('date_retour_reelle')->whereDate('date_retour_prevue', '<', today());
    }
}
