'use client';

import { useState } from 'react';
import { useTranslations } from 'next-intl';
import { BookText, Check, Sparkles } from 'lucide-react';
import type { BookInfoChoicesAction } from '@/lib/assistant';

type Champ = 'description' | 'resume' | 'nombre_pages';
const CHAMPS: Champ[] = ['description', 'resume', 'nombre_pages'];

// Infos trouvées pour un livre (Google Books, Open Library, IA) : l'admin choisit une option par champ
// (ou garde la valeur actuelle), puis l'agent prépare et demande « Je confirme ? ». Rien n'est enregistré ici.
export function BookInfoChoices({ action, onAsk }: { action: BookInfoChoicesAction; onAsk: (text: string) => void }) {
  const t = useTranslations('assistant.book_info');
  const [choix, setChoix] = useState<Record<Champ, number>>({ description: 0, resume: 0, nombre_pages: 0 });
  const [ouverts, setOuverts] = useState<Record<string, boolean>>({});
  const [envoye, setEnvoye] = useState(false);

  const champs = CHAMPS.filter((c) => action.choix[c]?.length);
  const aChoisi = champs.some((c) => choix[c] > 0);

  const valider = () => {
    const parties = champs.filter((c) => choix[c] > 0).map((c) => t(`pick_${c}`, { n: choix[c] }));
    setEnvoye(true);
    onAsk(t('pick', { choix: parties.join(t('separator')) }));
  };

  return (
    <div className="w-full rounded-xl border border-brand-200 bg-white p-3 text-sm space-y-3">
      <div>
        <p className="flex items-center gap-1.5 font-semibold text-stone-800">
          <BookText size={15} className="text-brand-600 shrink-0" />
          {t('title', { title: action.titre })}
        </p>
        {action.sources.length > 0 && (
          <ul className="mt-1 space-y-0.5 text-[11px] text-stone-500">
            {action.sources.map((s, i) => (
              <li key={i} dir="auto">
                <b>{s.source}</b> : {s.titre}{s.auteurs.length ? ` — ${s.auteurs.join(', ')}` : ''}{s.annee ? ` (${s.annee})` : ''}
              </li>
            ))}
          </ul>
        )}
      </div>

      {champs.map((champ) => {
        const actuel = action.actuel[champ];
        return (
          <fieldset key={champ} disabled={envoye} className="space-y-1.5">
            <legend className="text-xs font-semibold text-stone-700 mb-1">{t(`field_${champ}`)}</legend>
            <Option
              selected={choix[champ] === 0}
              onSelect={() => setChoix({ ...choix, [champ]: 0 })}
              badge={t('keep')}
              texte={actuel === null || actuel === '' ? t('empty') : String(actuel)}
              muted
            />
            {action.choix[champ].map((o) => {
              const cle = `${champ}-${o.n}`;
              const long = typeof o.valeur === 'string' && o.valeur.length > 160;
              return (
                <Option
                  key={cle}
                  selected={choix[champ] === o.n}
                  onSelect={() => setChoix({ ...choix, [champ]: o.n })}
                  numero={o.n}
                  badge={o.source === 'IA' ? t('ai_badge') : o.source}
                  ia={o.source === 'IA'}
                  texte={String(o.valeur)}
                  replie={long && !ouverts[cle]}
                  onToggle={long ? () => setOuverts({ ...ouverts, [cle]: !ouverts[cle] }) : undefined}
                  toggleLabel={ouverts[cle] ? t('less') : t('more')}
                />
              );
            })}
          </fieldset>
        );
      })}

      <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
        <p className="text-[11px] text-stone-500">{t('hint')}</p>
        <button
          type="button"
          onClick={valider}
          disabled={!aChoisi || envoye}
          className="inline-flex items-center gap-1.5 rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-brand-700 disabled:opacity-40 disabled:cursor-not-allowed"
        >
          <Check size={14} /> {envoye ? t('sent') : t('validate')}
        </button>
      </div>
    </div>
  );
}

function Option({ selected, onSelect, numero, badge, texte, ia, muted, replie, onToggle, toggleLabel }: {
  selected: boolean; onSelect: () => void; numero?: number; badge: string; texte: string;
  ia?: boolean; muted?: boolean; replie?: boolean; onToggle?: () => void; toggleLabel?: string;
}) {
  return (
    <div className={`rounded-lg border p-2 transition ${selected ? 'border-brand-500 bg-brand-50/60 ring-1 ring-brand-500' : 'border-stone-200 hover:border-stone-300'}`}>
      <button type="button" role="radio" aria-checked={selected} onClick={onSelect} className="w-full text-start">
        <span className="flex items-center gap-1.5 mb-1">
          <span className={`inline-flex h-4 w-4 items-center justify-center rounded-full border text-[10px] ${selected ? 'border-brand-600 bg-brand-600 text-white' : 'border-stone-300 text-stone-500'}`}>
            {numero ?? '·'}
          </span>
          <span className={`text-[10px] font-semibold rounded-full px-1.5 py-0.5 ${ia ? 'bg-gold-100 text-gold-800' : muted ? 'bg-stone-100 text-stone-600' : 'bg-brand-50 text-brand-700'}`}>
            {ia && <Sparkles size={10} className="inline -mt-0.5 me-0.5" />}{badge}
          </span>
        </span>
        <span dir="auto" className={`text-xs whitespace-pre-line ${muted ? 'text-stone-500' : 'text-stone-800'} ${replie ? 'line-clamp-3' : 'block'}`}>{texte}</span>
      </button>
      {onToggle && (
        <button type="button" onClick={onToggle} className="mt-1 text-[11px] font-medium text-brand-700 hover:underline">{toggleLabel}</button>
      )}
    </div>
  );
}
