import { ref } from 'vue'

/** GEDCOM-Export-Dialog für die ganze App (in App.vue eingebunden) */
export const showGedcomExport = ref(false)

/** Wie GedcomExporter::fileName: „Familie Huber.ged“ */
export function exportFileName(treeName, ext) {
  const base = String(treeName ?? '').replace(/[^\p{L}\p{N} ._-]+/gu, '').trim() || 'Stammbaum'
  return `${base}.${ext}`
}

/** Kann der Browser nach dem Speicherort fragen? (Chrome, Edge, Opera; nicht Firefox und Safari) */
export const canPickLocation = typeof window !== 'undefined' && 'showSaveFilePicker' in window

/**
 * Datei von url speichern. Mit Speichern-Dialog des Browsers, wo es ihn gibt: erst Ort und Namen wählen,
 * dann wird die Antwort direkt in die Datei geschrieben. Sonst als gewöhnlicher Download.
 * Muss direkt aus einem Klick heraus aufgerufen werden (der Speichern-Dialog verlangt eine Nutzeraktion).
 * @returns 'saved' | 'download' | 'cancelled'
 */
export async function saveExport(url, { name, mime, ext, description }) {
  if (canPickLocation) {
    let handle = null
    try {
      handle = await window.showSaveFilePicker({ suggestedName: name, types: [{ description, accept: { [mime]: ['.' + ext] } }] })
    } catch (e) {
      if (e?.name === 'AbortError') return 'cancelled'
      // z. B. in einem eingebetteten Rahmen nicht erlaubt: dann wie ohne Speichern-Dialog
    }
    if (handle) {
      const res = await fetch(url, { credentials: 'same-origin' })
      if (!res.ok || !res.body) {
        let msg = ''
        try { msg = (await res.json())?.error ?? '' } catch { /* keine JSON-Antwort */ }
        throw new Error(msg || `HTTP ${res.status}`)
      }
      await res.body.pipeTo(await handle.createWritable())
      return 'saved'
    }
  }
  const a = document.createElement('a')
  a.href = url
  a.download = name
  document.body.appendChild(a)
  a.click()
  a.remove()
  return 'download'
}
