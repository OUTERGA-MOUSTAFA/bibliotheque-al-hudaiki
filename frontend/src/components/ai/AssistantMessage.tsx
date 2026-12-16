'use client';

import { useState } from 'react';
import Image from 'next/image';
import { useTranslations } from 'next-intl';
import { toast } from 'sonner';
import { ArrowUpRight, Check, Loader2, X, BookOpen, Send, Mic, Volume2, Square, Hourglass } from 'lucide-react';
import { useRouter } from '@/navigation';
import { api, apiErrorMessage } from '@/lib/api';
import type { AssistantAction, AssistantBook, ChatMessage } from '@/lib/assistant';
import SimpleMarkdown from './SimpleMarkdown';

type Props = {
  message: ChatMessage;
  isAdmin: boolean;
  onAsk: (text: string) => void;
  onOpenBook: (book: AssistantBook) => void;
  onActionDone: (index: number, result: 'ok' | 'rejected') => void;
  onNavigate: () => void;
  speaking?: boolean;
  onSpeak?: () => void;
};

export default function AssistantMessage({ message, isAdmin, onAsk, onOpenBook, onActionDone, onNavigate, speaking, onSpeak }: Props) {
  const t = useTranslations('assistant');
  const isUser = message.role === 'user';

  return (
    <div className={`flex flex-col gap-2 ${isUser ? 'items-end' : 'items-start'}`}>
      <div
        className={`max-w-[88%] rounded-2xl px-3.5 py-2.5 text-sm ${
          isUser
            ? `bg-brand-600 text-white rounded-ee-sm whitespace-pre-wrap ${message.pending ? 'opacity-70' : ''}`
            : message.error
              ? 'bg-coral-50 text-coral-700 rounded-es-sm'
              : 'bg-stone-100 text-stone-800 rounded-es-sm'
        }`}
      >
        {isUser ? (
          <>
            {message.vocal && <Mic size={13} className="inline me-1 -mt-0.5 opacity-80" aria-label={t('voice_message')} />}
            {message.content}
          </>
        ) : <SimpleMarkdown text={message.content} />}
      </div>

      {!isUser && !message.error && onSpeak && (
        <button type="button" onClick={onSpeak} className="-mt-1 inline-flex items-center gap-1 text-[11px] text-stone-500 hover:text-brand-700" aria-pressed={speaking}>
          {speaking ? <><Square size={11} /> {t('stop_reading')}</> : <><Volume2 size={12} /> {t('read_aloud')}</>}
        </button>
      )}

      {!!message.books?.length && (
        <div className="flex gap-2 overflow-x-auto pb-1 w-full snap-x">
          {message.books.map((book) => (
            <BookCard key={book.id} book={book} isAdmin={isAdmin} onAsk={onAsk} onOpen={onOpenBook} />
          ))}
        </div>
      )}

      {message.actions?.map((action, i) => (
        <ActionCard
          key={i}
          action={action}
          done={message.done?.[i]}
          onDone={(result) => onActionDone(i, result)}
          onNavigate={onNavigate}
        />
      ))}
    </div>
  );
}

function BookCard({ book, isAdmin, onAsk, onOpen }: { book: AssistantBook; isAdmin: boolean; onAsk: (t: string) => void; onOpen: (b: AssistantBook) => void }) {
  const t = useTranslations('assistant');
  const available = book.stock > 0 && book.statut !== 'archive';

  return (
    <div className="snap-start shrink-0 w-36 rounded-xl border border-stone-200 bg-white overflow-hidden">
      <button type="button" onClick={() => onOpen(book)} className="block w-full aspect-[3/4] relative bg-stone-100" aria-label={book.titre}>
        {book.image && <Image src={book.image} alt="" fill sizes="144px" className="object-cover" />}
      </button>
      <div className="p-2 space-y-1.5">
        <p className="text-xs font-semibold text-stone-900 line-clamp-2 min-h-8">{book.titre}</p>
        <p className={`text-[11px] font-medium ${available ? 'text-brand-700' : 'text-coral-600'}`}>
          {book.statut === 'archive' ? t('archived') : available ? t('copies_available', { count: book.stock }) : t('unavailable')}
        </p>
        {isAdmin ? (
          <button type="button" onClick={() => onAsk(t('ask_loans_of', { title: book.titre }))} className="w-full text-[11px] rounded-lg border border-stone-200 py-1 hover:bg-stone-50">
            {t('who_has_it')}
          </button>
        ) : available ? (
          <button type="button" onClick={() => onAsk(t('ask_borrow', { title: book.titre }))} className="w-full text-[11px] rounded-lg bg-brand-600 text-white py-1 hover:bg-brand-700">
            {t('request_this')}
          </button>
        ) : (
          <button type="button" onClick={() => onAsk(t('ask_similar', { title: book.titre }))} className="w-full text-[11px] rounded-lg border border-stone-200 py-1 hover:bg-stone-50">
            {t('similar_books')}
          </button>
        )}
      </div>
    </div>
  );
}

function ActionCard({ action, done, onDone, onNavigate }: { action: AssistantAction; done?: 'ok' | 'rejected'; onDone: (r: 'ok' | 'rejected') => void; onNavigate: () => void }) {
  const t = useTranslations('assistant');
  const router = useRouter();
  const [busy, setBusy] = useState(false);
  const [days, setDays] = useState(action.type === 'confirm_request' ? action.borrow_days : 0);

  const run = async (call: () => Promise<{ data: { message?: string } }>, result: 'ok' | 'rejected') => {
    setBusy(true);
    try {
      const { data } = await call();
      if (data?.message) toast.success(data.message);
      onDone(result);
    } catch (err) {
      toast.error(apiErrorMessage(err, t('action_error')));
    } finally {
      setBusy(false);
    }
  };

  if (action.type === 'navigate') {
    return (
      <button
        type="button"
        onClick={() => { router.push(action.path); onNavigate(); }}
        className="inline-flex items-center gap-1.5 rounded-full border border-brand-200 bg-brand-50 px-3 py-1.5 text-xs font-semibold text-brand-700 hover:bg-brand-100"
      >
        {t.has(`pages.${action.page}`) ? t(`pages.${action.page}`) : t('open_page')} <ArrowUpRight size={14} className="rtl:-scale-x-100" />
      </button>
    );
  }

  // Demande envoyée par l'assistant après le « oui » du lecteur
  if (action.type === 'request_created') {
    return (
      <div className="w-full rounded-xl border border-brand-200 bg-brand-50/60 p-3 text-sm space-y-1">
        <p className="flex items-center gap-1.5 font-semibold text-brand-700"><Check size={16} /> {t('request_sent')}</p>
        <p className="text-stone-800 truncate">{action.titre} · {t('days_count', { count: action.borrow_days })}</p>
        <p className="flex items-center gap-1 text-xs text-stone-500"><Hourglass size={12} /> {t('needs_admin')}</p>
        <button type="button" onClick={() => { router.push('/compte/emprunts'); onNavigate(); }} className="text-xs font-semibold text-brand-700 hover:underline">
          {t('follow_request')}
        </button>
      </div>
    );
  }

  if (action.type === 'confirm_request') {
    return (
      <div className="w-full rounded-xl border border-brand-200 bg-brand-50/60 p-3 text-sm space-y-2">
        <div className="flex items-center gap-2 font-semibold text-stone-900">
          <BookOpen size={16} className="text-brand-600 shrink-0" /> <span className="truncate">{action.titre}</span>
        </div>
        {done ? (
          <p className="flex items-center gap-1.5 text-brand-700 font-medium"><Check size={16} /> {t('request_sent')}</p>
        ) : (
          <>
            <label className="flex items-center gap-2 text-xs text-stone-600">
              {t('duration')}
              <input
                type="number"
                min={1}
                max={action.max_days}
                value={days}
                onChange={(e) => setDays(Math.min(action.max_days, Math.max(1, Number(e.target.value) || 1)))}
                className="w-16 rounded-md border border-stone-200 px-2 py-1 text-sm bg-white"
              />
              {t('days_max', { max: action.max_days })}
            </label>
            <p className="text-xs text-stone-500">{t('needs_admin')}</p>
            <button
              type="button"
              disabled={busy}
              onClick={() => run(() => api.post('/loan-requests', { book_id: action.book_id, borrow_days: days }), 'ok')}
              className="inline-flex items-center gap-1.5 rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-700 disabled:opacity-60"
            >
              {busy ? <Loader2 size={14} className="animate-spin" /> : <Send size={14} className="rtl:-scale-x-100" />} {t('confirm_request')}
            </button>
          </>
        )}
      </div>
    );
  }

  // review_request (admin)
  return (
    <div className="w-full rounded-xl border border-stone-200 bg-white p-3 text-sm space-y-2">
      <p className="text-stone-900"><span className="font-semibold">{action.lecteur}</span> → <span className="font-semibold">{action.titre}</span></p>
      <p className="text-xs text-stone-500">
        {t('days_count', { count: action.borrow_days })} · {t('copies_available', { count: action.stock })}
      </p>
      {!action.can_approve && action.reason && !done && (
        <p className="text-xs text-coral-700 bg-coral-50 rounded-md px-2 py-1">⚠️ {action.reason}</p>
      )}
      {done ? (
        <p className={`flex items-center gap-1.5 font-medium ${done === 'ok' ? 'text-brand-700' : 'text-stone-600'}`}>
          {done === 'ok' ? <><Check size={16} /> {t('approved')}</> : <><X size={16} /> {t('rejected')}</>}
        </p>
      ) : (
        <div className="flex gap-2">
          <button
            type="button"
            disabled={busy || !action.can_approve}
            onClick={() => run(() => api.post(`/admin/loan-requests/${action.request_id}/approve`), 'ok')}
            className="inline-flex items-center gap-1 rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-700 disabled:opacity-50"
          >
            {busy ? <Loader2 size={14} className="animate-spin" /> : <Check size={14} />} {t('approve')}
          </button>
          <button
            type="button"
            disabled={busy}
            onClick={() => {
              const motif = window.prompt(t('reject_reason')) ;
              if (motif === null) return;
              run(() => api.post(`/admin/loan-requests/${action.request_id}/reject`, { motif: motif.slice(0, 255) || null }), 'rejected');
            }}
            className="inline-flex items-center gap-1 rounded-lg border border-stone-200 px-3 py-1.5 text-xs font-semibold text-stone-700 hover:bg-stone-50 disabled:opacity-50"
          >
            <X size={14} /> {t('reject')}
          </button>
        </div>
      )}
    </div>
  );
}
