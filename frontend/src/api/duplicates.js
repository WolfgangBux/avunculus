import { request } from './http.js'

/** Arten der Dublettensuche (Reihenfolge der Auswahl) */
export const DUPLICATE_KINDS = ['persons', 'families', 'sources', 'repositories', 'places']

/**
 * Mögliche Dubletten im aktuellen Baum (nur Bearbeiter):
 * { kind, items: [{ a, b, score, sure }], total, ignored, records: { id: Anzeige }, persons: { id: schlanke Personendaten } }
 */
export const fetchDuplicates = kind => request('GET', `/duplicates?kind=${encodeURIComponent(kind)}`)

/** Paar als „keine Dublette“ markieren – es erscheint nicht mehr */
export const ignoreDuplicate = (kind, a, b) => request('POST', '/duplicates/ignore', { kind, a, b })

/** Alle Markierungen „keine Dublette“ dieser Art aufheben */
export const resetIgnoredDuplicates = kind => request('DELETE', `/duplicates/ignore?kind=${encodeURIComponent(kind)}`)
