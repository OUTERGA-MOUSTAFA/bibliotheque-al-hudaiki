<?php

namespace App\Listeners;

use App\Events\LivreAjoute;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

// Webhook « book.created » : prévient un service extérieur (Make, Zapier, n8n, un bot Telegram ou Discord…)
// qu'un livre est arrivé. Désactivé tant que BOOK_WEBHOOK_URL est vide.
//
// - Envoyé APRÈS la réponse (defer) : l'admin n'attend jamais le service extérieur.
// - Signé : X-Hudaiki-Signature = « sha256= » + HMAC-SHA256(BOOK_WEBHOOK_SECRET, timestamp + "." + corps).
//   Le destinataire recalcule la signature, et refuse un horodatage trop ancien (rejeu).
// - Seulement des infos publiques du livre : jamais l'admin, ni un lecteur.
// - Délai court, 2 essais, aucune redirection suivie ; un échec est journalisé et n'annule pas l'ajout.
class EnvoyerWebhookLivreAjoute
{
    public function handle(LivreAjoute $event): void
    {
        $url = (string) config('library.book_webhook.url');
        if ($url === '') {
            return;
        }
        if (! self::urlAutorisee($url)) {
            Log::warning('Webhook livre ignoré : BOOK_WEBHOOK_URL doit être une adresse https.');
            return;
        }

        $corps = json_encode($this->charge($event), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $secret = (string) config('library.book_webhook.secret');
        $livraison = (string) Str::uuid();

        defer(function () use ($url, $corps, $secret, $livraison) {
            $horodatage = (string) time();
            $entetes = [
                'X-Hudaiki-Event' => 'book.created',
                'X-Hudaiki-Delivery' => $livraison,
                'X-Hudaiki-Timestamp' => $horodatage,
            ];
            if ($secret !== '') {
                $entetes['X-Hudaiki-Signature'] = 'sha256=' . hash_hmac('sha256', "{$horodatage}.{$corps}", $secret);
            }

            try {
                $reponse = Http::withHeaders($entetes)
                    ->withBody($corps, 'application/json')
                    ->withOptions(['allow_redirects' => false])
                    ->timeout(5)->connectTimeout(3)
                    ->retry(2, 500, throw: false)
                    ->post($url);

                if (! $reponse->successful()) {
                    Log::warning('Webhook livre refusé', ['delivery' => $livraison, 'status' => $reponse->status()]);
                }
            } catch (\Throwable $e) {
                Log::warning('Webhook livre impossible à envoyer', ['delivery' => $livraison, 'error' => $e->getMessage()]);
            }
        });
    }

    private function charge(LivreAjoute $event): array
    {
        $book = $event->book->loadMissing('categorie');
        $site = rtrim(explode(',', (string) config('app.frontend_url'))[0], '/');

        return [
            'event' => 'book.created',
            'occurred_at' => now()->toIso8601String(),
            'data' => [
                'id' => $book->id,
                'titre' => $book->titre,
                'slug' => $book->slug,
                'langue' => $book->langue,
                'categorie' => $book->categorie?->nom,
                'stock' => (int) $book->stock,
                'image' => $book->image,
                'url' => $site . '/catalogue?q=' . rawurlencode($book->titre),
                'origine' => $event->origine,
            ],
        ];
    }

    // https obligatoire (le corps est signé mais pas chiffré) ; http accepté seulement en local et en test
    public static function urlAutorisee(string $url): bool
    {
        $schema = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $hote = parse_url($url, PHP_URL_HOST);

        return is_string($hote) && $hote !== ''
            && ($schema === 'https' || ($schema === 'http' && app()->environment('local', 'testing')));
    }
}
