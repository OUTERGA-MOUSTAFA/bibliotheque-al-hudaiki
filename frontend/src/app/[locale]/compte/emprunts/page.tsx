'use client';

import { useEffect, useState } from 'react';
import Image from 'next/image';
import { useLocale, useTranslations } from 'next-intl';
import { Calendar, AlertCircle, CheckCircle, Loader2, Hourglass, XCircle } from 'lucide-react';
import { toast } from 'sonner';
import { api, apiErrorMessage } from '@/lib/api';
import type { LoanRequest } from '@/types';
import { formatDate } from '@/lib/format';
import ProtectedRoute from '@/components/auth/ProtectedRoute';

interface Loan {
  id: number;
  book: { titre: string; image?: string } | null;
  date_pret: string;
  date_retour_prevue: string;
  date_retour_reelle?: string;
  statut: 'en cours' | 'en retard' | 'retourné' | 'à retirer';
  jours_restants: number | null;
  jours_retard: number | null;
}

export default function MyLoansPage() {
  const t = useTranslations('account');
  const locale = useLocale();
  const [loans, setLoans] = useState<Loan[]>([]);
  const [loading, setLoading] = useState(true);
  // Demandes faites via l'assistant IA (en attente de l'admin, ou décidées récemment)
  const [requests, setRequests] = useState<LoanRequest[]>([]);
  // Prêts par pages de 20 (les plus récents d'abord) : « Voir plus » charge la suite
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [loadingMore, setLoadingMore] = useState(false);

  useEffect(() => {
    Promise.all([
      api.get('/my-loans', { params: { page: 1 } }).then(({ data }) => {
        setLoans(data.data || []);
        setLastPage(data.last_page ?? 1);
      }),
      api.get<{ data: LoanRequest[] }>('/my-loan-requests').then(({ data }) => setRequests(data.data || [])).catch(() => {}),
    ]).finally(() => setLoading(false));
  }, []);

  const loadMore = async () => {
    setLoadingMore(true);
    try {
      const { data } = await api.get('/my-loans', { params: { page: page + 1 } });
      setLoans((all) => [...all, ...(data.data || []).filter((l: Loan) => !all.some((x) => x.id === l.id))]);
      setPage(data.current_page ?? page + 1);
      setLastPage(data.last_page ?? lastPage);
    } catch (err) {
      toast.error(apiErrorMessage(err, t('load_more_error')));
    } finally {
      setLoadingMore(false);
    }
  };

  const cancelRequest = async (id: number) => {
    if (!confirm(t('confirm_cancel_request'))) return;
    try {
      await api.post(`/loan-requests/${id}/cancel`);
      setRequests((all) => all.map((r) => (r.id === id ? { ...r, statut: 'annulee' } : r)));
    } catch (err) {
      toast.error(apiErrorMessage(err, t('cancel_error')));
    }
  };

  const visibleRequests = requests.filter((r) => ['en_attente', 'refusee', 'expiree'].includes(r.statut)).slice(0, 6);

  return (
    <ProtectedRoute>
      <div className="mx-auto max-w-5xl px-4 py-12">
        <h1 className="text-3xl font-bold text-stone-900 mb-8">📚 {t('loans_title')}</h1>

        {!loading && visibleRequests.length > 0 && (
          <section className="mb-10">
            <h2 className="text-lg font-bold text-stone-900 mb-3">{t('requests_title')}</h2>
            <div className="space-y-3">
              {visibleRequests.map((r) => (
                <div key={r.id} className="bg-white rounded-2xl border border-stone-200 p-4 flex items-center gap-4">
                  <div className="w-12 h-16 rounded-lg bg-sand overflow-hidden shrink-0">
                    {r.book?.image && <Image src={r.book.image} alt={r.book.titre} width={48} height={64} className="object-cover w-full h-full" />}
                  </div>
                  <div className="flex-1 min-w-0">
                    <p className="font-semibold text-stone-900 truncate">{r.book?.titre}</p>
                    <p className="text-xs text-stone-500">{formatDate(r.created_at, locale)} · {t('request_days', { count: r.borrow_days })}</p>
                    {r.date_retrait && <p className="text-xs text-stone-700">{t('pickup_planned', { date: formatDate(r.date_retrait, locale) })}</p>}
                    {r.statut === 'en_attente' ? (
                      <span className="mt-1 inline-flex items-center gap-1 text-xs font-bold px-2.5 py-1 bg-gold-50 text-gold-700 rounded-full">
                        <Hourglass size={12} /> {t('request_pending')}
                      </span>
                    ) : (
                      <span className="mt-1 inline-flex items-center gap-1 text-xs font-bold px-2.5 py-1 bg-coral-50 text-coral-700 rounded-full">
                        <XCircle size={12} /> {r.statut === 'expiree' ? t('request_expired') : t('request_rejected')}{r.motif_refus ? ` — ${r.motif_refus}` : ''}
                      </span>
                    )}
                  </div>
                  {r.statut === 'en_attente' && (
                    <button type="button" onClick={() => cancelRequest(r.id)} className="text-xs font-semibold text-coral-600 hover:underline shrink-0">
                      {t('cancel_request')}
                    </button>
                  )}
                </div>
              ))}
            </div>
          </section>
        )}

        {loading ? (
          <div className="flex justify-center py-12"><Loader2 className="animate-spin text-brand-600" /></div>
        ) : loans.length ? (
          <div className="space-y-4">
            {loans.map((loan) => {
              const isLate = loan.statut === 'en retard';
              const isReturned = loan.statut === 'retourné';

              return (
                <div key={loan.id} className="bg-white rounded-2xl border border-stone-200 shadow-soft p-5 flex gap-5">
                  <div className="w-20 h-28 rounded-xl bg-sand overflow-hidden shrink-0">
                    {loan.book?.image && (
                      <Image src={loan.book.image} alt={loan.book.titre} width={80} height={112} className="object-cover w-full h-full" />
                    )}
                  </div>
                  <div className="flex-1 min-w-0">
                    <h3 className="font-bold text-stone-900 mb-2">{loan.book?.titre}</h3>
                    <div className="text-sm text-stone-600 space-y-1">
                      <p className="flex items-center gap-2">
                        <Calendar size={14} /> {t('borrowed_on')} {formatDate(loan.date_pret, locale)}
                      </p>
                      <p className="flex items-center gap-2">
                        <Calendar size={14} /> {t('due_on')} {formatDate(loan.date_retour_prevue, locale)}
                      </p>
                    </div>

                    <div className="mt-3">
                      {loan.statut === 'à retirer' ? (
                        <span className="inline-flex items-center gap-1.5 text-xs font-bold px-3 py-1.5 bg-gold-50 text-gold-700 rounded-full">
                          <Calendar size={14} /> {t('to_pick_up_on', { date: formatDate(loan.date_pret, locale) })}
                        </span>
                      ) : isReturned ? (
                        <span className="inline-flex items-center gap-1.5 text-xs font-bold px-3 py-1.5 bg-stone-100 text-stone-600 rounded-full">
                          <CheckCircle size={14} /> {t('returned')} · {formatDate(loan.date_retour_reelle, locale)}
                        </span>
                      ) : isLate ? (
                        <span className="inline-flex items-center gap-1.5 text-xs font-bold px-3 py-1.5 bg-coral-50 text-coral-700 rounded-full">
                          <AlertCircle size={14} /> {t('late', { count: loan.jours_retard ?? 0 })}
                        </span>
                      ) : (
                        <span className="inline-flex items-center gap-1.5 text-xs font-bold px-3 py-1.5 bg-brand-50 text-brand-700 rounded-full">
                          <CheckCircle size={14} /> {t('remaining', { count: loan.jours_restants ?? 0 })}
                        </span>
                      )}
                    </div>
                  </div>
                </div>
              );
            })}
            {page < lastPage && (
              <div className="flex justify-center pt-2">
                <button
                  type="button"
                  onClick={loadMore}
                  disabled={loadingMore}
                  className="inline-flex items-center gap-2 h-10 px-5 rounded-xl border border-stone-200 bg-white text-sm font-semibold text-stone-700 hover:border-brand-500 disabled:opacity-60"
                >
                  {loadingMore && <Loader2 size={14} className="animate-spin" />} {t('load_more')}
                </button>
              </div>
            )}
          </div>
        ) : (
          <div className="text-center py-16 text-stone-500">
            <p className="text-lg">{t('no_loans_any')}</p>
          </div>
        )}
      </div>
    </ProtectedRoute>
  );
}
