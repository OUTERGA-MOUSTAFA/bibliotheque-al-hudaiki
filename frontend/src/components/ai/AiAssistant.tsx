'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslations } from 'next-intl';
import { Bot, Loader2, Mic, RotateCcw, Send, Sparkles, Square, Trash2, X } from 'lucide-react';
import { useAuth } from '@/hooks/useAuth';
import { apiErrorMessage } from '@/lib/api';
import {
  assistantEnabled, fetchConversation, markActionDone, resetConversation, sendToAssistant, sendVoiceToAssistant,
  type AssistantBook, type AssistantReply, type ChatMessage,
} from '@/lib/assistant';
import PublicBookModal from '@/components/books/PublicBookModal';
import type { Book } from '@/types';
import AssistantMessage from './AssistantMessage';
import { useSpeech, useVoiceRecorder } from './useVoice';

const MAX_LENGTH = 1000;
// Au-delà, un appui long sur le micro est un « maintenir pour parler » : relâcher envoie
const HOLD_MS = 450;
const tempId = () => `tmp-${Math.random().toString(36).slice(2)}`;
const clock = (s: number) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;

export default function AiAssistant() {
  const t = useTranslations('assistant');
  const { user, isAuthenticated, isAdmin, loading: authLoading } = useAuth();
  const [enabled, setEnabled] = useState(false);
  const [open, setOpen] = useState(false);
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [loadedFor, setLoadedFor] = useState<number | null>(null);
  const [loadingHistory, setLoadingHistory] = useState(false);
  const [input, setInput] = useState('');
  const [sending, setSending] = useState(false);
  const [bookOpen, setBookOpen] = useState<Book | null>(null);
  // Réponse longue (recherche, plusieurs vérifications) : on le dit au lieu de laisser un simple « … »
  const [slow, setSlow] = useState(false);
  const scrollRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLTextAreaElement>(null);
  const pressStart = useRef(0);
  const { speak, stopSpeaking, speakingId, supported: canSpeak } = useSpeech();

  const userId = user?.id ?? null;

  // Assistant affiché seulement si l'API l'a activé (clé Gemini présente)
  useEffect(() => {
    if (!isAuthenticated) return;
    let cancelled = false;
    assistantEnabled().then((ok) => { if (!cancelled) setEnabled(ok); });
    return () => { cancelled = true; };
  }, [isAuthenticated]);

  // Changement de compte : la conversation affichée est oubliée
  if (userId !== loadedFor && !open) {
    setLoadedFor(userId);
    setMessages([]);
  }

  // À l'ouverture, on reprend la conversation gardée par le serveur (même sur un autre appareil)
  const openPanel = async () => {
    setOpen(true);
    if (loadedFor === userId && messages.length) return;
    setLoadedFor(userId);
    setLoadingHistory(true);
    try {
      setMessages(await fetchConversation());
    } catch {
      /* conversation indisponible : on repart d'une page blanche */
    } finally {
      setLoadingHistory(false);
    }
  };

  useEffect(() => {
    if (!sending) return;
    const timer = setTimeout(() => setSlow(true), 8000);
    return () => { clearTimeout(timer); setSlow(false); };
  }, [sending]);

  useEffect(() => {
    scrollRef.current?.scrollTo({ top: scrollRef.current.scrollHeight, behavior: 'smooth' });
  }, [messages, sending, open]);

  useEffect(() => {
    if (!open) return;
    inputRef.current?.focus();
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape' && !bookOpen) setOpen(false); };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [open, bookOpen]);

  // Remplace le message provisoire par la question et la réponse enregistrées
  const applyReply = useCallback((placeholderId: string, reply: AssistantReply, voice: boolean) => {
    setMessages((all) => [...all.filter((m) => m.id !== placeholderId), ...reply.messages]);
    // Question posée à la voix : la réponse est lue à voix haute (comme une conversation)
    if (voice && canSpeak) speak(reply.messages[1].id, reply.reply);
  }, [canSpeak, speak]);

  const fail = (placeholderId: string, err: unknown) =>
    setMessages((m) => [
      ...m.map((x) => (x.id === placeholderId ? { ...x, pending: false } : x)),
      { id: tempId(), role: 'assistant', content: apiErrorMessage(err, t('error')), error: true },
    ]);

  const ask = useCallback(async (text: string) => {
    const message = text.trim().slice(0, MAX_LENGTH);
    if (!message || sending) return;
    stopSpeaking();

    const id = tempId();
    setMessages((m) => [...m, { id, role: 'user', content: message, pending: true }]);
    setInput('');
    setSending(true);
    try {
      applyReply(id, await sendToAssistant(message), false);
    } catch (err) {
      fail(id, err);
    } finally {
      setSending(false);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [sending, applyReply, stopSpeaking]);

  const sendVoice = useCallback(async (audio: Blob) => {
    const id = tempId();
    setMessages((m) => [...m, { id, role: 'user', content: t('voice_transcribing'), vocal: true, pending: true }]);
    setSending(true);
    try {
      applyReply(id, await sendVoiceToAssistant(audio), true);
    } catch (err) {
      fail(id, err);
    } finally {
      setSending(false);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [applyReply, t]);

  const recorder = useVoiceRecorder(sendVoice);
  const recording = recorder.state === 'recording';

  // Micro : appui long = maintenir pour parler (relâcher envoie) ; appui court = enregistrement
  // verrouillé avec boutons Envoyer / Annuler
  const micDown = (e: React.PointerEvent) => {
    e.preventDefault();
    if (sending) return;
    stopSpeaking();
    pressStart.current = Date.now();
    recorder.start();
  };
  const micUp = () => {
    if (recording && Date.now() - pressStart.current >= HOLD_MS) recorder.stop(true);
  };

  const markDone = (messageId: string, index: number, result: 'ok' | 'rejected') => {
    setMessages((all) => all.map((m) => (m.id === messageId ? { ...m, done: { ...m.done, [index]: result } } : m)));
    markActionDone(messageId, index, result);
  };

  const newChat = async () => {
    stopSpeaking();
    setMessages([]);
    await resetConversation().catch(() => {});
  };

  // Fiche du livre (avis, favoris…) : la carte de l'assistant contient l'essentiel du livre
  const openBook = (b: AssistantBook) => setBookOpen({
    id: b.id, titre: b.titre, slug: b.slug, image: b.image ?? undefined, langue: b.langue, stock: b.stock,
    statut: b.statut, max_borrow_days: b.max_borrow_days, note_moyenne: 0, nb_favoris: 0, nb_emprunts: 0,
  });

  if (authLoading || !isAuthenticated || !enabled) return null;

  const suggestions = isAdmin
    ? [t('suggest_admin_requests'), t('suggest_admin_late'), t('suggest_admin_stats'), t('suggest_admin_out_of_stock')]
    : [t('suggest_recommend'), t('suggest_available_ar'), t('suggest_my_loans'), t('suggest_my_requests')];

  return (
    <>
      {!open && (
        <button
          type="button"
          onClick={openPanel}
          className="fixed bottom-5 end-5 z-50 flex items-center gap-2 rounded-full bg-brand-600 ps-4 pe-5 py-3 text-white shadow-lg hover:bg-brand-700 focus:outline-none focus:ring-4 focus:ring-brand-300"
          aria-label={t('open')}
        >
          <Sparkles size={20} /> <span className="text-sm font-semibold hidden sm:inline">{t('name')}</span>
        </button>
      )}

      {open && (
        <section
          role="dialog"
          aria-label={t('name')}
          className="fixed z-50 inset-0 sm:inset-auto sm:bottom-5 sm:end-5 sm:w-[400px] sm:h-[620px] sm:max-h-[calc(100vh-2.5rem)] flex flex-col bg-white sm:rounded-2xl shadow-2xl border border-stone-200 overflow-hidden"
        >
          <header className="flex items-center gap-3 px-4 py-3 bg-night text-white">
            <div className="w-9 h-9 rounded-full bg-brand-600 flex items-center justify-center"><Bot size={20} /></div>
            <div className="flex-1 min-w-0">
              <p className="text-sm font-bold">{t('name')}</p>
              <p className="text-[11px] text-stone-300 truncate">{isAdmin ? t('subtitle_admin') : t('subtitle_reader')}</p>
            </div>
            {!!messages.length && (
              <button type="button" onClick={newChat} className="p-2 rounded-full hover:bg-white/10" aria-label={t('new_chat')} title={t('new_chat')}>
                <RotateCcw size={16} />
              </button>
            )}
            <button type="button" onClick={() => { stopSpeaking(); recorder.stop(false); setOpen(false); }} className="p-2 rounded-full hover:bg-white/10" aria-label={t('close')}>
              <X size={18} />
            </button>
          </header>

          <div ref={scrollRef} className="flex-1 overflow-y-auto p-4 space-y-4" aria-live="polite">
            {loadingHistory && <div className="flex justify-center py-6"><Loader2 className="animate-spin text-brand-600" /></div>}

            {!loadingHistory && !messages.length && (
              <div className="space-y-3">
                <p className="text-sm text-stone-700">{t('welcome', { name: user?.prenom ?? '' })}</p>
                <p className="text-xs text-stone-500">{t('voice_hint')}</p>
                <div className="flex flex-wrap gap-2">
                  {suggestions.map((s) => (
                    <button key={s} type="button" onClick={() => ask(s)} className="rounded-full border border-stone-200 bg-stone-50 px-3 py-1.5 text-xs font-medium text-stone-700 hover:bg-brand-50 hover:border-brand-200">
                      {s}
                    </button>
                  ))}
                </div>
              </div>
            )}

            {messages.map((m) => (
              <AssistantMessage
                key={m.id}
                message={m}
                isAdmin={isAdmin}
                onAsk={ask}
                onOpenBook={openBook}
                onActionDone={(i, r) => markDone(m.id, i, r)}
                onNavigate={() => { if (window.innerWidth < 640) setOpen(false); }}
                speaking={speakingId === m.id}
                onSpeak={canSpeak ? () => (speakingId === m.id ? stopSpeaking() : speak(m.id, m.content)) : undefined}
              />
            ))}

            {sending && (
              <div className="flex items-center gap-2 text-xs text-stone-500">
                <Loader2 size={14} className="animate-spin" /> {slow ? t('thinking_slow') : t('thinking')}
              </div>
            )}
          </div>

          {(recorder.state === 'denied' || recorder.state === 'unsupported') && (
            <p className="px-3 pt-2 text-xs text-coral-700">{recorder.state === 'denied' ? t('mic_denied') : t('mic_unsupported')}</p>
          )}

          {recording ? (
            // Enregistrement en cours : durée, Annuler, Envoyer (comme WhatsApp)
            <div className="border-t border-stone-200 p-3 flex items-center gap-3">
              <button type="button" onClick={() => recorder.stop(false)} className="w-10 h-10 rounded-xl text-coral-600 hover:bg-coral-50 flex items-center justify-center" aria-label={t('voice_cancel')}>
                <Trash2 size={18} />
              </button>
              <div className="flex-1 flex items-center gap-2 text-sm text-stone-700">
                <span className="w-2.5 h-2.5 rounded-full bg-coral-500 animate-pulse" aria-hidden />
                <span className="font-mono tabular-nums">{clock(recorder.seconds)}</span>
                <span className="text-xs text-stone-500 truncate">{t('voice_recording')}</span>
              </div>
              <button type="button" onClick={() => recorder.stop(true)} className="w-10 h-10 rounded-xl bg-brand-600 text-white flex items-center justify-center hover:bg-brand-700" aria-label={t('voice_send')}>
                <Send size={18} className="rtl:-scale-x-100" />
              </button>
            </div>
          ) : (
            <form onSubmit={(e) => { e.preventDefault(); ask(input); }} className="border-t border-stone-200 p-3 flex items-end gap-2">
              <textarea
                ref={inputRef}
                value={input}
                onChange={(e) => setInput(e.target.value)}
                onKeyDown={(e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); ask(input); } }}
                maxLength={MAX_LENGTH}
                rows={1}
                placeholder={t('placeholder')}
                aria-label={t('placeholder')}
                className="flex-1 resize-none max-h-32 rounded-xl border border-stone-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500"
              />
              {input.trim() || !recorder.supported ? (
                <button
                  type="submit"
                  disabled={sending || !input.trim()}
                  className="shrink-0 w-10 h-10 rounded-xl bg-brand-600 text-white flex items-center justify-center hover:bg-brand-700 disabled:opacity-50"
                  aria-label={t('send')}
                >
                  <Send size={18} className="rtl:-scale-x-100" />
                </button>
              ) : (
                <button
                  type="button"
                  disabled={sending}
                  onPointerDown={micDown}
                  onPointerUp={micUp}
                  onContextMenu={(e) => e.preventDefault()}
                  className="shrink-0 w-10 h-10 rounded-xl bg-brand-600 text-white flex items-center justify-center hover:bg-brand-700 disabled:opacity-50 touch-none select-none"
                  aria-label={t('voice_start')}
                  title={t('voice_start')}
                >
                  <Mic size={18} />
                </button>
              )}
            </form>
          )}
          {speakingId && (
            <button type="button" onClick={stopSpeaking} className="mx-3 mb-1 inline-flex items-center justify-center gap-1 text-[11px] text-brand-700">
              <Square size={10} /> {t('stop_reading')}
            </button>
          )}
          <p className="px-3 pb-2 text-[10px] text-stone-400 text-center">{t('disclaimer')}</p>
        </section>
      )}

      <PublicBookModal book={bookOpen} isOpen={!!bookOpen} onClose={() => setBookOpen(null)} onRefresh={() => {}} />
    </>
  );
}
