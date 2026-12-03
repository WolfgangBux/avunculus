// Erstes Eingabefeld in einem eben geöffneten Bereich (z. B. neues Ereignis) fokussieren
import { nextTick, toValue } from 'vue'

const FOCUSABLE = 'input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled]), [role=combobox][tabindex="0"]'

/** root: Element, Ref oder Funktion, die es (nach dem nächsten Rendern) liefert */
export async function focusFirst(root) {
  await nextTick()
  toValue(root)?.querySelector(FOCUSABLE)?.focus()
}

/** Im zuletzt hinzugefügten Eintrag (letzter Treffer für selector in root) das erste Feld fokussieren */
export function focusLast(root, selector) {
  return focusFirst(() => {
    const all = toValue(root)?.querySelectorAll(selector)
    return all?.[all.length - 1]
  })
}

/**
 * Nach dem Schließen oder Entfernen eines Eintrags: Fokus auf die Zeile an dieser Stelle (sonst die letzte,
 * sonst fallback) – damit er nicht auf der Seite landet oder auf einem Knopf, der jetzt zum nächsten Eintrag gehört.
 * root: Element/Ref/Funktion; selector: die fokussierbaren Zeilen darin; fallback: Selektor in root
 */
export async function focusAt(root, selector, index, fallback = null) {
  await nextTick()
  const el = toValue(root)
  if (!el) return
  const all = el.querySelectorAll(selector)
  const target = all[Math.min(index, all.length - 1)] ?? (fallback && el.querySelector(fallback))
  target?.focus()
}

/**
 * Escape in einem Eintrags-Editor: schließen – außer eine Auswahl- oder Vorschlagsliste ist aufgeklappt, dann
 * schließt Escape nur diese. (Die Auswahlfelder der UI-Bibliothek verbrauchen Escape auch ohne offene Liste,
 * defaultPrevented hilft daher nicht.)
 */
export const escapeCloses = () =>
  !document.querySelector('.p-select-overlay, .p-autocomplete-overlay, .p-multiselect-overlay, .p-datepicker-panel')
