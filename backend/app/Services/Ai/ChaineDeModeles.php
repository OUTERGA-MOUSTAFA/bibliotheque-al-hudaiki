<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

// Chaîne de secours entre fournisseurs d'IA (AI_PROVIDERS=gemini,groq,openrouter).
// Si un fournisseur ne répond pas (quota 429, panne 5xx, délai dépassé, réponse vide), le suivant
// prend le relais pour le MÊME message : l'utilisateur ne voit rien.
// « Circuit breaker » : un fournisseur en échec est mis en pause (cache) quelques minutes, pour ne pas
// perdre du temps ni du quota à le réessayer à chaque message.
// Une chaîne ne revient jamais en arrière pendant un message : Gemini n'accepte pas les appels
// d'outils produits par un autre modèle (thought signatures), l'inverse ne pose pas de problème.
class ChaineDeModeles
{
    public const FOURNISSEURS = ['gemini', 'groq', 'openrouter'];

    private array $liste = [];
    private int $position = 0;

    public function __construct(
        private GeminiClient $gemini,
        private OpenAiCompatibleClient $openai,
    ) {}

    // Fournisseurs utilisables (clé renseignée), dans l'ordre d'AI_PROVIDERS
    public static function configures(): array
    {
        return collect(config('ai.providers', ['gemini']))
            ->map(fn($f) => strtolower(trim((string) $f)))
            ->filter(fn($f) => in_array($f, self::FOURNISSEURS, true) && filled(config("ai.{$f}.api_key")))
            ->unique()
            ->values()
            ->all();
    }

    public static function enPause(string $fournisseur): bool
    {
        return Cache::has("ai:pause:{$fournisseur}");
    }

    // Nouvelle chaîne pour un message : fournisseurs hors pause d'abord. S'ils sont tous en pause,
    // on les essaie quand même (mieux qu'un refus immédiat).
    public function nouvelle(): self
    {
        $chaine = clone $this;
        $tous = self::configures();
        $disponibles = array_values(array_filter($tous, fn($f) => ! self::enPause($f)));
        $chaine->liste = $disponibles ?: $tous;
        $chaine->position = 0;

        return $chaine;
    }

    /**
     * @param string $role chat (réponse avec outils) ou router (analyse JSON)
     * @return array contenu au format Gemini
     */
    public function generer(string $role, array $contenus, ?string $systeme, array $outils = [], array $config = []): array
    {
        $erreur = null;
        $quota = null;

        while ($this->position < count($this->liste)) {
            $fournisseur = $this->liste[$this->position];
            $debut = microtime(true);

            try {
                $contenu = $fournisseur === 'gemini'
                    ? $this->gemini->generate(config("ai.gemini.{$role}_model"), $contenus, $systeme, $outils, $config, timeout: $this->delai($role))
                    : $this->openai->generate($fournisseur, $contenus, $systeme, $outils, $config, $this->delai($role));

                Log::info('Assistant IA : fournisseur', ['fournisseur' => $fournisseur, 'role' => $role, 'ms' => (int) ((microtime(true) - $debut) * 1000)]);

                return $contenu;
            } catch (QuotaDepasse $e) {
                $quota = $echec = $e;
                $this->pause($fournisseur, (int) config('ai.cooldown_quota', 300));
            } catch (\Throwable $e) {
                $erreur = $echec = $e;
                $this->pause($fournisseur, (int) config('ai.cooldown_error', 60));
            }

            Log::warning('Assistant IA : fournisseur en échec, passage au suivant', [
                'fournisseur' => $fournisseur,
                'role' => $role,
                'ms' => (int) ((microtime(true) - $debut) * 1000),
                'error' => mb_substr($echec->getMessage(), 0, 300),
            ]);
            $this->position++;
        }

        // Tous en échec : « quota » seulement si c'est la seule cause (message clair côté utilisateur)
        throw $erreur ?? $quota ?? new RuntimeException('Aucun fournisseur IA configuré');
    }

    private function delai(string $role): int
    {
        return $role === 'router'
            ? (int) config('ai.router_timeout', 12)
            : (int) config('ai.chat_timeout', 25);
    }

    private function pause(string $fournisseur, int $secondes): void
    {
        if ($secondes > 0) {
            Cache::put("ai:pause:{$fournisseur}", true, $secondes);
        }
    }
}
