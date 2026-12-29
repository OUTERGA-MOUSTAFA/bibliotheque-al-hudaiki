import type { UserPhoto } from '@/lib/auth';
export interface Category {
  id: number;
  nom: string; // dans la langue de la requête
  nom_fr?: string | null;
  nom_ar?: string | null;
  slug: string;
  visuel?: string;
  description?: string;
  description_fr?: string | null;
  description_ar?: string | null;
  books_count?: number;
  statut?: 'actif' | 'archive';
}

export interface Book {
  id: number;
  titre: string;
  slug: string;
  description?: string;
  resume?: string;
  image?: string;
  nombre_pages?: number;
  langue: string;
  stock: number;
  statut: 'disponible' | 'emprunte' | 'archive';
  themes?: string[];
  personnes?: string[];
  lieux?: string[];
  periodes?: string[];
  note_moyenne: number;
  nb_favoris: number;
  nb_emprunts: number;
  categorie?: Category;
  reviews?: Review[];
  max_borrow_days: number;
  age_restriction?: number;
  created_at?: string;
  updated_at?: string;
  // Arrivé ces 7 derniers jours (calculé par l'API)
  est_nouveau?: boolean;
}

export interface Review {
  id: number;
  note: number;
  commentaire?: string;
  created_at: string;
  user_id?: number;
  // Public : prénom et initiale du nom (« B. »), avatar dessiné seulement (jamais une photo envoyée)
  user: { nom: string; prenom: string; photo?: UserPhoto | null } | null;
}

export interface Sponsor {
  id: number;
  nom: string;
  logo: string;
  lien_externe: string;
  ordre: number;
}

// Journal de l'assistant IA (admin) : une trace par message, sans le texte du message
export interface AiTrace {
  id: number;
  created_at: string;
  user: string | null;
  agent: 'user_agent' | 'admin_agent';
  intent: string | null;
  langue: string | null;
  outils: { tool: string; status: string; server: boolean }[];
  corrections: string[];
  echecs: string[];
  secours: boolean;
  action_executee: boolean;
  erreur: string | null;
  temps: Record<string, number>;
  ms: number;
}
export interface AiTraceStats {
  jours: number;
  messages: number;
  par_agent: Partial<Record<'user_agent' | 'admin_agent', number>>;
  ms_moyen: number;
  ms_p95: number;
  corriges: number;
  taux_corriges: number;
  taux_secours: number;
  erreurs: number;
  actions: number;
  corrections: Record<string, number>;
  intentions: Record<string, number>;
  outils: Record<string, number>;
}
export interface PaginatedResponse<T> {
  data: T[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}
// Réponse de GET /books/{slug} : le livre + infos propres au lecteur connecté
export interface BookDetails extends Book {
  is_favorited: boolean;
  can_review: boolean;
  my_review: (Review & { user_id: number }) | null;
  // Les 30 avis les plus récents ; reviews_count = le vrai total
  reviews: (Review & { user_id: number })[];
  reviews_count?: number;
}

export interface ContactMessage {
  id: number;
  nom: string;
  email: string;
  sujet: string;
  message: string;
  lu: boolean;
  created_at: string;
}

// ── Admin ──
export interface AdminUser {
  id: number;
  nom: string;
  prenom: string;
  email: string;
  telephone?: string;
  statut: 'actif' | 'archive';
  created_at: string;
  roles?: { name: string }[];
}

export interface AdminLoan {
  id: number;
  lecteur: { id: number; nom: string; prenom: string; photo?: UserPhoto | null; telephone?: string } | null;
  livre: { id: number; titre: string; image?: string } | null;
  date_pret: string;
  date_retour_prevue: string;
  jours_retard: number;
  a_retirer: boolean; // réservé, pas encore retiré à la bibliothèque
  annule_apres: string | null; // annulé automatiquement après ce jour s'il n'est pas retiré
}

export interface DashboardData {
  stats: {
    total_books: number;
    available_books: number;
    active_loans: number;
    late_loans: number;
    total_users: number;
    archived_users: number;
  };
  recent_loans: {
    id: number;
    created_at: string;
    date_retour_reelle?: string | null;
    user?: { nom: string; prenom: string } | null;
    book?: { titre: string } | null;
  }[];
}

// ── Bannière de la page d'accueil (hero) ──
export type HeroModele = 'classique' | 'carrousel' | 'image' | 'eventail';

export interface HeroReglages {
  modele: HeroModele;
  defilement: number; // secondes
  afficher_stats: boolean;
}

// Version publique : textes déjà dans la langue de la page
export interface HeroSlide {
  id: number;
  image: string;
  lien: string | null;
  badge: string | null;
  titre: string | null;
  sous_titre: string | null;
  bouton: string | null;
}

// Version admin : les deux langues
export interface AdminHeroSlide {
  id: number;
  image: string;
  lien: string | null;
  ordre: number;
  actif: boolean;
  badge_fr: string | null;
  badge_ar: string | null;
  titre_fr: string | null;
  titre_ar: string | null;
  sous_titre_fr: string | null;
  sous_titre_ar: string | null;
  bouton_fr: string | null;
  bouton_ar: string | null;
}

export interface HeroData {
  reglages: HeroReglages;
  slides: HeroSlide[];
}

// Demande d'emprunt faite via l'assistant IA (validée par l'admin)
export interface LoanRequest {
  id: number;
  statut: 'en_attente' | 'approuvee' | 'refusee' | 'annulee' | 'expiree';
  borrow_days: number;
  date_retrait: string | null; // jour où le lecteur viendra chercher le livre
  motif_refus: string | null;
  created_at: string;
  decided_at: string | null;
  book: { id: number; titre: string; slug: string; image?: string; stock: number; statut: string } | null;
  lecteur?: { id: number; nom: string; prenom: string; photo?: UserPhoto | null; telephone?: string } | null;
}
