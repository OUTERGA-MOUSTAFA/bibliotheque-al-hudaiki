<?php

namespace App\Services\Ai\Hooks;

// Hook de l'orchestrateur (comme les callbacks / guardrails de LangChain), appelé à 3 moments :
//  - avant()       : avant que le modèle parle (vérifier en base, ajouter des faits au prompt) ;
//  - apresOutil()  : après chaque outil (compléter ou corriger son résultat) ;
//  - apres()       : sur la réponse finale (vérifier qu'elle ne contredit pas la base, sinon la corriger).
abstract class Hook
{
    public function avant(Tour $tour): void {}

    public function apresOutil(Tour $tour, string $outil, array $args, array $resultat): array
    {
        return $resultat;
    }

    public function apres(Tour $tour, string $texte): string
    {
        return $texte;
    }
}
