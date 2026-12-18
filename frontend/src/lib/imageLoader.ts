'use client';

// Loader de next/image pour tout le site (next.config.ts → images.loaderFile).
// Au lieu de faire passer chaque image par l'optimiseur de Vercel (lent au premier affichage :
// l'image est téléchargée puis recompressée à la demande, et le quota gratuit est limité),
// on demande directement au CDN d'origine la bonne taille dans le meilleur format :
//  - Cloudinary : f_auto (AVIF ou WebP selon le navigateur), q_auto, largeur exacte, mise en cache CDN
//  - Unsplash   : mêmes réglages par paramètres d'URL
//  - autres     : l'image telle quelle (Open Library, avatars SVG du site…)

type Params = { src: string; width: number; quality?: number };

// Qualité demandée par next/image → niveau « auto » de Cloudinary (compression adaptée à l'image)
const qualiteCloudinary = (q?: number) => (!q ? 'q_auto' : q >= 85 ? 'q_auto:good' : q <= 50 ? 'q_auto:eco' : 'q_auto');

export default function imageLoader({ src, width, quality }: Params): string {
  if (src.startsWith('https://res.cloudinary.com/') && src.includes('/image/upload/')) {
    // …/image/upload/v123/al-hudaiki/books/x.webp → …/image/upload/f_auto,q_auto,c_limit,w_640/v123/…
    return src.replace('/image/upload/', `/image/upload/f_auto,${qualiteCloudinary(quality)},c_limit,w_${width}/`);
  }

  if (src.startsWith('https://images.unsplash.com/')) {
    const url = new URL(src);
    url.searchParams.set('w', String(width));
    url.searchParams.set('q', String(quality ?? 75));
    url.searchParams.set('auto', 'format');
    url.searchParams.set('fit', 'max');
    return url.toString();
  }

  // Pas de redimensionnement possible : l'image d'origine (le paramètre w évite l'avertissement de Next)
  return src.startsWith('/') || src.startsWith('https://') ? `${src}${src.includes('?') ? '&' : '?'}w=${width}` : src;
}
