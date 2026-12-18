'use client';

import { useRef, useState } from 'react';
import { useTranslations } from 'next-intl';
import { toast } from 'sonner';
import { Loader2, Upload, Trash2, Check } from 'lucide-react';
import { api, apiErrorMessage } from '@/lib/api';
import type { UserPhoto } from '@/lib/auth';
import { useAuth } from '@/hooks/useAuth';
import { Button } from '@/components/ui/button';
import UserAvatar, { AVATARS } from '@/components/account/UserAvatar';

const TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const TAILLE_MAX = 2 * 1024 * 1024; // 2 Mo, comme l'API

// Photo de profil : choisir un avatar du site, envoyer sa photo (enregistrée en WebP), ou revenir aux initiales
export default function PhotoSettings() {
  const t = useTranslations('settings');
  const { user, updateUser } = useAuth();
  const [occupe, setOccupe] = useState<string | null>(null); // action en cours
  const fichier = useRef<HTMLInputElement>(null);

  if (!user) return null;
  const photo = user.photo ?? null;

  const appliquer = async (action: string, requete: () => Promise<{ data: { photo: UserPhoto | null } }>) => {
    setOccupe(action);
    try {
      const { data } = await requete();
      updateUser({ photo: data.photo });
      toast.success(t('photo_saved'));
    } catch (err) {
      toast.error(apiErrorMessage(err, t('error')));
    } finally {
      setOccupe(null);
    }
  };

  const envoyer = (e: React.ChangeEvent<HTMLInputElement>) => {
    const f = e.target.files?.[0];
    e.target.value = ''; // permet de rechoisir le même fichier
    if (!f) return;
    if (!TYPES.includes(f.type)) return void toast.error(t('photo_bad_type'));
    if (f.size > TAILLE_MAX) return void toast.error(t('photo_too_big'));

    const corps = new FormData();
    corps.append('image', f);
    appliquer('upload', () => api.post('/profile/photo', corps));
  };

  return (
    <section className="bg-white rounded-2xl shadow-soft border border-stone-200 p-6" aria-labelledby="photo-titre">
      <h2 id="photo-titre" className="font-bold text-stone-900 mb-4">{t('photo')}</h2>

      <div className="flex flex-col sm:flex-row gap-6 sm:items-start">
        <div className="flex flex-col items-center gap-3">
          <UserAvatar user={user} size={96} className="rounded-full shadow-soft" />
          <div className="flex flex-col gap-2 w-full">
            <input ref={fichier} type="file" accept={TYPES.join(',')} className="sr-only" onChange={envoyer} tabIndex={-1} aria-hidden />
            <Button type="button" size="sm" variant="outline" disabled={!!occupe} onClick={() => fichier.current?.click()} className="rounded-xl">
              {occupe === 'upload' ? <Loader2 size={15} className="animate-spin me-1.5" /> : <Upload size={15} className="me-1.5" />}
              {t('photo_upload')}
            </Button>
            {photo && (
              <Button type="button" size="sm" variant="ghost" disabled={!!occupe} onClick={() => appliquer('supprimer', () => api.delete('/profile/photo'))}
                className="rounded-xl text-coral-600 hover:bg-coral-50">
                {occupe === 'supprimer' ? <Loader2 size={15} className="animate-spin me-1.5" /> : <Trash2 size={15} className="me-1.5" />}
                {t('photo_remove')}
              </Button>
            )}
          </div>
        </div>

        <div className="flex-1">
          <p className="text-sm text-stone-600 mb-3">{t('photo_choose_avatar')}</p>
          <div className="grid grid-cols-4 gap-3 max-w-xs" role="group" aria-label={t('photo_choose_avatar')}>
            {AVATARS.map((cle) => {
              const actif = photo?.type === 'avatar' && photo.avatar === cle;
              return (
                <button
                  key={cle}
                  type="button"
                  disabled={!!occupe}
                  aria-pressed={actif}
                  aria-label={t(`avatar_${cle}`)}
                  title={t(`avatar_${cle}`)}
                  onClick={() => appliquer(cle, () => api.put('/profile/photo/avatar', { avatar: cle }))}
                  className={`relative rounded-full transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 disabled:opacity-60
                    ${actif ? 'ring-2 ring-brand-600 ring-offset-2' : 'hover:scale-105'}`}
                >
                  <UserAvatar user={{ photo: { type: 'avatar', avatar: cle } }} size={56} />
                  {occupe === cle && <Loader2 size={20} className="absolute inset-0 m-auto animate-spin text-white" />}
                  {actif && <Check size={16} className="absolute -bottom-1 -end-1 bg-brand-600 text-white rounded-full p-0.5" />}
                </button>
              );
            })}
          </div>
          <p className="text-xs text-stone-500 mt-4">{t('photo_hint')}</p>
        </div>
      </div>
    </section>
  );
}
