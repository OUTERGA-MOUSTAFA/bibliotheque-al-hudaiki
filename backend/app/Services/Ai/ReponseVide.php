<?php

namespace App\Services\Ai;

use RuntimeException;

// Gemini a répondu sans rien (ni texte ni appel d'outil) alors qu'il avait des outils : souvent un appel
// d'outil mal formé (MALFORMED_FUNCTION_CALL) ou une réflexion qui a mangé toute la limite (MAX_TOKENS).
// Ce n'est pas une panne : on passe au modèle suivant sans mettre Gemini en pause.
class ReponseVide extends RuntimeException {}
