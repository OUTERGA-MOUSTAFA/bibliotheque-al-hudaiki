<?php

namespace App\Services\Ai\Outils;

use App\Models\AiAction;
use App\Models\AiConversation;
use App\Models\Book;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\User;
use App\Services\CatalogueService;
use App\Services\LecteurService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// Human-in-the-loop : une action préparée (prepare_* / propose_*) est retenue côté serveur, puis exécutée telle quelle au « oui » (confirm_action), journalisée et montrée par une carte vraie.
// Partie de AgentTools (mêmes propriétés et utilitaires : $this->user, $this->admin, $this->loans…).
trait ExecutionDesActions
{
    // Retient l'action (côté serveur) en attendant le « oui » ; rien n'est encore modifié
    private function proposer(string $action, array $data, string $resume, array $details = []): array
    {
        $this->conversation?->update(['proposition' => [
            'action' => $action, 'data' => $data, 'resume' => $resume, 'at' => now()->toIso8601String(),
        ]]);

        return ['status' => 'awaiting_user_confirmation', 'action' => $action, 'summary' => $resume] + $details + [
            'note' => 'Nothing is done yet. Summarize it for the user and ask them to confirm in the chat (yes / oui / نعم).',
        ];
    }

    // Double garde-fou : il faut une action retenue récente (≤ 30 min) ET que l'étape 1 ait compris le
    // dernier message comme une confirmation. On exécute les données RETENUES, pas celles du modèle.
    private function confirmAction(array $args): array
    {
        $p = $this->conversation && $this->memoire ? $this->memoire->propositionValide($this->conversation) : null;
        if (! $p) {
            $this->actions[] = ['type' => 'action_not_done', 'reason' => null];

            return ['status' => 'not_done', 'reason' => 'Nothing was pending, so nothing was done. Prepare the action now with the right propose_/prepare_ tool, then ask the user to confirm again.'];
        }
        if ($this->confirmationFaite) {
            return ['status' => 'not_done', 'reason' => 'The confirmation of this turn was already handled by the server (see RESULT OF THE USER\'S CONFIRMATION).'];
        }
        if ($this->intention !== 'confirm_request') {
            return ['status' => 'not_done', 'reason' => 'The user has not clearly confirmed. Ask them to confirm.'];
        }
        if (! in_array($p['action'], $this->admin ? self::ACTIONS_ADMIN : self::ACTIONS_LECTEUR, true)) {
            return ['status' => 'not_done', 'reason' => 'This action is not allowed for this user.'];
        }

        // Deux « oui » au même instant (double envoi, deux onglets) : la conversation est verrouillée et
        // l'action retenue retirée AVANT d'être exécutée. La 2e requête attend le verrou, puis ne trouve
        // plus rien à faire : le livre ou les exemplaires ne sont jamais ajoutés deux fois.
        $p = $this->prendreProposition();
        if (! $p) {
            $this->actions[] = ['type' => 'action_not_done', 'reason' => null];

            return ['status' => 'not_done', 'reason' => 'This action was already confirmed and done (or cancelled). Do not do it again.'];
        }

        $d = $p['data'];
        try {
            $resultat = match ($p['action']) {
                'loan_request' => $this->executerDemande($d, $args),
                'cancel_request' => $this->executerAnnulation($d),
                'approve_request' => $this->executerApprobation($d),
                'reject_request' => $this->executerRefus($d),
                'mark_picked_up' => $this->executerRetrait($d),
                'create_book' => $this->executerCreationLivre($d),
                'add_copies' => $this->executerAjout($d),
                'archive_book' => $this->executerArchivage($d),
                'create_category' => $this->executerCreationCategorie($d),
                'set_cover' => $this->executerCouverture($d),
                'renew_loan' => $this->executerProlongation($d),
                'update_book' => $this->executerModification($d),
                'mark_returned' => $this->executerRetour($d),
                'archive_reader' => $this->executerArchivageLecteur($d),
                'restore_reader' => $this->executerRestaurationLecteur($d),
            };
        } catch (HttpExceptionInterface $e) {
            $this->remettreProposition($p);
            return $this->pasFait($e->getMessage());
        } catch (ValidationException $e) {
            $this->remettreProposition($p);
            return $this->pasFait(collect($e->errors())->flatten()->first());
        } catch (\Throwable $e) {
            $this->remettreProposition($p);
            throw $e;
        }

        AiAction::create(['user_id' => $this->user->id, 'action' => $p['action'], 'data' => $d, 'result' => $resultat]);
        $this->aExecute = true;

        // Carte « ✅ Fait » construite à partir du VRAI résultat (la demande d'emprunt a déjà sa carte)
        if ($p['action'] !== 'loan_request') {
            $this->actions[] = ['type' => 'action_done', 'action' => $p['action'], 'label' => $this->etiquette($p['action'], $d, $resultat)];
        }

        return ['status' => 'done', 'action' => $p['action']] + $resultat;
    }

    // Retire l'action retenue sous verrou (SELECT … FOR UPDATE sur la conversation) et la renvoie,
    // ou null si une autre requête l'a déjà prise (ou si elle a expiré entre-temps)
    private function prendreProposition(): ?array
    {
        return DB::transaction(function () {
            $conversation = AiConversation::lockForUpdate()->find($this->conversation->id);
            $p = $conversation ? $this->memoire->propositionValide($conversation) : null;
            if ($p) {
                $conversation->update(['proposition' => null]);
            }
            $this->conversation->setRawAttributes($conversation?->getAttributes() ?? $this->conversation->getAttributes(), true);

            return $p;
        });
    }

    // Échec (stock changé, demande déjà traitée…) : l'action redevient en attente, comme avant,
    // sauf si une nouvelle proposition l'a remplacée entre-temps
    private function remettreProposition(array $p): void
    {
        DB::transaction(function () use ($p) {
            $conversation = AiConversation::lockForUpdate()->find($this->conversation->id);
            if ($conversation && ! $conversation->proposition) {
                $conversation->update(['proposition' => $p]);
                $this->conversation->setRawAttributes($conversation->getAttributes(), true);
            }
        });
    }

    private function pasFait(string $raison): array
    {
        $this->actions[] = ['type' => 'action_not_done', 'reason' => $raison];

        return ['status' => 'not_done', 'reason' => $raison];
    }

    // Texte court de la carte « ✅ Fait », tiré des données réellement enregistrées
    private function etiquette(string $action, array $d, array $r): string
    {
        return match ($action) {
            'create_book' => ($r['titre'] ?? $d['titre'] ?? '') . ' · ' . ($r['stock'] ?? '') . ' ×',
            'add_copies' => (Book::find($r['book_id'] ?? 0)?->titre ?? '') . ' · ' . ($r['stock'] ?? '') . ' ×',
            'archive_book' => (string) ($r['titre'] ?? ''),
            'create_category' => trim(($r['nom_fr'] ?? '') . ' / ' . ($r['nom_ar'] ?? ''), ' /'),
            'approve_request', 'reject_request', 'cancel_request' => '#' . ($r['request_id'] ?? $d['request_id'] ?? '') . (isset($r['book']) ? ' · ' . $r['book'] : ''),
            'mark_picked_up' => '#' . ($r['loan_id'] ?? ''),
            'set_cover', 'update_book' => (string) ($r['titre'] ?? ''),
            'renew_loan', 'mark_returned' => ($r['book'] ?? '') . (isset($r['due_on']) ? ' · ' . $r['due_on'] : ''),
            'archive_reader', 'restore_reader' => (string) ($r['reader'] ?? ''),
            default => '',
        };
    }

    private function executerDemande(array $d, array $args): array
    {
        $book = $this->trouverLivre((int) $d['book_id']);
        $max = $book?->max_borrow_days ?? 14;
        // Seuls la durée et le jour peuvent être changés au moment du « oui » (et ils sont revérifiés)
        $jours = is_numeric($args['borrow_days'] ?? null) && (int) $args['borrow_days'] > 0 ? min((int) $args['borrow_days'], $max) : (int) $d['borrow_days'];
        $retrait = is_string($args['pickup_date'] ?? null) && trim($args['pickup_date']) !== '' ? trim($args['pickup_date']) : ($d['date_retrait'] ?? null);

        $demande = $this->loans->demander($this->user->id, (int) $d['book_id'], $jours, $retrait);
        $this->actions[] = [
            'type' => 'request_created',
            'request_id' => $demande->id,
            'book_id' => $demande->book_id,
            'titre' => $d['titre'],
            'borrow_days' => $jours,
            'date_retrait' => $demande->date_retrait?->toDateString(),
        ];

        return ['request_id' => $demande->id, 'book' => $d['titre'], 'pickup_date' => $demande->date_retrait?->toDateString(), 'borrow_days' => $jours,
            'note' => 'Sent. The librarian approves it; the user can follow it in "Mes emprunts".'];
    }

    private function executerAnnulation(array $d): array
    {
        // Même verrou que la page « Mes emprunts » (LoanService::annulerDemande)
        $demande = $this->loans->annulerDemande($this->user->loanRequests()->findOrFail($d['request_id']), $this->user);

        return ['request_id' => $demande->id];
    }

    private function executerApprobation(array $d): array
    {
        $demande = $this->loans->approuver(LoanRequest::findOrFail($d['request_id']), $this->user)->load(['book', 'loan']);

        return ['request_id' => $demande->id, 'loan_id' => $demande->loan_id, 'book' => $demande->book?->titre,
            'pickup_date' => $demande->loan?->date_pret?->toDateString(), 'due_on' => $demande->loan?->date_retour_prevue?->toDateString(),
            'copies_left' => (int) ($demande->book?->fresh()?->stock ?? 0)];
    }

    private function executerRefus(array $d): array
    {
        $demande = $this->loans->refuser(LoanRequest::findOrFail($d['request_id']), $this->user, $d['motif'] ?? null);

        return ['request_id' => $demande->id];
    }

    private function executerRetrait(array $d): array
    {
        $loan = $this->loans->marquerRetire(Loan::findOrFail($d['loan_id']));

        return ['loan_id' => $loan->id, 'due_on' => $loan->date_retour_prevue?->toDateString()];
    }

    private function executerProlongation(array $d): array
    {
        $loan = $this->loans->prolonger($this->user->loans()->findOrFail($d['loan_id']), $this->user)->load('book:id,titre');

        return ['loan_id' => $loan->id, 'book' => $loan->book?->titre, 'due_on' => $loan->date_retour_prevue->toDateString(), 'renewals' => $loan->prolongations];
    }

    private function executerModification(array $d): array
    {
        $catalogue = app(CatalogueService::class);
        // Revalidé au moment du « oui » (une catégorie a pu disparaître entre-temps)
        $book = $catalogue->modifierSansConflit((int) $d['book_id'], $catalogue->validerModification($d['changes']), $d['stock_initial'] ?? null)->load('categorie');
        $this->afficherLivres([$book]);

        return ['book_id' => $book->id, 'titre' => $book->titre, 'changed' => array_keys($d['changes'])];
    }

    private function executerRetour(array $d): array
    {
        $loan = $this->loans->rendre(Loan::findOrFail($d['loan_id']))->load('book:id,titre,stock');

        return ['loan_id' => $loan->id, 'book' => $loan->book?->titre, 'returned_on' => $loan->date_retour_reelle?->toDateString(),
            'copies_now' => (int) ($loan->book?->stock ?? 0)];
    }

    private function executerArchivageLecteur(array $d): array
    {
        $u = app(LecteurService::class)->archiver(User::findOrFail($d['reader_id']), $this->user);

        return ['reader_id' => $u->id, 'reader' => $this->nomLecteur($u), 'account' => $u->statut];
    }

    private function executerRestaurationLecteur(array $d): array
    {
        $u = app(LecteurService::class)->restaurer(User::findOrFail($d['reader_id']));

        return ['reader_id' => $u->id, 'reader' => $this->nomLecteur($u), 'account' => $u->statut];
    }

    private function executerCreationLivre(array $d): array
    {
        $catalogue = app(CatalogueService::class);
        $book = $catalogue->creerLivre($catalogue->validerLivre($d), origine: 'assistant')->load('categorie');
        $this->afficherLivres([$book]);

        return ['book_id' => $book->id, 'titre' => $book->titre, 'stock' => (int) $book->stock];
    }

    private function executerAjout(array $d): array
    {
        $book = app(CatalogueService::class)->ajouterExemplaires(Book::findOrFail($d['book_id']), (int) $d['copies']);
        $this->afficherLivres([$book->load('categorie')]);

        return ['book_id' => $book->id, 'stock' => (int) $book->stock];
    }

    private function executerArchivage(array $d): array
    {
        $book = app(CatalogueService::class)->archiverLivre(Book::findOrFail($d['book_id']));

        return ['book_id' => $book->id, 'titre' => $book->titre];
    }

    private function executerCreationCategorie(array $d): array
    {
        $catalogue = app(CatalogueService::class);
        $categorie = $catalogue->creerCategorie($catalogue->validerCategorie($d));

        return ['categorie_id' => $categorie->id, 'nom_fr' => $categorie->nom_fr, 'nom_ar' => $categorie->nom_ar];
    }
}
