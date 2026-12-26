<?php

namespace App\Services;

use App\Models\User;

// Archivage / réactivation d'un compte lecteur par l'assistant de l'admin (mêmes effets que la page « Utilisateurs »,
// mais l'assistant ne touche jamais à un compte administrateur)
class LecteurService
{
    // Pourquoi ce compte ne peut pas être archivé par cet admin (null = possible)
    public function raisonArchivage(User $cible, User $admin): ?string
    {
        return match (true) {
            $cible->is($admin) => __('Vous ne pouvez pas effectuer cette action sur votre propre compte.'),
            $cible->hasRole('admin') => __('Un compte administrateur ne peut pas être archivé ici.'),
            $cible->statut === 'archive' => __('Ce compte est déjà archivé.'),
            default => null,
        };
    }

    public function archiver(User $cible, User $admin): User
    {
        if ($raison = $this->raisonArchivage($cible, $admin)) {
            abort(422, $raison);
        }
        $cible->update(['statut' => 'archive']);
        // Un compte archivé ne doit plus pouvoir utiliser ses anciens tokens
        $cible->tokens()->delete();

        return $cible;
    }

    public function restaurer(User $cible): User
    {
        if ($cible->statut !== 'archive') {
            abort(422, __('Ce compte est déjà actif.'));
        }
        $cible->update(['statut' => 'actif']);

        return $cible;
    }
}
