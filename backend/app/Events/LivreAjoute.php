<?php

namespace App\Events;

use App\Models\Book;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

// Un nouveau livre vient d'entrer au catalogue, ajouté par l'admin sur la page « Livres » (origine « manuel »)
// ou par l'assistant après le « oui » de l'admin (origine « assistant »). Les deux passent par
// CatalogueService::creerLivre, donc l'événement part dans les deux cas, et une seule fois.
// ShouldDispatchAfterCommit : si la création est annulée (transaction), rien n'est annoncé.
class LivreAjoute implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const ORIGINES = ['manuel', 'assistant'];

    public function __construct(
        public readonly Book $book,
        public readonly string $origine = 'manuel',
    ) {}
}
