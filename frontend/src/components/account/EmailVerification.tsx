'use client';

import { useEffect, useState } from 'react';
import { useTranslations } from 'next-intl';
import { toast } from 'sonner';
import { Loader2, MailCheck } from 'lucide-react';
import { api, apiErrorMessage } from '@/lib/api';
import { useAuth } from '@/hooks/useAuth';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

// Confirmation de l'adresse e-mail par le code reçu : à l'inscription, et pour une nouvelle adresse.
// L'état vient toujours du serveur (/me) : l'utilisateur gardé dans le navigateur peut être ancien.
// `pendingEmail` : nouvelle adresse que la page Paramètres vient de demander (sans attendre /me).
export default function EmailVerification({ pendingEmail: demandee, onDone }: { pendingEmail?: string | null; onDone?: () => void }) {
  const t = useTranslations('email_check');
  const { user, updateUser } = useAuth();
  const [etat, setEtat] = useState<{ verifiee: boolean; enAttente: string | null } | null>(null);
  const [code, setCode] = useState('');
  const [envoi, setEnvoi] = useState(false);

  useEffect(() => {
    let actif = true;
    api.get('/me')
      .then(({ data }) => {
        if (!actif) return;
        setEtat({ verifiee: !!data.user?.email_verified_at, enAttente: data.pending_email ?? null });
        if (data.user) updateUser({ email: data.user.email, email_verified_at: data.user.email_verified_at ?? null });
      })
      .catch(() => {});
    return () => { actif = false; };
    // updateUser change à chaque rendu : on ne relit /me qu'au montage (ou quand une adresse est demandée)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [demandee]);

  const enAttente = demandee ?? etat?.enAttente ?? null;
  if (!user || !etat || (etat.verifiee && !enAttente)) return null;
  const adresse = enAttente ?? user.email;

  const confirmer = async (e: React.FormEvent) => {
    e.preventDefault();
    setEnvoi(true);
    try {
      const { data } = await api.post('/email/verify', { code: code.trim() });
      updateUser({ email: data.user.email, email_verified_at: data.user.email_verified_at });
      setEtat({ verifiee: true, enAttente: null });
      setCode('');
      toast.success(t('done'));
      onDone?.();
    } catch (err) {
      toast.error(apiErrorMessage(err, t('error')));
    } finally {
      setEnvoi(false);
    }
  };

  const renvoyer = async () => {
    try {
      await api.post('/email/resend');
      toast.success(t('resent', { email: adresse }));
    } catch (err) {
      toast.error(apiErrorMessage(err, t('error')));
    }
  };

  const annuler = async () => {
    try {
      await api.delete('/email/pending');
      setEtat((x) => (x ? { ...x, enAttente: null } : x));
      onDone?.();
    } catch (err) {
      toast.error(apiErrorMessage(err, t('error')));
    }
  };

  return (
    <section className="bg-gold-50 border border-gold-200 rounded-2xl p-5 mb-6" aria-labelledby="email-check-title">
      <div className="flex items-start gap-3">
        <MailCheck className="text-gold-700 shrink-0 mt-0.5" size={22} aria-hidden />
        <div className="flex-1 min-w-0">
          <h2 id="email-check-title" className="font-bold text-stone-900">{enAttente ? t('title_change') : t('title')}</h2>
          <p className="text-sm text-stone-700 mt-1">
            {t(enAttente ? 'text_change' : 'text', { email: adresse })}
          </p>
          <form onSubmit={confirmer} className="mt-3 flex flex-wrap items-center gap-2">
            <label htmlFor="email-code" className="sr-only">{t('code_label')}</label>
            <Input
              id="email-code"
              inputMode="numeric"
              autoComplete="one-time-code"
              pattern="[0-9]{6}"
              maxLength={6}
              required
              placeholder="000000"
              value={code}
              onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))}
              className="w-36 bg-white tracking-[0.4em] text-center font-semibold"
              dir="ltr"
            />
            <Button type="submit" disabled={envoi || code.length !== 6} className="bg-brand-600 hover:bg-brand-700 rounded-xl">
              {envoi ? <Loader2 size={16} className="animate-spin" /> : t('confirm')}
            </Button>
            <button type="button" onClick={renvoyer} className="text-sm font-semibold text-brand-700 hover:underline">{t('resend')}</button>
            {enAttente && (
              <button type="button" onClick={annuler} className="text-sm font-semibold text-stone-600 hover:underline">{t('cancel_change')}</button>
            )}
          </form>
          {!enAttente && <p className="text-xs text-stone-600 mt-2">{t('why')}</p>}
        </div>
      </div>
    </section>
  );
}
