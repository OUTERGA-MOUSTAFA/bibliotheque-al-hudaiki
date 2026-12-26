<?php

namespace App\Http\Controllers\Api;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Services\Ai\GeminiClient;
use App\Services\Ai\Orchestrateur;
use App\Services\Ai\QuotaDepasse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

// Assistant IA : réservé aux utilisateurs connectés (lecteurs et admins), limité en débit.
// La conversation est gardée côté serveur, par utilisateur (mémoire de l'assistant).
class AiChatController extends Controller
{
    // Formats produits par MediaRecorder (Chrome/Firefox : webm/ogg, Safari : mp4) et fichiers courants
    private const AUDIO = 'audio/webm,video/webm,audio/ogg,application/ogg,audio/mp4,video/mp4,audio/x-m4a,audio/aac,audio/mpeg,audio/wav,audio/x-wav';

    public function status()
    {
        return response()->json(['enabled' => (bool) config('ai.enabled')]);
    }

    // Conversation de l'utilisateur (reprise sur n'importe quel appareil)
    public function conversation(Request $request)
    {
        $c = AiConversation::where('user_id', $request->user()->id)->first();
        $messages = $c ? $c->messages()->orderByDesc('id')->limit(60)->get()->reverse()->values() : collect();

        return response()->json(['messages' => $messages->map(fn(AiMessage $m) => $m->pourInterface())]);
    }

    // « Nouvelle conversation » : efface messages, résumé et livres retenus
    public function reset(Request $request)
    {
        AiConversation::where('user_id', $request->user()->id)->first()?->reinitialiser();

        return response()->noContent();
    }

    // Mémorise qu'un bouton d'un message a été utilisé (confirmé, approuvé, refusé)
    public function markDone(Request $request, AiMessage $aiMessage)
    {
        abort_if($aiMessage->conversation?->user_id !== $request->user()->id, 404);
        $validated = $request->validate([
            'index' => 'required|integer|min:0|max:20',
            'result' => 'required|string|in:ok,rejected',
        ]);

        $aiMessage->update(['done' => array_replace($aiMessage->done ?? [], [(string) $validated['index'] => $validated['result']])]);

        return response()->noContent();
    }

    // Signatures des formats audio acceptés (en-têtes de fichier)
    private static function estDeLAudio(string $octets): bool
    {
        $debut = substr($octets, 0, 12);

        return str_starts_with($debut, "\x1A\x45\xDF\xA3")              // WebM / Matroska
            || str_starts_with($debut, 'OggS')                           // Ogg / Opus
            || (str_starts_with($debut, 'RIFF') && substr($debut, 8, 4) === 'WAVE')
            || substr($debut, 4, 4) === 'ftyp'                           // MP4 / M4A (Safari)
            || str_starts_with($debut, 'ID3')                            // MP3
            || (strlen($debut) > 1 && ord($debut[0]) === 0xFF && (ord($debut[1]) & 0xE0) === 0xE0); // MP3 / AAC ADTS
    }

    public function chat(Request $request, Orchestrateur $agent, GeminiClient $gemini)
    {
        abort_unless(config('ai.enabled'), 503, __("L'assistant n'est pas disponible pour le moment."));

        $max = (int) config('ai.max_message_length', 1000);
        $validated = $request->validate([
            'message' => "required_without:audio|nullable|string|max:{$max}",
            'audio' => 'required_without:message|file|max:' . (int) config('ai.max_audio_kb', 4096) . '|mimetypes:' . self::AUDIO,
        ]);

        $user = $request->user();
        abort_if($user->statut !== 'actif', 403, __('Votre compte est archivé.'));

        $vocal = $request->hasFile('audio');

        try {
            $message = trim((string) ($validated['message'] ?? ''));

            // Message vocal : transcrit par Gemini, l'audio n'est ni stocké ni gardé en mémoire
            if ($vocal) {
                $fichier = $request->file('audio');
                // Deuxième contrôle, sur les octets eux-mêmes : un fichier renommé en .webm est refusé
                abort_unless(self::estDeLAudio($fichier->get()), 422, __("Ce fichier n'est pas un enregistrement audio."));
                $mime = str_replace(['video/', 'application/ogg'], ['audio/', 'audio/ogg'], $fichier->getMimeType());
                $message = mb_substr($gemini->transcrire($fichier->get(), $mime), 0, $max);
            }
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (QuotaDepasse $e) {
            abort(429, __("L'assistant a atteint sa limite d'utilisation. Réessayez dans quelques minutes."));
        } catch (\Throwable $e) {
            Log::warning('Assistant IA : transcription échouée', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            abort(503, __("Le message vocal n'a pas pu être lu. Réessayez, ou écrivez votre question."));
        }

        if ($message === '') {
            abort(422, __("Je n'ai pas compris le message vocal. Réessayez en parlant plus près du micro."));
        }

        try {
            $reponse = $agent->repondre($user, $message, app()->getLocale(), $vocal);
        } catch (QuotaDepasse $e) {
            abort(429, __("L'assistant a atteint sa limite d'utilisation. Réessayez dans quelques minutes."));
        } catch (\Throwable $e) {
            Log::warning('Assistant IA en échec', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            abort(503, __("L'assistant n'est pas disponible pour le moment."));
        }

        return response()->json($reponse + ['transcript' => $vocal ? $message : null]);
    }
}
