// Übergabe eines fertigen Regelwerks an die erweiterte Suche (z. B. „Als erweiterte Suche“ in der Ortsansicht):
// setzen, dann zur Suche wechseln – AdvancedSearchView übernimmt es, sucht sofort und leert es wieder.
import { ref } from 'vue'

export const pendingSearch = ref(null)   // { kind: 'person' | 'family', definition }
