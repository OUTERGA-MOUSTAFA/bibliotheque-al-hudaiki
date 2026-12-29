'use client';

import { useCallback, useEffect, useState } from 'react';
import { useLocale, useTranslations } from 'next-intl';
import { toast } from 'sonner';
import Image from 'next/image';
import { Loader2, CheckCircle, Trash2, Phone, PackageCheck, CalendarClock } from 'lucide-react';
import UserAvatar from '@/components/account/UserAvatar';
import { api, apiErrorMessage } from '@/lib/api';
import { useApresActionAssistant } from '@/lib/libraryEvents';
import type { AdminLoan, PaginatedResponse } from '@/types';
import { AdminPagination, AdminSearch, useDebounced } from '@/components/admin/AdminPagination';

export default function AdminLoansPage() {
  const t = useTranslations('admin');
  const locale = useLocale();
  const [loans, setLoans] = useState<AdminLoan[]>([]);
  const [loading, setLoading] = useState(true);
  // Par pages (l'API n'envoie plus toute la liste), avec recherche par lecteur ou par titre
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [search, setSearch] = useState('');
  const q = useDebounced(search.trim());

  const fetchLoans = useCallback(() => {
    api.get<PaginatedResponse<AdminLoan>>('/admin/loans', { params: { page, per_page: 24, q: q || undefined } })
      .then(({ data }) => {
        setLoans(data.data || []);
        setLastPage(data.last_page ?? 1);
        setTotal(data.total ?? 0);
      })
      .catch((err) => toast.error(apiErrorMessage(err, t('load_error'))))
      .finally(() => setLoading(false));
  }, [t, page, q]);

  // Nouvelle recherche : retour à la 1re page
  const changerRecherche = (v: string) => { setSearch(v); setPage(1); };

  useEffect(() => { fetchLoans(); }, [fetchLoans]);
  // Action faite par l'assistant dans le chat : la liste se met à jour toute seule
  useApresActionAssistant(fetchLoans, ['approve_request', 'mark_picked_up', 'renew_loan', 'mark_returned']);

  const returnBook = async (id: number) => {
    try {
      await api.post(`/admin/loans/${id}/return`);
      toast.success(t('loan_returned'));
      fetchLoans();
    } catch (err) {
      toast.error(apiErrorMessage(err, t('save_error')));
    }
  };

  // Le lecteur est venu chercher le livre réservé (sinon le prêt est annulé après le délai de grâce)
  const pickedUp = async (id: number) => {
    try {
      await api.post(`/admin/loans/${id}/picked-up`);
      toast.success(t('loan_picked_up'));
      fetchLoans();
    } catch (err) {
      toast.error(apiErrorMessage(err, t('save_error')));
    }
  };

  // Erreur de saisie : supprime le prêt et remet l'exemplaire en stock
  const deleteLoan = async (id: number) => {
    if (!confirm(t('confirm_delete_loan'))) return;
    try {
      await api.delete(`/admin/loans/${id}`);
      toast.success(t('deleted'));
      fetchLoans();
    } catch (err) {
      toast.error(apiErrorMessage(err, t('delete_error')));
    }
  };

  const dateFormat = new Intl.DateTimeFormat(locale === 'ar' ? 'ar-MA' : 'fr-FR');

  if (loading) return <div className="flex justify-center py-12"><Loader2 className="animate-spin text-brand-600" /></div>;

  return (
    <div>
      <div className="mb-8 flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold text-stone-900 mb-1">{t('active_loans')}</h1>
          <p className="text-stone-500 text-sm">{t('loans_count', { count: total })}</p>
        </div>
        <AdminSearch value={search} onChange={changerRecherche} placeholder={t('search_loans')} />
      </div>

      {loans.length ? (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
          {loans.map((loan) => {
            const isLate = !loan.a_retirer && loan.jours_retard > 0;
            return (
              <div key={loan.id} className={`bg-white rounded-2xl shadow-soft border-2 p-5 ${isLate ? 'border-coral-200' : loan.a_retirer ? 'border-gold-200' : 'border-stone-200'}`}>
                <div className="flex items-start gap-4 mb-4">
                  <UserAvatar user={loan.lecteur ?? {}} size={56} />
                  <div className="flex-1 min-w-0">
                    <div className="font-bold text-stone-900 truncate">
                      {loan.lecteur ? `${loan.lecteur.prenom} ${loan.lecteur.nom}` : t('deleted_user')}
                    </div>
                    {loan.lecteur?.telephone && (
                      <div className="text-xs text-stone-500 flex items-center gap-1 mt-1" dir="ltr">
                        <Phone size={12} /> {loan.lecteur.telephone}
                      </div>
                    )}
                  </div>
                </div>

                <div className="bg-sand rounded-xl p-3 mb-4 flex gap-3">
                  <div className="w-10 h-14 rounded-lg bg-white overflow-hidden shrink-0">
                    {loan.livre?.image && (
                      <Image src={loan.livre.image} alt={loan.livre.titre} width={40} height={56} className="object-cover w-full h-full" />
                    )}
                  </div>
                  <div className="min-w-0">
                    <div className="text-xs font-semibold text-stone-900 line-clamp-2">{loan.livre?.titre}</div>
                    <div className="text-[10px] text-stone-500 mt-1">
                      {t('return_due')} : {dateFormat.format(new Date(loan.date_retour_prevue))}
                    </div>
                  </div>
                </div>

                {loan.a_retirer && (
                  <div className="bg-gold-50 border border-gold-200 rounded-xl p-3 mb-4 text-xs text-gold-800 space-y-0.5">
                    <p className="font-semibold flex items-center gap-1.5"><CalendarClock size={14} /> {t('to_pick_up_on', { date: dateFormat.format(new Date(loan.date_pret)) })}</p>
                    {loan.annule_apres && <p>{t('cancelled_after', { date: dateFormat.format(new Date(loan.annule_apres)) })}</p>}
                  </div>
                )}

                {isLate && (
                  <div className="bg-coral-50 border border-coral-200 rounded-xl p-3 mb-4 text-xs text-coral-700 font-semibold">
                    ⚠️ {t('days_late', { count: loan.jours_retard })}
                  </div>
                )}

                <div className="flex gap-2">
                  {loan.a_retirer ? (
                  <button
                    onClick={() => pickedUp(loan.id)}
                    className="flex-1 bg-gold-500 hover:bg-gold-600 text-white py-2.5 rounded-xl font-semibold text-sm transition flex items-center justify-center gap-2"
                  >
                    <PackageCheck size={16} /> {t('mark_picked_up')}
                  </button>
                  ) : (
                  <button
                    onClick={() => returnBook(loan.id)}
                    className="flex-1 bg-brand-600 hover:bg-brand-700 text-white py-2.5 rounded-xl font-semibold text-sm transition flex items-center justify-center gap-2"
                  >
                    <CheckCircle size={16} /> {t('mark_returned')}
                  </button>
                  )}
                  <button
                    onClick={() => deleteLoan(loan.id)}
                    className="p-2.5 rounded-xl hover:bg-coral-50 text-coral-600 transition border border-stone-200"
                    title={t('delete')}
                    aria-label={t('delete')}
                  >
                    <Trash2 size={16} />
                  </button>
                </div>
              </div>
            );
          })}
        </div>
      ) : (
        <div className="text-center py-16 bg-white rounded-2xl border border-stone-200">
          <div className="text-6xl mb-3">📚</div>
          <p className="text-stone-500">{q ? t('no_loans_found') : t('no_active_loans')}</p>
        </div>
      )}

      <AdminPagination page={page} lastPage={lastPage} total={total} onChange={setPage} />
    </div>
  );
}
