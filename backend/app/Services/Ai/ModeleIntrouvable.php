<?php

namespace App\Services\Ai;

use RuntimeException;

// Le modèle Gemini demandé n'existe pas (ou plus) pour cette clé
class ModeleIntrouvable extends RuntimeException {}
