'use client';

import { useEffect, useState } from 'react';
import { useTranslations } from 'next-intl';
import { Loader2, ShieldAlert } from 'lucide-react';
import { Link } from '@/navigation';
import { api } from '@/lib/api';

// Pages admin : la double authentification est obligatoire pour un administrateur (API : code
// « two_factor_required »). Sans elle, on explique comment l'activer au lieu d'afficher des pages vides.
export default function AdminTwoFactorGate({ children }: { children: React.ReactNode }) {
  const t = useTranslations('admin_2fa');
  const [requise, setRequise] = useState<boolean | null>(null);

  useEffect(() => {
    api.get('/me')
      .then(({ data }) => setRequise(!!data.admin_two_factor_required))
      .catch(() => setRequise(false)); // l'API refusera elle-même si besoin (événement ci-dessous)
    const bloquer = () => setRequise(true);
    window.addEventListener('hudaiki:2fa-requise', bloquer);
    return () => window.removeEventListener('hudaiki:2fa-requise', bloquer);
  }, []);

  if (requise === null) {
    return <div className="flex justify-center py-16"><Loader2 className="animate-spin text-brand-600" /></div>;
  }
  if (!requise) return <>{children}</>;

  return (
    <div className="max-w-xl mx-auto mt-10 bg-white rounded-2xl border border-gold-200 shadow-soft p-8 text-center">
      <ShieldAlert className="mx-auto text-gold-600 mb-4" size={40} aria-hidden />
      <h1 className="text-2xl font-bold text-stone-900 mb-2">{t('title')}</h1>
      <p className="text-stone-600 mb-6">{t('text')}</p>
      <Link
        href="/compte/parametres#double-authentification"
        className="inline-flex items-center justify-center h-11 px-6 rounded-xl bg-brand-600 hover:bg-brand-700 text-white font-semibold"
      >
        {t('cta')}
      </Link>
    </div>
  );
}
