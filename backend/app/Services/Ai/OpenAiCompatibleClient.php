<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

// Client des API « compatibles OpenAI » (Groq, OpenRouter) utilisées en secours de Gemini.
// L'agent travaille au format Gemini (contents / parts / functionCall) : ce client traduit
// la conversation et les outils vers le format OpenAI, puis la réponse dans l'autre sens.
// La clé part dans l'en-tête Authorization, jamais dans l'URL ni dans les logs.
class OpenAiCompatibleClient
{
    /**
     * @param string $fournisseur clé de config('ai.<fournisseur>') : groq, openrouter
     * @return array contenu au format Gemini : ['role' => 'model', 'parts' => [...]]
     */
    public function generate(string $fournisseur, array $contenus, ?string $systeme = null, array $outils = [], array $config = [], ?int $timeout = null): array
    {
        $reglages = config("ai.{$fournisseur}");
        if (! is_array($reglages) || blank($reglages['api_key'] ?? null)) {
            throw new RuntimeException("Fournisseur IA non configuré : {$fournisseur}");
        }

        $json = ($config['responseMimeType'] ?? null) === 'application/json';
        if ($json && isset($config['responseSchema'])) {
            // Pas de schéma imposé côté OpenAI « json_object » : on le décrit dans le prompt
            $systeme = trim(($systeme ?? '') . "\n\nReply with ONLY a valid JSON object following this JSON schema:\n"
                . json_encode(self::schema($config['responseSchema']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $modele = (string) $reglages['model'];
        $corps = array_filter([
            'model' => $modele,
            'messages' => $this->messages($contenus, $systeme),
            'temperature' => $config['temperature'] ?? null,
            'max_tokens' => isset($config['maxOutputTokens']) ? max(2048, (int) $config['maxOutputTokens']) : null,
            'tools' => $outils ? array_map(fn($o) => self::outil($o), $outils) : null,
            'response_format' => $json ? ['type' => 'json_object'] : null,
        ], fn($v) => $v !== null);

        // Modèles « gpt-oss » : raisonnement court = réponses rapides (même logique que thinking_level de Gemini)
        if (filled($reglages['reasoning_effort'] ?? null) && str_contains($modele, 'gpt-oss')) {
            $corps['reasoning_effort'] = $reglages['reasoning_effort'];
        }

        try {
            $reponse = Http::withToken($reglages['api_key'])
                ->acceptJson()
                ->withHeaders(['X-Title' => 'Bibliotheque Al Hudaiki'])
                ->connectTimeout(5)
                ->timeout($timeout ?? (int) config('ai.chat_timeout', 25))
                ->post(rtrim($reglages['base_url'], '/') . '/chat/completions', $corps);
        } catch (ConnectionException $e) {
            throw new RuntimeException("{$fournisseur} injoignable ou trop lent", previous: $e);
        }

        $donnees = $reponse->json();
        // OpenRouter peut renvoyer une erreur dans un corps HTTP 200
        $code = $reponse->successful() ? (int) ($donnees['error']['code'] ?? 0) : $reponse->status();
        if ($code === 429) {
            throw new QuotaDepasse("{$fournisseur} : quota atteint");
        }
        if (! $reponse->successful() || isset($donnees['error'])) {
            $message = is_string($donnees['error']['message'] ?? null) ? mb_substr($donnees['error']['message'], 0, 200) : '';
            throw new RuntimeException("{$fournisseur} HTTP {$reponse->status()} {$message}");
        }

        return $this->versGemini($donnees['choices'][0]['message'] ?? null, $fournisseur);
    }

    // Conversation Gemini → messages OpenAI (system, user, assistant + tool_calls, tool)
    private function messages(array $contenus, ?string $systeme): array
    {
        $messages = filled($systeme) ? [['role' => 'system', 'content' => $systeme]] : [];
        $enAttente = []; // ids des appels d'outils sans réponse, dans l'ordre
        $n = 0;

        foreach ($contenus as $contenu) {
            $parts = $contenu['parts'] ?? [];
            $texte = trim(collect($parts)->filter(fn($p) => isset($p['text']) && empty($p['thought']))->pluck('text')->implode(''));

            if (($contenu['role'] ?? 'user') === 'model') {
                $appels = [];
                foreach ($parts as $p) {
                    if (! isset($p['functionCall'])) {
                        continue;
                    }
                    $id = (string) ($p['functionCall']['id'] ?? 'call_' . (++$n));
                    $enAttente[] = $id;
                    $appels[] = ['id' => $id, 'type' => 'function', 'function' => [
                        'name' => (string) ($p['functionCall']['name'] ?? ''),
                        'arguments' => json_encode((object) ($p['functionCall']['args'] ?? []), JSON_UNESCAPED_UNICODE),
                    ]];
                }
                if ($texte !== '' || $appels) {
                    $messages[] = array_filter(['role' => 'assistant', 'content' => $texte !== '' ? $texte : null, 'tool_calls' => $appels ?: null], fn($v) => $v !== null)
                        + ['content' => null];
                }
                continue;
            }

            $reponses = array_values(array_filter($parts, fn($p) => isset($p['functionResponse'])));
            foreach ($reponses as $i => $p) {
                $id = $p['functionResponse']['id'] ?? ($enAttente[$i] ?? 'call_' . (++$n));
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => (string) $id,
                    'content' => json_encode($p['functionResponse']['response'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ];
            }
            if ($reponses) {
                $enAttente = [];
            }
            if ($texte !== '' || ! $reponses) {
                $messages[] = ['role' => 'user', 'content' => $texte];
            }
        }

        return $messages;
    }

    // Message OpenAI → contenu Gemini (texte + functionCall avec l'id de l'appel)
    private function versGemini(mixed $message, string $fournisseur): array
    {
        if (! is_array($message)) {
            throw new RuntimeException("{$fournisseur} : réponse vide");
        }

        $parts = [];
        if (is_string($message['content'] ?? null) && trim($message['content']) !== '') {
            $parts[] = ['text' => $message['content']];
        }
        foreach ($message['tool_calls'] ?? [] as $i => $appel) {
            $args = json_decode((string) ($appel['function']['arguments'] ?? '{}'), true);
            $parts[] = ['functionCall' => [
                'id' => (string) ($appel['id'] ?? "call_{$i}"),
                'name' => (string) ($appel['function']['name'] ?? ''),
                'args' => is_array($args) ? $args : [],
            ]];
        }
        if (! $parts) {
            throw new RuntimeException("{$fournisseur} : réponse vide");
        }

        return ['role' => 'model', 'parts' => $parts];
    }

    // Déclaration d'outil Gemini → outil OpenAI
    private static function outil(array $declaration): array
    {
        return ['type' => 'function', 'function' => [
            'name' => $declaration['name'],
            'description' => $declaration['description'] ?? '',
            'parameters' => isset($declaration['parameters'])
                ? self::schema($declaration['parameters'])
                : ['type' => 'object', 'properties' => new \stdClass()],
        ]];
    }

    // Schéma OpenAPI de Gemini (types en MAJUSCULES, nullable) → JSON Schema
    private static function schema(array $schema): array
    {
        $resultat = [];
        foreach ($schema as $cle => $valeur) {
            $resultat[$cle] = match ($cle) {
                'type' => strtolower((string) $valeur),
                'properties' => array_map(fn($p) => self::schema($p), $valeur),
                'items' => self::schema($valeur),
                default => $valeur,
            };
        }
        if (($resultat['nullable'] ?? false) === true) {
            unset($resultat['nullable']);
            $resultat['type'] = [$resultat['type'] ?? 'string', 'null'];
            if (isset($resultat['enum'])) {
                $resultat['enum'][] = null;
            }
        }

        return $resultat;
    }
}
