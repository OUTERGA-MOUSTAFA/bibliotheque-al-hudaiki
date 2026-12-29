'use client';

import { useEffect, useRef, useState } from 'react';
import AmazighBand from './AmazighBand';

// La frise amazighe devient un ruban de tissu en 3D (Three.js) : elle ondule et se vrille toute seule,
// et le curseur (ou le doigt) la pousse — l'onde part de là et court le long du ruban.
//
// - Le ruban garde la place de l'ancienne frise (24 px) ; son canevas déborde au-dessus et au-dessous
//   sans bloquer les clics (pointer-events: none) : le curseur est suivi sur toute la fenêtre.
// - Three.js n'est chargé qu'une fois la page affichée ; en attendant, et si WebGL manque ou si
//   « réduire les animations » est activé, la frise SVG d'origine reste affichée.
// - La boucle s'arrête quand le ruban sort de l'écran ou que l'onglet est caché.

const DEBORD = 80; // px de canevas au-dessus et au-dessous de la frise
const LARGEUR_RUBAN = 26; // hauteur visible du ruban, en px

export default function AmazighRibbon() {
  const zone = useRef<HTMLDivElement>(null);
  const [pret, setPret] = useState(false);

  useEffect(() => {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    let annule = false;
    let arreter: (() => void) | undefined;

    import('three').then((THREE) => {
      if (annule || !zone.current) return;
      try {
        arreter = lancer(THREE, zone.current, () => setPret(true));
      } catch (e) {
        // Pas de WebGL (ou autre souci) : la frise SVG reste
        console.warn('Ruban 3D désactivé :', e);
      }
    }).catch((e) => console.warn('Ruban 3D non chargé :', e));

    return () => {
      annule = true;
      arreter?.();
    };
  }, []);

  return (
    <div ref={zone} className="relative z-10 h-6" aria-hidden>
      <AmazighBand className={`transition-opacity duration-700 ${pret ? 'opacity-0' : 'opacity-100'}`} />
    </div>
  );
}

// Motif d'un tapis de l'Anti-Atlas (même dessin que AmazighBand), dessiné en grand pour rester net
function texture(THREE: typeof import('three'), anisotropie: number) {
  const e = 8; // 1 unité du motif = 8 px de texture
  const c = document.createElement('canvas');
  c.width = 48 * e;
  c.height = 24 * e;
  const g = c.getContext('2d')!;
  const chemin = (pts: number[][], couleur: string, alpha = 1) => {
    g.globalAlpha = alpha;
    g.fillStyle = couleur;
    g.beginPath();
    pts.forEach(([x, y], i) => (i ? g.lineTo(x * e, y * e) : g.moveTo(x * e, y * e)));
    g.closePath();
    g.fill();
    g.globalAlpha = 1;
  };
  g.fillStyle = '#1d2747';
  g.fillRect(0, 0, c.width, c.height);
  chemin([[24, 3], [35, 12], [24, 21], [13, 12]], '#c87157');
  chemin([[24, 8], [29, 12], [24, 16], [19, 12]], '#e5a833');
  chemin([[0, 3], [11, 12], [0, 21]], '#f1c4b5');
  chemin([[48, 3], [37, 12], [48, 21]], '#f1c4b5');
  chemin([[0, 0], [6, 3], [12, 0], [18, 3], [24, 0], [30, 3], [36, 0], [42, 3], [48, 0]], '#fbf5f2', 0.9);
  chemin([[0, 24], [6, 21], [12, 24], [18, 21], [24, 24], [30, 21], [36, 24], [42, 21], [48, 24]], '#fbf5f2', 0.9);

  const t = new THREE.CanvasTexture(c);
  t.wrapS = THREE.RepeatWrapping;
  t.colorSpace = THREE.SRGBColorSpace;
  t.anisotropy = anisotropie;
  return t;
}

function lancer(THREE: typeof import('three'), zone: HTMLDivElement, quandPret: () => void): () => void {
  const renderer = new THREE.WebGLRenderer({ alpha: true, antialias: true, powerPreference: 'low-power' });
  renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
  const canvas = renderer.domElement;
  Object.assign(canvas.style, {
    position: 'absolute',
    left: '0',
    top: `-${DEBORD}px`,
    width: '100%',
    height: `calc(100% + ${DEBORD * 2}px)`,
    pointerEvents: 'none',
    filter: 'drop-shadow(0 12px 10px rgba(29, 39, 71, 0.22))',
  });
  zone.appendChild(canvas);

  const scene = new THREE.Scene();
  const camera = new THREE.PerspectiveCamera(30, 1, 1, 6000);
  scene.add(new THREE.AmbientLight(0xffffff, 2.1));
  const soleil = new THREE.DirectionalLight(0xfff1e0, 1.5); // lumière chaude, de face et d'en haut
  soleil.position.set(0.25, 0.9, 1);
  scene.add(soleil);

  const carte = texture(THREE, renderer.capabilities.getMaxAnisotropy());
  const matiere = new THREE.MeshLambertMaterial({ map: carte, side: THREE.DoubleSide });

  const N = 240; // segments le long du ruban
  const positions = new Float32Array((N + 1) * 2 * 3);
  const uvs = new Float32Array((N + 1) * 2 * 2);
  const indices: number[] = [];
  for (let i = 0; i < N; i++) {
    const a = i * 2;
    indices.push(a, a + 1, a + 2, a + 1, a + 3, a + 2);
  }
  const geo = new THREE.BufferGeometry();
  geo.setAttribute('position', new THREE.BufferAttribute(positions, 3));
  geo.setAttribute('uv', new THREE.BufferAttribute(uvs, 2));
  geo.setIndex(indices);
  scene.add(new THREE.Mesh(geo, matiere));

  // Onde libre (équation des ondes) : hauteur et vrille, poussées par le curseur
  const h = new Float32Array(N + 1);
  const vh = new Float32Array(N + 1);
  const tw = new Float32Array(N + 1);
  const vtw = new Float32Array(N + 1);

  let largeur = 1;
  let hauteur = 1;
  let longueur = 1;
  const taille = () => {
    largeur = zone.clientWidth || 1;
    hauteur = zone.clientHeight + DEBORD * 2;
    renderer.setSize(largeur, hauteur, false);
    camera.aspect = largeur / hauteur;
    camera.position.set(0, 0, hauteur / 2 / Math.tan(THREE.MathUtils.degToRad(15)));
    camera.updateProjectionMatrix();
    longueur = largeur + 240; // dépasse des deux bords
    const motif = LARGEUR_RUBAN * 2; // un motif (48 × 24) garde ses proportions
    for (let i = 0; i <= N; i++) {
      const u = ((i / N) * longueur) / motif;
      uvs.set([u, 1, u, 0], i * 4);
    }
    geo.attributes.uv.needsUpdate = true;
  };
  taille();
  const ro = new ResizeObserver(taille);
  ro.observe(zone);

  // Curseur, en px dans le repère du canevas (origine au centre, y vers le haut)
  const curseur = { x: 0, y: 0, vx: 0, vy: 0, actif: false, vu: 0 };
  const suivre = (clientX: number, clientY: number) => {
    const r = canvas.getBoundingClientRect();
    const x = clientX - r.left - r.width / 2;
    const y = -(clientY - r.top - r.height / 2);
    const dedans = clientY > r.top - 60 && clientY < r.bottom + 60;
    if (curseur.actif && dedans) {
      curseur.vx = curseur.vx * 0.5 + (x - curseur.x) * 0.5;
      curseur.vy = curseur.vy * 0.5 + (y - curseur.y) * 0.5;
    }
    curseur.x = x;
    curseur.y = y;
    curseur.actif = dedans;
    curseur.vu = performance.now();
  };
  const surSouris = (e: PointerEvent) => suivre(e.clientX, e.clientY);
  const surDoigt = (e: TouchEvent) => e.touches[0] && suivre(e.touches[0].clientX, e.touches[0].clientY);
  window.addEventListener('pointermove', surSouris, { passive: true });
  window.addEventListener('touchmove', surDoigt, { passive: true });

  let visible = true;
  let image = 0;
  let avant = performance.now();
  let temps = Math.random() * 100;
  let premiere = true;

  const pas = (dt: number) => {
    temps += dt;
    const sigma = 70;
    const recent = performance.now() - curseur.vu < 120;
    for (let k = 0; k < 3; k++) {
      const d = dt / 3;
      for (let i = 1; i < N; i++) {
        const lap = h[i - 1] + h[i + 1] - 2 * h[i];
        const lapT = tw[i - 1] + tw[i + 1] - 2 * tw[i];
        vh[i] += (lap * 900 - h[i] * 6 - vh[i] * 2.2) * d;
        vtw[i] += (lapT * 700 - tw[i] * 5 - vtw[i] * 2.6) * d;
      }
      for (let i = 1; i < N; i++) {
        h[i] += vh[i] * d;
        tw[i] += vtw[i] * d;
      }
    }
    if (curseur.actif) {
      for (let i = 1; i < N; i++) {
        const x = -longueur / 2 + (i / N) * longueur;
        const dx = x - curseur.x;
        const g = Math.exp(-(dx * dx) / (2 * sigma * sigma));
        if (g < 0.01) continue;
        // Attirée doucement vers le curseur s'il est tout près, poussée par son mouvement
        const ecart = curseur.y - h[i];
        if (Math.abs(ecart) < 110) vh[i] += g * ecart * 9 * dt;
        if (recent) {
          vh[i] += g * curseur.vy * 26 * dt;
          vtw[i] += g * curseur.vx * 0.22 * dt;
        }
      }
    }
    curseur.vx *= 0.9;
    curseur.vy *= 0.9;
  };

  const placer = () => {
    const pts: [number, number, number, number][] = [];
    for (let i = 0; i <= N; i++) {
      const x = -longueur / 2 + (i / N) * longueur;
      // Mouvement propre : deux houles qui se croisent, une vrille lente et un peu de profondeur
      const y = 17 * Math.sin(x * 0.0068 - temps * 1.1) + 8 * Math.sin(x * 0.017 + temps * 1.7 + 1.3) + h[i];
      const z = 26 * Math.sin(x * 0.004 + temps * 0.6);
      const vrille = 0.85 * Math.sin(x * 0.0046 - temps * 0.75) + 0.25 * Math.sin(x * 0.013 + temps * 1.3) + tw[i];
      pts.push([x, Math.max(-DEBORD + 18, Math.min(DEBORD - 18, y)), z, vrille]);
    }
    for (let i = 0; i <= N; i++) {
      const [x, y, z, a] = pts[i];
      const [x2, y2] = pts[Math.min(i + 1, N)];
      const [x0, y0] = pts[Math.max(i - 1, 0)];
      // Perpendiculaire à la direction du ruban, tournée autour de lui selon la vrille
      let px = -(y2 - y0);
      let py = x2 - x0;
      const l = Math.hypot(px, py) || 1;
      px /= l;
      py /= l;
      const c = Math.cos(a) * (LARGEUR_RUBAN / 2);
      const s = Math.sin(a) * (LARGEUR_RUBAN / 2);
      positions.set([x + px * c, y + py * c, z + s, x - px * c, y - py * c, z - s], i * 6);
    }
    geo.attributes.position.needsUpdate = true;
    geo.computeVertexNormals();
    geo.computeBoundingSphere();
  };

  const boucle = (maintenant: number) => {
    const dt = Math.min((maintenant - avant) / 1000, 1 / 30);
    avant = maintenant;
    pas(dt);
    placer();
    renderer.render(scene, camera);
    if (premiere) {
      premiere = false;
      quandPret();
    }
    if (visible && !document.hidden) image = requestAnimationFrame(boucle);
  };

  const reprendre = () => {
    cancelAnimationFrame(image);
    if (visible && !document.hidden) {
      avant = performance.now();
      image = requestAnimationFrame(boucle);
    }
  };
  const io = new IntersectionObserver(([e]) => { visible = e.isIntersecting; reprendre(); }, { rootMargin: '120px' });
  io.observe(zone);
  document.addEventListener('visibilitychange', reprendre);
  reprendre();

  return () => {
    cancelAnimationFrame(image);
    io.disconnect();
    ro.disconnect();
    document.removeEventListener('visibilitychange', reprendre);
    window.removeEventListener('pointermove', surSouris);
    window.removeEventListener('touchmove', surDoigt);
    geo.dispose();
    matiere.dispose();
    carte.dispose();
    renderer.dispose();
    canvas.remove();
  };
}
