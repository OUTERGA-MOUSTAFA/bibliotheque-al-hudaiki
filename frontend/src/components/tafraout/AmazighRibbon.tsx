'use client';

import { useEffect, useRef, useState } from 'react';
import AmazighBand from './AmazighBand';

// La frise amazighe devient trois cordes en 3D (Three.js) qui bougent comme la mer :
//  - devant, une corde torsadée (trois brins) tissée du motif des tapis de l'Anti-Atlas ;
//  - derrière, deux cordes plus fines, du même motif en couleurs granit et nuit, estompées par la distance ;
//  - une houle douce et continue (vagues de Gerstner : crêtes plus pointues, creux plus larges),
//    et de temps en temps une grande vague qui arrive du côté (de la gauche en français, de la droite
//    en arabe) et soulève les cordes l'une après l'autre, de la plus lointaine à la plus proche ;
//  - le curseur (ou le doigt) pousse les cordes, et l'onde part de là.
//
// Les cordes gardent la place de l'ancienne frise (24 px) ; le canevas déborde au-dessus et au-dessous
// sans bloquer les clics (pointer-events: none) : le curseur est suivi sur toute la fenêtre.
// Three.js n'est chargé qu'une fois la page affichée ; en attendant, et si WebGL manque ou si
// « réduire les animations » est activé, la frise SVG d'origine reste affichée.
// La boucle s'arrête quand les cordes sortent de l'écran ou que l'onglet est caché.

const DEBORD = 110; // px de canevas au-dessus et au-dessous de la frise
const FOND = 0xfbf5f2; // crème du site : les cordes lointaines s'y fondent

type Palette = { fond: string; losange: string; coeur: string; demi: string; dents: string };

type Corde = {
  rayon: number; // px
  z: number; // profondeur (négatif = plus loin)
  decalage: number; // px vers le haut
  retard: number; // s : la grande vague l'atteint plus tôt ou plus tard
  pousse: number; // part de l'onde du curseur reçue
  brins: number; // creux des brins torsadés (0 = lisse)
  palette: Palette; // même motif de tapis, couleurs propres à chaque corde
};

// Les trois cordes portent le motif du tapis, chacune dans ses couleurs (nuit, granit, safran)
const CORDES: Corde[] = [
  {
    rayon: 9, z: -300, decalage: 48, retard: -0.9, pousse: 0.3, brins: 0.16,
    palette: { fond: '#45507e', losange: '#e5a833', coeur: '#fbf5f2', demi: '#e8a890', dents: '#eef0f7' },
  },
  {
    rayon: 10.5, z: -150, decalage: 26, retard: -0.45, pousse: 0.55, brins: 0.15,
    palette: { fond: '#a85a44', losange: '#f1c4b5', coeur: '#1d2747', demi: '#e5a833', dents: '#fcf1ed' },
  },
  {
    rayon: 12.5, z: 0, decalage: 0, retard: 0, pousse: 1, brins: 0.13,
    palette: { fond: '#1d2747', losange: '#c87157', coeur: '#e5a833', demi: '#f1c4b5', dents: '#fbf5f2' },
  },
];

export default function AmazighRibbon() {
  const zone = useRef<HTMLDivElement>(null);
  const [pret, setPret] = useState(false);

  useEffect(() => {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    let annule = false;
    let arreter: (() => void) | undefined;

    import('three')
      .then((THREE) => {
        if (annule || !zone.current) return;
        try {
          arreter = lancer(THREE, zone.current, () => setPret(true));
        } catch (e) {
          // Pas de WebGL (ou autre souci) : la frise SVG reste
          console.warn('Cordes 3D désactivées :', e);
        }
      })
      .catch((e) => console.warn('Cordes 3D non chargées :', e));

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

// Motif du tapis (même dessin que AmazighBand), dessiné en grand pour rester net
function textureMotif(THREE: typeof import('three'), anisotropie: number, p: Palette) {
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
  g.fillStyle = p.fond;
  g.fillRect(0, 0, c.width, c.height);
  chemin([[24, 3], [35, 12], [24, 21], [13, 12]], p.losange);
  chemin([[24, 8], [29, 12], [24, 16], [19, 12]], p.coeur);
  chemin([[0, 3], [11, 12], [0, 21]], p.demi);
  chemin([[48, 3], [37, 12], [48, 21]], p.demi);
  chemin([[0, 0], [6, 3], [12, 0], [18, 3], [24, 0], [30, 3], [36, 0], [42, 3], [48, 0]], p.dents, 0.9);
  chemin([[0, 24], [6, 21], [12, 24], [18, 21], [24, 24], [30, 21], [36, 24], [42, 21], [48, 24]], p.dents, 0.9);

  const t = new THREE.CanvasTexture(c);
  t.wrapS = THREE.RepeatWrapping;
  t.wrapT = THREE.RepeatWrapping;
  t.colorSpace = THREE.SRGBColorSpace;
  t.anisotropy = anisotropie;
  return t;
}

function lancer(THREE: typeof import('three'), zone: HTMLDivElement, quandPret: () => void): () => void {
  const petit = window.innerWidth < 640;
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
    filter: 'drop-shadow(0 14px 12px rgba(29, 39, 71, 0.18))',
  });
  zone.appendChild(canvas);

  const sens = document.documentElement.dir === 'rtl' ? -1 : 1; // côté d'où arrive la grande vague

  const scene = new THREE.Scene();
  const camera = new THREE.PerspectiveCamera(30, 1, 1, 8000);
  scene.add(new THREE.AmbientLight(0xffffff, 1.55));
  scene.add(new THREE.HemisphereLight(0xfff4e8, 0x1d2747, 0.55));
  const soleil = new THREE.DirectionalLight(0xfff1e0, 2.1); // lumière chaude, d'en haut et de face
  soleil.position.set(-0.35 * sens, 1, 0.8);
  scene.add(soleil);

  const anisotropie = renderer.capabilities.getMaxAnisotropy();
  const N = petit ? 120 : 200; // segments le long d'une corde
  const R = petit ? 12 : 16; // segments autour

  // Géométrie d'un tube (anneaux de R+1 sommets, couture dupliquée pour la texture)
  const cordes = CORDES.map((c) => {
    const positions = new Float32Array((N + 1) * (R + 1) * 3);
    const uvs = new Float32Array((N + 1) * (R + 1) * 2);
    const indices: number[] = [];
    for (let i = 0; i < N; i++) {
      for (let j = 0; j < R; j++) {
        const a = i * (R + 1) + j;
        const b = a + R + 1;
        indices.push(a, b, a + 1, b, b + 1, a + 1);
      }
    }
    const geo = new THREE.BufferGeometry();
    geo.setAttribute('position', new THREE.BufferAttribute(positions, 3));
    geo.setAttribute('uv', new THREE.BufferAttribute(uvs, 2));
    geo.setIndex(indices);
    const motif = textureMotif(THREE, anisotropie, c.palette);
    const matiere = new THREE.MeshLambertMaterial({ map: motif });
    const mesh = new THREE.Mesh(geo, matiere);
    scene.add(mesh);
    return { ...c, geo, matiere, motif, positions, uvs };
  });

  // Onde libre poussée par le curseur (équation des ondes, partagée par les trois cordes)
  const h = new Float32Array(N + 1);
  const vh = new Float32Array(N + 1);

  let largeur = 1;
  let hauteur = 1;
  let longueur = 1;
  const taille = () => {
    largeur = zone.clientWidth || 1;
    hauteur = zone.clientHeight + DEBORD * 2;
    renderer.setSize(largeur, hauteur, false);
    camera.aspect = largeur / hauteur;
    const distance = hauteur / 2 / Math.tan(THREE.MathUtils.degToRad(15));
    camera.position.set(0, 0, distance);
    camera.updateProjectionMatrix();
    // Les cordes lointaines se fondent dans le crème du site
    scene.fog = new THREE.Fog(FOND, distance + 20, distance + 650);
    longueur = largeur * 1.5 + 300; // dépasse des deux bords, même pour les cordes lointaines
  };
  taille();
  const ro = new ResizeObserver(taille);
  ro.observe(zone);

  // Curseur, en px dans le repère du canevas (origine au centre, y vers le haut)
  const curseur = { x: 0, y: 0, vy: 0, actif: false, vu: 0 };
  const suivre = (clientX: number, clientY: number) => {
    const r = canvas.getBoundingClientRect();
    const x = clientX - r.left - r.width / 2;
    const y = -(clientY - r.top - r.height / 2);
    const dedans = clientY > r.top - 40 && clientY < r.bottom + 40;
    if (curseur.actif && dedans) curseur.vy = curseur.vy * 0.5 + (y - curseur.y) * 0.5;
    curseur.x = x;
    curseur.y = y;
    curseur.actif = dedans;
    curseur.vu = performance.now();
  };
  const surSouris = (e: PointerEvent) => suivre(e.clientX, e.clientY);
  const surDoigt = (e: TouchEvent) => e.touches[0] && suivre(e.touches[0].clientX, e.touches[0].clientY);
  window.addEventListener('pointermove', surSouris, { passive: true });
  window.addEventListener('touchmove', surDoigt, { passive: true });

  const xDe = (i: number) => -longueur / 2 + (i / N) * longueur;

  const physique = (dt: number) => {
    for (let k = 0; k < 3; k++) {
      const d = dt / 3;
      for (let i = 1; i < N; i++) vh[i] += ((h[i - 1] + h[i + 1] - 2 * h[i]) * 650 - h[i] * 5 - vh[i] * 1.9) * d;
      for (let i = 1; i < N; i++) h[i] += vh[i] * d;
    }
    if (!curseur.actif) return;
    const recent = performance.now() - curseur.vu < 120;
    for (let i = 1; i < N; i++) {
      const dx = xDe(i) - curseur.x;
      const g = Math.exp(-(dx * dx) / (2 * 80 * 80));
      if (g < 0.01) continue;
      const ecart = curseur.y - h[i];
      if (Math.abs(ecart) < 120) vh[i] += g * ecart * 6 * dt;
      if (recent) vh[i] += g * curseur.vy * 22 * dt;
    }
    curseur.vy *= 0.9;
  };

  // Houle : deux vagues de Gerstner (le point avance et recule un peu : crêtes pointues)
  // + la grande vague qui traverse tout l'écran toutes les 9 secondes
  const houle = (x: number, t: number, c: Corde): [number, number] => {
    const tt = t + c.retard;
    const a1 = 0.0058 * x * sens - tt * 1.05;
    const a2 = 0.0131 * x * sens - tt * 1.6 + 1.7;
    let dx = -7 * Math.cos(a1) * sens - 2.5 * Math.cos(a2) * sens;
    let y = 15 * Math.sin(a1) + 6 * Math.sin(a2);
    // Grande vague : une bosse qui court du bord d'où elle vient vers l'autre
    const periode = 9;
    const cycle = ((tt % periode) + periode) % periode;
    const centre = sens * (-longueur / 2 - 250 + (cycle / 5.5) * (longueur + 500));
    const dist = (x - centre) / 230;
    const bosse = Math.exp(-dist * dist);
    y += 34 * bosse * (1 - 0.35 * dist * sens); // front plus raide que le dos, comme une vraie vague
    dx += -10 * bosse * dist;
    return [dx, y];
  };

  const pts = new Float32Array((N + 1) * 3);
  const placer = (t: number) => {
    for (const c of cordes) {
      // Centre de la corde
      for (let i = 0; i <= N; i++) {
        const x = xDe(i);
        const [dx, y] = houle(x, t, c);
        pts[i * 3] = x + dx;
        pts[i * 3 + 1] = Math.max(-DEBORD + 20, Math.min(DEBORD - 6, y + c.decalage + h[i] * c.pousse));
        pts[i * 3 + 2] = c.z + 10 * Math.sin(x * 0.004 + t * 0.5);
      }
      // Anneaux autour du centre, avec trois brins torsadés qui roulent lentement
      const tour = 2; // le motif fait deux fois le tour de la corde
      const pas = (2 * Math.PI * c.rayon) / tour * 2; // un motif garde ses proportions (48 × 24)
      for (let i = 0; i <= N; i++) {
        const i0 = Math.max(i - 1, 0);
        const i1 = Math.min(i + 1, N);
        let tx = pts[i1 * 3] - pts[i0 * 3];
        let ty = pts[i1 * 3 + 1] - pts[i0 * 3 + 1];
        const l = Math.hypot(tx, ty) || 1;
        tx /= l;
        ty /= l;
        const nx = -ty; // normale dans le plan de l'écran ; la 2e direction est l'axe z
        const ny = tx;
        const s = (i / N) * longueur;
        for (let j = 0; j <= R; j++) {
          const phi = (j / R) * Math.PI * 2;
          const torsion = phi * 3 + s * 0.09 + t * 0.6; // 3 brins enroulés, qui tournent doucement
          const r = c.rayon * (1 - c.brins * Math.pow(Math.abs(Math.sin(torsion / 2)), 3));
          const cx = Math.cos(phi) * r;
          const cz = Math.sin(phi) * r;
          const k = (i * (R + 1) + j) * 3;
          c.positions[k] = pts[i * 3] + nx * cx;
          c.positions[k + 1] = pts[i * 3 + 1] + ny * cx;
          c.positions[k + 2] = pts[i * 3 + 2] + cz;
          const u = (i * (R + 1) + j) * 2;
          c.uvs[u] = s / pas + (j / R) * 0.5; // motif en spirale, comme une corde tressée
          c.uvs[u + 1] = (j / R) * tour;
        }
      }
      c.geo.attributes.position.needsUpdate = true;
      c.geo.attributes.uv.needsUpdate = true;
      c.geo.computeVertexNormals();
      c.geo.computeBoundingSphere();
    }
  };

  let visible = true;
  let image = 0;
  let avant = performance.now();
  let temps = 0;
  let premiere = true;

  const boucle = (maintenant: number) => {
    const dt = Math.min((maintenant - avant) / 1000, 1 / 30);
    avant = maintenant;
    temps += dt;
    physique(dt);
    placer(temps);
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
  const io = new IntersectionObserver(([e]) => { visible = e.isIntersecting; reprendre(); }, { rootMargin: '150px' });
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
    for (const c of cordes) {
      c.geo.dispose();
      c.matiere.dispose();
      c.motif.dispose();
    }
    renderer.dispose();
    canvas.remove();
  };
}
