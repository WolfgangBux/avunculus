// Entfernen mit „Rückgängig“ statt Rückfrage: ein Eintrag (Name, Ereignis, Quellenangabe …) verschwindet
// sofort, eine Leiste unten (UndoBar in App.vue) bietet für einige Sekunden an, ihn wieder einzufügen.
// Das automatische Speichern sichert beides; ein wieder eingefügter Eintrag wird neu angelegt.
import { shallowRef } from 'vue'

const LIFE = 8000

/** Angebot, das die Leiste zeigt: { text, restore } oder null */
export const undoOffer = shallowRef(null)
let timer = null

export function clearUndo() {
  clearTimeout(timer)
  undoOffer.value = null
}

/**
 * Eintrag i aus list (Array, z. B. form.names) entfernen und Rückgängig anbieten.
 * text: was entfernt wurde („Ereignis „Taufe“ entfernt“); after(): z. B. aufgeklappten Zustand zurücksetzen
 */
export function removeWithUndo(list, i, text, after = () => {}) {
  const [item] = list.splice(i, 1)
  after()
  clearTimeout(timer)
  undoOffer.value = {
    text,
    restore() {
      list.splice(Math.min(i, list.length), 0, item)
      after()
    },
  }
  timer = setTimeout(clearUndo, LIFE)
}

export function undo() {
  const offer = undoOffer.value
  clearUndo()
  offer?.restore()
}
