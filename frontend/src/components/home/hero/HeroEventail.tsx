'use client';

import { useEffect, useRef, useState } from 'react';
import Image from 'next/image';
import { useLocale, useTranslations } from 'next-intl';
import { Pause, Play } from 'lucide-react';
import { Link } from '@/navigation';
import PublicBookModal from '@/components/books/PublicBookModal';
import type { Book, HeroSlide } from '@/types';
import HeroLink, { imageNonOptimisee } from './HeroLink';

// Modèle « Éventail » : les couvertures des livres les plus empruntés s'ouvrent comme un jeu de cartes.
//
//  Arrivée : le titre apparaît mot à mot (flou → net), une couverture monte du bas en tournant,
//            puis les autres sortent de derrière elle et s'étalent en éventail ; deux étiquettes apparaissent.
//  Ensuite (grand écran), tout seul et lentement, en boucle : l'éventail se referme en pile, la pile
//            glisse sur le côté et s'étale en escalier pendant que le 2e texte s'écrit ; puis retour.
//            Pas besoin de faire défiler la page. Pause au survol, au clavier (focus), hors de l'écran,
//            ou avec le bouton pause (WCAG 2.2.2). « Réduire les animations » : éventail ouvert, immobile.
//
// Les textes viennent des diapositives (1re : titre, texte, bouton ; 2e : 2e texte) ou de textes par défaut.
// Une seule boucle d'animation écrit les transform directement (pas de rendu React à chaque image).

type Pose = { x: number; y: number; r: number; s: number; o: number };

const DUREE_ARRIVEE = 1.7; // s
// Un tour complet de la boucle, en secondes : [début, fin] de chaque mouvement
const CYCLE = 19;
const T = {
  fermer: [6, 7.4], // éventail → pile, le 1er texte s'efface
  glisser: [7.4, 8.5], // la pile glisse sur le côté
  etaler: [8.5, 10.1], // pile → escalier
  ecrire: [8.8, 10.8], // le 2e texte s'écrit
  revenir: [15.2, 16.4], // escalier → pile (le 2e texte s'efface)
  reglisser: [16.4, 17.5], // la pile revient au centre
  rouvrir: [17.5, 19], // pile → éventail, le 1er texte revient
} as const;

const clamp = (v: number, a = 0, b = 1) => Math.min(b, Math.max(a, v));
const doux = (t: number) => 1 - Math.pow(1 - clamp(t), 3); // ease-out (arrivée)
// ease-in-out sinusoïdal : démarre et s'arrête sans à-coup, plus reposant à regarder
const lent = (t: number) => 0.5 - Math.cos(Math.PI * clamp(t)) / 2;
const entre = (t: number, [a, b]: readonly [number, number]) => lent((t - a) / (b - a));
const melange = (a: Pose, b: Pose, t: number): Pose => ({
  x: a.x + (b.x - a.x) * t,
  y: a.y + (b.y - a.y) * t,
  r: a.r + (b.r - a.r) * t,
  s: a.s + (b.s - a.s) * t,
  o: a.o + (b.o - a.o) * t,
});

export default function HeroEventail({ slides, livres }: { slides: HeroSlide[]; livres: Book[] }) {
  const t = useTranslations('home');
  const locale = useLocale();
  const rtl = locale === 'ar';

  const s1 = slides[0];
  const s2 = slides[1];
  const titre = s1?.titre || t('fan_title');
  const sousTitre = s1?.sous_titre || t('fan_subtitle');
  const titre2 = s2?.titre || t('fan_title2');
  const texte2 = s2?.sous_titre || t('fan_text2');

  // 7 couvertures au plus ; celles sans vraie image en dernier
  const cartes = [...livres].sort((a, b) => Number(!a.image) - Number(!b.image)).slice(0, 7);

  const sectionRef = useRef<HTMLElement>(null);
  const titreRef = useRef<HTMLDivElement>(null);
  const basRef = useRef<HTMLDivElement>(null);
  const scene2Ref = useRef<HTMLDivElement>(null);
  const cartesRef = useRef<(HTMLDivElement | null)[]>([]);
  const etiquettesRef = useRef<(HTMLDivElement | null)[]>([]);
  const arretRef = useRef({ survol: false, focus: false, bouton: false });
  const [boucle, setBoucle] = useState(false); // boucle animée (grand écran, animations permises)
  const [enPause, setEnPause] = useState(false);
  const [ouvert, setOuvert] = useState<Book | null>(null);

  useEffect(() => {
    arretRef.current.bouton = enPause;
  }, [enPause]);

  useEffect(() => {
    const section = sectionRef.current;
    if (!section) return;

    const reduit = window.matchMedia('(prefers-reduced-motion: reduce)');
    const grand = window.matchMedia('(min-width: 1024px)');
    const majBoucle = () => setBoucle(grand.matches && !reduit.matches);
    majBoucle();
    grand.addEventListener('change', majBoucle);
    reduit.addEventListener('change', majBoucle);

    let visible = true;
    let image = 0;
    let avant = performance.now();
    let horloge = 0; // secondes d'animation réellement jouées (n'avance pas en pause)

    const n = cartes.length;
    const sens = rtl ? -1 : 1;

    const poses = () => {
      const l = section.clientWidth;
      const largeur = l < 640 ? 92 : l < 1024 ? 124 : 150; // largeur d'une couverture (CSS identique)
      const h = largeur * 1.5;
      // Sur petit écran, 5 couvertures (les 2 des bords disparaissent)
      const affichees = l < 640 ? Math.min(n, 5) : n;
      const premier = Math.floor((n - affichees) / 2);
      const milieu = (affichees - 1) / 2;
      const ecart = largeur * (l < 640 ? 0.55 : 0.64);
      const depart = Math.min(l * 0.05, 70);

      return cartes.map((_, i) => {
        const cache = i < premier || i >= premier + affichees;
        const k = i - premier - milieu;
        const j = i - premier;
        const eventail: Pose = { x: sens * k * ecart, y: k * k * (h * 0.028), r: sens * k * 4.5, s: 1, o: cache ? 0 : 1 };
        const pile: Pose = { x: sens * k * 3, y: -k * 2, r: sens * (k % 2 ? 2.5 : -1.5), s: 1, o: cache ? 0 : 1 };
        // Escalier : du centre vers le bord (droite en français, gauche en arabe), en descendant
        const escalier: Pose = { x: sens * (depart + j * largeur * 0.48), y: -h * 0.42 + j * h * 0.15, r: 0, s: 1.15, o: cache ? 0 : 1 };
        const pileCote: Pose = { ...pile, x: sens * depart + pile.x, y: -h * 0.42 + pile.y, s: 1.15 };
        return { eventail, pile, pileCote, escalier, k, cache };
      });
    };

    let p = poses();
    const surTaille = () => { p = poses(); };
    window.addEventListener('resize', surTaille);

    const dessiner = (maintenant: number) => {
      const dt = Math.min((maintenant - avant) / 1000, 0.1);
      avant = maintenant;
      const arret = arretRef.current;
      const avecAnim = !reduit.matches;
      if (avecAnim && !(horloge >= DUREE_ARRIVEE && (arret.survol || arret.focus || arret.bouton))) horloge += dt;

      const ti = avecAnim ? clamp(horloge / DUREE_ARRIVEE) : 1;
      // Position dans la boucle (seulement sur grand écran, après l'arrivée)
      const c = avecAnim && grand.matches && horloge > DUREE_ARRIVEE ? (horloge - DUREE_ARRIVEE) % CYCLE : 0;
      const fermer = entre(c, T.fermer) * (1 - entre(c, T.rouvrir));
      const glisser = entre(c, T.glisser) * (1 - entre(c, T.reglisser));
      const etaler = entre(c, T.etaler) * (1 - entre(c, T.revenir));
      const ecrit = clamp((c - T.ecrire[0]) / (T.ecrire[1] - T.ecrire[0])) * (1 - entre(c, T.revenir));

      const derniere = n - 1; // la couverture qui arrive la première, et reste au-dessus
      p.forEach((carte, i) => {
        const monte = doux(ti / 0.42);
        const ouvre = doux((ti - 0.4 - Math.abs(carte.k) * 0.035) / 0.5);
        let pose: Pose;
        if (i === derniere) {
          const bas: Pose = { x: carte.pile.x + sens * 40, y: window.innerHeight * 0.55, r: sens * -24, s: 0.92, o: 1 };
          pose = melange(melange(bas, carte.pile, monte), carte.eventail, ouvre);
        } else {
          pose = melange({ ...carte.pile, o: 0 }, carte.eventail, ouvre);
          pose.o = carte.cache ? 0 : clamp(ouvre * 4);
        }
        pose = melange(pose, carte.pile, fermer);
        pose = melange(pose, carte.pileCote, glisser);
        pose = melange(pose, carte.escalier, etaler);

        const el = cartesRef.current[i];
        if (el) {
          el.style.transform = `translate(-50%, -50%) translate3d(${pose.x.toFixed(1)}px, ${pose.y.toFixed(1)}px, 0) rotate(${pose.r.toFixed(2)}deg) scale(${pose.s.toFixed(3)})`;
          el.style.opacity = pose.o.toFixed(3);
        }
      });

      // Étiquettes : là quand l'éventail est ouvert
      const etiquettes = clamp((ti - 0.85) / 0.12) * (1 - clamp(fermer * 3));
      etiquettesRef.current.forEach((el, j) => {
        if (!el) return;
        const e = clamp(etiquettes * 1.4 - j * 0.3);
        el.style.opacity = e.toFixed(3);
        el.style.transform = `scale(${(0.6 + 0.4 * e).toFixed(3)})`;
      });

      // 1er texte : s'efface (flou, vers le haut) pendant que l'éventail se ferme, revient avec lui
      for (const el of [titreRef.current, basRef.current]) {
        if (!el) continue;
        el.style.opacity = (1 - fermer).toFixed(3);
        el.style.filter = fermer > 0.001 ? `blur(${(fermer * 8).toFixed(1)}px)` : '';
        el.style.transform = fermer > 0.001 ? `translateY(${(-fermer * 40).toFixed(1)}px)` : '';
      }
      basRef.current?.toggleAttribute('inert', fermer > 0.5);

      // 2e texte : s'écrit mot à mot, puis s'efface d'un coup au retour
      const mots = scene2Ref.current?.querySelectorAll<HTMLElement>('[data-mot]') ?? [];
      mots.forEach((el, j) => {
        const v = clamp((ecrit * (mots.length + 2) - j) / 2.5);
        el.style.opacity = v.toFixed(3);
        el.style.filter = v < 1 ? `blur(${((1 - v) * 8).toFixed(1)}px)` : '';
        el.style.transform = v < 1 ? `translateY(${((1 - v) * 12).toFixed(1)}px)` : '';
      });
      if (scene2Ref.current) {
        scene2Ref.current.toggleAttribute('inert', ecrit < 0.9);
        scene2Ref.current.setAttribute('aria-hidden', String(ecrit < 0.5));
      }

      if (visible) image = requestAnimationFrame(dessiner);
    };

    const observateur = new IntersectionObserver(([e]) => {
      visible = e.isIntersecting;
      cancelAnimationFrame(image);
      if (visible) {
        avant = performance.now();
        image = requestAnimationFrame(dessiner);
      }
    });
    observateur.observe(section);
    image = requestAnimationFrame(dessiner);

    return () => {
      cancelAnimationFrame(image);
      observateur.disconnect();
      window.removeEventListener('resize', surTaille);
      grand.removeEventListener('change', majBoucle);
      reduit.removeEventListener('change', majBoucle);
    };
    // cartes vient des props (même liste tant que la page n'est pas rechargée)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [rtl, livres]);

  const motsTitre = titre.split(/\s+/);
  const motsTitre2 = titre2.split(/\s+/);
  const premiere = cartes[0];
  const derniere = cartes[cartes.length - 1];
  const bouton = 'inline-flex items-center h-12 px-7 rounded-full bg-night text-cream font-semibold hover:bg-indigo-night-700 transition focus-visible:outline-3 focus-visible:outline-offset-3 focus-visible:outline-brand-600';

  return (
    <section
      ref={sectionRef}
      className="relative bg-cream overflow-hidden"
      aria-labelledby="eventail-titre"
      onFocus={() => { arretRef.current.focus = true; }}
      onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget)) arretRef.current.focus = false; }}
    >
      {/* Lueur de granit rose derrière l'éventail et grain de papier */}
      <div aria-hidden className="absolute inset-0 bg-[radial-gradient(60%_45%_at_50%_62%,#f8e0d7_0%,rgba(251,245,242,0)_70%)]" />
      <div aria-hidden className="absolute inset-0 opacity-[0.35] mix-blend-multiply bg-[url('data:image/svg+xml;utf8,<svg xmlns=%22http://www.w3.org/2000/svg%22 width=%22160%22 height=%22160%22><filter id=%22g%22><feTurbulence type=%22fractalNoise%22 baseFrequency=%220.9%22 numOctaves=%222%22/><feColorMatrix values=%220 0 0 0 0.11 0 0 0 0 0.15 0 0 0 0 0.28 0 0 0 0.09 0%22/></filter><rect width=%22100%25%22 height=%22100%25%22 filter=%22url(%23g)%22/></svg>')]" />

      <div className="relative mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 flex flex-col items-center text-center pt-14 sm:pt-20 pb-14 lg:pb-16 lg:min-h-[740px]">
        <div ref={titreRef}>
          <h1
            id="eventail-titre"
            className="font-display text-night text-[2.5rem] leading-[1.08] sm:text-6xl lg:text-[5.25rem] lg:leading-[1.02] max-w-4xl text-balance"
          >
            {motsTitre.map((mot, i) => (
              <span key={i} className="eventail-mot inline-block" style={{ animationDelay: `${120 + i * 90}ms` }}>
                {mot}{i < motsTitre.length - 1 ? '\u00a0' : ''}
              </span>
            ))}
          </h1>
        </div>

        {/* L'éventail : chaque couverture ouvre la fiche du livre. La boucle s'arrête tant que la souris
            est sur un livre (pour pouvoir le choisir), pas sur le reste de la bannière. */}
        <div className="relative w-full h-[230px] sm:h-[300px] lg:h-[330px] my-4 sm:my-6">
          {cartes.map((livre, i) => (
            <div
              key={livre.id}
              ref={(el) => { cartesRef.current[i] = el; }}
              onPointerEnter={() => { arretRef.current.survol = true; }}
              onPointerLeave={() => { arretRef.current.survol = false; }}
              // Ancré au centre (left: 50%) dans les deux langues : le sens est appliqué par le calcul
              className="absolute left-1/2 top-1/2 will-change-transform opacity-0"
              style={{ zIndex: i + 1 }}
            >
              <button
                type="button"
                onClick={() => setOuvert(livre)}
                aria-label={livre.titre}
                className="group block w-[92px] sm:w-[124px] lg:w-[150px] aspect-[2/3] rounded-xl focus-visible:outline-3 focus-visible:outline-offset-4 focus-visible:outline-brand-600"
              >
                <span className="relative block h-full w-full overflow-hidden rounded-xl bg-sand ring-1 ring-night/10
                  shadow-[0_18px_32px_-14px_rgba(29,39,71,0.55),0_2px_6px_rgba(29,39,71,0.12)]
                  transition-transform duration-300 ease-out motion-safe:group-hover:-translate-y-4 motion-safe:group-hover:scale-[1.04]
                  motion-safe:group-focus-visible:-translate-y-4">
                  {livre.image ? (
                    <Image src={livre.image} alt="" fill sizes="180px" unoptimized={imageNonOptimisee(livre.image)} className="object-cover" priority={i > cartes.length - 3} />
                  ) : (
                    <span className="absolute inset-0 grid place-items-center p-3 text-sm font-display text-night/70">{livre.titre}</span>
                  )}
                  {/* Reflet sur la couverture */}
                  <span aria-hidden className="absolute inset-0 bg-[linear-gradient(115deg,rgba(255,255,255,0.28)_0%,rgba(255,255,255,0)_38%)]" />
                </span>
              </button>
            </div>
          ))}

          {/* Étiquettes, terminées par un petit losange comme sur les tapis de l'Anti-Atlas */}
          {premiere?.categorie && (
            <Etiquette
              refEl={(el) => { etiquettesRef.current[0] = el; }}
              position="start-[4%] sm:start-[14%] lg:start-[21%] top-[2%]"
              couleur="bg-brand-600 text-cream"
              losange="bg-brand-600"
              texte={premiere.categorie.nom}
            />
          )}
          {derniere && derniere !== premiere && (
            <Etiquette
              refEl={(el) => { etiquettesRef.current[1] = el; }}
              position="end-[4%] sm:end-[14%] lg:end-[21%] top-[9%]"
              couleur="bg-gold-400 text-night"
              losange="bg-gold-400"
              texte={derniere.est_nouveau ? t('fan_tag_new') : (derniere.categorie?.nom ?? t('fan_tag_new'))}
            />
          )}
        </div>

        <div ref={basRef} className="flex flex-col items-center">
          <p className="eventail-apparait max-w-xl text-base sm:text-lg text-indigo-night-500" style={{ animationDelay: '1450ms' }}>{sousTitre}</p>
          <div className="eventail-apparait mt-7 flex flex-wrap items-center justify-center gap-3" style={{ animationDelay: '1650ms' }}>
            {s1?.bouton && s1.lien ? (
              <HeroLink href={s1.lien} className={bouton}>{s1.bouton}</HeroLink>
            ) : (
              <Link href="/catalogue" className={bouton}>{t('fan_cta')}</Link>
            )}
            <Link href="/catalogue?nouveau=mois" className="inline-flex items-center h-12 px-5 rounded-full text-night font-semibold hover:bg-sand transition focus-visible:outline-3 focus-visible:outline-offset-3 focus-visible:outline-brand-600">
              {t('fan_cta_new')}
            </Link>
          </div>
        </div>
      </div>

      {boucle && (
        <>
          {/* 2e texte, écrit pendant que les livres sont en escalier */}
          <div ref={scene2Ref} className="absolute inset-0 pointer-events-none" inert aria-hidden="true">
            <div className="mx-auto max-w-7xl h-full px-8 flex items-center">
              <div
                className="w-[44%] text-start pointer-events-auto"
                onPointerEnter={() => { arretRef.current.survol = true; }}
                onPointerLeave={() => { arretRef.current.survol = false; }}
              >
                <h2 className="font-display text-night text-5xl xl:text-6xl leading-[1.05]">
                  {motsTitre2.map((mot, i) => (
                    <span key={i} data-mot className="inline-block opacity-0">
                      {mot}{i < motsTitre2.length - 1 ? '\u00a0' : ''}
                    </span>
                  ))}
                </h2>
                <p data-mot className="mt-6 max-w-md text-lg text-indigo-night-500 opacity-0">{texte2}</p>
                <div data-mot className="mt-8 opacity-0">
                  {s2?.bouton && s2.lien ? (
                    <HeroLink href={s2.lien} className={bouton}>{s2.bouton}</HeroLink>
                  ) : (
                    <Link href="/catalogue" className={bouton}>{t('fan_cta2')}</Link>
                  )}
                </div>
              </div>
            </div>
          </div>

          {/* Mettre l'animation en pause (elle s'arrête aussi au survol et au clavier) */}
          <button
            type="button"
            onClick={() => setEnPause((v) => !v)}
            aria-pressed={enPause}
            aria-label={enPause ? t('fan_play') : t('fan_pause')}
            title={enPause ? t('fan_play') : t('fan_pause')}
            className="absolute top-5 end-6 z-30 w-10 h-10 rounded-full bg-white/80 backdrop-blur ring-1 ring-night/10 text-night grid place-items-center
              hover:bg-white transition focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-brand-600"
          >
            {enPause ? <Play size={16} /> : <Pause size={16} />}
          </button>
        </>
      )}

      <PublicBookModal book={ouvert} isOpen={!!ouvert} onClose={() => setOuvert(null)} onRefresh={() => window.location.reload()} />
    </section>
  );
}

function Etiquette({ refEl, position, couleur, losange, texte }: { refEl: (el: HTMLDivElement | null) => void; position: string; couleur: string; losange: string; texte: string }) {
  return (
    <div ref={refEl} aria-hidden className={`absolute z-20 opacity-0 origin-bottom ${position}`}>
      <span className={`relative block rounded-full px-4 py-1.5 text-sm font-semibold shadow-[0_10px_24px_-10px_rgba(29,39,71,0.5)] whitespace-nowrap ${couleur}`}>
        {texte}
        <span className={`absolute -bottom-1.5 start-6 w-3 h-3 rotate-45 ${losange}`} />
      </span>
    </div>
  );
}
