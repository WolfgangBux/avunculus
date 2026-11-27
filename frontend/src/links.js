import { currentTreeId } from './trees.js'

/** Datensatztyp → Ansicht in der Adresse (#/<Baum>/<Ansicht>/<ID>, siehe composables/hashRoute.js) */
const VIEWS = { person: 'persons', family: 'families', source: 'sources', repository: 'repositories', place: 'places', media: 'media' }

/**
 * Adresse eines Datensatzes im aktuellen Stammbaum – für echte Links (mittlere Maustaste, Kontextmenü, Strg+Klick).
 * type: Datensatztyp oder direkt eine Ansicht (z. B. die eines Moduls); ohne id nur die Ansicht.
 */
export function recordHref(type, id = null) {
  if (!currentTreeId.value) return undefined
  return `#/${currentTreeId.value}/${VIEWS[type] ?? type}` + (id ? `/${id}` : '')
}
