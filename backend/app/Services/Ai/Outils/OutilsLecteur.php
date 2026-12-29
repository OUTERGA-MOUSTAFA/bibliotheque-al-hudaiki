<?php

namespace App\Services\Ai\Outils;

use App\Models\Book;
use App\Models\Loan;
use App\Models\LoanRequest;

// Outils du lecteur : ses demandes, ses prêts, la prolongation.
// Partie de AgentTools (mêmes propriétés et utilitaires : $this->user, $this->admin, $this->loans…).
trait OutilsLecteur
{
    private function proposeRequest(int $id, mixed $jours, mixed $retrait): array
    {
        $book = $this->trouverLivre($id);
        if (! $book) {
            return ['status' => 'not_possible', 'reason' => 'Book not found'];
        }

        $max = $book->max_borrow_days ?? 14;
        $jours = is_numeric($jours) && (int) $jours > 0 ? min((int) $jours, $max) : min(14, $max);

        $this->afficherLivres([$book]);

        $raison = $this->loans->raisonDuRefus($this->user, $book, $jours, avecDemandes: true);
        if ($raison) {
            return ['status' => 'not_possible', 'reason' => $raison, 'copies_available' => max(0, (int) $book->stock)];
        }

        if (! is_string($retrait) || trim($retrait) === '') {
            return ['status' => 'need_pickup_date', 'book' => $book->titre, 'borrow_days' => $jours,
                'note' => 'Ask the user which day they will come to the library to take it (see CALENDAR). Nothing is prepared yet.'];
        }
        if ($raison = $this->loans->raisonDateRetrait(trim($retrait))) {
            return ['status' => 'invalid_pickup_date', 'reason' => $raison, 'note' => 'Ask for another day from the CALENDAR.'];
        }

        $retour = \Illuminate\Support\Carbon::parse($retrait)->addDays($jours)->toDateString();

        return $this->proposer('loan_request',
            ['book_id' => $book->id, 'titre' => $book->titre, 'borrow_days' => $jours, 'date_retrait' => trim($retrait)],
            "borrow request for book #{$book->id} {$book->titre}: pickup on {$retrait}, {$jours} days (return by {$retour})",
            ['book' => $book->titre, 'pickup_date' => trim($retrait), 'borrow_days' => $jours, 'return_by' => $retour, 'max_days' => $max]);
    }

    private function prepareCancelRequest(int $id): array
    {
        $demande = $this->user->loanRequests()->with('book:id,titre')->find($id);
        if (! $demande) {
            return ['status' => 'not_possible', 'reason' => 'Request not found among this user\'s requests'];
        }
        if ($demande->statut !== LoanRequest::EN_ATTENTE) {
            return ['status' => 'not_possible', 'reason' => 'Only a waiting request can be cancelled', 'request_status' => $demande->statut];
        }

        return $this->proposer('cancel_request', ['request_id' => $demande->id],
            "cancel the request #{$demande->id} for {$demande->book?->titre}", ['book' => $demande->book?->titre]);
    }

    private function myLoans(): array
    {
        $loans = $this->user->loans()->with('book:id,titre')->latest()->limit(10)->get();

        return ['loans' => $loans->map(fn(Loan $l) => [
            'loan_id' => $l->id,
            'book_id' => $l->book_id,
            'book' => $l->book?->titre,
            'borrowed_on' => $l->date_pret?->toDateString(),
            'due_on' => $l->date_retour_prevue?->toDateString(),
            'returned_on' => $l->date_retour_reelle?->toDateString(),
            'to_pick_up' => ! $l->retire_at && ! $l->date_retour_reelle,
            'late' => ! $l->date_retour_reelle && $l->date_retour_prevue?->lt(today()),
            'renew_blocked_reason' => $l->date_retour_reelle ? null : $this->loans->raisonProlongation($l, $this->user),
        ])->all(), 'note' => 'To return a book, the reader brings it to the library desk: the librarian records it.'];
    }

    private function prepareRenew(int $id): array
    {
        $loan = $this->user->loans()->with('book:id,titre')->find($id);
        if (! $loan) {
            return ['status' => 'not_possible', 'reason' => 'This loan is not among the user\'s loans', 'current_loans' => $this->pretsEnCours()];
        }
        if ($raison = $this->loans->raisonProlongation($loan, $this->user)) {
            return ['status' => 'not_possible', 'reason' => $raison, 'due_on' => $loan->date_retour_prevue?->toDateString()];
        }
        $nouvelle = $this->loans->nouvelleDateProlongee($loan)->toDateString();

        return $this->proposer('renew_loan', ['loan_id' => $loan->id],
            "renew loan #{$loan->id} {$loan->book?->titre}: return date {$loan->date_retour_prevue->toDateString()} → {$nouvelle}",
            ['book' => $loan->book?->titre, 'due_on_now' => $loan->date_retour_prevue->toDateString(), 'due_on_after' => $nouvelle]);
    }

    // Prêts pas encore rendus de l'utilisateur (pour dire « vous n'avez pas emprunté ce livre » avec la vraie liste)
    public function pretsEnCours(): array
    {
        return $this->user->loans()->whereNull('date_retour_reelle')->with('book:id,titre')->get()
            ->map(fn(Loan $l) => ['loan_id' => $l->id, 'book' => $l->book?->titre, 'due_on' => $l->date_retour_prevue?->toDateString()])
            ->all();
    }

    private function myRequests(): array
    {
        $demandes = $this->user->loanRequests()->with('book:id,titre')->latest()->limit(10)->get();

        return ['requests' => $demandes->map(fn(LoanRequest $d) => [
            'request_id' => $d->id,
            'book' => $d->book?->titre,
            'status' => $d->statut,
            'pickup_date' => $d->date_retrait?->toDateString(),
            'borrow_days' => $d->borrow_days,
            'asked_on' => $d->created_at?->toDateString(),
            'reject_reason' => $d->motif_refus,
        ])->all()];
    }
}
