<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Demande d'emprunt faite via l'assistant IA, en attente de la décision de l'admin
class LoanRequest extends Model
{
    public const EN_ATTENTE = 'en_attente';
    public const APPROUVEE = 'approuvee';
    public const REFUSEE = 'refusee';
    public const ANNULEE = 'annulee';

    protected $fillable = [
        'user_id',
        'book_id',
        'borrow_days',
        'statut',
        'source',
        'motif_refus',
        'decided_by',
        'decided_at',
        'loan_id',
    ];

    protected $casts = [
        'borrow_days' => 'integer',
        'decided_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function book()
    {
        return $this->belongsTo(Book::class)->withTrashed();
    }

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function scopeEnAttente($q)
    {
        return $q->where('statut', self::EN_ATTENTE);
    }
}
