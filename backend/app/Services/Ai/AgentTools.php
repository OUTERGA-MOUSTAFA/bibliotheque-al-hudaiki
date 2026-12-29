<?php

namespace App\Services\Ai;

use App\Models\AiConversation;
use App\Models\Book;
use App\Models\User;
use App\Services\CatalogueService;
use App\Services\LoanService;
use Illuminate\Support\Str;

// Outils que le modèle peut appeler (function calling). Règles de sécurité :
//  - l'utilisateur vient TOUJOURS de la session (jamais d'un argument choisi par le modèle) ;
//  - la liste des outils dépend du rôle, et chaque outil revérifie le rôle : un lecteur n'a jamais
//    accès aux outils admin, même s'il les réclame ;
//  - rien n'est écrit en base sans le « oui » de l'humain dans la conversation : un outil prepare_* /
//    propose_* vérifie tout (mêmes règles que les pages du site) et RETIENT l'action côté serveur ;
//    confirm_action exécute ensuite exactement l'action retenue, seulement si l'étape 1 a compris le
//    dernier message comme une confirmation. Le modèle ne peut pas changer les données à ce moment-là ;
//  - chaque action exécutée est journalisée (ai_actions) ;
//  - les données personnelles envoyées au modèle sont réduites au strict nécessaire (loi 09-08).
class AgentTools
{
    use Outils\OutilsCatalogue, Outils\OutilsLecteur, Outils\OutilsDemandesEtPrets, Outils\OutilsCatalogueAdmin,
        Outils\OutilsInfosEtCouvertures, Outils\OutilsLecteursAdmin, Outils\ExecutionDesActions;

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

    // Actions que confirm_action peut exécuter, selon le rôle
    private const ACTIONS_LECTEUR = ['loan_request', 'cancel_request', 'renew_loan'];
    private const ACTIONS_ADMIN = ['approve_request', 'reject_request', 'mark_picked_up', 'mark_returned', 'create_book', 'update_book',
        'add_copies', 'archive_book', 'create_category', 'set_cover', 'archive_reader', 'restore_reader'];

    // Outils toujours donnés, quel que soit le sous-ensemble choisi par l'agent
    private const TOUJOURS = ['navigate', 'confirm_action'];

    // Sous-ensemble d'outils choisi par l'agent (Admin / Lecteur) pour cette intention ; null = tous ceux du rôle
    private ?array $autorises = null;

    // Outils sans paramètre déjà appelés par le serveur (pré-chargement) : plus proposés au modèle
    private array $caches = [];

    // La confirmation de ce tour a déjà été exécutée par le serveur (Orchestrateur) : le modèle ne la refait pas
    private bool $confirmationFaite = false;
    // Une action a vraiment été écrite en base pendant ce tour
    private bool $aExecute = false;

    /** Livres et cartes à afficher dans l'interface, collectés pendant les appels d'outils */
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

    // L'agent choisi par l'orchestrateur ne donne au modèle que les outils utiles à cette demande
    // (moins d'outils = moins d'appels mal formés chez les petits modèles). Le rôle reste vérifié à part.
    public function limiterA(?array $noms): void
    {
        $this->autorises = $noms === null ? null : array_values(array_unique([...$noms, ...self::TOUJOURS]));
    }

    // l-lista li kanwerriw l Gemini (chno y9der y3iyet 3lih).
    // Déclarations envoyées à Gemini (schéma OpenAPI)
    public function declarations(): array
    {
        return array_values(array_filter($this->declarationsAutorisees(), fn($d) => ! in_array($d['name'], $this->caches, true)));
    }

    // Le serveur a déjà donné le résultat de ces outils au modèle : inutile de les lui proposer
    public function cacher(array $noms): void
    {
        $this->caches = array_values(array_unique([...$this->caches, ...$noms]));
    }

    /** @return list<string> outils que ce rôle et cet agent permettent, cachés compris */
    public function nomsPermis(): array
    {
        return collect($this->declarationsAutorisees())->pluck('name')->all();
    }

    private function declarationsAutorisees(): array
    {
        $toutes = $this->declarationsDuRole();

        return $this->autorises === null ? $toutes
            : array_values(array_filter($toutes, fn($d) => in_array($d['name'], $this->autorises, true)));
    }

    private function declarationsDuRole(): array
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
            $this->outil('new_books', 'Books recently added to the catalogue (newest first): added today, in the last 7 days or in the last 30 days.', [
                'period' => ['type' => 'STRING', 'enum' => ['today', 'week', 'month'], 'description' => 'today, week = last 7 days, month = last 30 days (default week)'],
                'langue' => ['type' => 'STRING', 'enum' => ['ar', 'fr', 'en']],
            ]),
            $this->outil('navigate', 'Show a button that opens a page of the website for the user.', [
                'page' => ['type' => 'STRING', 'enum' => array_keys($this->pages())],
                'search' => ['type' => 'STRING', 'description' => 'Optional search text, only for the catalogue page'],
            ], ['page']),
        ];

        $confirmer = $this->confirmationFaite ? null : $this->outil('confirm_action', 'Execute the pending action prepared earlier in this conversation (see MEMORY). ONLY when the user\'s LAST message clearly says yes / confirms it (by text or voice). The server executes exactly what was prepared.', $this->admin ? [] : [
            'borrow_days' => ['type' => 'INTEGER', 'description' => 'Only if the user changed the duration in their confirmation'],
            'pickup_date' => ['type' => 'STRING', 'description' => 'Only if the user changed the pickup day in their confirmation (YYYY-MM-DD, from the CALENDAR)'],
        ]);

        if (! $this->admin) {
            return array_values(array_filter(array_merge($commun, [
                $this->outil('propose_book_request', 'Prepare a borrow request: checks stock, the borrowing rules and the pickup day. Nothing is sent yet: then ask the user to confirm in the chat. The librarian approves it afterwards.', [
                    'book_id' => ['type' => 'INTEGER'],
                    'borrow_days' => ['type' => 'INTEGER', 'description' => 'Wanted duration in days (default 14, capped by the book maximum)'],
                    'pickup_date' => ['type' => 'STRING', 'description' => 'Day the user will come to the library to take the book, YYYY-MM-DD taken from the CALENDAR. Omit if the user has not said it: you will be asked to ask them.'],
                ], ['book_id']),
                $confirmer,
                $this->outil('prepare_cancel_request', "Prepare the cancellation of one of the user's own requests that is still waiting. Then ask the user to confirm.", [
                    'request_id' => ['type' => 'INTEGER'],
                ], ['request_id']),
                $this->outil('my_loans', "The user's current and recent loans: loan_id, due dates, books to pick up, and whether each loan can be renewed."),
                $this->outil('prepare_renew_loan', 'Prepare renewing (extending) one of the user\'s current loans (checks the rules). Then ask the user to confirm.', [
                    'loan_id' => ['type' => 'INTEGER', 'description' => 'From my_loans'],
                ], ['loan_id']),
                $this->outil('recommend_books', 'Recommend books for this reader: from their reading history (loans, favorites) or from a wish they describe. Books already read are left out.', [
                    'based_on' => ['type' => 'STRING', 'description' => 'Optional wish: topic, author, mood, a book they liked'],
                    'langue' => ['type' => 'STRING', 'enum' => ['ar', 'fr', 'en']],
                ]),
                $this->outil('my_requests', "The user's borrow requests with their id, pickup day and status (waiting, approved, rejected, expired)."),
            ])));
        }

        return array_values(array_filter(array_merge($commun, [
            $this->outil('list_pending_requests', 'Borrow requests waiting for a decision, each checked against current stock and the reader\'s eligibility, with the pickup day.'),
            $this->outil('check_request', 'Re-check one borrow request (stock + reader eligibility + pickup day).', [
                'request_id' => ['type' => 'INTEGER'],
            ], ['request_id']),
            $this->outil('prepare_approve_request', 'Prepare the approval of a borrow request: re-checks stock and the reader\'s eligibility. Then ask the admin to confirm.', [
                'request_id' => ['type' => 'INTEGER'],
            ], ['request_id']),
            $this->outil('prepare_reject_request', 'Prepare the rejection of a borrow request with a reason the reader will see. Then ask the admin to confirm.', [
                'request_id' => ['type' => 'INTEGER'],
                'reason' => ['type' => 'STRING', 'description' => 'Short reason, in the reader\'s likely language'],
            ], ['request_id']),
            $this->outil('list_pickups', 'Approved loans whose book has not been taken yet, with the pickup day (overdue ones first).'),
            $this->outil('prepare_mark_picked_up', 'Prepare marking that the reader came and took the book of this loan. Then ask the admin to confirm.', [
                'loan_id' => ['type' => 'INTEGER'],
            ], ['loan_id']),
            $this->outil('prepare_mark_returned', 'Prepare recording that the reader brought back the book of this loan (the copy goes back to stock). Then ask the admin to confirm.', [
                'loan_id' => ['type' => 'INTEGER', 'description' => 'From list_loans or reader_details'],
            ], ['loan_id']),
            $this->outil('list_categories', 'All categories with their id and their French and Arabic names.'),
            $this->outil('prepare_create_book', 'Prepare a new book in the catalogue (checked with the same rules as the Books page; warns about similar existing titles). Then ask the admin to confirm. The cover image is added later on the Books page.', [
                'titre' => ['type' => 'STRING', 'description' => 'Exact title, in the book\'s own language'],
                'langue' => ['type' => 'STRING', 'enum' => CatalogueService::LANGUES, 'description' => 'Language the book is written in'],
                'stock' => ['type' => 'INTEGER', 'description' => 'Number of copies'],
                'categorie_id' => ['type' => 'INTEGER', 'description' => 'From list_categories'],
                'max_borrow_days' => ['type' => 'INTEGER', 'description' => 'Maximum borrowing duration (default 14)'],
                'description' => ['type' => 'STRING', 'description' => 'Short description (max 555 characters)'],
                'nombre_pages' => ['type' => 'INTEGER'],
                'age_restriction' => ['type' => 'INTEGER', 'description' => 'Minimum age, if any'],
            ], ['titre', 'langue', 'stock']),
            $this->outil('prepare_update_book', 'Prepare changing fields of an existing book (only the fields given change; same rules as the Books page). Then ask the admin to confirm.', [
                'book_id' => ['type' => 'INTEGER'],
                'titre' => ['type' => 'STRING'],
                'langue' => ['type' => 'STRING', 'enum' => CatalogueService::LANGUES],
                'categorie_id' => ['type' => 'INTEGER', 'description' => 'From list_categories'],
                'description' => ['type' => 'STRING', 'description' => 'Short description, max 555 characters'],
                'resume' => ['type' => 'STRING', 'description' => 'Full summary, max 1200 characters'],
                'max_borrow_days' => ['type' => 'INTEGER'],
                'age_restriction' => ['type' => 'INTEGER'],
                'nombre_pages' => ['type' => 'INTEGER'],
                'stock' => ['type' => 'INTEGER', 'description' => 'Copies available now (to add received copies use prepare_add_copies)'],
            ], ['book_id']),
            $this->outil('prepare_add_copies', 'Prepare adding new copies of an existing book to the stock. Then ask the admin to confirm.', [
                'book_id' => ['type' => 'INTEGER'],
                'copies' => ['type' => 'INTEGER', 'description' => 'Number of copies to add (1 to 100)'],
            ], ['book_id', 'copies']),
            $this->outil('prepare_archive_book', 'Prepare removing a book from the catalogue (it is archived: hidden from readers, can be restored from Archives). Then ask the admin to confirm.', [
                'book_id' => ['type' => 'INTEGER'],
            ], ['book_id']),
            $this->outil('find_cover_images', 'Search cover images for a book (Google Books + Open Library) and SHOW them, numbered, to the admin in the chat. Then ask which number they choose.', [
                'book_id' => ['type' => 'INTEGER'],
                'query' => ['type' => 'STRING', 'description' => 'Optional other title / author to search, if the first results are wrong'],
            ], ['book_id']),
            $this->outil('prepare_set_cover', 'Prepare using cover number N (from the last find_cover_images) as the book cover. Then ask the admin to confirm.', [
                'book_id' => ['type' => 'INTEGER'],
                'choice' => ['type' => 'INTEGER', 'description' => 'Number of the chosen cover'],
            ], ['book_id', 'choice']),
            $this->outil('find_book_info', 'Fetch the description, full summary and number of pages of a book from Google Books and Open Library, plus a version written by the AI from those sources only. SHOWS numbered choices for each field to the admin in the chat. Then ask which numbers they choose (or their own text).', [
                'book_id' => ['type' => 'INTEGER'],
                'query' => ['type' => 'STRING', 'description' => 'Optional other title (+ author) to search with'],
                'langue' => ['type' => 'STRING', 'enum' => ['fr', 'ar', 'en'], 'description' => 'Language of the AI-written version: the language the admin speaks in this chat'],
            ], ['book_id']),
            $this->outil('prepare_book_info', 'Prepare saving the info numbers the admin chose (from the last find_book_info). 0 or missing = keep the current value. Then ask the admin to confirm.', [
                'book_id' => ['type' => 'INTEGER'],
                'description' => ['type' => 'INTEGER', 'description' => 'Choice number for the description'],
                'resume' => ['type' => 'INTEGER', 'description' => 'Choice number for the full summary'],
                'nombre_pages' => ['type' => 'INTEGER', 'description' => 'Choice number for the number of pages'],
            ], ['book_id']),
            $this->outil('prepare_create_category', 'Prepare a new category with its French AND Arabic name (translate the one the admin did not give). Then ask the admin to confirm.', [
                'nom_fr' => ['type' => 'STRING'],
                'nom_ar' => ['type' => 'STRING'],
                'description_fr' => ['type' => 'STRING'],
                'description_ar' => ['type' => 'STRING'],
            ], ['nom_fr', 'nom_ar']),
            $confirmer,
            $this->outil('library_stats', 'Library figures: books, copies, active and late loans, pending requests, books to pick up, readers, most borrowed and out-of-stock books.'),
            $this->outil('list_loans', 'Current loans (late ones first).', [
                'late_only' => ['type' => 'BOOLEAN'],
                'book_id' => ['type' => 'INTEGER', 'description' => 'Only loans of this book'],
            ]),
            $this->outil('find_reader', 'Find readers by first or last name. Returns reader_id and summary data only (no contact details).', [
                'name' => ['type' => 'STRING'],
            ], ['name']),
            $this->outil('reader_details', 'One reader: account status, current loans (loan_id, due date, late), waiting requests, number of past loans. No contact details.', [
                'reader_id' => ['type' => 'INTEGER', 'description' => 'From find_reader'],
            ], ['reader_id']),
            $this->outil('prepare_archive_reader', 'Prepare archiving (disabling) a reader account: they can no longer log in; restorable. Then ask the admin to confirm.', [
                'reader_id' => ['type' => 'INTEGER'],
            ], ['reader_id']),
            $this->outil('prepare_restore_reader', 'Prepare re-activating an archived reader account. Then ask the admin to confirm.', [
                'reader_id' => ['type' => 'INTEGER'],
            ], ['reader_id']),
        ])));
    }

    // Appelé par l'Orchestrateur quand l'utilisateur vient de dire « oui » : le SERVEUR exécute l'action retenue
    // (le modèle ne peut ni oublier de le faire, ni prétendre l'avoir fait). Renvoie le vrai résultat.
    public function executerConfirmation(): array
    {
        $resultat = $this->executer('confirm_action', []);
        $this->confirmationFaite = true;

        return $resultat;
    }

    public function aExecute(): bool
    {
        return $this->aExecute;
    }

    // fin kaytnffed kol outil bhal search_books
    // Exécute un outil demandé par le modèle. Ne lève jamais d'erreur : renvoie un résultat lisible.
    public function executer(string $nom, array $args): array
    {
        // Un outil caché (déjà pré-chargé) reste permis : seul le rôle et l'agent décident
        $outils = collect($this->declarationsAutorisees())->pluck('name')->all();
        if (! in_array($nom, $outils, true)) {
            return ['error' => 'Unknown or forbidden tool'];
        }

        try {
            return match ($nom) {
                'search_books' => $this->searchBooks($args),
                'new_books' => $this->newBooks($args['period'] ?? null, $args['langue'] ?? null),
                'get_book' => $this->getBook((int) ($args['book_id'] ?? 0)),
                'check_availability' => $this->checkAvailability((int) ($args['book_id'] ?? 0)),
                'navigate' => $this->navigate((string) ($args['page'] ?? ''), $args['search'] ?? null),
                'propose_book_request' => $this->proposeRequest((int) ($args['book_id'] ?? 0), $args['borrow_days'] ?? null, $args['pickup_date'] ?? null),
                'prepare_cancel_request' => $this->prepareCancelRequest((int) ($args['request_id'] ?? 0)),
                'confirm_action' => $this->confirmAction($args),
                'my_loans' => $this->myLoans(),
                'my_requests' => $this->myRequests(),
                'list_pending_requests' => $this->pendingRequests(),
                'check_request' => $this->checkRequest((int) ($args['request_id'] ?? 0)),
                'prepare_approve_request' => $this->prepareApprove((int) ($args['request_id'] ?? 0)),
                'prepare_reject_request' => $this->prepareReject((int) ($args['request_id'] ?? 0), $args['reason'] ?? null),
                'list_pickups' => $this->listPickups(),
                'prepare_mark_picked_up' => $this->preparePickedUp((int) ($args['loan_id'] ?? 0)),
                'list_categories' => $this->listCategories(),
                'prepare_create_book' => $this->prepareCreateBook($args),
                'prepare_add_copies' => $this->prepareAddCopies((int) ($args['book_id'] ?? 0), $args['copies'] ?? null),
                'prepare_archive_book' => $this->prepareArchive((int) ($args['book_id'] ?? 0)),
                'prepare_create_category' => $this->prepareCreateCategory($args),
                'find_cover_images' => $this->findCovers((int) ($args['book_id'] ?? 0), $args['query'] ?? null),
                'prepare_set_cover' => $this->prepareSetCover((int) ($args['book_id'] ?? 0), (int) ($args['choice'] ?? 0)),
                'find_book_info' => $this->findBookInfo((int) ($args['book_id'] ?? 0), $args['query'] ?? null, $args['langue'] ?? null),
                'prepare_book_info' => $this->prepareBookInfo($args),
                'library_stats' => $this->stats(),
                'list_loans' => $this->listLoans((bool) ($args['late_only'] ?? false), isset($args['book_id']) ? (int) $args['book_id'] : null),
                'find_reader' => $this->findReader((string) ($args['name'] ?? '')),
                'prepare_renew_loan' => $this->prepareRenew((int) ($args['loan_id'] ?? 0)),
                'recommend_books' => $this->recommend($args['based_on'] ?? null, $args['langue'] ?? null),
                'prepare_update_book' => $this->prepareUpdateBook($args),
                'prepare_mark_returned' => $this->prepareReturned((int) ($args['loan_id'] ?? 0)),
                'reader_details' => $this->readerDetails((int) ($args['reader_id'] ?? 0)),
                'prepare_archive_reader' => $this->prepareArchiveReader((int) ($args['reader_id'] ?? 0)),
                'prepare_restore_reader' => $this->prepareRestoreReader((int) ($args['reader_id'] ?? 0)),
            };
        } catch (\Throwable $e) {
            report($e);
            return ['error' => 'Tool failed, tell the user to try again later.'];
        }
    }

    // ───────────── Outil commun (les autres sont dans Outils/, un fichier par domaine) ─────────────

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

    // ───────────── Utilitaires ─────────────

    // Prénom + initiale du nom : assez pour que l'admin reconnaisse le lecteur, sans plus (loi 09-08)
    private function nomLecteur(?User $u): ?string
    {
        return $u ? trim($u->prenom . ' ' . mb_substr((string) $u->nom, 0, 1) . '.') : null;
    }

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
