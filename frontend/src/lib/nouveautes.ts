// Nouveautés : mêmes périodes que l'API (?nouveau=jour|semaine|mois, Book::nouveautes côté Laravel)
export const PERIODES = ['jour', 'semaine', 'mois'] as const;
export type Periode = (typeof PERIODES)[number];
export type CompteNouveautes = Record<Periode, number>;

export function periodeParDefaut(compte: CompteNouveautes | null): Periode | null {
  return compte ? PERIODES.find((p) => compte[p] > 0) ?? null : null;
}
