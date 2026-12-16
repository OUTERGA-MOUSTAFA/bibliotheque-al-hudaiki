<?php

namespace App\Services\Ai;

use App\Models\AiConversation;
use App\Models\Book;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\User;
use App\Services\LoanService;
use Illuminate\Support\Str;

// Outils que le modèle peut appeler (function calling). Règles de sécurité :
//  - l'utilisateur vient TOUJOURS de la session (jamais d'un argument choisi par le modèle) ;
//  - chaque outil revérifie le rôle : un lecteur n'a jamais accès aux outils admin ;
//  - rien n'est écrit en base sans l'accord explicite de l'humain : bouton cliqué, ou (lecteur)
//    « oui » donné dans la conversation juste après une proposition vérifiée par le serveur ;
//  - l'assistant ne prend jamais de décision d'admin (approuver / refuser = boutons) ;
//  - les données personnelles envoyées au modèle sont réduites au strict nécessaire (loi 09-08).
class AgentTools
{
    // Pages que l'assistant peut ouvrir (liste fermée : le modèle ne peut pas inventer d'URL)
    private const PAGES = [
        'home' => '/', 'catalogue' => '/catalogue', 'categories' => '/categories',
        'my_account' => '/compte', 'my_loans' => '/compte/emprunts', 'my_favorites' => '/compte/favoris',
        'settings' => '/compte/parametres', 'contact' => '/contact', 'history' => '/histoire',
    ];

    private const PAGES_ADMIN = [
        'admin_dashboard' => '/admin', 'admin_books' => '/admin/books', 'admin_categories' => '/admin/categories',
        'admin_loans' => '/admin/loans', 'admin_requests' => '/admin/demandes', 'admin_users' => '/admin/users',
        'admin_sponsors' => '/admin/sponsors', 'admin_messages' => '/admin/contacts',
        'admin_archives' => '/admin/archives', 'admin_home_page' => '/admin/accueil',
    ];

    /** Livres et boutons à afficher dans l'interface, collectés pendant les appels d'outils */
    public array $livres = [];
    public array $actions = [];

    public function __construct(
        private User $user,
        private bool $admin,
        private BookRetriever $retriever,
        private LoanService $loans,
        private ?AiConversation $conversation = null,
        private ?ConversationMemory $memoire = null,
        private string $intention = '',
    ) {}

    // l-lista li kanwerriw l Gemini (chno y9der y3iyet 3lih).
    // Déclarations envoyées à Gemini (schéma OpenAPI)
    public function declarations(): array
    {
        $commun = [
            $this->outil('search_books', 'Search the library catalogue by meaning and keywords. Use it for any new book search or recommendation.', [
                'query' => ['type' => 'STRING', 'description' => 'What the user is looking for: title, author, topic, place, period...'],
                'langue' => ['type' => 'STRING', 'enum' => ['ar', 'fr', 'en'], 'description' => 'Only books in this language'],
                'only_available' => ['type' => 'BOOLEAN', 'description' => 'Only books with at least one copy in stock'],
            ], ['query']),
            $this->outil('get_book', 'Full details of one book (summary, pages, max borrowing days, age limit, rating).', [
                'book_id' => ['type' => 'INTEGER'],
            ], ['book_id']),
            $this->outil('check_availability', 'Current stock of a book (copies available now).', [
                'book_id' => ['type' => 'INTEGER'],
            ], ['book_id']),
            $this->outil('navigate', 'Show a button that opens a page of the website for the user.', [
                'page' => ['type' => 'STRING', 'enum' => array_keys($this->pages())],
                'search' => ['type' => 'STRING', 'description' => 'Optional search text, only for the catalogue page'],
            ], ['page']),
        ];

        if (! $this->admin) {
            return array_merge($commun, [
                $this->outil('propose_book_request', 'Check that the user can borrow this book now (stock + rules). If yes, shows a "Confirm request" button; the request then waits for the librarian\'s approval. Does NOT borrow by itself.', [
                    'book_id' => ['type' => 'INTEGER'],
                    'borrow_days' => ['type' => 'INTEGER', 'description' => 'Wanted duration in days (default 14, capped by the book maximum)'],
                ], ['book_id']),
                $this->outil('submit_book_request', 'Send the borrow request to the librarian. ONLY when the user\'s LAST message clearly says yes / confirms the pending proposal (by text or voice). It must be the same book as the pending proposal.', [
                    'book_id' => ['type' => 'INTEGER'],
                    'borrow_days' => ['type' => 'INTEGER', 'description' => 'Only if the user changed the duration in their confirmation'],
                ], ['book_id']),
                $this->outil('my_loans', "The user's current and recent loans with due dates."),
                $this->outil('my_requests', "The user's borrow requests and their status (waiting, approved, rejected)."),
            ]);
        }

        return array_merge($commun, [
            $this->outil('list_pending_requests', 'Borrow requests waiting for a decision, each checked against current stock and the reader\'s eligibility. Shows Approve/Reject buttons to the admin.'),
            $this->outil('check_request', 'Re-check one borrow request (stock + reader eligibility) and show its Approve/Reject buttons.', [
                'request_id' => ['type' => 'INTEGER'],
            ], ['request_id']),
            $this->outil('library_stats', 'Library figures: books, copies, active and late loans, pending requests, readers, most borrowed and out-of-stock books.'),
            $this->outil('list_loans', 'Current loans (late ones first).', [
                'late_only' => ['type' => 'BOOLEAN'],
                'book_id' => ['type' => 'INTEGER', 'description' => 'Only loans of this book'],
            ]),
            $this->outil('find_reader', 'Find readers by first or last name. Returns summary data only (no contact details).', [
                'name' => ['type' => 'STRING'],
            ], ['name']),
        ]);
    }

    // fin kaytnffed kol outil bhal search_books
    // Exécute un outil demandé par le modèle. Ne lève jamais d'erreur : renvoie un résultat lisible.
    public function executer(string $nom, array $args): array
    {
        $outils = collect($this->declarations())->pluck('name')->all();
        if (! in_array($nom, $outils, true)) {
            return ['error' => 'Unknown or forbidden tool'];
        }

        try {
            return match ($nom) {
                'search_books' => $this->searchBooks($args),
                'get_book' => $this->getBook((int) ($args['book_id'] ?? 0)),
                'check_availability' => $this->checkAvailability((int) ($args['book_id'] ?? 0)),
                'navigate' => $this->navigate((string) ($args['page'] ?? ''), $args['search'] ?? null),
                'propose_book_request' => $this->proposeRequest((int) ($args['book_id'] ?? 0), $args['borrow_days'] ?? null),
                'submit_book_request' => $this->submitRequest((int) ($args['book_id'] ?? 0), $args['borrow_days'] ?? null),
                'my_loans' => $this->myLoans(),
                'my_requests' => $this->myRequests(),
                'list_pending_requests' => $this->pendingRequests(),
                'check_request' => $this->checkRequest((int) ($args['request_id'] ?? 0)),
                'library_stats' => $this->stats(),
                'list_loans' => $this->listLoans((bool) ($args['late_only'] ?? false), isset($args['book_id']) ? (int) $args['book_id'] : null),
                'find_reader' => $this->findReader((string) ($args['name'] ?? '')),
            };
        } catch (\Throwable $e) {
            report($e);
            return ['error' => 'Tool failed, tell the user to try again later.'];
        }
    }

    // ───────────── Outils communs ─────────────

    private function searchBooks(array $args): array
    {
        $livres = $this->retriever->rechercher(
            (string) ($args['query'] ?? ''),
            ['langue' => $args['langue'] ?? null, 'disponible' => ($args['only_available'] ?? false) === true],
            avecArchives: $this->admin,
        );

        $this->afficherLivres($livres->all());

        return ['count' => $livres->count(), 'books' => $livres->map(fn(Book $b) => self::resumeLivre($b))->all()];
    }

    private function getBook(int $id): array
    {
        $book = $this->trouverLivre($id);
        if (! $book) {
            return ['error' => 'Book not found'];
        }
        $this->afficherLivres([$book]);

        return self::resumeLivre($book) + [
            'resume' => Str::limit((string) $book->resume, 700),
            'nombre_pages' => $book->nombre_pages,
            'note_moyenne' => $book->note_moyenne,
            'nb_emprunts' => $book->nb_emprunts,
        ];
    }

    private function checkAvailability(int $id): array
    {
        $book = $this->trouverLivre($id);
        if (! $book) {
            return ['error' => 'Book not found'];
        }

        $data = [
            'book_id' => $book->id,
            'titre' => $book->titre,
            'copies_available' => max(0, (int) $book->stock),
            'can_be_borrowed_now' => $book->stock > 0 && $book->statut !== 'archive',
            'statut' => $book->statut,
        ];

        if ($this->admin) {
            $data['active_loans'] = $book->loans()->enCours()->count();
            $data['pending_requests'] = LoanRequest::enAttente()->where('book_id', $book->id)->count();
        }

        return $data;
    }

    private function navigate(string $page, mixed $recherche): array
    {
        $pages = $this->pages();
        if (! isset($pages[$page])) {
            return ['error' => 'Unknown page'];
        }

        $chemin = $pages[$page];
        if ($page === 'catalogue' && is_string($recherche) && trim($recherche) !== '') {
            $chemin .= '?' . http_build_query(['q' => mb_substr(trim($recherche), 0, 100)]);
        }

        $this->actions[] = ['type' => 'navigate', 'page' => $page, 'path' => $chemin];

        return ['ok' => true, 'button_shown' => $page];
    }

    // ───────────── Lecteur ─────────────

    private function proposeRequest(int $id, mixed $jours): array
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

        // Retenue dans la conversation : un « oui » du lecteur pourra l'envoyer (submit_book_request)
        if ($this->conversation) {
            $this->conversation->update(['proposition' => [
                'book_id' => $book->id, 'titre' => $book->titre, 'borrow_days' => $jours, 'at' => now()->toIso8601String(),
            ]]);
        }

        $this->actions[] = [
            'type' => 'confirm_request',
            'book_id' => $book->id,
            'titre' => $book->titre,
            'image' => $book->image,
            'borrow_days' => $jours,
            'max_days' => $max,
        ];

        return [
            'status' => 'awaiting_user_confirmation',
            'book' => $book->titre,
            'borrow_days' => $jours,
            'max_days' => $max,
            'copies_available' => (int) $book->stock,
            'note' => 'The user must click "Confirm request"; then the librarian approves it.',
        ];
    }

    // Envoi de la demande après le « oui » du lecteur. Double garde-fou côté serveur : il faut une
    // proposition récente pour ce livre ET que l'étape 1 ait compris le dernier message comme une confirmation.
    private function submitRequest(int $id, mixed $jours): array
    {
        $proposition = $this->conversation && $this->memoire ? $this->memoire->propositionValide($this->conversation) : null;

        if (! $proposition || (int) $proposition['book_id'] !== $id) {
            return ['status' => 'not_sent', 'reason' => 'No pending proposal for this book: call propose_book_request first and wait for the user\'s yes.'];
        }
        if ($this->intention !== 'confirm_request') {
            return ['status' => 'not_sent', 'reason' => 'The user has not clearly confirmed. Ask them to confirm (or to click the Confirm button).'];
        }

        $book = $this->trouverLivre($id);
        $max = $book?->max_borrow_days ?? 14;
        $jours = is_numeric($jours) && (int) $jours > 0 ? min((int) $jours, $max) : (int) $proposition['borrow_days'];

        try {
            $demande = $this->loans->demander($this->user->id, $id, $jours);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            return ['status' => 'not_sent', 'reason' => $e->getMessage()];
        }

        $this->conversation->update(['proposition' => null]);
        $this->actions[] = [
            'type' => 'request_created',
            'request_id' => $demande->id,
            'book_id' => $id,
            'titre' => $proposition['titre'],
            'borrow_days' => $jours,
        ];

        return ['status' => 'sent', 'request_id' => $demande->id, 'book' => $proposition['titre'], 'borrow_days' => $jours,
            'note' => 'Waiting for the librarian\'s approval. The user can follow it in "Mes emprunts".'];
    }

    private function myLoans(): array
    {
        $loans = $this->user->loans()->with('book:id,titre')->latest()->limit(10)->get();

        return ['loans' => $loans->map(fn(Loan $l) => [
            'book' => $l->book?->titre,
            'borrowed_on' => $l->date_pret?->toDateString(),
            'due_on' => $l->date_retour_prevue?->toDateString(),
            'returned_on' => $l->date_retour_reelle?->toDateString(),
            'late' => ! $l->date_retour_reelle && $l->date_retour_prevue?->lt(today()),
        ])->all()];
    }

    private function myRequests(): array
    {
        $demandes = $this->user->loanRequests()->with('book:id,titre')->latest()->limit(10)->get();

        return ['requests' => $demandes->map(fn(LoanRequest $d) => [
            'book' => $d->book?->titre,
            'status' => $d->statut,
            'borrow_days' => $d->borrow_days,
            'asked_on' => $d->created_at?->toDateString(),
            'reject_reason' => $d->motif_refus,
        ])->all()];
    }

    // ───────────── Admin ─────────────

    private function pendingRequests(): array
    {
        $demandes = LoanRequest::enAttente()->with(['book', 'user'])->orderBy('created_at')->limit(20)->get();

        return [
            'count' => LoanRequest::enAttente()->count(),
            // Boutons Approuver/Refuser pour les 5 plus anciennes (les autres : page « Demandes »)
            'requests' => $demandes->map(fn(LoanRequest $d, int $i) => $this->examinerDemande($d, bouton: $i < 5))->all(),
        ];
    }

    private function checkRequest(int $id): array
    {
        $demande = LoanRequest::with(['book', 'user'])->find($id);
        if (! $demande) {
            return ['error' => 'Request not found'];
        }

        return $this->examinerDemande($demande, bouton: $demande->statut === LoanRequest::EN_ATTENTE);
    }

    // Vérifie stock + règles pour le lecteur concerné, exactement comme le fera l'approbation
    private function examinerDemande(LoanRequest $d, bool $bouton): array
    {
        $raison = null;
        if ($d->statut === LoanRequest::EN_ATTENTE) {
            $raison = $d->user && $d->book
                ? $this->loans->raisonDuRefus($d->user, $d->book, $d->borrow_days)
                : 'Reader or book deleted';
        }

        $lecteur = $d->user ? trim($d->user->prenom . ' ' . mb_substr((string) $d->user->nom, 0, 1) . '.') : null;

        if ($bouton) {
            $this->actions[] = [
                'type' => 'review_request',
                'request_id' => $d->id,
                'lecteur' => $lecteur,
                'titre' => $d->book?->titre,
                'image' => $d->book?->image,
                'borrow_days' => $d->borrow_days,
                'stock' => (int) ($d->book?->stock ?? 0),
                'can_approve' => $raison === null,
                'reason' => $raison,
            ];
        }

        return [
            'request_id' => $d->id,
            'status' => $d->statut,
            'reader' => $lecteur,
            'book' => $d->book?->titre,
            'copies_available' => (int) ($d->book?->stock ?? 0),
            'borrow_days' => $d->borrow_days,
            'asked_on' => $d->created_at?->toDateString(),
            'can_approve_now' => $d->statut === LoanRequest::EN_ATTENTE && $raison === null,
            'blocking_reason' => $raison,
        ];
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
            'reader' => $l->user ? trim($l->user->prenom . ' ' . $l->user->nom) : null,
            'book' => $l->book?->titre,
            'due_on' => $l->date_retour_prevue?->toDateString(),
            'days_late' => max(0, (int) $l->date_retour_prevue->diffInDays(today(), false)),
        ])->all()];
    }

    private function findReader(string $nom): array
    {
        $nom = mb_substr(trim($nom), 0, 60);
        if (mb_strlen($nom) < 2) {
            return ['error' => 'Name too short'];
        }

        $lecteurs = User::where(fn($q) => $q->whereLike('nom', "%{$nom}%")->orWhereLike('prenom', "%{$nom}%"))
            ->withCount([
                'loans as active_loans' => fn($q) => $q->whereNull('date_retour_reelle'),
                'loans as late_loans' => fn($q) => $q->whereNull('date_retour_reelle')->whereDate('date_retour_prevue', '<', today()),
            ])
            ->limit(10)
            ->get();

        return ['readers' => $lecteurs->map(fn(User $u) => [
            'name' => trim($u->prenom . ' ' . $u->nom),
            'status' => $u->statut,
            'active_loans' => $u->active_loans,
            'late_loans' => $u->late_loans,
        ])->all()];
    }

    // ───────────── Utilitaires ─────────────

    private function pages(): array
    {
        return $this->admin ? self::PAGES + self::PAGES_ADMIN : self::PAGES;
    }

    // Un lecteur ne voit jamais un livre archivé
    private function trouverLivre(int $id): ?Book
    {
        $book = Book::with('categorie')->find($id);

        return $book && ($this->admin || $book->statut !== 'archive') ? $book : null;
    }

    // Données d'un livre transmises au modèle (contexte RAG et résultats d'outils)
    public static function resumeLivre(Book $b): array
    {
        return [
            'book_id' => $b->id,
            'titre' => $b->titre,
            'categorie' => $b->categorie?->nom,
            'langue' => $b->langue,
            'copies_available' => max(0, (int) $b->stock),
            'statut' => $b->statut,
            'max_borrow_days' => $b->max_borrow_days,
            'min_age' => $b->age_restriction,
            'description' => Str::limit((string) $b->description, 300),
        ];
    }

    // Cartes « livre » affichées dans la conversation (sans doublon, 8 au plus)
    public function afficherLivres(array $livres): void
    {
        foreach ($livres as $b) {
            $this->livres[$b->id] = [
                'id' => $b->id,
                'titre' => $b->titre,
                'slug' => $b->slug,
                'image' => $b->image,
                'langue' => $b->langue,
                'stock' => max(0, (int) $b->stock),
                'statut' => $b->statut,
                'max_borrow_days' => $b->max_borrow_days,
                'categorie' => $b->categorie?->nom,
            ];
        }
        $this->livres = array_slice($this->livres, 0, 8, preserve_keys: true);
    }

    private function outil(string $nom, string $description, array $proprietes = [], array $requis = []): array
    {
        $decl = ['name' => $nom, 'description' => $description];
        if ($proprietes) {
            $decl['parameters'] = array_filter([
                'type' => 'OBJECT',
                'properties' => $proprietes,
                'required' => $requis ?: null,
            ]);
        }

        return $decl;
    }
}
