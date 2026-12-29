<?php

namespace App\Services\Ai\Outils;

use App\Models\Book;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\User;

// Outils de l'admin pour les demandes d'emprunt, les retraits, les retours et les chiffres.
// Partie de AgentTools (mêmes propriétés et utilitaires : $this->user, $this->admin, $this->loans…).
trait OutilsDemandesEtPrets
{
    private function pendingRequests(): array
    {
        $demandes = LoanRequest::enAttente()->with(['book', 'user'])->orderBy('created_at')->limit(20)->get();

        return [
            'count' => LoanRequest::enAttente()->count(),
            'requests' => $demandes->map(fn(LoanRequest $d) => $this->examinerDemande($d))->all(),
        ];
    }

    private function checkRequest(int $id): array
    {
        $demande = LoanRequest::with(['book', 'user'])->find($id);

        return $demande ? $this->examinerDemande($demande) : ['error' => 'Request not found'];
    }

    // Vérifie stock + règles pour le lecteur concerné, exactement comme le fera l'approbation
    private function examinerDemande(LoanRequest $d): array
    {
        $raison = $d->statut === LoanRequest::EN_ATTENTE ? $this->raisonDemande($d) : null;

        return [
            'request_id' => $d->id,
            'status' => $d->statut,
            'reader' => $this->nomLecteur($d->user),
            'book' => $d->book?->titre,
            'copies_available' => (int) ($d->book?->stock ?? 0),
            'borrow_days' => $d->borrow_days,
            'pickup_date' => $d->date_retrait?->toDateString(),
            'asked_on' => $d->created_at?->toDateString(),
            'can_approve_now' => $d->statut === LoanRequest::EN_ATTENTE && $raison === null,
            'blocking_reason' => $raison,
        ];
    }

    private function raisonDemande(LoanRequest $d): ?string
    {
        return $d->user && $d->book ? $this->loans->raisonDuRefus($d->user, $d->book, $d->borrow_days) : 'Reader or book deleted';
    }

    private function prepareApprove(int $id): array
    {
        $d = LoanRequest::with(['book', 'user'])->find($id);
        if (! $d) {
            return ['status' => 'not_possible', 'reason' => 'Request not found'];
        }
        if ($d->statut !== LoanRequest::EN_ATTENTE) {
            return ['status' => 'not_possible', 'reason' => "This request is already {$d->statut}"];
        }
        if ($raison = $this->raisonDemande($d)) {
            return ['status' => 'not_possible', 'reason' => $raison, 'check' => $this->examinerDemande($d)];
        }

        $lecteur = $this->nomLecteur($d->user);

        return $this->proposer('approve_request', ['request_id' => $d->id],
            "approve request #{$d->id}: {$lecteur} → {$d->book->titre}, pickup " . ($d->date_retrait?->toDateString() ?? 'today') . ", {$d->borrow_days} days",
            ['check' => $this->examinerDemande($d)]);
    }

    private function prepareReject(int $id, mixed $motif): array
    {
        $d = LoanRequest::with(['book', 'user'])->find($id);
        if (! $d) {
            return ['status' => 'not_possible', 'reason' => 'Request not found'];
        }
        if ($d->statut !== LoanRequest::EN_ATTENTE) {
            return ['status' => 'not_possible', 'reason' => "This request is already {$d->statut}"];
        }
        $motif = is_string($motif) && trim($motif) !== '' ? mb_substr(trim($motif), 0, 255) : null;

        return $this->proposer('reject_request', ['request_id' => $d->id, 'motif' => $motif],
            "reject request #{$d->id}: " . $this->nomLecteur($d->user) . " → {$d->book?->titre}" . ($motif ? " (reason: {$motif})" : ' (no reason)'),
            ['reason_shown_to_reader' => $motif]);
    }

    private function listPickups(): array
    {
        $prets = Loan::aRetirer()->with(['book:id,titre', 'user:id,nom,prenom'])->orderBy('date_pret')->limit(30)->get();

        return ['count' => Loan::aRetirer()->count(), 'loans' => $prets->map(fn(Loan $l) => [
            'loan_id' => $l->id,
            'reader' => $this->nomLecteur($l->user),
            'book' => $l->book?->titre,
            'pickup_date' => $l->date_pret?->toDateString(),
            'pickup_overdue' => $l->date_pret?->lt(today()),
            'cancelled_after' => $l->date_pret?->copy()->addDays((int) config('library.pickup_grace_days', 2))->toDateString(),
        ])->all()];
    }

    private function preparePickedUp(int $id): array
    {
        $loan = Loan::with(['book:id,titre', 'user:id,nom,prenom'])->find($id);
        if (! $loan) {
            return ['status' => 'not_possible', 'reason' => 'Loan not found'];
        }
        if ($loan->retire_at || $loan->date_retour_reelle) {
            return ['status' => 'not_possible', 'reason' => 'This book was already picked up or returned'];
        }

        return $this->proposer('mark_picked_up', ['loan_id' => $loan->id],
            'mark loan #' . $loan->id . ' as picked up: ' . $this->nomLecteur($loan->user) . " took {$loan->book?->titre}",
            ['due_on' => $loan->date_retour_prevue?->toDateString()]);
    }

    private function stats(): array
    {
        return [
            'books' => Book::where('statut', '!=', 'archive')->count(),
            'archived_books' => Book::where('statut', 'archive')->count(),
            'copies_in_stock' => (int) Book::where('statut', '!=', 'archive')->sum('stock'),
            'out_of_stock_books' => Book::where('statut', '!=', 'archive')->where('stock', '<=', 0)->limit(10)->pluck('titre')->all(),
            'active_loans' => Loan::enCours()->count(),
            'late_loans' => Loan::enRetard()->count(),
            'pending_requests' => LoanRequest::enAttente()->count(),
            'books_to_pick_up' => Loan::aRetirer()->count(),
            'readers' => User::count(),
            'most_borrowed' => Book::orderByDesc('nb_emprunts')->limit(5)->get(['titre', 'nb_emprunts'])->toArray(),
        ];
    }

    private function listLoans(bool $retardsSeulement, ?int $bookId): array
    {
        $query = Loan::with(['book:id,titre', 'user:id,nom,prenom'])
            ->when($retardsSeulement, fn($q) => $q->enRetard(), fn($q) => $q->enCours())
            ->when($bookId, fn($q) => $q->where('book_id', $bookId))
            ->orderBy('date_retour_prevue')
            ->limit(20);

        return ['loans' => $query->get()->map(fn(Loan $l) => [
            'loan_id' => $l->id,
            'reader_id' => $l->user_id,
            'reader' => $l->user ? trim($l->user->prenom . ' ' . $l->user->nom) : null,
            'book' => $l->book?->titre,
            'due_on' => $l->date_retour_prevue?->toDateString(),
            'picked_up' => (bool) $l->retire_at,
            'days_late' => max(0, (int) $l->date_retour_prevue->diffInDays(today(), false)),
        ])->all()];
    }

    private function prepareReturned(int $id): array
    {
        $loan = Loan::with(['book:id,titre', 'user:id,nom,prenom'])->find($id);
        if (! $loan) {
            return ['status' => 'not_possible', 'reason' => 'Loan not found'];
        }
        if ($loan->date_retour_reelle) {
            return ['status' => 'not_possible', 'reason' => 'This book was already returned on ' . $loan->date_retour_reelle->toDateString()];
        }

        return $this->proposer('mark_returned', ['loan_id' => $loan->id],
            'record the return of loan #' . $loan->id . ': ' . $this->nomLecteur($loan->user) . " brought back {$loan->book?->titre}",
            ['reader' => $this->nomLecteur($loan->user), 'book' => $loan->book?->titre, 'due_on' => $loan->date_retour_prevue?->toDateString(),
                'days_late' => max(0, (int) $loan->date_retour_prevue->diffInDays(today(), false))]);
    }
}
