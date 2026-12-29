<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Review extends Model
{
    /** @use HasFactory<\Database\Factories\ReviewFactory> */
    use HasFactory;

    protected $fillable = ['user_id', 'book_id', 'note', 'commentaire'];

    protected $casts = ['note' => 'integer'];

    public function book()
    {
        return $this->belongsTo(Book::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Un lecteur ne note que ce qu'il a eu entre les mains : livre retiré au comptoir, pas seulement réservé
    public static function peutNoter(User $user, Book $book): bool
    {
        return $user->loans()->where('book_id', $book->id)->retire()->exists();
    }

    // Avis tel qu'il est montré à tous (les lecteurs peuvent être des enfants) : prénom et initiale du nom,
    // et seulement un avatar dessiné du site, jamais une photo envoyée par le lecteur
    public function pourLePublic(): array
    {
        $u = $this->user;
        $photo = $u?->photo;

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'note' => $this->note,
            'commentaire' => $this->commentaire,
            'created_at' => $this->created_at?->toIso8601String(),
            'user' => $u ? [
                'prenom' => $u->prenom,
                'nom' => mb_strtoupper(mb_substr((string) $u->nom, 0, 1)) . '.',
                'photo' => $photo && $photo->type === 'avatar' ? ['type' => 'avatar', 'avatar' => $photo->avatar, 'url' => null] : null,
            ] : null,
        ];
    }
}
