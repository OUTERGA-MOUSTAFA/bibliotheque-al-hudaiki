'use client';

import { useState } from 'react';
import { useTranslations } from 'next-intl';
import { ArrowRight, Loader2 } from 'lucide-react';
import { Link } from '@/navigation';
import { api } from '@/lib/api';
import BookGrid from '@/components/books/BookGrid';
import { PERIODES, type CompteNouveautes, type Periode } from '@/lib/nouveautes';
import type { Book } from '@/types';

// « Nouveautés » de l'accueil : les livres arrivés aujourd'hui, ces 7 jours ou ces 30 jours.
// La 1re période non vide est rendue par le serveur ; les autres sont chargées au clic, puis gardées.
// Rien d'arrivé en 30 jours (ou API muette) : on montre simplement les derniers livres ajoutés.
export default function NewBooks({
  compte,
  periodeInitiale,
  livresInitiaux,
}: {
  compte: CompteNouveautes | null;
  periodeInitiale: Periode | null;
  livresInitiaux: Book[];
}) {
  const t = useTranslations('home');
  const [periode, setPeriode] = useState<Periode | null>(periodeInitiale);
  const [parPeriode, setParPeriode] = useState<Partial<Record<Periode, Book[]>>>(
    periodeInitiale ? { [periodeInitiale]: livresInitiaux } : {}
  );
  const [chargement, setChargement] = useState(false);

  const choisir = (p: Periode) => {
    setPeriode(p);
    if (parPeriode[p]) return;
    setChargement(true);
    api.get('/books', { params: { nouveau: p, per_page: 8 } })
      .then(({ data }) => setParPeriode((d) => ({ ...d, [p]: data.data ?? [] })))
      .catch(() => setParPeriode((d) => ({ ...d, [p]: [] })))
      .finally(() => setChargement(false));
  };

  if (!periode || !compte) {
    if (livresInitiaux.length === 0) return null;
    return (
      <section className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 py-16">
        <h2 className="text-3xl sm:text-4xl text-night mb-10">{t('latest_books')}</h2>
        <BookGrid books={livresInitiaux} />
      </section>
    );
  }

  const livres = parPeriode[periode];

  return (
    <section className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 py-16" aria-labelledby="nouveautes-titre">
      <div className="flex flex-wrap items-end justify-between gap-4 mb-8">
        <div>
          <h2 id="nouveautes-titre" className="text-3xl sm:text-4xl text-night">{t('new_books')}</h2>
          <p className="mt-2 text-stone-600">{t('new_books_subtitle')}</p>
        </div>
        <Link
          href={`/catalogue?nouveau=${periode}`}
          className="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700 hover:text-brand-800"
        >
          {t('new_books_see_all', { count: compte[periode] })} <ArrowRight size={16} className="rtl:-scale-x-100" />
        </Link>
      </div>

      <div role="tablist" aria-label={t('new_books')} className="flex flex-wrap gap-2 mb-8">
        {PERIODES.map((p) => {
          const actif = p === periode;
          const vide = compte[p] === 0;
          return (
            <button
              key={p}
              type="button"
              role="tab"
              aria-selected={actif}
              disabled={vide}
              onClick={() => choisir(p)}
              className={`inline-flex items-center gap-2 rounded-full px-4 h-10 text-sm font-semibold transition
                focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2
                ${actif ? 'bg-brand-600 text-white shadow-brand-glow' : 'bg-white border border-stone-200 text-stone-700 hover:border-brand-500'}
                disabled:opacity-45 disabled:cursor-not-allowed disabled:hover:border-stone-200`}
            >
              {t(`periods.${p}`)}
              <span className={`min-w-6 rounded-full px-1.5 text-xs tabular-nums ${actif ? 'bg-white/20' : 'bg-stone-100 text-stone-600'}`}>
                {compte[p]}
              </span>
            </button>
          );
        })}
      </div>

      <div role="tabpanel" aria-busy={chargement}>
        {!livres ? (
          <div className="flex justify-center py-16"><Loader2 className="animate-spin text-brand-600" /></div>
        ) : livres.length > 0 ? (
          <BookGrid books={livres} />
        ) : (
          <p className="py-10 text-center text-stone-500">{t('new_books_empty')}</p>
        )}
      </div>
    </section>
  );
}
