/**
 * Vergleichspreis in der Spotpreis-Analyse. Die Berechnung ist für beide
 * Varianten identisch (Menge × fester Preis), nur die Bezeichnung ändert sich.
 */
export type SpotComparisonType = 'eg' | 'fix';

export interface SpotComparisonLabels {
  /** Kurzname, z. B. in "Vorteil EG" oder "EG-Kosten" */
  short: string;
  /** Bezeichnung des Preises, z. B. "EG-Preis" */
  price: string;
  /** Beschriftung der Preiszeile unter dem Betrag */
  priceNote: string;
}

export const SPOT_COMPARISON_LABELS: Record<SpotComparisonType, SpotComparisonLabels> = {
  eg: { short: 'EG', price: 'EG-Preis', priceNote: 'Festpreis' },
  fix: { short: 'Fixpreis', price: 'Fixpreis', priceNote: 'Fixpreis' },
};
