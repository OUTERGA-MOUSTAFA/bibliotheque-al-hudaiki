'use client';

import { useCallback, useEffect, useState } from 'react';
import Image from 'next/image';
import { useLocale, useTranslations } from 'next-intl';
import { toast } from 'sonner';
import { Check, Loader2, Phone, X } from 'lucide-react';
import { api, apiErrorMessage } from '@/lib/api';
import { useApresActionAssistant } from '@/lib/libraryEvents';
import { formatDate } from '@/lib/format';
import type { LoanRequest } from '@/types';

// Demandes d'emprunt faites via l'assistant IA : l'admin les approuve (le prêt est créé
// et le stock baisse) ou les refuse. Le stock est revérifié par l'API au moment du clic.
export default function AdminLoanRequestsPage() {
  const t = useTranslations('admin');
  const locale = useLocale();
  const [requests, setRequests] = useState<LoanRequest[]>([]);
  const [history, setHistory] = useState(false);
  const [loading, setLoading] = useState(true);
  const [busyId, setBusyId] = useState<number | null>(null);

  const fetchRequests = useCallback(() => {
    api.get<{ data: LoanRequest[] }>('/admin/loan-requests', { params: history ? { statut: 'tous' } : {} })
      .then(({ data }) => setRequests(data.data || []))
      .catch((err) => toast.error(apiErrorMessage(err, t('load_error'))))
      .finally(() => setLoading(false));
  }, [history, t]);

  useEffect(() => { fetchRequests(); }, [fetchRequests]);
  // Action faite par l'assistant dans le chat : la liste se met à jour toute seule
  useApresActionAssistant(fetchRequests, ['approve_request', 'reject_request', 'cancel_request']);

  const decide = async (id: number, action: 'approve' | 'reject') => {
    let body: { motif: string | null } | undefined;
    if (action === 'reject') {
      const motif = window.prompt(t('reject_reason_prompt'));
      if (motif === null) return;
      body = { motif: motif.slice(0, 255) || null };
    }
    setBusyId(id);
    try {
      const { data } = await api.post(`/admin/loan-requests/${id}/${action}`, body);
      toast.success(data?.message ?? t('saved'));
      fetchRequests();
    } catch (err) {
      toast.error(apiErrorMessage(err, t('save_error')));
    } finally {
      setBusyId(null);
    }
  };

  return (
    <div>
      <div className="mb-8 flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold text-stone-900 mb-1">{t('loan_requests')}</h1>
          <p className="text-stone-500 text-sm">{t('loan_requests_hint')}</p>
        </div>
        <div className="flex rounded-lg border border-stone-200 bg-white p-1 text-sm">
          <button type="button" onClick={() => { setLoading(true); setHistory(false); }} className={`px-3 py-1.5 rounded-md ${!history ? 'bg-brand-600 text-white' : 'text-stone-600'}`}>{t('requests_pending')}</button>
          <button type="button" onClick={() => { setLoading(true); setHistory(true); }} className={`px-3 py-1.5 rounded-md ${history ? 'bg-brand-600 text-white' : 'text-stone-600'}`}>{t('requests_all')}</button>
        </div>
      </div>

      {loading ? (
        <div className="flex justify-center py-12"><Loader2 className="animate-spin text-brand-600" /></div>
      ) : requests.length ? (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
          {requests.map((r) => {
            const pending = r.statut === 'en_attente';
            const outOfStock = (r.book?.stock ?? 0) < 1;
            return (
              <div key={r.id} className="bg-white rounded-2xl border border-stone-200 shadow-soft p-5 flex flex-col gap-4">
                <div className="flex gap-4">
                  <div className="w-16 h-24 rounded-lg bg-sand overflow-hidden shrink-0 relative">
                    {r.book?.image && <Image src={r.book.image} alt={r.book.titre} fill sizes="64px" className="object-cover" />}
                  </div>
                  <div className="min-w-0 space-y-1 text-sm">
                    <h3 className="font-bold text-stone-900 line-clamp-2">{r.book?.titre ?? '—'}</h3>
                    <p className="text-stone-700">{r.lecteur ? `${r.lecteur.prenom} ${r.lecteur.nom}` : t('deleted_user')}</p>
                    {r.lecteur?.telephone && (
                      <a href={`tel:${r.lecteur.telephone}`} className="flex items-center gap-1 text-xs text-stone-500 hover:text-brand-700" dir="ltr">
                        <Phone size={12} /> {r.lecteur.telephone}
                      </a>
                    )}
                    <p className="text-xs text-stone-500">{t('requested_on', { date: formatDate(r.created_at, locale) })} · {t('request_days', { count: r.borrow_days })}</p>
                    {r.date_retrait && <p className="text-xs font-semibold text-gold-700">{t('pickup_planned', { date: formatDate(r.date_retrait, locale) })}</p>}
                    <p className={`text-xs font-semibold ${outOfStock ? 'text-coral-600' : 'text-brand-700'}`}>{t('stock')} : {r.book?.stock ?? 0}</p>
                  </div>
                </div>

                {pending ? (
                  <div className="flex gap-2 mt-auto">
                    <button
                      type="button"
                      disabled={busyId === r.id || outOfStock}
                      title={outOfStock ? t('out_of_stock_hint') : undefined}
                      onClick={() => decide(r.id, 'approve')}
                      className="flex-1 inline-flex items-center justify-center gap-1.5 rounded-lg bg-brand-600 px-3 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-50"
                    >
                      {busyId === r.id ? <Loader2 size={16} className="animate-spin" /> : <Check size={16} />} {t('approve')}
                    </button>
                    <button
                      type="button"
                      disabled={busyId === r.id}
                      onClick={() => decide(r.id, 'reject')}
                      className="flex-1 inline-flex items-center justify-center gap-1.5 rounded-lg border border-stone-200 px-3 py-2 text-sm font-semibold text-stone-700 hover:bg-stone-50 disabled:opacity-50"
                    >
                      <X size={16} /> {t('reject')}
                    </button>
                  </div>
                ) : (
                  <p className="mt-auto text-xs font-semibold text-stone-600">
                    {t(`request_status.${r.statut}`)}{r.motif_refus ? ` — ${r.motif_refus}` : ''}
                  </p>
                )}
              </div>
            );
          })}
        </div>
      ) : (
        <div className="text-center py-16 text-stone-500">{history ? t('no_requests_any') : t('no_pending_requests')}</div>
      )}
    </div>
  );
}
