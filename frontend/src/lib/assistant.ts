import { api } from '@/lib/api';

// Assistant IA : la conversation est gardée par l'API (mémoire par utilisateur), le navigateur
// n'envoie que le nouveau message, tapé ou vocal.

export interface AssistantBook {
  id: number;
  titre: string;
  slug: string;
  image?: string | null;
  langue: string;
  stock: number;
  statut: 'disponible' | 'emprunte' | 'archive';
  max_borrow_days: number;
  categorie?: string | null;
}

export type AssistantAction =
  | { type: 'navigate'; page: string; path: string }
  // Demande envoyée par l'agent après le « oui » du lecteur (carte d'information, sans bouton d'action)
  | { type: 'request_created'; request_id: number; book_id: number; titre: string; borrow_days: number; date_retrait?: string | null }
  // Résultat RÉEL d'une action exécutée par le serveur après le « oui » (seule preuve qu'elle est faite)
  | { type: 'action_done'; action: string; label: string }
  | { type: 'action_not_done'; reason: string | null }
  // Le livre nommé n'existe pas (vérifié en base par le serveur) : titres proches à proposer
  | { type: 'book_not_found'; query: string; suggestions: string[] }
  // Couvertures trouvées par l'agent (Google Books, Open Library) : l'admin en choisit une par son numéro
  | { type: 'cover_choices'; book_id: number; titre: string; images: { n: number; url: string; source: string; label: string }[] }
  | BookInfoChoicesAction
  // Admin seulement : pourquoi un fournisseur d'IA a échoué pendant cette réponse (quota, requête refusée…)
  | { type: 'ai_notice'; secours: boolean; details: string[] };

export interface ChatMessage {
  id: string;
  role: 'user' | 'assistant';
  content: string;
  vocal?: boolean;
  books?: AssistantBook[];
  actions?: AssistantAction[];
  // Boutons déjà utilisés (confirmé, approuvé…) : clé = index de l'action
  done?: Record<string, 'ok' | 'rejected'>;
  error?: boolean;
  pending?: boolean; // message affiché avant la réponse du serveur
}

export interface AssistantReply {
  reply: string;
  intent: string;
  books: AssistantBook[];
  actions: AssistantAction[];
  transcript: string | null;
  messages: [ChatMessage, ChatMessage]; // la question et la réponse, telles qu'enregistrées
}

const TIMEOUT = 60_000;

export async function sendToAssistant(message: string): Promise<AssistantReply> {
  const { data } = await api.post<AssistantReply>('/assistant/chat', { message }, { timeout: TIMEOUT });
  return data;
}

// Message vocal : l'API le transcrit (Gemini) puis répond comme à un message écrit
export async function sendVoiceToAssistant(audio: Blob): Promise<AssistantReply> {
  const extension = audio.type.includes('wav') ? 'wav' : audio.type.includes('mp4') ? 'm4a' : audio.type.includes('ogg') ? 'ogg' : 'webm';
  const data = new FormData();
  data.append('audio', new File([audio], `message.${extension}`, { type: audio.type || 'audio/webm' }));
  const res = await api.post<AssistantReply>('/assistant/chat', data, {
    timeout: TIMEOUT,
    headers: { 'Content-Type': 'multipart/form-data' },
  });
  return res.data;
}

export async function fetchConversation(): Promise<ChatMessage[]> {
  const { data } = await api.get<{ messages: ChatMessage[] }>('/assistant/conversation');
  return data.messages ?? [];
}

export async function resetConversation(): Promise<void> {
  await api.delete('/assistant/conversation');
}

// Retient côté serveur qu'un bouton a été utilisé (il reste « fait » sur tous les appareils)
export function markActionDone(messageId: string, index: number, result: 'ok' | 'rejected') {
  return api.patch(`/assistant/messages/${messageId}/done`, { index, result }).catch(() => {});
}

export async function assistantEnabled(): Promise<boolean> {
  try {
    const { data } = await api.get<{ enabled: boolean }>('/assistant/status');
    return data.enabled;
  } catch {
    return false;
  }
}

// Infos d'un livre trouvées par l'agent de l'admin (Google Books, Open Library, IA), à choisir puis confirmer
export type BookInfoChoicesAction = {
  type: 'book_info_choices';
  book_id: number;
  titre: string;
  actuel: { description: string | null; resume: string | null; nombre_pages: number | null };
  choix: Record<'description' | 'resume' | 'nombre_pages', { n: number; valeur: string | number; source: string }[]>;
  sources: { source: string; titre: string; auteurs: string[]; annee: string | null }[];
};
