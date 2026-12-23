<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

// Appels REST à l'API Gemini (aucun SDK : le client HTTP de Laravel suffit et se teste avec Http::fake).
// La clé part dans l'en-tête x-goog-api-key, jamais dans l'URL (elle finirait dans les logs).
class GeminiClient
{
    // Raisons de fin qui sont un vrai blocage (sécurité, droits) : inutile d'essayer un autre modèle
    private const BLOCAGES = ['SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'IMAGE_SAFETY', 'OTHER'];

    // Génération de texte, avec outils (function calling) et/ou sortie JSON imposée.
    // $contents : historique au format Gemini [['role' => 'user'|'model', 'parts' => [...]], ...]
    // $timeout : délai max en secondes pour cet appel (sinon AI_TIMEOUT)
    public function generate(string $model, array $contents, ?string $system = null, array $tools = [], array $config = [], ?int $timeout = null): array
    {
        // Gemini 3 « réfléchit » beaucoup par défaut, ce qui ralentit chaque réponse de plusieurs
        // secondes. Pour un assistant de bibliothèque, un raisonnement court suffit (AI_THINKING_LEVEL).
        if (str_starts_with($model, 'gemini-3') && ! isset($config['thinkingConfig']) && config('ai.thinking_level')) {
            $config['thinkingConfig'] = ['thinkingLevel' => config('ai.thinking_level')];
        }

        $body = array_filter([
            'systemInstruction' => $system ? ['parts' => [['text' => $system]]] : null,
            'contents' => self::objets($contents),
            'tools' => $tools ? [['functionDeclarations' => $tools]] : null,
            'generationConfig' => $config ?: null,
            // Les filtres de sécurité par défaut de Google restent actifs
        ]);

        $debut = microtime(true);
        try {
            try {
                $response = $this->post("models/{$model}:generateContent", $body, $timeout);
            } catch (RuntimeException $e) {
                // Réglage de réflexion refusé par ce modèle (400) : on réessaie sans lui
                $refuse = $e->getPrevious() instanceof RequestException && $e->getPrevious()->response->status() === 400;
                if (! $refuse || ! isset($body['generationConfig']['thinkingConfig'])) {
                    throw $e;
                }
                unset($body['generationConfig']['thinkingConfig']);
                $response = $this->post("models/{$model}:generateContent", array_filter($body), $timeout);
            }
        } catch (ModeleIntrouvable $e) {
            // Modèle retiré ou non ouvert à ce projet (fréquent avec les nouvelles clés « AQ. ») :
            // on bascule sur l'alias « latest » de Google plutôt que de casser l'assistant
            $secours = config('ai.gemini.fallback_model');
            if (! $secours || $secours === $model) {
                throw $e;
            }
            Log::warning("Gemini : modèle {$model} indisponible, bascule sur {$secours}");
            $response = $this->post("models/{$secours}:generateContent", $body, $timeout);
        }

        // Durée de chaque appel dans les logs : pour voir quelle étape ralentit l'assistant
        // « role » plutôt que le nom du modèle : l'hébergeur masque les valeurs de ses variables dans les logs
        Log::info('Gemini generate', ['role' => $this->role($model), 'ms' => (int) ((microtime(true) - $debut) * 1000), 'tools' => count($tools)]);

        $candidate = $response['candidates'][0] ?? null;
        if (! $candidate || empty($candidate['content']['parts'])) {
            $raison = (string) ($candidate['finishReason'] ?? $response['promptFeedback']['blockReason'] ?? 'EMPTY');
            Log::warning('Gemini : réponse vide', ['role' => $this->role($model), 'raison' => $raison, 'tools' => count($tools)]);
            // Avec des outils, une réponse vide est un échec (appel d'outil mal formé, réflexion trop longue…) :
            // le modèle suivant prend le relais. Un blocage de sécurité reste une réponse vide.
            if ($tools && ! in_array($raison, self::BLOCAGES, true)) {
                throw new ReponseVide("Gemini : réponse vide ({$raison})");
            }
            return ['role' => 'model', 'parts' => []];
        }

        return $candidate['content'];
    }

    // Un appel d'outil sans paramètres revient de Gemini avec « args: {} », que PHP décode en tableau vide
    // puis renvoie en « [] » (une liste) : Google refuse alors toute la requête (400 « Proto field is not
    // repeating »). On renvoie toujours args / response comme des objets JSON.
    private static function objets(array $contents): array
    {
        foreach ($contents as &$contenu) {
            foreach ($contenu['parts'] ?? [] as $i => $part) {
                // Seul un tableau VIDE devient « [] » : un tableau avec des clés part déjà comme un objet
                if (isset($part['functionCall']) && ($part['functionCall']['args'] ?? []) === []) {
                    $contenu['parts'][$i]['functionCall']['args'] = new \stdClass();
                }
                if (isset($part['functionResponse']) && ($part['functionResponse']['response'] ?? []) === []) {
                    $contenu['parts'][$i]['functionResponse']['response'] = new \stdClass();
                }
            }
        }

        return $contents;
    }

    // Message vocal → texte, dans la langue et l'écriture d'origine (darija comprise).
    // L'audio est envoyé une seule fois à Gemini et n'est jamais stocké.
    public function transcrire(string $audio, string $mime): string
    {
        $contenu = $this->generate(
            config('ai.gemini.transcribe_model'),
            [['role' => 'user', 'parts' => [
                ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($audio)]],
                ['text' => 'Transcribe this voice message exactly as spoken. Keep the original language: '
                    . 'Moroccan Darija and Arabic in Arabic script, French in Latin script, mixed if the speaker mixes. '
                    . 'Do not translate, do not answer, do not add anything. If nothing intelligible is said, return an empty text.'],
            ]]],
            config: ['temperature' => 0],
        );

        return trim(collect($contenu['parts'] ?? [])->filter(fn($p) => isset($p['text']) && empty($p['thought']))->pluck('text')->implode(''));
    }

    // Modèles disponibles pour cette clé (commande ai:check)
    public function modeles(): array
    {
        return collect($this->get('models?pageSize=200')['models'] ?? [])
            ->map(fn($m) => [
                'name' => str_replace('models/', '', $m['name'] ?? ''),
                'methods' => $m['supportedGenerationMethods'] ?? [],
            ])->all();
    }

    // Texte → vecteur. $type : RETRIEVAL_DOCUMENT (livres indexés) ou RETRIEVAL_QUERY (question du lecteur)
    public function embed(string $text, string $type = 'RETRIEVAL_QUERY'): array
    {
        return $this->embedMany([['text' => $text]], $type)[0] ?? [];
    }

    // Plusieurs textes en un seul appel (indexation du catalogue)
    public function embedMany(array $items, string $type = 'RETRIEVAL_DOCUMENT'): array
    {
        $model = config('ai.gemini.embedding_model');
        $requests = array_map(fn(array $item) => array_filter([
            'model' => "models/{$model}",
            'content' => ['parts' => [['text' => $item['text']]]],
            'taskType' => $type,
            'title' => $type === 'RETRIEVAL_DOCUMENT' ? ($item['title'] ?? null) : null,
            'outputDimensionality' => config('ai.embedding_dimensions'),
        ]), $items);

        $response = $this->post("models/{$model}:batchEmbedContents", ['requests' => $requests]);

        return array_map(
            fn(array $e) => $this->normaliser($e['values'] ?? []),
            $response['embeddings'] ?? []
        );
    }

    // Les vecteurs réduits (768 au lieu de 3072) doivent être normalisés pour que
    // la similarité cosinus reste fiable
    private function normaliser(array $v): array
    {
        $norme = sqrt(array_sum(array_map(fn($x) => $x * $x, $v)));

        return $norme > 0 ? array_map(fn($x) => $x / $norme, $v) : $v;
    }

    private function post(string $path, array $body, ?int $timeout = null): array
    {
        return $this->envoyer('post', $path, $body, $timeout);
    }

    // chat / router / transcribe / fallback… (nom de la clé de config qui désigne ce modèle)
    private function role(string $model): string
    {
        foreach (['chat_model' => 'chat', 'router_model' => 'router', 'transcribe_model' => 'transcribe', 'fallback_model' => 'fallback'] as $cle => $role) {
            if (config("ai.gemini.{$cle}") === $model) {
                return $role;
            }
        }
        return 'autre';
    }

    private function get(string $path): array
    {
        return $this->envoyer('get', $path);
    }

    private function envoyer(string $methode, string $path, array $body = [], ?int $timeout = null): array
    {
        $key = config('ai.gemini.api_key');
        if (! $key) {
            throw new RuntimeException('GEMINI_API_KEY manquante');
        }

        try {
            $url = rtrim(config('ai.gemini.base_url'), '/') . '/' . $path;
            $client = $this->http($key, $timeout);
            $reponse = $methode === 'get' ? $client->get($url) : $client->post($url, $body);

            return $reponse->throw()->json() ?? [];
        } catch (RequestException $e) {
            if ($e->response->status() === 429) {
                Log::warning('Gemini : quota dépassé (429)', ['path' => $path, 'error' => $e->response->json('error.message')]);
                $detail = $e->response->json('error.message');
                // Le détail de Google dit quelle limite est atteinte (par minute, par jour…) : utile à l'admin
                throw new QuotaDepasse('Quota Gemini dépassé' . (is_string($detail) ? ' : ' . mb_substr($detail, 0, 200) : ''), previous: $e);
            }
            if ($e->response->status() === 404 && str_starts_with($path, 'models/')) {
                throw new ModeleIntrouvable('Modèle Gemini introuvable : ' . strtok($path, ':'), previous: $e);
            }
            // On ne garde que le statut et le message (le corps peut contenir la question de l'utilisateur)
            Log::warning('Gemini : requête refusée', [
                'path' => $path,
                'status' => $e->response->status(),
                'error' => $e->response->json('error.message'),
            ]);
            $message = $e->response->json('error.message');
            throw new RuntimeException('Gemini a refusé la requête (' . $e->response->status() . ')'
                . (is_string($message) ? ' : ' . mb_substr($message, 0, 160) : ''), previous: $e);
        } catch (ConnectionException $e) {
            Log::warning('Gemini : injoignable', ['path' => $path, 'error' => $e->getMessage()]);
            throw new RuntimeException('Gemini est injoignable', previous: $e);
        }
    }

    private function http(string $key, ?int $timeout = null): PendingRequest
    {
        return Http::withHeaders(['x-goog-api-key' => $key])
            ->acceptJson()
            ->timeout($timeout ?? config('ai.gemini.timeout'))
            ->connectTimeout(5)
            // Nouvelle tentative seulement si Google est surchargé (429 / 5xx), puis on abandonne
            // (pas sur 429 : quota dépassé, réessayer tout de suite ne sert à rien)
            ->retry(2, 800, fn($e) => $e instanceof RequestException && in_array($e->response->status(), [500, 503], true), throw: false);
    }
}
