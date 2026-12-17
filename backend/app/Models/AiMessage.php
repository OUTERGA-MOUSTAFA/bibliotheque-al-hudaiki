<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiMessage extends Model
{
    protected $fillable = ['ai_conversation_id', 'role', 'content', 'vocal', 'books', 'actions', 'done', 'intent'];

    protected $casts = [
        'vocal' => 'boolean',
        'books' => 'array',
        'actions' => 'array',
        'done' => 'array',
    ];

    public function conversation()
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    // Format renvoyé à l'interface
    public function pourInterface(): array
    {
        return [
            'id' => (string) $this->id,
            'role' => $this->role,
            'content' => $this->content,
            'vocal' => $this->vocal,
            'books' => $this->books ?? [],
            'actions' => $this->actions ?? [],
            'done' => (object) ($this->done ?? []),
        ];
    }

    // Version texte pour le modèle : la réponse + ce que l'interface a montré (livres, boutons).
    // C'est ce qui permet de comprendre « le deuxième », « oui, celui-là », « pour 10 jours »…
    public function pourModele(): string
    {
        if ($this->role !== 'assistant') {
            return $this->content;
        }

        // Anciennes réponses ratées (appel d'outil écrit en JSON) : ne pas les montrer au modèle,
        // sinon il recopie ce format
        if (preg_match('/^\s*(?:```\s*json)?\s*\{\s*"(?:name|tool|function)"\s*:/i', $this->content)) {
            return '(no answer was given)';
        }

        $notes = [];
        if ($this->books) {
            $notes[] = 'Books shown (in order): ' . collect($this->books)
                ->values()->map(fn($b, $i) => ($i + 1) . ". #{$b['id']} {$b['titre']}")->implode('; ');
        }
        foreach ($this->actions ?? [] as $a) {
            $notes[] = match ($a['type'] ?? null) {
                'confirm_request' => "Proposed borrow request: book #{$a['book_id']} {$a['titre']} for {$a['borrow_days']} days (waiting for the user's yes)",
                'request_created' => "Borrow request sent for book #{$a['book_id']} {$a['titre']}",
                'review_request' => "Showed request #{$a['request_id']} ({$a['titre']}) to approve/reject",
                'navigate' => "Showed a button to open page {$a['page']}",
                default => null,
            };
        }
        $notes = array_filter($notes);

        return $notes ? $this->content . "\n[" . implode(' | ', $notes) . ']' : $this->content;
    }
}
