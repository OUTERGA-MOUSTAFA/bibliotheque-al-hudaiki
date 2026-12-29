'use client';

import { BookInfoChoices } from './BookInfoChoices';
import Image from 'next/image';
import { useLocale, useTranslations } from 'next-intl';
import { ArrowUpRight, Check, Mic, Volume2, Square, Hourglass, CalendarDays, CircleCheck, CircleAlert, Wrench, SearchX } from 'lucide-react';
import { useRouter } from '@/navigation';
import type { AssistantAction, AssistantBook, ChatMessage } from '@/lib/assistant';
import SimpleMarkdown from './SimpleMarkdown';

type Props = {
  message: ChatMessage;
  isAdmin: boolean;
  onAsk: (text: string) => void;
  onOpenBook: (book: AssistantBook) => void;
  onNavigate: () => void;
  speaking?: boolean;
  onSpeak?: () => void;
};

export default function AssistantMessage({ message, isAdmin, onAsk, onOpenBook, onNavigate, speaking, onSpeak }: Props) {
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
        <ActionCard key={i} action={action} onNavigate={onNavigate} onAsk={onAsk} />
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

// Les actions (demande, approbation, ajout de livre…) sont faites par l'agent après un « oui » dans la
// conversation : plus de bouton Confirmer / Approuver ici. Restent : ouvrir une page, et la carte
// d'information d'une demande envoyée. Les anciennes cartes à boutons de l'historique ne s'affichent plus.
function ActionCard({ action, onNavigate, onAsk }: { action: AssistantAction; onNavigate: () => void; onAsk: (text: string) => void }) {
  const t = useTranslations('assistant');
  const locale = useLocale();
  const router = useRouter();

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

  // Demande envoyée par l'agent après le « oui » du lecteur
  if (action.type === 'request_created') {
    const jour = action.date_retrait
      ? new Intl.DateTimeFormat(locale === 'ar' ? 'ar-MA' : 'fr-FR', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' })
        .format(new Date(`${action.date_retrait}T00:00:00Z`))
      : null;
    return (
      <div className="w-full rounded-xl border border-brand-200 bg-brand-50/60 p-3 text-sm space-y-1">
        <p className="flex items-center gap-1.5 font-semibold text-brand-700"><Check size={16} /> {t('request_sent')}</p>
        <p className="text-stone-800 truncate">{action.titre} · {t('days_count', { count: action.borrow_days })}</p>
        {jour && <p className="flex items-center gap-1 text-xs text-stone-700"><CalendarDays size={12} /> {t('pickup_on', { date: jour })}</p>}
        <p className="flex items-center gap-1 text-xs text-stone-500"><Hourglass size={12} /> {t('needs_admin')}</p>
      </div>
    );
  }

  // Vérifié en base par le serveur : ce livre n'est pas dans le catalogue. Un clic sur un titre proche le demande.
  if (action.type === 'book_not_found') {
    return (
      <div className="w-full rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm space-y-2">
        <p className="flex items-start gap-1.5 font-semibold text-amber-800">
          <SearchX size={16} className="shrink-0 mt-0.5" />
          <span>{t('not_found', { title: action.query })}</span>
        </p>
        {action.suggestions.length > 0 && (
          <div className="flex flex-wrap gap-1.5">
            {action.suggestions.map((titre) => (
              <button
                key={titre}
                type="button"
                onClick={() => onAsk(t('ask_about', { title: titre }))}
                className="rounded-full border border-amber-300 bg-white px-2.5 py-1 text-xs text-stone-800 hover:bg-amber-100"
              >
                {titre}
              </button>
            ))}
          </div>
        )}
      </div>
    );
  }

  // Carte construite par le serveur à partir du vrai résultat : c'est elle qui fait foi, pas le texte du modèle
  if (action.type === 'action_done') {
    return (
      <div className="w-full rounded-xl border border-brand-200 bg-brand-50 px-3 py-2 text-sm flex items-start gap-2" role="status">
        <CircleCheck size={18} className="text-brand-600 shrink-0 mt-0.5" />
        <p className="min-w-0">
          <span className="font-semibold text-brand-700">{t.has(`done.${action.action}`) ? t(`done.${action.action}`) : t('done.default')}</span>
          {action.label && <span className="text-stone-700"> — <bdi>{action.label}</bdi></span>}
        </p>
      </div>
    );
  }

  // Choix d'une couverture : un clic envoie « Je choisis la couverture n°X » dans la conversation,
  // puis l'agent prépare et demande confirmation (rien ne change avant le « oui »)
  if (action.type === 'book_info_choices') {
    return <BookInfoChoices action={action} onAsk={onAsk} />;
  }

  if (action.type === 'cover_choices') {
    return (
      <div className="w-full rounded-xl border border-stone-200 bg-white p-3 space-y-2">
        <p className="text-xs font-semibold text-stone-700 truncate">{t('covers_for', { title: action.titre })}</p>
        <div className="grid grid-cols-3 gap-2">
          {action.images.map((img) => (
            <button
              key={img.n}
              type="button"
              onClick={() => onAsk(t('pick_cover', { n: img.n }))}
              className="group relative aspect-[2/3] rounded-lg overflow-hidden border border-stone-200 bg-stone-100 hover:ring-2 hover:ring-brand-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
              aria-label={`${t('pick_cover', { n: img.n })} — ${img.label} (${img.source})`}
              title={`${img.label} · ${img.source}`}
            >
              <Image src={img.url} alt="" fill sizes="120px" unoptimized referrerPolicy="no-referrer" className="object-cover" />
              <span className="absolute top-1 start-1 min-w-6 h-6 px-1 rounded-full bg-brand-600 text-white text-xs font-bold flex items-center justify-center shadow">{img.n}</span>
              <span className="absolute inset-x-0 bottom-0 bg-black/55 text-[9px] text-white px-1 py-0.5 truncate">{img.source}</span>
            </button>
          ))}
        </div>
        <p className="text-[11px] text-stone-500">{t('covers_hint')}</p>
      </div>
    );
  }

  if (action.type === 'ai_notice') {
    return (
      <details className="w-full rounded-xl border border-stone-200 bg-stone-50 px-3 py-2 text-[11px] text-stone-600">
        <summary className="cursor-pointer select-none flex items-center gap-1.5 font-medium">
          <Wrench size={13} className="shrink-0" />
          {t(action.secours ? 'notice_backup' : 'notice_title')}
        </summary>
        <ul className="mt-1.5 space-y-1 font-mono break-words" dir="ltr">
          {action.details.map((d, i) => <li key={i}>{d}</li>)}
        </ul>
      </details>
    );
  }

  if (action.type === 'action_not_done') {
    return (
      <div className="w-full rounded-xl border border-coral-200 bg-coral-50 px-3 py-2 text-sm flex items-start gap-2" role="status">
        <CircleAlert size={18} className="text-coral-600 shrink-0 mt-0.5" />
        <p className="min-w-0 text-coral-800">
          <span className="font-semibold">{t('not_done')}</span>
          {action.reason && <span> — {action.reason}</span>}
        </p>
      </div>
    );
  }

  return null;
}
