import { ref } from 'vue'
import de from './de.js'
import en from './en.js'

const LOCALES = { de, en }

export const locale = ref('de')

export function setLocale(lang) {
  if (LOCALES[lang]) locale.value = lang
}

export function t(key, params) {
  const msgs = LOCALES[locale.value] ?? LOCALES.de
  const val  = key.split('.').reduce((o, k) => (o != null ? o[k] : undefined), msgs)
  if (typeof val !== 'string') return key
  if (!params) return val
  return val.replace(/\{\{(\w+)\}\}/g, (_, k) => String(params[k] ?? `{{${k}}}`))
}

/**
 * Weitere Texte hinzufügen (Module): { de: { kb: { … } }, en: { … } } – vorhandene Schlüssel werden
 * zusammengeführt, gleichnamige Texte überschrieben. Nur bekannte Sprachen.
 */
export function addMessages(messages) {
  const merge = (target, src) => {
    for (const [k, v] of Object.entries(src ?? {})) {
      if (v && typeof v === 'object' && !Array.isArray(v)) merge(target[k] ??= {}, v)
      else target[k] = v
    }
  }
  for (const [lang, msgs] of Object.entries(messages ?? {})) {
    if (LOCALES[lang]) merge(LOCALES[lang], msgs)
  }
}

export const availableLocales = [
  { value: 'de', label: 'DE', name: 'Deutsch' },
  { value: 'en', label: 'EN', name: 'English' },
]
