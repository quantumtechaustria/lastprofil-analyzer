import { supabase } from './supabase';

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

const LOCAL_STORAGE_KEY = 'spot_prices_local';
const BATCH_SIZE = 1000;
const BATCH_ATTEMPTS = 2;

/**
 * Speichert Spotpreise und ergänzt dabei den vorhandenen Bestand (gleiche
 * Zeitpunkte werden überschrieben). Angemeldet in Supabase, sonst lokal im
 * Browser. Bricht das Speichern ab, sagt das Ergebnis, wie viele Preise
 * gespeichert wurden, statt den Rest stillschweigend zu verlieren.
 */
export async function saveSpotPrices(prices: SpotPriceToSave[]): Promise<SaveSpotPricesResult> {
  const total = prices.length;
  if (total === 0) return { saved: 0, total };

  const { data: { user } } = await supabase.auth.getUser();

  if (!user) {
    try {
      const merged = new Map<string, { timestamp: string; price_eur_mwh: number; price_ct_kwh: number }>();

      const existing = localStorage.getItem(LOCAL_STORAGE_KEY);
      if (existing) {
        const parsed = JSON.parse(existing);
        (parsed.data || []).forEach((sp: any) => merged.set(new Date(sp.timestamp).toISOString(), sp));
      }

      prices.forEach(price => {
        const timestamp = price.timestamp.toISOString();
        merged.set(timestamp, {
          timestamp,
          price_eur_mwh: price.priceEurMwh,
          price_ct_kwh: price.priceCtKwh,
        });
      });

      const data = Array.from(merged.values()).sort((a, b) => a.timestamp.localeCompare(b.timestamp));

      localStorage.setItem(LOCAL_STORAGE_KEY, JSON.stringify({
        data,
        dateRange: {
          start: data[0].timestamp,
          end: data[data.length - 1].timestamp,
          totalHours: data.length,
        },
      }));

      return { saved: total, total };
    } catch (err) {
      return {
        saved: 0,
        total,
        error: err instanceof Error ? err.message : 'Lokales Speichern fehlgeschlagen',
      };
    }
  }

  const records = prices.map(price => ({
    user_id: user.id,
    timestamp: price.timestamp.toISOString(),
    price_eur_mwh: price.priceEurMwh,
    price_ct_kwh: price.priceCtKwh,
  }));

  let saved = 0;

  for (let i = 0; i < records.length; i += BATCH_SIZE) {
    const batch = records.slice(i, i + BATCH_SIZE);
    let lastError = '';

    for (let attempt = 0; attempt < BATCH_ATTEMPTS; attempt++) {
      const { error } = await supabase
        .from('spot_prices')
        .upsert(batch, {
          onConflict: 'user_id,timestamp',
          ignoreDuplicates: false,
        });

      if (!error) {
        lastError = '';
        break;
      }
      lastError = error.message;
    }

    if (lastError) {
      return { saved, total, error: lastError };
    }

    saved += batch.length;
  }

  return { saved, total };
}
