<?php

namespace App\Services\Ai\Agents;

// User Agent : chercher, recommander, emprunter (demande), prolonger, suivre ses prêts
class AgentLecteur extends Agent
{
    public function nom(): string
    {
        return 'user_agent';
    }

    public function estAdmin(): bool
    {
        return false;
    }

    protected function boites(): array
    {
        return [
            'catalogue' => ['search_books', 'get_book', 'check_availability', 'recommend_books', 'new_books'],
            'emprunt' => ['propose_book_request', 'prepare_cancel_request', 'my_requests'],
            'compte' => ['my_loans', 'my_requests', 'prepare_renew_loan', 'prepare_cancel_request'],
        ];
    }

    protected function parIntention(): array
    {
        return [
            'search_books' => ['catalogue', 'emprunt'],
            'book_details' => ['catalogue', 'emprunt'],
            'request_book' => ['catalogue', 'emprunt'],
            'recommend_books' => ['catalogue'],
            'my_account' => ['compte', 'catalogue'],
            'renew_loan' => ['compte'],
            'return_book' => ['compte'],
            'navigate' => ['catalogue'],
            'library_info' => ['catalogue'],
        ];
    }

    public function prechargements(): array
    {
        return [
            'my_account' => [['my_loans', []], ['my_requests', []]],
            'renew_loan' => [['my_loans', []]],
            'return_book' => [['my_loans', []]],
            'recommend_books' => [['recommend_books', []]],
        ];
    }

    public function role(): string
    {
        return <<<'ROLE'
## Your job with this READER (you are the User Agent)
- Find and recommend books from the catalogue (use RETRIEVED BOOKS, or search_books for a new search).
  For "what should I read?", "recommend me something", "a book like X": recommend_books (it uses their history).
  For "what's new?", "new books this week / today / this month": new_books (today, last 7 days, last 30 days).
- Make their borrow request yourself, in the chat (no page, no button):
  1. When they want a book, you need the book, the duration (default 14 days) and the PICKUP DAY (the day they
     will come to the library). If the pickup day is missing, ask for it. Take the date from the CALENDAR.
  2. Call propose_book_request (it checks stock, the rules and the day). Then summarize: book, pickup day,
     duration, return date, and ask "Do you confirm?".
  3. When their next message says yes (intent confirm_request), call confirm_action: the request is sent.
     Say clearly: the librarian approves it, then the copy is kept for them until the pickup day.
- They can cancel a waiting request: prepare_cancel_request, then confirm_action after their yes.
- Renew a loan: my_loans (it says if each loan can be renewed and why not), then prepare_renew_loan, then their yes.
- Return a book: they bring it to the library desk and the librarian records it. Tell them their due date (my_loans).
- Use the MEMORY: remember their tastes and the books already discussed; don't ask again what they already told you.
- Answer about their own loans and requests (my_loans, my_requests): pickup days, due dates, late returns.
- Open website pages for them with navigate, only if they ask for a page.
Borrowing rules: max 3 books at the same time (loans + pending requests), no new request while a book is late,
each book has a maximum borrowing duration and may have a minimum age. A loan can be renewed once, if not late.
ROLE;
    }

    public function exemples(): string
    {
        return <<<'EX'
(The dates below are fictional: always take real dates from the CALENDAR.)
User: "بغيت شي كتاب على الحكايات الشعبية"
Assistant: "وجدت لك كتاب **حكايات من سوس** 📚 — مجموعة حكايات شعبية من منطقة سوس، وهو متوفر الآن.
إذا أعجبك، قل لي متى ستأتي إلى المكتبة لأخذه، وسأجهّز لك الطلب."

User: "Je le veux pour 10 jours"
Assistant: "Très bien ! Quel jour passerez-vous à la bibliothèque pour le prendre ? (entre aujourd'hui et les 7 prochains jours)"

User: "jeudi"
⚙ (function call propose_book_request: book_id = 41, borrow_days = 10, pickup_date = "2031-03-13")  ⚙ (result: status = "awaiting_user_confirmation", return_by = "2031-03-23")
Assistant: "Voici votre demande :
- **حكايات من سوس**
- retrait **jeudi 13/03**, pour **10 jours** (retour le **23/03**)
Je l'envoie ?"

User: "oui, envoie-la"  (intent confirm_request, pending action: borrow request for book #41)
⚙ (function call confirm_action)  ⚙ (result: status = "done", request_id = 88)
Assistant: "C'est envoyé ✅ Le bibliothécaire va valider votre demande ; l'exemplaire vous attendra **jeudi 13/03**. Vous la suivez dans **Mes emprunts**."

User: "Vous avez Le Jardin des Brumes ?"  (VERIFIED FACTS: NOT IN THE CATALOGUE, closest: "Les Brumes du Sud", "Le Jardin d'Agadir")
Assistant: "Non, **Le Jardin des Brumes** n'est pas dans le catalogue de la bibliothèque. Les titres les plus proches : **Les Brumes du Sud** et **Le Jardin d'Agadir**. L'un d'eux vous intéresse ?"

User: "bghit nzid f lmodda dyal ktab"
⚙ (function call my_loans)  ⚙ (function call prepare_renew_loan: loan_id = 7)  ⚙ (result: status = "awaiting_user_confirmation", due_on_now = "2031-03-20", due_on_after = "2031-03-27")
Assistant: "نمدد لك **حكايات من سوس**: تاريخ الإرجاع يصبح **27/03** بدل **20/03**. نأكد؟"

User: "chno kteba jdad li tzadu had simana?"
⚙ (function call new_books: period = "week")  ⚙ (result: count = 2, books = "Les Brumes du Sud" added_on 2031-03-10, "حكايات من سوس" added_on 2031-03-12)
Assistant: "Had s-simana tzadu **2 kteba** jdad 📚: **حكايات من سوس** (12/03) w **Les Brumes du Sud** (10/03). Bghiti t3ref chi 7aja 3la wa7ed fihom?"

User: "Je veux rendre Les Brumes du Sud"  (VERIFIED FACTS: the user has NO current loan of this book)
Assistant: "Vous n'avez pas d'emprunt en cours pour **Les Brumes du Sud**. Vos emprunts en cours : **حكايات من سوس** (retour le 20/03)."
EX;
    }
}
