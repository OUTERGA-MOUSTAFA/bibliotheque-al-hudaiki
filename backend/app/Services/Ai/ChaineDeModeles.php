<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

// Chaîne de secours entre fournisseurs d'IA (AI_PROVIDERS=gemini,groq,openrouter).
// Si un fournisseur ne répond pas (quota 429, panne 5xx, délai dépassé, réponse vide), le suivant
// prend le relais pour le MÊME message : l'utilisateur ne voit rien.
// Chez Gemini, la réponse avec outils essaie d'abord le modèle principal, puis le modèle léger :
// chaque modèle a son propre quota, et le léger répond souvent quand le principal est épuisé.
// « Circuit breaker » : un fournisseur (ou un modèle Gemini) en échec est mis en pause (cache) quelques
// minutes, pour ne pas perdre du temps ni du quota à le réessayer à chaque message.
// Une chaîne ne revient jamais en arrière pendant un message : Gemini n'accepte pas les appels
// d'outils produits par un autre modèle (thought signatures), l'inverse ne pose pas de problème.
class ChaineDeModeles
{
    public const FOURNISSEURS = ['gemini', 'groq', 'openrouter'];

    private array $liste = [];
    private int $position = 0;

    // Modèle Gemini à partir duquel essayer (on ne revient jamais à un modèle déjà abandonné)
    private int $geminiDepuis = 0;

    /** @var list<string> échecs de ce message, lisibles (pour les logs et le diagnostic de l'admin) */
    private array $echecs = [];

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
        $chaine->geminiDepuis = 0;
        $chaine->echecs = [];

        return $chaine;
    }

    /** @return list<string> */
    public function echecs(): array
    {
        return $this->echecs;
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
                    ? $this->viaGemini($role, $contenus, $systeme, $outils, $config)
                    : $this->openai->generate($fournisseur, $contenus, $systeme, $outils, $config, $this->delai($role));

                Log::info('Assistant IA : fournisseur', ['fournisseur' => $fournisseur, 'role' => $role, 'ms' => (int) ((microtime(true) - $debut) * 1000)]);

                return $contenu;
            } catch (QuotaDepasse $e) {
                $quota = $echec = $e;
                // Gemini : les modèles sont déjà mis en pause un par un (quotas séparés)
                if ($fournisseur !== 'gemini') {
                    $this->pause($fournisseur, (int) config('ai.cooldown_quota', 300));
                }
            } catch (\Throwable $e) {
                $erreur = $echec = $e;
                // Réponse vide ou requête refusée par un modèle : pas une panne de tout Gemini
                if ($fournisseur !== 'gemini' || self::injoignable($e)) {
                    $this->pause($fournisseur, (int) config('ai.cooldown_error', 60));
                }
            }

            if ($fournisseur !== 'gemini') {
                $this->noter($fournisseur, $role, $echec);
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

    // Gemini : modèle principal puis modèle léger pour la réponse (role chat), un seul modèle sinon
    private function viaGemini(string $role, array $contenus, ?string $systeme, array $outils, array $config): array
    {
        $modeles = $role === 'chat'
            ? array_values(array_unique(array_filter([config('ai.gemini.chat_model'), config('ai.gemini.router_model')])))
            : [config("ai.gemini.{$role}_model")];
        $restants = array_slice($modeles, $this->geminiDepuis, preserve_keys: true);
        $disponibles = array_filter($restants, fn($m) => ! Cache::has("ai:pause:gemini:{$m}"));
        // Tous en pause et aucun autre fournisseur : on essaie quand même
        if (! $disponibles && count($this->liste) - $this->position <= 1) {
            $disponibles = $restants;
        }

        $echec = new RuntimeException('Modèles Gemini en pause');
        foreach ($disponibles as $i => $modele) {
            try {
                $contenu = $this->gemini->generate($modele, $contenus, $systeme, $outils, $config, timeout: $this->delai($role));
                $this->geminiDepuis = $i; // la suite du message reste sur ce modèle (ou les suivants)

                return $contenu;
            } catch (\Throwable $e) {
                $echec = $e;
                $nom = $i === 0 ? $role : 'chat-léger';
                $this->noter('gemini', $nom, $e);
                $this->geminiDepuis = $i + 1;
                if (self::injoignable($e)) {
                    throw $e; // réseau : inutile d'essayer l'autre modèle
                }
                if ($e instanceof QuotaDepasse) {
                    Cache::put("ai:pause:gemini:{$modele}", true, (int) config('ai.cooldown_quota', 300));
                } elseif (! $e instanceof ReponseVide) {
                    Cache::put("ai:pause:gemini:{$modele}", true, (int) config('ai.cooldown_error', 60));
                }
            }
        }

        throw $echec;
    }

    private static function injoignable(\Throwable $e): bool
    {
        return $e instanceof ConnectionException || $e->getPrevious() instanceof ConnectionException;
    }

    private function noter(string $fournisseur, string $role, \Throwable $e): void
    {
        $this->echecs[] = "{$fournisseur} ({$role}) : " . mb_substr($e->getMessage(), 0, 220);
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
