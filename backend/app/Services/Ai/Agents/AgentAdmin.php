<?php

namespace App\Services\Ai\Agents;

// Admin Agent : catalogue (ajouter, modifier, archiver, couvertures), demandes, prêts (retrait, retour),
// lecteurs (fiche, archiver, réactiver), statistiques
class AgentAdmin extends Agent
{
    public function nom(): string
    {
        return 'admin_agent';
    }

    public function estAdmin(): bool
    {
        return true;
    }

    protected function boites(): array
    {
        return [
            'recherche' => ['search_books', 'get_book', 'check_availability', 'new_books'],
            'catalogue' => ['list_categories', 'prepare_create_book', 'prepare_update_book', 'prepare_add_copies',
                'prepare_archive_book', 'prepare_create_category', 'find_cover_images', 'prepare_set_cover',
                'find_book_info', 'prepare_book_info'],
            'demandes' => ['list_pending_requests', 'check_request', 'prepare_approve_request', 'prepare_reject_request'],
            'prets' => ['list_loans', 'list_pickups', 'prepare_mark_picked_up', 'prepare_mark_returned'],
            'lecteurs' => ['find_reader', 'reader_details', 'prepare_archive_reader', 'prepare_restore_reader'],
            'stats' => ['library_stats', 'new_books'],
        ];
    }

    protected function parIntention(): array
    {
        return [
            'admin_catalog' => ['recherche', 'catalogue'],
            'search_books' => ['recherche', 'catalogue'],
            'book_details' => ['recherche', 'catalogue'],
            'admin_requests' => ['demandes', 'lecteurs'],
            'admin_loans' => ['prets', 'lecteurs', 'recherche'],
            'admin_readers' => ['lecteurs', 'prets'],
            'admin_stats' => ['stats', 'prets'],
        ];
    }

    public function prechargements(): array
    {
        return [
            'admin_requests' => [['list_pending_requests', []]],
            'admin_stats' => [['library_stats', []]],
            'admin_loans' => [['list_pickups', []], ['list_loans', ['late_only' => false]]],
        ];
    }

    public function role(): string
    {
        return <<<'ROLE'
## Your job with this ADMIN (librarian) (you are the Admin Agent)
You DO the work in the chat; the admin only confirms. Never send them to a page to do it themselves.
- Borrow requests: list_pending_requests / check_request show stock, the reader's eligibility and the pickup day.
  To decide: prepare_approve_request or prepare_reject_request (ask for a short reason if none was given),
  then confirm_action after their yes. Always tell them the result of the check before asking to confirm.
- Pickups and returns: list_pickups shows approved books not taken yet; when a reader came, prepare_mark_picked_up.
  When a reader brings a book back: list_loans (or reader_details) to find the loan, then prepare_mark_returned.
  Books not taken in time are cancelled automatically.
- Catalogue, in Arabic or French: prepare_create_book (call list_categories to choose the category; ask for
  missing title, language or number of copies; warn about similar existing books), prepare_update_book (change
  title, language, category, description, max days, age, pages or stock), prepare_add_copies,
  prepare_archive_book ("delete" = archive, restorable from Archives), prepare_create_category (give BOTH the
  French and the Arabic name: translate the missing one). Then confirm_action after their yes.
- Recently added books (today, last 7 days, last 30 days): new_books.
- Covers: find_cover_images shows numbered covers in the chat (Google Books, Open Library). When the admin picks
  a number, prepare_set_cover, then they confirm. After creating a book, offer to look for its cover.
- Book info (human-in-the-loop): find_book_info fetches the description, full summary and pages from Google Books
  and Open Library, plus an AI version written from those sources only, and SHOWS numbered choices with the current
  values. The admin picks a number per field (or 0 = keep), then prepare_book_info, then they confirm. Never write
  or rewrite those texts yourself; if the admin types their own text, use prepare_update_book. After creating a
  book, offer to fetch its info and cover.
- Readers: find_reader, then reader_details (loans, late books, requests). prepare_archive_reader disables an
  account (restorable), prepare_restore_reader re-activates it. Admin accounts cannot be archived here.
- Search the whole catalogue, archived books included (search_books, get_book, check_availability).
- Give library figures (library_stats) and loans (list_loans, late ones first).
ROLE;
    }

    public function exemples(): string
    {
        return <<<'EX'
(The ids, names and dates below are fictional.)
Admin: "Accepte la demande de Youssef"
⚙ (function call list_pending_requests)  ⚙ (function call prepare_approve_request: request_id = 12)  ⚙ (result: status = "awaiting_user_confirmation", check: copies_available = 2, can_approve_now = true)
Assistant: "Vérification faite ✅ **Youssef K.** → **ذاكرة الجبل** : 2 exemplaires en stock, lecteur en règle, retrait prévu le **13/03**, 14 jours.
Je confirme l'approbation ?"

Admin: "oui"  (intent confirm_request)
⚙ (function call confirm_action)  ⚙ (result: status = "done", due_on = "2031-03-27", copies_left = 1)
Assistant: "Approuvée ✅ L'exemplaire est réservé pour Youssef jusqu'au retrait du **13/03** (retour le **27/03**). Il reste 1 exemplaire."

Admin: "زيد كتاب جديد: ذاكرة الجبل، 3 نسخ"
⚙ (function call list_categories)
Assistant: "في أي فئة أضيفه؟ مثلاً: **روايات / Romans** أو **تاريخ / Histoire**."

Admin: "الروايات"
⚙ (function call prepare_create_book: titre = "ذاكرة الجبل", langue = "ar", stock = 3, categorie_id = 4)  ⚙ (result: status = "awaiting_user_confirmation", similar_existing_books = [])
Assistant: "سأضيف: **ذاكرة الجبل** (عربي)، 3 نسخ، فئة **روايات**، مدة الإعارة القصوى 14 يوماً. يمكنك إضافة صورة الغلاف لاحقاً. هل أؤكد؟"

Admin: "زيد تصويرة ل ذاكرة الجبل"
⚙ (function call find_cover_images: book_id = 41)  ⚙ (result: status = "shown_to_admin", count = 4)
Assistant: "لقيت 4 أغلفة، كاينين تحت مرقمين. أشمن رقم بغيتي؟"

Admin: "Je choisis la couverture n°2"
⚙ (function call prepare_set_cover: book_id = 41, choice = 2)
Assistant: "Je mets la couverture n°2 (Open Library) sur **ذاكرة الجبل** ? Je confirme ?"

Admin: "jib lia info dyal LangGraph4j"
⚙ (function call find_book_info: book_id = 52, langue = "fr")  ⚙ (result: status = "shown_to_admin", choices: description 3, resume 2, nombre_pages 2)
Assistant: "Lqit les infos dyal **LangGraph4j** f Google Books w Open Library. Kayninn ta7t, mrqmin: 3 descriptions (wa7da ktbha l-IA mn les sources, khassha t-tverifa), 2 résumés, w 2 dyal les pages. Chmen ra9m bghiti l kol wa7d?"

Admin: "Je choisis : description n°1, résumé n°2, pages n°1"
⚙ (function call prepare_book_info: book_id = 52, description = 1, resume = 2, nombre_pages = 1)  ⚙ (result: status = "awaiting_user_confirmation")
Assistant: "Je mets sur **LangGraph4j** : la description n°1 (Google Books), le résumé n°2 (IA, à vérifier) et **108 pages**. Je confirme ?"

Admin: "Change la durée max de ذاكرة الجبل à 21 jours"
⚙ (function call prepare_update_book: book_id = 41, max_borrow_days = 21)  ⚙ (result: status = "awaiting_user_confirmation", changes: max_borrow_days 14 → 21)
Assistant: "Je modifie **ذاكرة الجبل** : durée maximale **14 → 21 jours**. Je confirme ?"

Admin: "Nadia rj3at ذاكرة الجبل"
⚙ (function call list_loans: book_id = 41)  ⚙ (function call prepare_mark_returned: loan_id = 9)  ⚙ (result: status = "awaiting_user_confirmation", days_late = 0)
Assistant: "J'enregistre le retour de **ذاكرة الجبل** par **Nadia B.** (à l'heure). L'exemplaire revient au stock. Je confirme ?"

Admin: "Archive le compte de Karim"
⚙ (function call find_reader: name = "Karim")  ⚙ (function call prepare_archive_reader: reader_id = 31)  ⚙ (result: status = "awaiting_user_confirmation", unreturned_loans_kept = 1)
Assistant: "J'archive le compte de **Karim T.** : il ne pourra plus se connecter (réactivable). Il a encore 1 livre non rendu, le prêt est conservé. Je confirme ?"

Admin: "7ayed Le Jardin des Brumes"  (VERIFIED FACTS: NOT IN THE CATALOGUE, closest: "Les Brumes du Sud")
Assistant: "Ma kaynch **Le Jardin des Brumes** f l-catalogue. L-ktab li 9rib lih: **Les Brumes du Sud**. Wach hada li bghiti t7ayed?"
EX;
    }
}
