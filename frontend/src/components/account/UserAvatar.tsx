import Image from 'next/image';
import type { UserPhoto } from '@/lib/auth';

// Avatars dessinés du site (public/avatars/<clé>.svg) : même liste que Photo::AVATARS côté API
export const AVATARS = ['livre', 'lune', 'etoile', 'palmier', 'plume', 'montagne', 'lampe', 'globe'] as const;

type Props = {
  user: { nom?: string; prenom?: string; photo?: UserPhoto | null };
  size?: number;
  className?: string;
};

// Photo de profil : image envoyée (WebP via Cloudinary), avatar du site, ou initiales par défaut.
// Décorative (alt vide) : le nom est toujours écrit à côté.
export default function UserAvatar({ user, size = 40, className = 'rounded-full' }: Props) {
  const photo = user.photo;
  const boite = `relative inline-block shrink-0 overflow-hidden align-middle ${className}`;

  if (photo?.type === 'upload' && photo.url) {
    return (
      <span className={boite} style={{ width: size, height: size }}>
        <Image src={photo.url} alt="" fill sizes={`${size}px`} className="object-cover" />
      </span>
    );
  }

  if (photo?.type === 'avatar' && photo.avatar && (AVATARS as readonly string[]).includes(photo.avatar)) {
    return (
      <span className={boite} style={{ width: size, height: size }}>
        {/* SVG local de 1 Ko : pas besoin d'optimisation */}
        <Image src={`/avatars/${photo.avatar}.svg`} alt="" fill sizes={`${size}px`} unoptimized />
      </span>
    );
  }

  const initiales = `${user.prenom?.[0] ?? ''}${user.nom?.[0] ?? ''}`.toUpperCase() || '?';
  return (
    <span
      className={`${boite} !inline-flex items-center justify-center bg-gradient-to-br from-brand-500 to-brand-700 text-white font-bold select-none`}
      style={{ width: size, height: size, fontSize: Math.max(10, Math.round(size * 0.36)) }}
      aria-hidden
    >
      {initiales}
    </span>
  );
}
