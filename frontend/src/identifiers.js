// Kennungen (REFN, UID, EXID) von Familien, Quellen, Archiven und Medien – Umwandlung für Formular und API

export const identifiersFromApi = list =>
  (list ?? []).map(r => ({ id: r.id ?? null, kind: r.kind ?? 'REFN', value: r.value ?? '', type: r.type ?? '' }))

/** zu sendende Zeilen (leere entfallen) – dieselbe Reihenfolge wie in der Antwort */
export const filledIdentifiers = rows => (rows ?? []).filter(r => (r.value ?? '').trim() !== '')

export const identifiersToApi = rows =>
  filledIdentifiers(rows).map(r => ({ id: r.id ?? null, kind: r.kind, value: r.value.trim(), type: r.kind === 'UID' ? '' : (r.type ?? '').trim() }))

/** IDs neuer Zeilen aus der Antwort übernehmen; false, wenn die Zahl nicht passt */
export function adoptIdentifiers(formRows, sentRows, savedRows) {
  if (formRows.length !== (savedRows ?? []).length) return false
  formRows.forEach((r, i) => { r.id = savedRows[i].id; if (sentRows?.[i]) sentRows[i].id = savedRows[i].id })
  return true
}
