import { apiRequest } from './backend';

export interface SpotPriceToSave {
  timestamp: Date;
  priceEurMwh: number;
  priceCtKwh: number;
}

export interface SaveSpotPricesResult {
  /** Anzahl gespeicherter Preise */
  saved: number;
  /** Anzahl der Preise, die gespeichert werden sollten */
  total: number;
  /** Gesetzt, wenn das Speichern vorzeitig abgebrochen wurde */
  error?: string;
}

export interface StoredSpotPrice {
  /** Tatsächlicher Zeitpunkt (UTC); für die Anzeige mit utcToCETDate umrechnen */
  timestamp: Date;
  priceCtKwh: number;
}

export interface SpotPriceStatus {
  count: number;
  first: Date | null;
  last: Date | null;
}

const BATCH_SIZE = 5000;
const BATCH_ATTEMPTS = 2;

/** Anzahl und Zeitraum der gespeicherten Spotpreise des angemeldeten Benutzers. */
export async function getSpotPriceStatus(): Promise<SpotPriceStatus> {
  const status = await apiRequest<{ count: number; first: number | null; last: number | null }>(
    'spot-prices.php?action=status'
  );
  return {
    count: status.count,
    first: status.first !== null ? new Date(status.first * 1000) : null,
    last: status.last !== null ? new Date(status.last * 1000) : null,
  };
}

/** Alle gespeicherten Spotpreise des angemeldeten Benutzers, zeitlich aufsteigend. */
export async function loadSpotPrices(): Promise<StoredSpotPrice[]> {
  const data = await apiRequest<{ ts: number[]; eur: number[] }>('spot-prices.php?action=list');
  return data.ts.map((seconds, index) => ({
    timestamp: new Date(seconds * 1000),
    priceCtKwh: data.eur[index] / 10,
  }));
}

/**
 * Speichert Spotpreise und ergänzt dabei den vorhandenen Bestand (gleiche
 * Zeitpunkte werden überschrieben). Bricht das Speichern ab, sagt das Ergebnis,
 * wie viele Preise gespeichert wurden, statt den Rest stillschweigend zu verlieren.
 */
export async function saveSpotPrices(prices: SpotPriceToSave[]): Promise<SaveSpotPricesResult> {
  const total = prices.length;
  let saved = 0;

  for (let i = 0; i < prices.length; i += BATCH_SIZE) {
    const batch = prices.slice(i, i + BATCH_SIZE);
    const body = {
      ts: batch.map(price => Math.round(price.timestamp.getTime() / 1000)),
      eur: batch.map(price => price.priceEurMwh),
    };

    let lastError = '';
    for (let attempt = 0; attempt < BATCH_ATTEMPTS; attempt++) {
      try {
        await apiRequest('spot-prices.php?action=save', body);
        lastError = '';
        break;
      } catch (err) {
        lastError = err instanceof Error ? err.message : 'Speichern fehlgeschlagen';
      }
    }

    if (lastError) {
      return { saved, total, error: lastError };
    }

    saved += batch.length;
  }

  return { saved, total };
}

export async function deleteAllSpotPrices(): Promise<void> {
  await apiRequest('spot-prices.php?action=delete', {});
}
