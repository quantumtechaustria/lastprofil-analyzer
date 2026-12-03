export interface EnergyChartsApiResponse {
  license_info: string;
  unix_seconds: number[];
  price: Array<number | null>;
  unit: string;
  deprecated?: boolean;
}

export interface EnergyChartsSpotPrice {
  timestamp: Date;
  priceEurMwh: number;
  priceCtKwh: number;
}

export interface EnergyChartsFetchResult {
  success: boolean;
  data?: EnergyChartsSpotPrice[];
  error?: string;
  dateRange?: {
    start: Date;
    end: Date;
    totalHours: number;
  };
  licenseInfo?: string;
  /**
   * Zeiträume, die trotz Wiederholung nicht geladen werden konnten.
   * Kann auch bei success === true gefüllt sein (Teilergebnis).
   */
  failedRanges?: FailedRange[];
}

export interface DateRange {
  start: Date;
  end: Date;
}

export interface FailedRange extends DateRange {
  error: string;
}

const SUPABASE_URL = import.meta.env.VITE_SUPABASE_URL;
const SUPABASE_ANON_KEY = import.meta.env.VITE_SUPABASE_ANON_KEY;

/** Pause zwischen zwei Monatsabrufen (die API drosselt schnelle Folgen) */
const CHUNK_DELAY_MS = 600;
/** Wartezeiten vor den Wiederholungen bei Rate-Limit, Serverfehler oder Netzwerkfehler */
const RETRY_DELAYS_MS = [2000, 5000, 10000];

const RATE_LIMIT_MESSAGE = 'API Rate Limit erreicht. Bitte versuchen Sie es später erneut.';

const wait = (ms: number) => new Promise(resolve => setTimeout(resolve, ms));

type ChunkResult =
  | { ok: true; prices: EnergyChartsSpotPrice[]; licenseInfo: string }
  | { ok: false; error: string; rateLimited: boolean };

async function fetchChunk(chunk: DateRange): Promise<ChunkResult> {
  const startStr = formatDateForApi(chunk.start);
  const endStr = formatDateForApi(chunk.end);
  const url = `${SUPABASE_URL}/functions/v1/energy-charts-proxy?startDate=${startStr}&endDate=${endStr}`;

  let lastError = 'Unbekannter Fehler beim API-Abruf';
  let rateLimited = false;

  for (let attempt = 0; attempt <= RETRY_DELAYS_MS.length; attempt++) {
    if (attempt > 0) {
      await wait(RETRY_DELAYS_MS[attempt - 1]);
    }

    let response: Response;
    try {
      response = await fetch(url, {
        headers: {
          'Authorization': `Bearer ${SUPABASE_ANON_KEY}`,
        },
      });
    } catch (error) {
      // Netzwerkfehler: erneut versuchen
      lastError = error instanceof Error ? error.message : 'Netzwerkfehler beim API-Abruf';
      rateLimited = false;
      continue;
    }

    if (!response.ok) {
      rateLimited = response.status === 429;
      lastError = rateLimited
        ? RATE_LIMIT_MESSAGE
        : `API Fehler: ${response.status} ${response.statusText}`;
      // Nur vorübergehende Fehler wiederholen
      if (rateLimited || response.status >= 500) continue;
      return { ok: false, error: lastError, rateLimited: false };
    }

    const apiData: EnergyChartsApiResponse = await response.json();

    if (!apiData.unix_seconds || !apiData.price) {
      return { ok: false, error: 'Ungültige API Antwort: Fehlende Daten', rateLimited: false };
    }

    if (apiData.unix_seconds.length !== apiData.price.length) {
      return { ok: false, error: 'Ungültige API Antwort: Datenlängen stimmen nicht überein', rateLimited: false };
    }

    const prices: EnergyChartsSpotPrice[] = [];
    apiData.unix_seconds.forEach((unixSeconds, index) => {
      const priceEurMwh = apiData.price[index];
      // Noch nicht veröffentlichte Preise kommen als null und dürfen nicht als 0 gespeichert werden
      if (priceEurMwh === null || priceEurMwh === undefined || !Number.isFinite(priceEurMwh)) return;
      prices.push({
        timestamp: new Date(unixSeconds * 1000),
        priceEurMwh,
        priceCtKwh: priceEurMwh / 10,
      });
    });

    return { ok: true, prices, licenseInfo: apiData.license_info || '' };
  }

  return { ok: false, error: lastError, rateLimited };
}

export async function fetchSpotPricesFromEnergyCharts(
  startDate: Date,
  endDate: Date
): Promise<EnergyChartsFetchResult> {
  return fetchSpotPriceRanges(splitIntoMonthlyChunks(startDate, endDate));
}

/**
 * Lädt Spotpreise für die angegebenen Zeiträume (je Zeitraum ein API-Abruf).
 * Bereits geladene Zeiträume bleiben erhalten, auch wenn ein späterer Abruf
 * scheitert; die gescheiterten stehen dann in failedRanges.
 */
export async function fetchSpotPriceRanges(ranges: DateRange[]): Promise<EnergyChartsFetchResult> {
  try {
    const allSpotPrices: EnergyChartsSpotPrice[] = [];
    const failedRanges: FailedRange[] = [];
    let licenseInfo = '';

    for (let i = 0; i < ranges.length; i++) {
      if (i > 0) {
        await wait(CHUNK_DELAY_MS);
      }

      const result = await fetchChunk(ranges[i]);

      if (!result.ok) {
        failedRanges.push({ ...ranges[i], error: result.error });
        if (result.rateLimited) {
          // Weitere Abrufe würden ebenfalls gedrosselt: Rest als offen melden
          ranges.slice(i + 1).forEach(rest => failedRanges.push({ ...rest, error: result.error }));
          break;
        }
        continue;
      }

      allSpotPrices.push(...result.prices);
      if (result.licenseInfo && !licenseInfo) {
        licenseInfo = result.licenseInfo;
      }
    }

    if (allSpotPrices.length === 0) {
      return {
        success: false,
        error: failedRanges.length > 0
          ? failedRanges[0].error
          : 'Keine Daten für den ausgewählten Zeitraum verfügbar',
        failedRanges,
      };
    }

    allSpotPrices.sort((a, b) => a.timestamp.getTime() - b.timestamp.getTime());

    const dateRange = {
      start: allSpotPrices[0].timestamp,
      end: allSpotPrices[allSpotPrices.length - 1].timestamp,
      totalHours: allSpotPrices.length,
    };

    return {
      success: true,
      data: allSpotPrices,
      dateRange,
      licenseInfo,
      failedRanges,
    };
  } catch (error) {
    return {
      success: false,
      error: error instanceof Error ? error.message : 'Unbekannter Fehler beim API-Abruf',
    };
  }
}

/**
 * Fasst einzelne Tage (YYYY-MM-DD, lokale Zeit) zu einem Zeitraum je Monat
 * zusammen: vom ersten bis zum letzten betroffenen Tag des Monats.
 */
export function daysToMonthlyRanges(days: string[]): DateRange[] {
  const byMonth = new Map<string, { first: string; last: string }>();

  days.forEach(day => {
    const monthKey = day.slice(0, 7);
    const entry = byMonth.get(monthKey);
    if (!entry) {
      byMonth.set(monthKey, { first: day, last: day });
    } else {
      if (day < entry.first) entry.first = day;
      if (day > entry.last) entry.last = day;
    }
  });

  const toLocalDate = (day: string) => {
    const [year, month, date] = day.split('-').map(Number);
    return new Date(year, month - 1, date);
  };

  return Array.from(byMonth.keys()).sort().map(monthKey => {
    const { first, last } = byMonth.get(monthKey)!;
    return { start: toLocalDate(first), end: toLocalDate(last) };
  });
}

export function formatFailedRanges(failedRanges: FailedRange[]): string {
  const fmt = (d: Date) => `${String(d.getDate()).padStart(2, '0')}.${String(d.getMonth() + 1).padStart(2, '0')}.${d.getFullYear()}`;
  return failedRanges.map(r => `${fmt(r.start)} - ${fmt(r.end)}`).join(', ');
}

function splitIntoMonthlyChunks(startDate: Date, endDate: Date): Array<{ start: Date; end: Date }> {
  const chunks: Array<{ start: Date; end: Date }> = [];

  let currentStart = new Date(startDate);
  currentStart.setHours(0, 0, 0, 0);

  const finalEnd = new Date(endDate);
  finalEnd.setHours(23, 59, 59, 999);

  while (currentStart < finalEnd) {
    const currentEnd = new Date(currentStart);
    currentEnd.setMonth(currentEnd.getMonth() + 1);
    currentEnd.setDate(0);
    currentEnd.setHours(23, 59, 59, 999);

    if (currentEnd > finalEnd) {
      currentEnd.setTime(finalEnd.getTime());
    }

    chunks.push({
      start: new Date(currentStart),
      end: new Date(currentEnd),
    });

    currentStart = new Date(currentEnd);
    currentStart.setDate(currentStart.getDate() + 1);
    currentStart.setHours(0, 0, 0, 0);
  }

  return chunks;
}

function formatDateForApi(date: Date): string {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

export function validateDateRange(startDate: Date, endDate: Date): string | null {
  if (startDate >= endDate) {
    return 'Enddatum muss nach dem Startdatum liegen';
  }

  const now = new Date();
  const maxDate = new Date(now);
  maxDate.setDate(maxDate.getDate() + 2);

  if (endDate > maxDate) {
    return 'Enddatum darf höchstens 2 Tage in der Zukunft liegen';
  }

  const minDate = new Date('2020-01-01');
  if (startDate < minDate) {
    return 'Startdatum darf nicht vor dem 01.01.2020 liegen';
  }

  return null;
}

export function getDefaultDateRange(): { start: Date; end: Date } {
  const now = new Date();
  const start = new Date(now);
  start.setDate(start.getDate() - 30);
  start.setHours(0, 0, 0, 0);

  const end = new Date(now);
  end.setDate(end.getDate() + 1);
  end.setHours(23, 59, 59, 999);

  return { start, end };
}
