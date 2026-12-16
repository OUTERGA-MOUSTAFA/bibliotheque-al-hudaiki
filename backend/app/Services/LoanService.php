<?php

namespace App\Services;

use App\Models\Book;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// Règles d'emprunt, partagées par le bouton « Emprunter », les demandes de l'assistant IA
// et l'approbation de ces demandes par l'admin : une seule source de vérité.
class LoanService
{
    // Nombre maximum de livres empruntés en même temps par un lecteur
    public const MAX_PRETS_SIMULTANES = 3;

    // Vérifie qu'un lecteur peut emprunter ce livre pour cette durée. Sinon : erreur HTTP lisible.
    // $avecDemandes : compte aussi les demandes en attente (création d'une demande via l'assistant).
    public function verifier(User $user, Book $book, int $jours, bool $avecDemandes = false): void
    {
        if ($user->statut !== 'actif') {
            abort(403, __("Votre compte est archivé."));
        }

        if ($book->statut === 'archive' || $book->trashed()) {
            abort(422, __("Ce livre n'est plus disponible."));
        }

        // 🛡️ Restriction d'âge
        if ($book->age_restriction && $user->age < $book->age_restriction) {
            abort(403, __("Vous n'avez pas l'âge requis pour emprunter ce livre."));
        }

        if ($book->stock < 1) {
            abort(422, __("Livre indisponible."));
        }

        $enCours = $user->loans()->enCours();

        if ((clone $enCours)->where('book_id', $book->id)->exists()) {
            abort(422, __("Vous avez déjà emprunté ce livre."));
        }

        if ((clone $enCours)->whereDate('date_retour_prevue', '<', today())->exists()) {
            abort(422, __("Vous avez un livre en retard. Merci de le rendre avant un nouvel emprunt."));
        }

        $total = $enCours->count();
        if ($avecDemandes) {
            if ($user->loanRequests()->enAttente()->where('book_id', $book->id)->exists()) {
                abort(422, __('Vous avez déjà une demande en attente pour ce livre.'));
            }
            $total += $user->loanRequests()->enAttente()->count();
        }

        if ($total >= self::MAX_PRETS_SIMULTANES) {
            abort(422, __('Vous avez atteint le maximum de :max emprunts en cours.', ['max' => self::MAX_PRETS_SIMULTANES]));
        }

        // 📅 Durée choisie par le lecteur, plafonnée par la limite fixée par l'admin
        $maxJours = $book->max_borrow_days ?? 14;
        if ($jours > $maxJours) {
            abort(422, __('La durée maximale pour ce livre est de :max jours.', ['max' => $maxJours]));
        }
    }

    // Même vérification, mais renvoie la raison du refus au lieu de lever une erreur (null = possible).
    // Utilisé par l'assistant IA pour expliquer la situation sans rien créer.
    public function raisonDuRefus(User $user, Book $book, int $jours, bool $avecDemandes = false): ?string
    {
        try {
            $this->verifier($user, $book, $jours, $avecDemandes);
            return null;
        } catch (HttpExceptionInterface $e) {
            return $e->getMessage();
        }
    }

    // Crée le prêt et retire l'exemplaire du stock. Le lecteur et le livre sont verrouillés :
    // deux demandes simultanées ne peuvent ni dépasser la limite, ni emprunter le dernier exemplaire deux fois.
    public function emprunter(int $userId, int $bookId, int $jours): Loan
    {
        return DB::transaction(function () use ($userId, $bookId, $jours) {
            $user = User::lockForUpdate()->findOrFail($userId);
            $book = Book::lockForUpdate()->findOrFail($bookId);

            $this->verifier($user, $book, $jours);

            $loan = Loan::create([
                'book_id' => $book->id,
                'user_id' => $user->id,
                'date_pret' => today(),
                'date_retour_prevue' => today()->addDays($jours),
            ]);

            $book->decrement('stock');
            $book->increment('nb_emprunts');
            if ($book->stock <= 0) {
                $book->update(['statut' => 'emprunte']);
            }

            return $loan;
        });
    }

    // Demande faite via l'assistant : rien ne bouge dans le stock tant que l'admin n'a pas approuvé
    public function demander(int $userId, int $bookId, int $jours): LoanRequest
    {
        return DB::transaction(function () use ($userId, $bookId, $jours) {
            $user = User::lockForUpdate()->findOrFail($userId);
            $book = Book::findOrFail($bookId);

            $this->verifier($user, $book, $jours, avecDemandes: true);

            return LoanRequest::create([
                'user_id' => $user->id,
                'book_id' => $book->id,
                'borrow_days' => $jours,
                'statut' => LoanRequest::EN_ATTENTE,
            ]);
        });
    }

    // L'admin approuve : le stock et les règles sont revérifiés à cet instant, puis le prêt est créé
    public function approuver(LoanRequest $demande, User $admin): LoanRequest
    {
        return DB::transaction(function () use ($demande, $admin) {
            $demande = LoanRequest::lockForUpdate()->findOrFail($demande->id);
            if ($demande->statut !== LoanRequest::EN_ATTENTE) {
                abort(422, __('Cette demande a déjà été traitée.'));
            }

            $loan = $this->emprunter($demande->user_id, $demande->book_id, $demande->borrow_days);

            $demande->update([
                'statut' => LoanRequest::APPROUVEE,
                'decided_by' => $admin->id,
                'decided_at' => now(),
                'loan_id' => $loan->id,
            ]);

            return $demande;
        });
    }

    public function refuser(LoanRequest $demande, User $admin, ?string $motif): LoanRequest
    {
        return DB::transaction(function () use ($demande, $admin, $motif) {
            $demande = LoanRequest::lockForUpdate()->findOrFail($demande->id);
            if ($demande->statut !== LoanRequest::EN_ATTENTE) {
                abort(422, __('Cette demande a déjà été traitée.'));
            }

            $demande->update([
                'statut' => LoanRequest::REFUSEE,
                'motif_refus' => $motif,
                'decided_by' => $admin->id,
                'decided_at' => now(),
            ]);

            return $demande;
        });
    }
}
