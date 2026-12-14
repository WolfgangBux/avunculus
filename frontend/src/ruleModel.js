import { ATTRIBUTE_VALUES } from './personModel.js'

// Regelwerk der erweiterten Suche (backend/lib/PersonFilter.php) ↔ Bearbeitungsform im Regel-Baukasten.
// In der Bearbeitung steht „egal“ als eigener Wert (ANY) – ein leerer Wert zählt in Auswahlfeldern als „nichts gewählt“.

export const ANY = 'any'

/** Familienereignisse (wie FamilyFilter::EVENT_TYPES bzw. FamilyController im Backend) */
export const FAMILY_EVENT_TYPES = ['MARR', 'MARB', 'MARC', 'MARL', 'MARS', 'ENGA', 'DIV', 'DIVF', 'ANUL', 'CENS', 'RESI', 'EVEN']

/** Regeln je Art der Suche (Reihenfolge im Baukasten) */
export const RULES = {
  person: ['name', 'sex', 'parents', 'event', 'source', 'ancestors', 'descendants', 'relatives', 'family', 'saved'],
  family: ['event', 'children', 'partners', 'partner', 'source', 'saved'],
}

export function blankRule(rule) {
  switch (rule) {
    case 'group':       return { rule: 'group', match: 'all', rules: [blankRule('name')] }
    case 'name':        return { rule: 'name', given: '', surname: '' }
    case 'sex':         return { rule: 'sex', value: 'F' }
    case 'parents':     return { rule: 'parents', has: false }
    case 'event':       return { rule: 'event', has: true, type: ANY, from: null, to: null, place: null, place_label: '', value: '', cited: ANY }
    case 'ancestors':
    case 'descendants': return { rule, person: '', person_label: '', generations: null, self: false }
    case 'relatives':   return { rule: 'relatives', person: '', person_label: '', partners: false }
    case 'saved':       return { rule: 'saved', id: null }
    case 'source':      return { rule: 'source', source: null, source_label: '', title: '', page: '' }
    case 'children':    return { rule: 'children', min: null, max: null }
    case 'partners':    return { rule: 'partners', value: 'one' }
    case 'partner':     return { rule: 'partner', search: null, both: false }
    case 'family':      return { rule: 'family', search: null, role: 'any' }
  }
  return blankRule('name')
}

/** Neues Regelwerk zum Bearbeiten */
export const blankDefinition = (kind = 'person') => ({ match: 'all', rules: [blankRule(RULES[kind][0])] })

/** gespeichertes Regelwerk → Bearbeitungsform */
export function toEditable(def, kind = 'person') {
  const group = g => ({
    match: ['all', 'any', 'none'].includes(g?.match) ? g.match : 'all',
    rules: (g?.rules ?? []).map(rule),
  })
  const rule = r => {
    const base = blankRule(r.rule)
    if (r.rule === 'group') return { rule: 'group', ...group(r) }
    if (r.rule === 'event') return { ...base, ...r, type: r.type || ANY, cited: r.cited || ANY,
                                     from: r.from ?? null, to: r.to ?? null, place: r.place ?? null,
                                     place_label: r.place_label ?? '', value: r.value ?? '', has: r.has !== false }
    if (['ancestors', 'descendants', 'relatives'].includes(r.rule)) return { ...base, ...r, person: r.person ?? '', person_label: r.person_label ?? '' }
    if (r.rule === 'source') return { ...base, ...r, source: r.source ?? null, source_label: r.source_label ?? '', title: r.title ?? '', page: r.page ?? '' }
    return { ...base, ...r }
  }
  const g = group(def)
  if (!g.rules.length) g.rules.push(blankRule(RULES[kind][0]))
  return g
}

/**
 * Bearbeitungsform → Regelwerk zum Senden und Speichern: unvollständige Regeln (leerer Name, Ereignis ohne jede Angabe,
 * keine Person bzw. Suche gewählt) und leere Gruppen fallen weg, „egal“ wird wieder leer.
 */
export function toDefinition(def) {
  const group = g => ({ match: g.match, rules: g.rules.map(rule).filter(Boolean) })
  const rule = r => {
    switch (r.rule) {
      case 'group': { const g = group(r); return g.rules.length ? { rule: 'group', ...g } : null }
      case 'name':  return r.given.trim() || r.surname.trim() ? { rule: 'name', given: r.given.trim(), surname: r.surname.trim() } : null
      case 'sex':   return { rule: 'sex', value: r.value }
      case 'parents': return { rule: 'parents', has: !!r.has }
      case 'event': {
        const type = r.type === ANY ? '' : r.type, cited = r.cited === ANY ? null : r.cited
        if (!type && !r.from && !r.to && !r.place && !r.value.trim() && !cited) return null
        return { rule: 'event', has: r.has, type, from: r.from || null, to: r.to || null, place: r.place || null,
                 place_label: r.place ? r.place_label : '', value: showsValue(r) ? r.value.trim() : '', cited }
      }
      case 'ancestors':
      case 'descendants':
        return r.person ? { rule: r.rule, person: Number(r.person), person_label: r.person_label, generations: r.generations || null, self: !!r.self } : null
      case 'relatives': return r.person ? { rule: 'relatives', person: Number(r.person), person_label: r.person_label, partners: !!r.partners } : null
      case 'saved':     return r.id ? { rule: 'saved', id: Number(r.id) } : null
      case 'source':
        if (r.source) return { rule: 'source', source: Number(r.source), source_label: r.source_label, page: r.page.trim() }
        return r.title.trim() ? { rule: 'source', title: r.title.trim(), page: r.page.trim() } : null
      case 'children':  return r.min != null || r.max != null ? { rule: 'children', min: r.min ?? null, max: r.max ?? null } : null
      case 'partners':  return { rule: 'partners', value: r.value }
      case 'partner':   return r.search ? { rule: 'partner', search: Number(r.search), both: !!r.both } : null
      case 'family':    return r.search ? { rule: 'family', search: Number(r.search), role: r.role } : null
    }
    return null
  }
  return group(def)
}

// Wert nur bei Merkmalen, sonstigem Ereignis oder beliebigem Ereignis (wie im Baukasten angezeigt)
const showsValue = r => r.type === ANY || r.type === 'EVEN' || ATTRIBUTE_VALUES.includes(r.type)
// (bei Familien gibt es keinen Wert – das Backend übergeht ihn)

/** Hat das Regelwerk mindestens eine Regel? („keine der folgenden“ ohne Regeln wäre der ganze Baum) */
export const hasRules = def => def.rules.length > 0
