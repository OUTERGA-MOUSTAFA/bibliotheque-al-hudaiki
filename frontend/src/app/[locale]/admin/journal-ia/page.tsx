'use client';

import { useCallback, useEffect, useState } from 'react';
import { useLocale, useTranslations } from 'next-intl';
import { toast } from 'sonner';
import { Loader2, Activity, ShieldCheck, Timer, ServerCrash, CheckCircle2, Bot, ChevronDown } from 'lucide-react';
import { api, apiErrorMessage } from '@/lib/api';
import { AdminPagination } from '@/components/admin/AdminPagination';
import type { AiTrace, AiTraceStats, PaginatedResponse } from '@/types';

type Filtre = '' | 'corrige' | 'secours' | 'erreur' | 'action';
const FILTRES: Filtre[] = ['', 'corrige', 'secours', 'erreur', 'action'];

// Journal de l'assistant IA : ce que l'orchestrateur a fait pour chaque message (sans le texte des messages)
export default function AdminAiJournalPage() {
  const t = useTranslations('admin.ai_journal');
  const locale = useLocale();
  const [traces, setTraces] = useState<AiTrace[]>([]);
  const [stats, setStats] = useState<AiTraceStats | null>(null);
  const [jours, setJours] = useState(7);
  const [filtre, setFiltre] = useState<Filtre>('');
  const [agent, setAgent] = useState('');
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [openId, setOpenId] = useState<number | null>(null);

  const fetchTraces = useCallback(() => {
    api.get<PaginatedResponse<AiTrace>>('/admin/ai-traces', { params: { page, ...(filtre && { filtre }), ...(agent && { agent }) } })
      .then(({ data }) => {
        setTraces(data.data || []);
        setLastPage(data.last_page || 1);
        setTotal(data.total || 0);
      })
      .catch((err) => toast.error(apiErrorMessage(err, t('load_error'))))
      .finally(() => setLoading(false));
  }, [page, filtre, agent, t]);

  useEffect(() => { fetchTraces(); }, [fetchTraces]);

  useEffect(() => {
    api.get<AiTraceStats>('/admin/ai-traces/stats', { params: { jours } })
      .then(({ data }) => setStats(data))
      .catch(() => setStats(null));
  }, [jours]);

  const dateFormat = new Intl.DateTimeFormat(locale === 'ar' ? 'ar-MA' : 'fr-FR', { dateStyle: 'short', timeStyle: 'short' });
  const changer = (f: () => void) => { setLoading(true); setPage(1); f(); };
  const label = (cle: string) => (t.has(`corrections.${cle}`) ? t(`corrections.${cle}`) : cle);

  return (
    <div>
      <div className="flex flex-wrap items-end justify-between gap-4 mb-6">
        <div>
          <h1 className="text-3xl font-bold text-stone-900 mb-1">{t('title')}</h1>
          <p className="text-stone-500 text-sm max-w-2xl">{t('subtitle')}</p>
        </div>
        <div className="inline-flex rounded-xl border border-stone-200 bg-white p-1 text-sm">
          {[7, 30, 90].map((j) => (
            <button key={j} onClick={() => setJours(j)}
              className={`px-3 py-1.5 rounded-lg font-medium transition ${jours === j ? 'bg-brand-600 text-white' : 'text-stone-600 hover:bg-sand'}`}>
              {t('days', { count: j })}
            </button>
          ))}
        </div>
      </div>

      {stats && (
        <>
          <div className="grid grid-cols-2 lg:grid-cols-5 gap-3 mb-4">
            <Tile icon={Activity} label={t('stat_messages')} value={String(stats.messages)}
              hint={`${t('agent_user')} ${stats.par_agent.user_agent ?? 0} · ${t('agent_admin')} ${stats.par_agent.admin_agent ?? 0}`} />
            <Tile icon={Timer} label={t('stat_speed')} value={`${(stats.ms_moyen / 1000).toFixed(1)} s`} hint={t('p95', { s: (stats.ms_p95 / 1000).toFixed(1) })} />
            <Tile icon={ShieldCheck} label={t('stat_lies')} value={String(stats.corriges)} hint={t('rate', { rate: stats.taux_corriges })} tone="coral" />
            <Tile icon={ServerCrash} label={t('stat_fallback')} value={`${stats.taux_secours} %`} hint={t('errors', { count: stats.erreurs })} tone="gold" />
            <Tile icon={CheckCircle2} label={t('stat_actions')} value={String(stats.actions)} hint={t('actions_hint')} />
          </div>
          <div className="grid md:grid-cols-2 gap-3 mb-6 text-sm">
            <Chips title={t('top_corrections')} items={Object.entries(stats.corrections).map(([k, n]) => [label(k), n])} empty={t('none')} tone="coral" />
            <Chips title={t('top_tools')} items={Object.entries(stats.outils)} empty={t('none')} />
          </div>
        </>
      )}

      <div className="flex flex-wrap items-center gap-2 mb-4">
        <div className="inline-flex flex-wrap rounded-xl border border-stone-200 bg-white p-1 text-sm">
          {FILTRES.map((f) => (
            <button key={f || 'tous'} onClick={() => f !== filtre && changer(() => setFiltre(f))}
              className={`px-3 py-1.5 rounded-lg font-medium transition ${filtre === f ? 'bg-brand-600 text-white' : 'text-stone-600 hover:bg-sand'}`}>
              {t(`filter_${f || 'all'}`)}
            </button>
          ))}
        </div>
        <select value={agent} onChange={(e) => changer(() => setAgent(e.target.value))} aria-label={t('agent')}
          className="h-10 rounded-xl border border-stone-200 bg-white px-3 text-sm text-stone-700">
          <option value="">{t('all_agents')}</option>
          <option value="user_agent">{t('agent_user')}</option>
          <option value="admin_agent">{t('agent_admin')}</option>
        </select>
      </div>

      {loading ? (
        <div className="flex justify-center py-12"><Loader2 className="animate-spin text-brand-600" /></div>
      ) : traces.length === 0 ? (
        <div className="bg-white rounded-2xl border border-dashed border-stone-300 p-12 text-center text-stone-500">
          <Bot className="mx-auto mb-3 text-stone-300" size={40} />
          {t('empty')}
        </div>
      ) : (
        <ul className="bg-white rounded-2xl shadow-soft border border-stone-200 divide-y divide-stone-100 overflow-hidden">
          {traces.map((tr) => (
            <li key={tr.id}>
              <button onClick={() => setOpenId(openId === tr.id ? null : tr.id)} aria-expanded={openId === tr.id}
                className="w-full text-start px-4 py-3 flex flex-wrap items-center gap-x-3 gap-y-1.5 hover:bg-sand/60 transition">
                <time className="text-xs text-stone-400 w-28 shrink-0">{dateFormat.format(new Date(tr.created_at))}</time>
                <span className={`text-[11px] font-semibold rounded-full px-2 py-0.5 ${tr.agent === 'admin_agent' ? 'bg-gold-100 text-gold-800' : 'bg-brand-50 text-brand-700'}`}>
                  {tr.agent === 'admin_agent' ? t('agent_admin') : t('agent_user')}
                </span>
                <span className="text-sm text-stone-800 font-medium">{tr.intent ?? '—'}</span>
                <span className="text-xs text-stone-500 truncate max-w-[10rem]" dir="auto">{tr.user ?? ''}</span>
                <span className="flex flex-wrap gap-1 flex-1 min-w-0">
                  {tr.outils.map((o, i) => (
                    <span key={i} dir="ltr" title={o.server ? t('server_tool') : undefined}
                      className={`font-mono text-[10px] rounded px-1.5 py-0.5 border ${o.server ? 'border-brand-200 bg-brand-50 text-brand-700' : 'border-stone-200 bg-stone-50 text-stone-600'}`}>
                      {o.tool}{o.status !== 'ok' ? ` · ${o.status}` : ''}
                    </span>
                  ))}
                </span>
                {tr.corrections.map((c) => (
                  <span key={c} className="text-[11px] font-semibold rounded-full px-2 py-0.5 bg-coral-50 text-coral-700 border border-coral-200">{label(c)}</span>
                ))}
                {(tr.secours || tr.echecs.length > 0) && <span className="text-[11px] font-semibold rounded-full px-2 py-0.5 bg-gold-50 text-gold-800 border border-gold-200">{t('fallback')}</span>}
                {tr.erreur && <span className="text-[11px] font-semibold rounded-full px-2 py-0.5 bg-coral-600 text-white">{t('error')}</span>}
                {tr.action_executee && <CheckCircle2 size={15} className="text-brand-600" aria-label={t('action_done')} />}
                <span className="text-xs text-stone-500 tabular-nums w-14 text-end" dir="ltr">{(tr.ms / 1000).toFixed(1)} s</span>
                <ChevronDown size={14} className={`text-stone-400 transition ${openId === tr.id ? 'rotate-180' : ''}`} />
              </button>
              {openId === tr.id && (
                <div className="px-4 pb-4 space-y-2 text-xs text-stone-600">
                  <p className="font-semibold text-stone-700">{t('steps')}</p>
                  <div className="flex flex-wrap gap-1.5" dir="ltr">
                    {Object.entries(tr.temps).map(([n, ms]) => (
                      <span key={n} className="font-mono rounded bg-sand px-2 py-1">{n} <b>{ms} ms</b></span>
                    ))}
                  </div>
                  {tr.echecs.length > 0 && (
                    <ul className="font-mono bg-gold-50 rounded-lg p-2 space-y-1 break-words" dir="ltr">{tr.echecs.map((e, i) => <li key={i}>{e}</li>)}</ul>
                  )}
                  {tr.erreur && <p className="font-mono bg-coral-50 text-coral-700 rounded-lg p-2 break-words" dir="ltr">{tr.erreur}</p>}
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
      <AdminPagination page={page} lastPage={lastPage} total={total} onChange={(p) => { setLoading(true); setPage(p); }} />
    </div>
  );
}

function Tile({ icon: Icon, label, value, hint, tone }: { icon: typeof Activity; label: string; value: string; hint: string; tone?: 'coral' | 'gold' }) {
  const couleur = tone === 'coral' ? 'text-coral-600' : tone === 'gold' ? 'text-gold-700' : 'text-brand-700';
  return (
    <div className="bg-white rounded-2xl border border-stone-200 shadow-soft p-4">
      <p className="flex items-center gap-1.5 text-xs font-medium text-stone-500"><Icon size={14} className={couleur} /> {label}</p>
      <p className={`mt-1 text-2xl font-bold tabular-nums ${couleur}`}><bdi dir="ltr">{value}</bdi></p>
      <p className="text-[11px] text-stone-500 mt-0.5">{hint}</p>
    </div>
  );
}

function Chips({ title, items, empty, tone }: { title: string; items: [string, number][]; empty: string; tone?: 'coral' }) {
  return (
    <div className="bg-white rounded-2xl border border-stone-200 p-4">
      <p className="text-xs font-semibold text-stone-700 mb-2">{title}</p>
      {items.length === 0 ? <p className="text-xs text-stone-400">{empty}</p> : (
        <div className="flex flex-wrap gap-1.5">
          {items.map(([k, n]) => (
            <span key={k} className={`text-xs rounded-full px-2.5 py-1 border ${tone === 'coral' ? 'border-coral-200 bg-coral-50 text-coral-700' : 'border-stone-200 bg-stone-50 text-stone-700'}`}>
              <span dir="auto">{k}</span> <b className="tabular-nums">{n}</b>
            </span>
          ))}
        </div>
      )}
    </div>
  );
}
