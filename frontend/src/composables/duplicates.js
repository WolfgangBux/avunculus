import { ref } from 'vue'

/** Dublettensuche für die ganze App (DuplicateDialog in App.vue eingebunden) */
export const showDuplicates = ref(false)

/**
 * Letztes Zusammenführen aus der Dublettensuche: { kind, from, to, n } – App.vue lädt daraufhin die Listen neu
 * und zeigt statt des entfallenen Datensatzes den bleibenden (n zählt hoch, damit jedes Mal ein Wechsel entsteht).
 */
export const duplicateMerged = ref(null)
