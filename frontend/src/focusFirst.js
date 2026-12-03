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
