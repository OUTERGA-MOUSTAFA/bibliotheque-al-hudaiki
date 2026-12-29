<?php

namespace App\Services;

use App\Models\Book;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
    // $retrait : jour de retrait prévu (prêt issu d'une demande). Le prêt commence ce jour-là, la date de
    // retour est calculée à partir de lui (le lecteur ne perd pas les jours où il n'a pas encore le livre),
    // et il reste « à retirer » tant que l'admin n'a pas constaté le retrait.
    public function emprunter(int $userId, int $bookId, int $jours, ?Carbon $retrait = null): Loan
    {
        return DB::transaction(function () use ($userId, $bookId, $jours, $retrait) {
            $user = User::lockForUpdate()->findOrFail($userId);
            $book = Book::lockForUpdate()->findOrFail($bookId);

            $this->verifier($user, $book, $jours);

            $debut = $retrait ? Carbon::parse(max($retrait->toDateString(), self::aujourdhui()->toDateString())) : today();
            $loan = Loan::create([
                'book_id' => $book->id,
                'user_id' => $user->id,
                'date_pret' => $debut,
                'date_retour_prevue' => $debut->copy()->addDays($jours),
            ] + ($retrait ? ['retire_at' => null] : []));

            $book->decrement('stock');
            $book->increment('nb_emprunts');
            if ($book->stock <= 0) {
                $book->update(['statut' => 'emprunte']);
            }

            return $loan;
        });
    }

    // Demande faite via l'assistant : rien ne bouge dans le stock tant que l'admin n'a pas approuvé.
    // $retrait : jour où le lecteur viendra chercher le livre (aujourd'hui par défaut).
    public function demander(int $userId, int $bookId, int $jours, ?string $retrait = null): LoanRequest
    {
        $date = $this->verifierDateRetrait($retrait ?? self::aujourdhui()->toDateString());

        return DB::transaction(function () use ($userId, $bookId, $jours, $date) {
            $user = User::lockForUpdate()->findOrFail($userId);
            $book = Book::findOrFail($bookId);

            $this->verifier($user, $book, $jours, avecDemandes: true);

            return LoanRequest::create([
                'user_id' => $user->id,
                'book_id' => $book->id,
                'borrow_days' => $jours,
                'date_retrait' => $date->toDateString(),
                'statut' => LoanRequest::EN_ATTENTE,
            ]);
        });
    }

    // « Aujourd'hui » à la bibliothèque (Tafraout), pas en UTC : à 23 h 30 au Maroc, c'est déjà demain en UTC+1
    public static function aujourdhui(): CarbonImmutable
    {
        return CarbonImmutable::now(config('library.timezone', 'Africa/Casablanca'))->startOfDay();
    }

    // Jour de retrait valide : format AAAA-MM-JJ, entre aujourd'hui et aujourd'hui + N jours, bibliothèque ouverte.
    // Le modèle d'IA traduit « jeudi » ou « ghda » en date ; c'est ICI que la date est réellement contrôlée.
    public function verifierDateRetrait(string $date): CarbonImmutable
    {
        $fuseau = config('library.timezone', 'Africa/Casablanca');
        try {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw new \InvalidArgumentException();
            }
            $jour = CarbonImmutable::createFromFormat('!Y-m-d', $date, $fuseau);
        } catch (\Throwable) {
            abort(422, __('Date de retrait invalide.'));
        }

        $max = (int) config('library.pickup_max_days', 7);
        if ($jour->lt(self::aujourdhui())) {
            abort(422, __('La date de retrait est déjà passée.'));
        }
        if ($jour->gt(self::aujourdhui()->addDays($max))) {
            abort(422, __('Le retrait doit avoir lieu dans les :max prochains jours.', ['max' => $max]));
        }
        if (in_array(strtolower($jour->englishDayOfWeek), config('library.closed_days', []), true)) {
            abort(422, __('La bibliothèque est fermée ce jour-là.'));
        }

        return $jour;
    }

    // Même vérification, sans erreur : la raison du refus, ou null si la date convient
    public function raisonDateRetrait(string $date): ?string
    {
        try {
            $this->verifierDateRetrait($date);
            return null;
        } catch (HttpExceptionInterface $e) {
            return $e->getMessage();
        }
    }

    // Retour d'un livre (page des prêts ET assistant de l'admin) : l'exemplaire revient au stock
    public function rendre(Loan $loan): Loan
    {
        return DB::transaction(function () use ($loan) {
            $loan = Loan::lockForUpdate()->findOrFail($loan->id);
            if ($loan->date_retour_reelle) {
                abort(422, __('Ce livre a déjà été rendu.'));
            }
            $loan->update(['date_retour_reelle' => today()]);

            $book = Book::withTrashed()->lockForUpdate()->find($loan->book_id);
            if ($book) {
                $book->increment('stock');
                // Un livre archivé reste archivé même après le retour
                if ($book->statut === 'emprunte') {
                    $book->update(['statut' => 'disponible']);
                }
            }

            return $loan;
        });
    }

    // Pourquoi ce prêt ne peut pas être prolongé (null = possible). Même règle pour l'assistant et le serveur.
    public function raisonProlongation(Loan $loan, User $user): ?string
    {
        $max = (int) config('library.max_renewals', 1);

        return match (true) {
            $loan->user_id !== $user->id => __('Ce prêt n\'est pas le vôtre.'),
            (bool) $loan->date_retour_reelle => __('Ce livre a déjà été rendu.'),
            ! $loan->retire_at => __('Le livre n\'a pas encore été retiré : il ne peut pas être prolongé.'),
            $loan->date_retour_prevue->lt(today()) => __('Ce prêt est en retard : merci de rendre le livre.'),
            $loan->prolongations >= $max => __('Ce prêt a déjà été prolongé :max fois.', ['max' => $max]),
            // Un autre lecteur attend ce livre et il n'en reste aucun exemplaire
            (int) Book::withTrashed()->whereKey($loan->book_id)->value('stock') < 1
                && LoanRequest::enAttente()->where('book_id', $loan->book_id)->where('user_id', '!=', $user->id)->exists()
                => __('Un autre lecteur attend ce livre : il ne peut pas être prolongé.'),
            default => null,
        };
    }

    public function nouvelleDateProlongee(Loan $loan): Carbon
    {
        return $loan->date_retour_prevue->copy()->addDays((int) config('library.renew_days', 7));
    }

    public function prolonger(Loan $loan, User $user): Loan
    {
        return DB::transaction(function () use ($loan, $user) {
            $loan = Loan::lockForUpdate()->findOrFail($loan->id);
            if ($raison = $this->raisonProlongation($loan, $user)) {
                abort(422, $raison);
            }
            $loan->update([
                'date_retour_prevue' => $this->nouvelleDateProlongee($loan),
                'prolongations' => $loan->prolongations + 1,
            ]);

            return $loan;
        });
    }

    // L'admin constate que le lecteur est venu chercher le livre. Venu plus tôt que prévu :
    // le prêt commence aujourd'hui (même durée), le lecteur ne perd aucun jour.
    public function marquerRetire(Loan $loan): Loan
    {
        return DB::transaction(function () use ($loan) {
            $loan = Loan::lockForUpdate()->findOrFail($loan->id);
            if ($loan->date_retour_reelle) {
                abort(422, __('Ce livre a déjà été rendu.'));
            }
            if ($loan->retire_at) {
                abort(422, __('Ce livre a déjà été retiré.'));
            }

            $donnees = ['retire_at' => now()];
            if ($loan->date_pret->gt(today())) {
                $duree = (int) $loan->date_pret->diffInDays($loan->date_retour_prevue);
                $donnees += ['date_pret' => today(), 'date_retour_prevue' => today()->addDays($duree)];
            }
            $loan->update($donnees);

            return $loan;
        });
    }

    // Livres jamais retirés : au-delà de la date de retrait + le délai de grâce,
    //  - une demande toujours en attente expire ;
    //  - un prêt « à retirer » est annulé et l'exemplaire revient au stock.
    // Lancé chaque nuit (planificateur) ET au plus une fois par heure quand l'admin ou l'assistant regarde
    // les prêts : sur un hébergement sans planificateur, l'annulation se fait quand même.
    public function expirerRetraitsManques(): array
    {
        $limite = self::aujourdhui()->subDays((int) config('library.pickup_grace_days', 2))->toDateString();

        $demandes = LoanRequest::enAttente()->whereNotNull('date_retrait')->whereDate('date_retrait', '<', $limite)
            ->update(['statut' => LoanRequest::EXPIREE, 'motif_refus' => __('Non traitée avant la date de retrait.'), 'decided_at' => now()]);

        $prets = 0;
        Loan::aRetirer()->whereDate('date_pret', '<', $limite)->orderBy('id')->each(function (Loan $loan) use (&$prets) {
            DB::transaction(function () use ($loan, &$prets) {
                $loan = Loan::lockForUpdate()->find($loan->id);
                if (! $loan || $loan->retire_at || $loan->date_retour_reelle) {
                    return;
                }
                LoanRequest::where('loan_id', $loan->id)->update(['statut' => LoanRequest::EXPIREE, 'motif_refus' => __('Livre non retiré à temps.')]);

                $book = Book::withTrashed()->lockForUpdate()->find($loan->book_id);
                if ($book) {
                    $book->increment('stock');
                    $book->decrement('nb_emprunts');
                    if ($book->statut === 'emprunte') {
                        $book->update(['statut' => 'disponible']);
                    }
                }
                $loan->delete();
                $prets++;
            });
        });

        if ($demandes || $prets) {
            Log::info('Retraits manqués expirés', ['demandes' => $demandes, 'prets' => $prets]);
        }

        return ['requests' => $demandes, 'loans' => $prets];
    }

    // Au plus une fois par heure (voir expirerRetraitsManques)
    public function expirerSiBesoin(): void
    {
        if (Cache::add('loans:expiration-retraits', true, 3600)) {
            $this->expirerRetraitsManques();
        }
    }

    // L'admin approuve : le stock et les règles sont revérifiés à cet instant, puis le prêt est créé
    public function approuver(LoanRequest $demande, User $admin): LoanRequest
    {
        return DB::transaction(function () use ($demande, $admin) {
            $demande = LoanRequest::lockForUpdate()->findOrFail($demande->id);
            if ($demande->statut !== LoanRequest::EN_ATTENTE) {
                abort(422, __('Cette demande a déjà été traitée.'));
            }

            // Le prêt commence le jour de retrait choisi (ou aujourd'hui pour les anciennes demandes sans date)
            // et reste « à retirer » jusqu'à ce que l'admin constate le retrait
            $loan = $this->emprunter($demande->user_id, $demande->book_id, $demande->borrow_days,
                Carbon::parse(($demande->date_retrait ?? self::aujourdhui())->toDateString()));

            $demande->update([
                'statut' => LoanRequest::APPROUVEE,
                'decided_by' => $admin->id,
                'decided_at' => now(),
                'loan_id' => $loan->id,
            ]);

            return $demande;
        });
    }

    // Le lecteur annule sa demande. Verrou sur la demande : si l'admin l'approuve au même instant, une seule
    // des deux décisions passe. Avant, l'annulation pouvait écraser une approbation déjà enregistrée
    // (demande « annulée » alors que le prêt existait et que le stock avait baissé).
    public function annulerDemande(LoanRequest $demande, User $lecteur): LoanRequest
    {
        return DB::transaction(function () use ($demande, $lecteur) {
            $demande = LoanRequest::lockForUpdate()->findOrFail($demande->id);
            abort_if($demande->user_id !== $lecteur->id, 404);
            if ($demande->statut !== LoanRequest::EN_ATTENTE) {
                abort(422, __('Cette demande a déjà été traitée.'));
            }
            $demande->update(['statut' => LoanRequest::ANNULEE]);

            return $demande;
        });
    }

    // Prêt supprimé par l'admin (erreur de saisie) : l'exemplaire non rendu revient au stock.
    // Verrou sur le prêt : deux suppressions simultanées (double clic) ne rendent qu'un exemplaire.
    public function supprimerPret(Loan $loan): void
    {
        DB::transaction(function () use ($loan) {
            $loan = Loan::lockForUpdate()->find($loan->id);
            if (! $loan) {
                return; // déjà supprimé par la première requête
            }
            if (! $loan->date_retour_reelle) {
                $book = Book::withTrashed()->lockForUpdate()->find($loan->book_id);
                if ($book) {
                    $book->increment('stock');
                    // Un livre archivé reste archivé
                    if ($book->statut === 'emprunte') {
                        $book->update(['statut' => 'disponible']);
                    }
                }
            }
            $loan->delete();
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
