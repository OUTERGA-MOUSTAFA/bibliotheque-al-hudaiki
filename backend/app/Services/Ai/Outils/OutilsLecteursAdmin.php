<?php

namespace App\Services\Ai\Outils;

use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\User;
use App\Services\LecteurService;

// Outils de l'admin pour les comptes des lecteurs : trouver, fiche, archiver, réactiver.
// Partie de AgentTools (mêmes propriétés et utilitaires : $this->user, $this->admin, $this->loans…).
trait OutilsLecteursAdmin
{
    private function findReader(string $nom): array
    {
        $nom = mb_substr(trim($nom), 0, 60);
        if (mb_strlen($nom) < 2) {
            return ['error' => 'Name too short'];
        }

        $motif = \App\Support\Like::contient($nom);
        $lecteurs = User::where(fn($q) => $q->whereLike('nom', $motif)->orWhereLike('prenom', $motif))
            ->withCount([
                'loans as active_loans' => fn($q) => $q->whereNull('date_retour_reelle'),
                'loans as late_loans' => fn($q) => $q->whereNull('date_retour_reelle')->whereDate('date_retour_prevue', '<', today()),
            ])
            ->limit(10)
            ->get();

        return ['readers' => $lecteurs->map(fn(User $u) => [
            'reader_id' => $u->id,
            'name' => trim($u->prenom . ' ' . $u->nom),
            'status' => $u->statut,
            'active_loans' => $u->active_loans,
            'late_loans' => $u->late_loans,
        ])->all()];
    }

    private function readerDetails(int $id): array
    {
        $u = User::find($id);
        if (! $u) {
            return ['status' => 'not_found', 'reason' => 'Reader not found'];
        }
        $prets = $u->loans()->whereNull('date_retour_reelle')->with('book:id,titre')->orderBy('date_retour_prevue')->get();

        return [
            'reader_id' => $u->id,
            'name' => trim($u->prenom . ' ' . $u->nom),
            'account' => $u->statut,
            'is_admin' => $u->hasRole('admin'),
            'member_since' => $u->created_at?->toDateString(),
            'current_loans' => $prets->map(fn(Loan $l) => [
                'loan_id' => $l->id,
                'book' => $l->book?->titre,
                'due_on' => $l->date_retour_prevue?->toDateString(),
                'picked_up' => (bool) $l->retire_at,
                'days_late' => max(0, (int) $l->date_retour_prevue->diffInDays(today(), false)),
            ])->all(),
            'waiting_requests' => $u->loanRequests()->enAttente()->with('book:id,titre')->get()
                ->map(fn(LoanRequest $d) => ['request_id' => $d->id, 'book' => $d->book?->titre, 'pickup_date' => $d->date_retrait?->toDateString()])->all(),
            'past_loans' => $u->loans()->whereNotNull('date_retour_reelle')->count(),
        ];
    }

    private function prepareArchiveReader(int $id): array
    {
        $u = User::find($id);
        if (! $u) {
            return ['status' => 'not_possible', 'reason' => 'Reader not found'];
        }
        if ($raison = app(LecteurService::class)->raisonArchivage($u, $this->user)) {
            return ['status' => 'not_possible', 'reason' => $raison];
        }
        $prets = $u->loans()->whereNull('date_retour_reelle')->count();

        return $this->proposer('archive_reader', ['reader_id' => $u->id],
            "archive the account of {$this->nomLecteur($u)} (#{$u->id}): they can no longer log in, restorable",
            ['reader' => $this->nomLecteur($u), 'unreturned_loans_kept' => $prets]);
    }

    private function prepareRestoreReader(int $id): array
    {
        $u = User::find($id);
        if (! $u) {
            return ['status' => 'not_possible', 'reason' => 'Reader not found'];
        }
        if ($u->statut !== 'archive') {
            return ['status' => 'not_possible', 'reason' => 'This account is already active'];
        }

        return $this->proposer('restore_reader', ['reader_id' => $u->id],
            "re-activate the account of {$this->nomLecteur($u)} (#{$u->id})", ['reader' => $this->nomLecteur($u)]);
    }
}
