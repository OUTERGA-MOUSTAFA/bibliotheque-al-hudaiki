// src/app/[locale]/page.tsx
import { fetchBooks, fetchCategories, fetchHero, fetchNouveautes, fetchSponsors } from '@/lib/api';
import { periodeParDefaut } from '@/lib/nouveautes';
import Hero from '@/components/home/Hero';
import PopularCarousel from '@/components/home/PopularCarousel';
import Categories from '@/components/home/Categories';
import Sponsors from '@/components/home/Sponsors';
import NewBooks from '@/components/home/NewBooks';
import AmazighBand from '@/components/tafraout/AmazighBand';
import { setRequestLocale } from 'next-intl/server';

export default async function HomePage({ params }: { params: Promise<{ locale: string }> }) {
  const { locale } = await params;
  setRequestLocale(locale);

  // La langue est transmise à l'API : noms de catégories traduits
  const [hero, popular, compte, categories, sponsors] = await Promise.all([
    fetchHero(locale),
    fetchBooks({ tri: 'populaire', per_page: 10 }, locale).catch(() => ({ data: [] })),
    fetchNouveautes(locale),
    fetchCategories(locale),
    fetchSponsors(locale),
  ]);
  // Nouveautés : la 1re période qui a des livres (aujourd'hui, sinon 7 jours, sinon 30 jours) ;
  // aucune arrivée en 30 jours : les derniers livres ajoutés
  const periode = periodeParDefaut(compte);
  const nouveautes = await fetchBooks(periode ? { nouveau: periode, per_page: 8 } : { tri: 'recent', per_page: 8 }, locale)
    .catch(() => ({ data: [] }));

  return (
    <>
      <Hero data={hero} />
      <AmazighBand />
      <PopularCarousel books={popular.data || []} />
      <Categories categories={categories || []} />
      <NewBooks compte={compte} periodeInitiale={periode} livresInitiaux={nouveautes.data || []} />
      <Sponsors sponsors={sponsors || []} />
    </>
  );
}