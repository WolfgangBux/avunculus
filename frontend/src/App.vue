<script>
import { ref, reactive, computed, watch, watchEffect, onMounted, defineComponent } from 'vue'
import { usePrimeVue } from 'openvue/config'
import Toast from 'openvue/toast'
import UndoBar from './components/UndoBar.vue'
import ConfirmDialog from 'openvue/confirmdialog'
import Menu from 'openvue/menu'
import TieredMenu from 'openvue/tieredmenu'
import { recordHref } from './links.js'
import { fetchTrees, setTreeStartPerson, setTreePublic } from './api/trees.js'
import { currentTreeId, setCurrentTree, storedTreeId } from './trees.js'
import TreeOpenDialog     from './components/TreeOpenDialog.vue'
import TreeNewDialog      from './components/TreeNewDialog.vue'
import GedcomImportDialog from './components/GedcomImportDialog.vue'
import { fetchPerson }  from './api/persons.js'
import { fetchSource }  from './api/sources.js'
import { fetchRepository } from './api/repositories.js'
import { fetchPlace } from './api/places.js'
import { t, locale, setLocale, availableLocales } from './i18n/index.js'
import PersonForm  from './components/PersonForm.vue'
import PersonList  from './components/PersonList.vue'
import SourceForm  from './components/SourceForm.vue'
import SourceList  from './components/SourceList.vue'
import FamilyModal from './components/FamilyModal.vue'
import FamilyList   from './components/FamilyList.vue'
import FamilyEditor from './components/FamilyEditor.vue'
import RepositoryList from './components/RepositoryList.vue'
import RepositoryForm from './components/RepositoryForm.vue'
import TreeView    from './components/TreeView.vue'
import PlaceList   from './components/PlaceList.vue'
import PlaceForm   from './components/PlaceForm.vue'
import PlaceOverview from './components/PlaceOverview.vue'
import MediaList   from './components/MediaList.vue'
import MediaForm   from './components/MediaForm.vue'
import StatisticsView from './components/StatisticsView.vue'
import CalendarView from './components/CalendarView.vue'
import FanChartView from './components/FanChartView.vue'
import RelationshipGraphView from './components/RelationshipGraphView.vue'
import AdvancedSearchView from './components/AdvancedSearchView.vue'
import { showSurnameInList, showSearchInList } from './composables/personListNav.js'
import RelativesTreeDialog from './components/RelativesTreeDialog.vue'
import { fetchMedia } from './api/media.js'
import LoginDialog     from './components/LoginDialog.vue'
import PasswordDialog  from './components/PasswordDialog.vue'
import UserAdminDialog from './components/UserAdminDialog.vue'
import ChangeLogDialog from './components/ChangeLogDialog.vue'
import MediaLightbox from './components/MediaLightbox.vue'
import CheckDialog from './components/CheckDialog.vue'
import DuplicateDialog from './components/DuplicateDialog.vue'
import { duplicateMerged } from './composables/duplicates.js'
import GedcomExportDialog from './components/GedcomExportDialog.vue'
import RelationshipDialog from './components/RelationshipDialog.vue'
import ReportDialog from './components/ReportDialog.vue'
import GlobalSearch from './components/GlobalSearch.vue'
import EdgeSidebar from './components/EdgeSidebar.vue'
import { pendingSearch } from './composables/searchPrefill.js'
import { openRelationship } from './composables/relationship.js'
import UpdateDialog from './components/UpdateDialog.vue'
import SettingsDialog from './components/SettingsDialog.vue'
import { checkUpdates, updateAvailable } from './composables/updates.js'
import { user, needsSetup, isAdmin, canEdit, loadMe, logout, userLabel, legalLinks, siteName } from './auth.js'
import { useNotify } from './composables/feedback.js'
import { useHashRoute } from './composables/hashRoute.js'
import { useTreeMenu, useUserMenu, useAnalysisMenu } from './composables/appMenus.js'
import { useNavOverflow } from './composables/navOverflow.js'
import { SOURCE_URL, APP_VERSION, LICENSES_URL } from './about.js'
import { moduleViews, loadModules } from './modules.js'
import { refreshTasksSoon } from './composables/tasks.js'

export default defineComponent({
  components: { PersonForm, PersonList, SourceForm, SourceList, FamilyModal, FamilyList, FamilyEditor, RepositoryList, RepositoryForm, PlaceList, PlaceForm, PlaceOverview, MediaList, MediaForm, StatisticsView, CalendarView, FanChartView, RelationshipGraphView, AdvancedSearchView, RelativesTreeDialog, TreeView, Toast, UndoBar, ConfirmDialog,
                Menu, TieredMenu, TreeOpenDialog, TreeNewDialog, GedcomImportDialog, LoginDialog, PasswordDialog, UserAdminDialog, ChangeLogDialog, MediaLightbox, CheckDialog, DuplicateDialog, GedcomExportDialog, RelationshipDialog, ReportDialog, GlobalSearch, EdgeSidebar, UpdateDialog, SettingsDialog },

  setup() {
    const view = ref('tree')

    // Name der Seite (Einstellungen) als Titel im Browser; ohne Namen „Avunculus – Ahnenforschung“
    watchEffect(() => { document.title = siteName.value || `Avunculus – ${t('app.tagline')}` })

    // ── Datei: Stammbäume ─────────────────────────────────
    const trees       = ref([])
    const currentTree = computed(() => trees.value.find(tr => tr.id === currentTreeId.value) ?? null)
    const showOpen    = ref(false)
    const showNew     = ref(false)
    const showImport  = ref(false)
    const treeMenu    = ref(null)

    const treeMenuItems = useTreeMenu({
      currentTree,
      // neuer Baum aus den Verwandten: die gerade im Personen-Tab geöffnete Person
      relativesFrom: () => view.value === 'persons' ? editingPerson.value : null,
      on: {
        open:   () => { showOpen.value = true },
        new:    () => { showNew.value = true },
        import: () => { showImport.value = true },
        relativesTree: p => openRelativesTree(p),
        togglePublic: () => toggleTreePublic(),
      },
    })

    // Geöffneten Baum öffentlich freigeben bzw. die Freigabe zurückziehen (auch in „Stammbaum laden“)
    async function toggleTreePublic() {
      const tree = currentTree.value
      if (!tree) return
      try {
        await setTreePublic(tree.id, !tree.is_public)
        notify.success(t(tree.is_public ? 'privacy.madePrivate' : 'privacy.madePublic', { name: tree.name }))
        await loadTrees()
      } catch {
        notify.error(t('action.saveError'))
      }
    }

    // ── Auswertung: Statistik, Berichte (vorbelegt mit der gerade gezeigten Person bzw. Familie), Werkzeuge ──
    const analysisMenu      = ref(null)
    const analysisMenuItems = useAnalysisMenu({
      context: () => ({
        person: view.value === 'persons' ? editingPerson.value?.id ?? treeRootId.value : treeRootId.value ?? startPersonId.value,
        family: view.value === 'families' ? editingFamilyId.value : null,
      }),
      on: {
        statistics: () => { view.value = 'statistics' },
        calendar:   () => { view.value = 'calendar' },
        advancedSearch: () => { view.value = 'search' },
        // mit der gerade gezeigten Person in der Mitte
        fan: () => {
          fanRootId.value = (view.value === 'persons' ? editingPerson.value?.id : null) ?? treeRootId.value ?? startPersonId.value ?? null
          view.value = 'fan'
        },
        graph: () => {
          graphRootId.value = (view.value === 'persons' ? editingPerson.value?.id : null) ?? treeRootId.value ?? startPersonId.value ?? null
          view.value = 'graph'
        },
        // vorbelegt mit der gerade gezeigten Person und der Startperson
        relationship: () => openRelationship(
          view.value === 'persons' ? editingPerson.value?.id : view.value === 'tree' ? treeRootId.value : null, startPersonId.value),
      },
    })

    // Quellen und Archive teilen sich einen Tab; er öffnet die zuletzt gezeigte der beiden Listen
    const sourcesView = ref('sources')
    watch(view, v => { if (v === 'sources' || v === 'repositories') sourcesView.value = v })

    // ── Neuer Stammbaum aus den Verwandten einer Person ───
    const showRelatives   = ref(false)
    const relativesPerson = ref(null)
    function openRelativesTree(p) {
      if (!p?.id) return
      const n = p.names?.[0]
      relativesPerson.value = { id: Number(p.id), name: p.name ?? [n?.given_name, n?.surname_prefix, n?.surname].filter(Boolean).join(' ') }
      showRelatives.value = true
    }

    // ── Anmeldung ─────────────────────────────────────────
    const notify       = useNotify()
    const showLogin    = ref(false)
    const showPassword = ref(false)
    const showUsers    = ref(false)
    const showSettings = ref(false)
    const userMenu     = ref(null)
    const userMenuItems = useUserMenu({ on: {
      password: () => { showPassword.value = true },
      users:    () => { showUsers.value = true },
      settings: () => { showSettings.value = true },
      logout:   () => doLogout(),
    } })

    // Nach An-/Abmelden sieht man andere Bäume und andere Daten: alles neu laden
    async function afterAuthChange() {
      editingMedia.value = null; editingPlace.value = null; editingPerson.value = null
      editingSource.value = null; editingRepository.value = null; familyPerson.value = null
      editingFamilyId.value = null; creatingFamily.value = false
      showNew.value = false
      await loadModules()
      await loadTrees()
    }
    async function onLoggedIn(u) {
      notify.success(t('auth.loggedIn', { name: userLabel(u) }))
      await afterAuthChange()
    }
    async function doLogout() {
      try { await logout() } catch { /* Sitzung ohnehin weg */ }
      notify.success(t('auth.loggedOut'))
      await afterAuthChange()
    }
    // Server meldet 401 (Sitzung abgelaufen, Konto gelöscht …)
    window.addEventListener('avunculus:unauthorized', async () => {
      if (!user.value) return
      await loadMe()
      if (!user.value) { notify.error(t('auth.sessionExpired')); await afterAuthChange() }
    })

    async function loadTrees() {
      try { trees.value = await fetchTrees() } catch { trees.value = [] }
      const ids = trees.value.map(tr => tr.id)
      if (!ids.includes(currentTreeId.value)) {
        const stored = storedTreeId()
        setCurrentTree(ids.includes(stored) ? stored : ids[0] ?? null)
      }
    }

    function openTree(tree) {
      // derselbe Baum (z. B. nach Import hinein): Ansichten neu laden statt neu aufbauen
      if (tree.id === currentTreeId.value) {
        personRefresh.value++; familyRefresh.value++; sourceRefresh.value++; placeRefresh.value++; mediaRefresh.value++
      }
      editingMedia.value  = null
      editingPlace.value  = null
      editingPerson.value = null
      editingSource.value = null
      familyPerson.value  = null
      setCurrentTree(tree.id)
      loadTrees()
    }

    async function onTreeDeleted(tree) {
      if (tree.id === currentTreeId.value) setCurrentTree(null)
      await loadTrees()
    }

    // Beim Start: Position aus der Adresse übernehmen (Neuladen, Lesezeichen)
    onMounted(async () => {
      await loadMe()
      if (needsSetup.value) showLogin.value = true   // erster Start: Administrator anlegen
      await loadModules()   // vor parseHash: Module bringen eigene Ansichten mit
      const h = parseHash()
      if (h) setCurrentTree(h.tree)   // wird von loadTrees übernommen, wenn es den Baum gibt
      await loadTrees()
      await applyHash(h)
    })

    // Hauptperson beim Öffnen eines Baums: festgelegte Startperson, sonst die zuletzt gewählte
    // (im Browser gemerkt – nur Komfort, darf fehlen), sonst wählt der Server
    const rootKey    = () => 'avunculus.treeRoot.' + currentTreeId.value
    const treeRootId = ref(null)
    const startPersonId = computed(() => currentTree.value?.start_person_id ?? null)
    watch(() => currentTree.value?.id, () => {
      let stored = null
      try { stored = Number(localStorage.getItem(rootKey())) || null } catch { /* kein Storage */ }
      treeRootId.value = startPersonId.value ?? stored
    }, { immediate: true })

    // Startperson festlegen (Administratoren) – Baumliste aktualisieren, Ansicht bleibt
    async function setStartPerson(personId) {
      try {
        const tree = await setTreeStartPerson(currentTreeId.value, personId)
        trees.value = trees.value.map(tr => tr.id === tree.id ? tree : tr)
        notify.success(personId ? t('startPerson.saved') : t('startPerson.cleared'))
      } catch {
        notify.error(t('action.saveError'))
      }
    }
    watch(treeRootId, id => {
      try { if (id && currentTreeId.value) localStorage.setItem(rootKey(), String(id)) } catch { /* kein Storage */ }
    })

    // Vom Personen-Tab in den Stammbaum: die gerade gewählte Person wird Hauptperson
    function goTree() {
      if (view.value === 'persons' && editingPerson.value?.id) treeRootId.value = Number(editingPerson.value.id)
      view.value = 'tree'
    }
    // Vom Stammbaum zu den Personen: die Hauptperson wird zum Bearbeiten geöffnet
    async function goPersons() {
      const fromTree = view.value === 'tree' && treeRootId.value
      view.value = 'persons'
      if (fromTree && Number(editingPerson.value?.id) !== Number(treeRootId.value)) {
        await startEditPerson({ id: treeRootId.value }).catch(() => {})
      }
    }
    function showInTree(person) {
      treeRootId.value = Number(person.id)
      view.value = 'tree'
    }
    async function editFromTree(person) {
      view.value = 'persons'
      await startEditPerson(person)
    }
    function createFromTree() {
      editingPerson.value = null
      view.value = 'persons'
    }

    // PrimeVue-eigene Texte (Aria-Labels, leere Listen …) an die App-Sprache koppeln
    const primevue = usePrimeVue()
    // Admins sehen im Benutzermenü, wenn es eine neue Version gibt (der Server fragt höchstens täglich)
    watch(isAdmin, admin => { if (admin) checkUpdates() }, { immediate: true })

    watch(locale, () => {
      Object.assign(primevue.config.locale, {
        accept:             t('action.yes'),
        reject:             t('action.no'),
        emptyMessage:       t('common.empty'),
        emptySearchMessage: t('person.search.noMatch'),
      })
    }, { immediate: true })

    // ── Personen ──────────────────────────────────────────
    const personRefresh = ref(0)
    const editingPerson = ref(null)
    const familyPerson  = ref(null)

    async function startEditPerson(person) {
      editingPerson.value = await fetchPerson(person.id)
    }
    // Automatisch gespeichert: die Fassung vom Server wird zur bearbeiteten Person (auch eine eben
    // angelegte); shown = false, wenn das Formular inzwischen schon eine andere Person zeigt
    function onPersonSaved(person, shown = true) {
      personRefresh.value++
      refreshTasksSoon()   // Zahl am Reiter „Aufgaben“
      if (shown && person?.id) editingPerson.value = person
    }
    function onCancelEditPerson() { editingPerson.value = null }
    // „Neue Person“: Formular ausdrücklich leeren (auch wenn schon keine gewählt ist, das Formular aber eine eben
    // erfasste zeigt) und den Fokus in den Vornamen setzen
    const newPersonKey = ref(0)
    function newPerson() {
      editingPerson.value = null
      newPersonKey.value++
    }

    const familyAdding  = ref(null)   // gleich Vater, Mutter oder Partner suchen bzw. anlegen
    function openFamily(person) { familyAdding.value = null; familyPerson.value = person }
    // Beziehungsdialog aus dem Personenformular: Hauptname für die Anzeige übernehmen
    function openFamilyFor(person, adding = null) {
      familyAdding.value = adding
      familyPerson.value = { ...(person.names?.[0] ?? {}), ...person, id: person.id }
    }
    function closeFamily()      { familyPerson.value = null }
    function onFamilyChanged()  { personRefresh.value++; familyRefresh.value++; refreshTasksSoon() }

    // ── Familien ──────────────────────────────────────────
    const familyRefresh   = ref(0)
    const editingFamilyId = ref(null)
    const creatingFamily  = ref(false)

    function selectFamily(id)  { editingFamilyId.value = id; creatingFamily.value = false }
    function startNewFamily()  { editingFamilyId.value = null; creatingFamily.value = true }
    function onFamilyEdited()  { familyRefresh.value++; personRefresh.value++; refreshTasksSoon() }
    function onFamilyCreated(id) {
      creatingFamily.value  = false
      editingFamilyId.value = id
      onFamilyEdited()
    }
    function onFamilyDeleted(id) {
      if (editingFamilyId.value === id) editingFamilyId.value = null
      onFamilyEdited()
    }
    function openFamilyEditor(id) {
      familyPerson.value = null
      selectFamily(id)
      view.value = 'families'
    }

    // ── Quellen ───────────────────────────────────────────
    const sourceRefresh = ref(0)
    const editingSource = ref(null)

    async function startEditSource(source) {
      editingSource.value = await fetchSource(source.id)
    }
    // Automatisch gespeichert: die Fassung vom Server wird zur bearbeiteten Quelle (auch eine eben angelegte);
    // shown = false, wenn das Formular inzwischen schon eine andere zeigt
    function onSourceSaved(source, shown = true) {
      sourceRefresh.value++
      if (shown) editingSource.value = source
    }
    function onCancelEditSource() { editingSource.value = null }

    // ── Archive (REPO) ────────────────────────────────────
    const repoRefresh       = ref(0)
    const editingRepository = ref(null)

    async function startEditRepository(repo) {
      editingRepository.value = await fetchRepository(repo.id)
    }
    function onRepositorySaved(repo, shown = true) {
      repoRefresh.value++
      sourceRefresh.value++          // Quellenliste zeigt den Archivnamen
      if (shown) editingRepository.value = repo
    }
    function onRepositoryDeleted(id) {
      if (editingRepository.value?.id === id) editingRepository.value = null
      sourceRefresh.value++
    }
    // Querverweise Quelle ⇄ Archiv
    async function openRepositoryFromSource(id) {
      view.value = 'repositories'
      await startEditRepository({ id })
    }
    async function openSourceFromRepository(id) {
      view.value = 'sources'
      await startEditSource({ id })
    }

    // ── Orte ──────────────────────────────────────────────
    const placeRefresh = ref(0)
    const editingPlace = ref(null)

    async function selectPlace(id) {
      editingPlace.value = await fetchPlace(id)
    }
    async function openPlaceFromStats(id) {
      view.value = 'places'
      await selectPlace(id)
    }
    // „Nächster Ort ohne Koordinaten“ in der Karte der Ortsansicht
    const placeListEl = ref(null)
    const placeStats  = ref(null)   // Zahlen der Ortsliste für die Übersicht
    function nextMissingPlace() {
      const id = placeListEl.value?.nextMissing(editingPlace.value?.id)
      if (id) selectPlace(id)
      else notify.info(t('place.area.allDone'))
    }
    function onPlaceSaved(place, shown = true) {
      if (shown) editingPlace.value = place
      placeRefresh.value++
    }
    // Unterort/neuer Ort angelegt oder zusammengeführt: dorthin wechseln
    function onPlaceChanged(place) {
      editingPlace.value = place
      placeRefresh.value++
    }
    function onPlaceDeleted(place) {
      editingPlace.value = null
      placeRefresh.value++
    }

    // ── Medien ────────────────────────────────────────────
    const mediaRefresh = ref(0)
    const editingMedia = ref(null)

    async function selectMedia(id) {
      editingMedia.value = await fetchMedia(id)
    }
    function onMediaChanged(m) {
      if (m) editingMedia.value = m
      mediaRefresh.value++
    }
    function onMediaDeleted() {
      editingMedia.value = null
      mediaRefresh.value++
      personRefresh.value++   // Hauptbilder in Listen
      loadTrees()             // Medienanzahl (Export-Menü)
    }
    async function openPersonFromMedia(id) {
      view.value = 'persons'
      await startEditPerson({ id })
    }
    async function openSourceFromMedia(id) {
      view.value = 'sources'
      await startEditSource({ id })
    }
    // Wolke (Auswertung): Personenliste auf diesen Nachnamen stellen bzw. nach dem Vornamen suchen
    function openSurname(surname) {
      showSurnameInList(surname)
      view.value = 'persons'
    }
    function openGivenName(name) {
      showSearchInList(name)
      view.value = 'persons'
    }
    // Treffer der Suche (Kopfzeile) in seinem Tab öffnen
    async function openFromSearch({ type, id }) {
      if (type === 'person') return openPersonFromMedia(id)
      if (type === 'family') { view.value = 'families'; return selectFamily(id) }
      if (type === 'source') return openSourceFromMedia(id)
      if (type === 'place')  return openPlaceFromStats(id)
      if (type === 'media')  { view.value = 'media'; await selectMedia(id) }
      if (type === 'repository') return openRepositoryFromSource(id)
    }

    // ── Hauptnavigation: Tabs und Auswertung; was nicht in die Leiste passt, steht unter „Mehr“ ──
    const navTabs = computed(() => [
      { key: 'tree',     icon: 'pi pi-sitemap',     label: t('nav.tree'),     active: view.value === 'tree',     go: goTree },
      { key: 'persons',  icon: 'pi pi-user',        label: t('nav.persons'),  active: view.value === 'persons',  go: goPersons },
      { key: 'families', icon: 'pi pi-users',       label: t('nav.families'), active: view.value === 'families', go: () => { view.value = 'families' } },
      { key: 'sources',  icon: 'pi pi-book',        label: t('nav.sources'),
        active: view.value === 'sources' || view.value === 'repositories', go: () => { view.value = sourcesView.value } },
      { key: 'places',   icon: 'pi pi-map-marker',  label: t('nav.places'),   active: view.value === 'places',   go: () => { view.value = 'places' } },
      { key: 'media',    icon: 'pi pi-images',      label: t('nav.media'),    active: view.value === 'media',    go: () => { view.value = 'media' } },
      // Ansichten der Module (modules.js)
      ...moduleViews.value.map(mv => ({ key: mv.key, icon: mv.icon, label: typeof mv.label === 'function' ? mv.label() : mv.label, active: view.value === mv.key,
                                        go: () => { view.value = mv.key } })),
    ])
    const navEl    = ref(null)
    const navItems = ref([])      // Tabs, dann der Auswertungs-Knopf
    const moreBtn  = ref(null)
    const moreMenu = ref(null)
    const { visible: navVisible, measuring: navMeasuring, update: updateNav } = useNavOverflow({ nav: navEl, items: navItems, more: moreBtn })
    watch([locale, () => currentTree.value?.name, user], updateNav)   // Beschriftungen bzw. Nachbarn ändern ihre Breite
    const analysisShown = computed(() => navMeasuring.value || navVisible.value > navTabs.value.length)
    // Hauptmenü als echte Links: Adresse der Ansicht mit dem Datensatz, den sie gerade zeigt bzw. wieder zeigen würde –
    // mittlere Maustaste, Strg+Klick und Kontextmenü öffnen sie in einem neuen Tab; ein einfacher Klick bleibt in der App (tab.go)
    const tabHref = tab => {
      const v = tab.key === 'sources' ? sourcesView.value : tab.key
      return recordHref(v, TABS[v]?.id() ?? null)
    }
    function onNavClick(e, tab) {
      if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return
      e.preventDefault()
      tab.go()
    }
    const moreItems = computed(() => [
      ...navTabs.value.slice(navVisible.value).map(tab => ({
        label: tab.label, icon: tab.icon, class: tab.active ? 'menu-active' : undefined, url: tabHref(tab),
        command: ({ originalEvent: e }) => {
          // Strg+Klick: der Browser öffnet den Link in einem neuen Tab
          if (e && (e.ctrlKey || e.metaKey || e.shiftKey)) return
          e?.preventDefault()
          tab.go()
        } })),
      ...(analysisShown.value ? [] : [{ label: t('nav.analysis'), icon: 'pi pi-chart-line', items: analysisMenuItems.value }]),
    ])
    const moreActive = computed(() => navTabs.value.slice(navVisible.value).some(tab => tab.active)
                                      || (!analysisShown.value && ['statistics', 'calendar', 'fan', 'graph', 'search'].includes(view.value)))

    // ── Position in der Adresse: #/<Baum>/<Ansicht>[/<ID>] (siehe composables/hashRoute.js) ──
    // Jeder Tab steht hier genau einmal: welche ID er in der Adresse merkt und wie er sie
    // wiederherstellt. Ein neuer Tab braucht nur einen weiteren Eintrag.
    const calendarId = ref(null)
    const fanRootId  = ref(null)
    const graphRootId = ref(null)
    const advSearchId = ref(null)
    // fertiges Regelwerk (z. B. aus der Ortsansicht) in der erweiterten Suche öffnen
    function openAdvancedSearchWith(search) {
      pendingSearch.value = search
      advSearchId.value = null
      view.value = 'search'
    }
    const TABS = {
      tree:     { id: () => treeRootId.value,        restore: id => { if (id) treeRootId.value = id } },
      persons:  { id: () => editingPerson.value?.id,
                  restore: id => id ? startEditPerson({ id }).catch(() => { editingPerson.value = null }) : (editingPerson.value = null) },
      families: { id: () => editingFamilyId.value,   restore: id => selectFamily(id) },
      sources:  { id: () => editingSource.value?.id,
                  restore: id => id ? startEditSource({ id }).catch(() => { editingSource.value = null }) : (editingSource.value = null) },
      repositories: { id: () => editingRepository.value?.id,
                      restore: id => id ? startEditRepository({ id }).catch(() => { editingRepository.value = null }) : (editingRepository.value = null) },
      places:   { id: () => editingPlace.value?.id,
                  restore: id => id ? selectPlace(id).catch(() => { editingPlace.value = null }) : (editingPlace.value = null) },
      media:    { id: () => editingMedia.value?.id,
                  restore: id => id ? selectMedia(id).catch(() => { editingMedia.value = null }) : (editingMedia.value = null) },
      statistics: { id: () => null, restore: () => {} },
      // Kalender: gewählter Tag, Monat und Jahr als Zahl (siehe CalendarView)
      calendar:   { id: () => calendarId.value, restore: id => { calendarId.value = id } },
      fan:        { id: () => fanRootId.value, restore: id => { fanRootId.value = id } },
      graph:      { id: () => graphRootId.value, restore: id => { graphRootId.value = id } },
      search:     { id: () => advSearchId.value, restore: id => { advSearchId.value = id } },
    }
    const BUILTIN_VIEWS = new Set(Object.keys(TABS))
    const { parseHash, applyHash } = useHashRoute({ view, tabs: TABS, trees })

    // Module: je Ansicht eine ID in der Adresse (z. B. das geöffnete Buch), die das Modul per v-model:route-id pflegt
    const moduleIds = reactive({})
    watch(moduleViews, list => {
      for (const mv of list) {
        TABS[mv.key] ??= { id: () => moduleIds[mv.key] ?? null, restore: id => { moduleIds[mv.key] = id } }
      }
      // Modul nach dem Abmelden nicht mehr verfügbar
      if (!BUILTIN_VIEWS.has(view.value) && !list.some(mv => mv.key === view.value)) view.value = 'tree'
    }, { immediate: true, flush: 'sync' })   // sync: parseHash() direkt nach loadModules() kennt die Ansichten schon

    // Zusammengeführt in der Dublettensuche: Listen neu laden; zeigt eine Ansicht einen der beiden Datensätze,
    // den bleibenden frisch laden (der entfallene ist gelöscht)
    watch(duplicateMerged, m => {
      if (!m) return
      const hit = id => id != null && (Number(id) === m.from || Number(id) === m.to)   // IDs aus der Adresse sind Text
      if (m.kind === 'persons') {
        personRefresh.value++; familyRefresh.value++
        if (hit(editingPerson.value?.id)) startEditPerson({ id: m.to }).catch(() => { editingPerson.value = null })
        if (Number(treeRootId.value) === m.from) treeRootId.value = m.to
      } else if (m.kind === 'families') {
        familyRefresh.value++; personRefresh.value++
        if (hit(editingFamilyId.value)) selectFamily(m.to)
      } else if (m.kind === 'sources') {
        sourceRefresh.value++
        if (hit(editingSource.value?.id)) startEditSource({ id: m.to }).catch(() => { editingSource.value = null })
      } else if (m.kind === 'places') {
        placeRefresh.value++; personRefresh.value++   // Personenlisten zeigen Geburtsorte
        if (hit(editingPlace.value?.id)) selectPlace(m.to).catch(() => { editingPlace.value = null })
      } else {
        repoRefresh.value++; sourceRefresh.value++
        if (hit(editingRepository.value?.id)) startEditRepository({ id: m.to }).catch(() => { editingRepository.value = null })
      }
    })

    return {
      updateAvailable, moduleViews, moduleIds,
      SOURCE_URL, APP_VERSION, LICENSES_URL,
      t, locale, setLocale, availableLocales,
      siteName, user, needsSetup, isAdmin, canEdit, userLabel, showLogin, showPassword, showUsers, showSettings, legalLinks, userMenu, userMenuItems, onLoggedIn,
      view, calendarId, fanRootId, graphRootId, advSearchId, openFromSearch, treeRootId, startPersonId, openRelationship, setStartPerson, goTree, goPersons, showInTree, editFromTree, createFromTree,
      navTabs, tabHref, onNavClick, navEl, navItems, navVisible, navMeasuring, moreBtn, moreMenu, moreItems, moreActive, analysisShown,
      trees, currentTree, currentTreeId, showOpen, showNew, showImport, treeMenu, treeMenuItems, analysisMenu, analysisMenuItems, sourcesView,
      loadTrees, openTree, onTreeDeleted,
      personRefresh, editingPerson, startEditPerson, onPersonSaved, onCancelEditPerson, newPersonKey, newPerson, showRelatives, relativesPerson, openRelativesTree,
      familyPerson, familyAdding, openFamily, openFamilyFor, closeFamily, onFamilyChanged,
      familyRefresh, editingFamilyId, creatingFamily, selectFamily, startNewFamily,
      onFamilyEdited, onFamilyCreated, onFamilyDeleted, openFamilyEditor,
      sourceRefresh, editingSource, startEditSource, onSourceSaved, onCancelEditSource,
      repoRefresh, editingRepository, startEditRepository, onRepositorySaved, onRepositoryDeleted,
      openRepositoryFromSource, openSourceFromRepository,
      placeRefresh, editingPlace, selectPlace, placeListEl, placeStats, nextMissingPlace, openAdvancedSearchWith, openPlaceFromStats, onPlaceSaved, onPlaceChanged, onPlaceDeleted,
      mediaRefresh, editingMedia, selectMedia, onMediaChanged, onMediaDeleted, openPersonFromMedia, openSourceFromMedia, openSurname, openGivenName,
    }
  },
})
</script>

<template>
<header class="app-header">
  <!-- Eigener Seitenname (Einstellungen): bis zu zwei Zeilen statt „Avunculus / Ahnenforschung“ -->
  <div :class="['brand', { 'brand-custom': siteName }]" :title="siteName || null">
    <img class="brand-logo" :src="'favicon.svg'" alt="" aria-hidden="true" />
    <div class="brand-text">
      <h1>{{ siteName || 'Avunculus' }}</h1>
      <span v-if="!siteName" class="tagline">{{ t('app.tagline') }}</span>
    </div>
  </div>

  <button class="tree-btn" aria-haspopup="true" aria-controls="tree-menu"
    :title="currentTree ? currentTree.name + (currentTree.is_public && isAdmin ? ' – ' + t('privacy.public') : '') : ''"
    @click="treeMenu.toggle($event)">
    <!-- Weltkugel: der Baum ist öffentlich freigegeben (für Admins sichtbar, wie in „Stammbaum laden“) -->
    <i :class="['pi', currentTree?.is_public && isAdmin ? 'pi-globe' : 'pi-sitemap']" />
    <span>{{ currentTree?.name ?? t('file.chooseTree') }}</span>
    <i class="pi pi-angle-down" />
  </button>
  <Menu id="tree-menu" ref="treeMenu" :model="treeMenuItems" popup />

  <nav ref="navEl" class="app-nav">
    <a v-for="(tab, i) in navTabs" :key="tab.key" :ref="el => (navItems[i] = el)" :href="tabHref(tab)" draggable="false"
      :class="['nav-tab', { active: tab.active, 'nav-hidden': i >= navVisible }]" :aria-current="tab.active ? 'page' : undefined"
      @click="onNavClick($event, tab)">{{ tab.label }}</a>
    <span :class="['nav-divider', { 'nav-hidden': !analysisShown }]" aria-hidden="true" />
    <button :ref="el => (navItems[navTabs.length] = el)"
      :class="['nav-tab', 'nav-menu', { active: ['statistics', 'calendar', 'fan', 'graph', 'search'].includes(view), 'nav-hidden': !analysisShown }]"
      aria-haspopup="true" aria-controls="analysis-menu"
      :aria-label="t('nav.analysis')" :title="t('nav.analysis')" @click="analysisMenu.toggle($event)">
      <i class="pi pi-chart-line nav-menu-icon" /><span class="nav-menu-label">{{ t('nav.analysis') }}</span> <i class="pi pi-angle-down" />
    </button>
    <TieredMenu id="analysis-menu" ref="analysisMenu" :model="analysisMenuItems" popup />
    <!-- „Mehr“: was nicht in die Leiste passt (beim Messen kurz sichtbar, um seine Breite zu kennen) -->
    <button ref="moreBtn" :class="['nav-tab', 'nav-menu', { active: moreActive, 'nav-hidden': !navMeasuring && !moreItems.length }]"
      aria-haspopup="true" aria-controls="more-menu" @click="moreMenu.toggle($event)">
      {{ t('nav.more') }} <i class="pi pi-angle-down" />
    </button>
    <TieredMenu id="more-menu" ref="moreMenu" :model="moreItems" popup />
  </nav>


  <GlobalSearch @open="openFromSearch" />

  <button v-if="user" class="user-btn" :title="userLabel(user)" :aria-label="userLabel(user)" aria-haspopup="true" aria-controls="user-menu" @click="userMenu.toggle($event)">
    <i :class="['pi', isAdmin ? 'pi-shield' : 'pi-user']" />
    <span>{{ userLabel(user) }}</span>
    <i class="pi pi-angle-down" />
    <span v-if="updateAvailable" class="update-dot" :title="t('update.dot')" />
  </button>
  <button v-else class="user-btn" @click="showLogin = true">
    <i class="pi pi-sign-in" />
    <span>{{ t('auth.login') }}</span>
  </button>
  <Menu id="user-menu" ref="userMenu" :model="userMenuItems" popup />

</header>

<div v-if="!user && currentTreeId" class="readonly-banner">
  <i class="pi pi-eye" /> {{ t('auth.readOnly') }}
</div>

<main v-if="!user && !currentTreeId && !needsSetup" class="app-main">
  <div class="card empty-hint public-empty">
    <i class="pi pi-lock" />
    <p><strong>{{ t('auth.noPublicTrees') }}</strong></p>
    <p>{{ t('auth.noPublicTreesHint') }}</p>
    <button class="user-btn" @click="showLogin = true"><i class="pi pi-sign-in" /> {{ t('auth.login') }}</button>
  </div>
</main>

<main v-if="currentTreeId" :key="currentTreeId + '/' + (user?.role ?? 'guest')" class="app-main">
  <TreeView
    v-if="view === 'tree'"
    :root-id="treeRootId"
    :start-id="startPersonId"
    @set-start="setStartPerson"
    :refresh="personRefresh"
    @select-root="id => treeRootId = id"
    @edit="editFromTree"
    @family="openFamily"
    @create="createFromTree"
  />

  <div v-if="view === 'persons'" class="workspace">
    <PersonList
      :refresh="personRefresh"
      :selected-id="editingPerson?.id ?? null"
      :selected-person="editingPerson"
      @edit="startEditPerson"
      @family="openFamily"
      @tree="showInTree"
      @create="newPerson"
    />
    <PersonForm
      v-if="canEdit || editingPerson"
      :edit-person="editingPerson"
      :new-key="newPersonKey"
      :start-person-id="startPersonId"
      :refresh="personRefresh"
      @set-start="setStartPerson"
      @person-saved="onPersonSaved"
      @edit-person="id => startEditPerson({ id })"
      @edit-family="openFamilyEditor"
      @relations="openFamilyFor"
      @relatives-tree="openRelativesTree"
      @relationship="id => openRelationship(id, startPersonId)"
      @open-place="openPlaceFromStats"
    />
    <div v-else class="card empty-hint">
      <i class="pi pi-user" />
      <p>{{ t('person.selectHint') }}</p>
    </div>
  </div>

  <div v-if="view === 'families'" class="workspace">
    <FamilyList
      :refresh="familyRefresh"
      :selected-id="editingFamilyId"
      @select="selectFamily"
      @create="startNewFamily"
      @deleted="onFamilyDeleted"
    />
    <FamilyEditor
      v-if="editingFamilyId || creatingFamily"
      :family-id="editingFamilyId"
      :creating="creatingFamily"
      @changed="onFamilyEdited"
      @created="onFamilyCreated"
      @deleted="onFamilyDeleted"
      @merged="onFamilyCreated"
      @cancel="creatingFamily = false"
      @show-person="m => editFromTree({ id: m.person_id })"
    />
    <div v-else class="card empty-hint">
      <i class="pi pi-users" />
      <p>{{ t('families.selectHint') }}</p>
    </div>
  </div>

  <div v-if="view === 'sources'" class="workspace">
    <SourceList :refresh="sourceRefresh" @switch="v => view = v" :selected-id="editingSource?.id ?? null" :selected-source="editingSource"
      @edit="startEditSource" @create="onCancelEditSource" />
    <SourceForm
      v-if="canEdit || editingSource"
      :edit-source="editingSource"
      @source-saved="onSourceSaved"
      @merged="onSourceSaved"
      @open-repository="openRepositoryFromSource"
    />
    <div v-else class="card empty-hint">
      <i class="pi pi-book" />
      <p>{{ t('source.selectHint') }}</p>
    </div>
  </div>

  <div v-if="view === 'repositories'" class="workspace">
    <RepositoryList :refresh="repoRefresh" @switch="v => view = v" :selected-id="editingRepository?.id ?? null"
      @edit="startEditRepository" @create="editingRepository = null" @deleted="onRepositoryDeleted" />
    <RepositoryForm v-if="canEdit || editingRepository" :edit-repository="editingRepository"
      @saved="onRepositorySaved" @merged="onRepositorySaved" @open-source="openSourceFromRepository" />
    <div v-else class="card empty-hint">
      <i class="pi pi-building" />
      <p>{{ t('repository.selectHint') }}</p>
    </div>
  </div>

  <div v-if="view === 'places'" class="workspace">
    <PlaceList ref="placeListEl" :refresh="placeRefresh" @stats="v => placeStats = v" :selected-id="editingPlace?.id ?? null" @select="selectPlace" @created="onPlaceChanged"
      @bulk-updated="editingPlace && selectPlace(editingPlace.id)"
      @bulk-deleted="ids => editingPlace && !ids.has(editingPlace.id) && (editingPlace = null)" />
    <PlaceForm v-if="editingPlace" :place="editingPlace"
      @saved="onPlaceSaved" @select="selectPlace" @created="onPlaceChanged" @merged="onPlaceChanged" @deleted="onPlaceDeleted"
      @next-missing="nextMissingPlace" @open-person="openPersonFromMedia" @open-family="openFamilyEditor"
      @advanced-search="openAdvancedSearchWith" />
    <PlaceOverview v-else :stats="placeStats" @filter="k => placeListEl?.setShow(k)" @locate="nextMissingPlace" />
  </div>

  <StatisticsView v-if="view === 'statistics'" :tree-name="currentTree?.name ?? ''"
    @open-person="openPersonFromMedia" @open-place="openPlaceFromStats" @open-surname="openSurname" @open-given="openGivenName" />

  <CalendarView v-if="view === 'calendar'" v-model:route-id="calendarId"
    @open-person="openPersonFromMedia" @open-family="openFamilyEditor" />

  <AdvancedSearchView v-if="view === 'search' && user" v-model:route-id="advSearchId" @open-person="openPersonFromMedia" @open-family="openFamilyEditor"
    @open-tree="tree => { loadTrees(); openTree(tree) }" />

  <FanChartView v-if="view === 'fan'" v-model:root-id="fanRootId"
    :fallback-id="Number(treeRootId ?? startPersonId) || null" @open-person="openPersonFromMedia" />

  <RelationshipGraphView v-if="view === 'graph'" v-model:root-id="graphRootId"
    :fallback-id="Number(treeRootId ?? startPersonId) || null" @open-person="openPersonFromMedia" @open-family="openFamilyEditor" />

  <template v-for="mv in moduleViews" :key="mv.key">
    <component :is="mv.component" v-if="view === mv.key" v-model:route-id="moduleIds[mv.key]"
      @open-person="openPersonFromMedia" @open-family="openFamilyEditor" @open-source="openSourceFromMedia"
      @changed="onFamilyEdited(); sourceRefresh++" />
  </template>

  <div v-if="view === 'media'" class="workspace workspace-media">
    <MediaList :refresh="mediaRefresh" :selected-id="editingMedia?.id ?? null" @select="selectMedia"
      @uploaded="m => { selectMedia(m.id); loadTrees() }" />
    <MediaForm v-if="editingMedia" :media="editingMedia"
      @saved="onMediaChanged" @deleted="onMediaDeleted"
      @open-person="openPersonFromMedia" @open-family="openFamilyEditor" @open-source="openSourceFromMedia" />
    <div v-else class="card empty-hint">
      <i class="pi pi-images" />
      <p>{{ t('media.selectHint') }}</p>
    </div>
  </div>
</main>

<EdgeSidebar @open="openFromSearch" />

<footer class="app-footer">
  <span>Avunculus {{ APP_VERSION }}</span>
  <a :href="SOURCE_URL" target="_blank" rel="noopener">{{ t('app.source') }}</a>
  <a :href="SOURCE_URL + '/blob/main/LICENSE'" target="_blank" rel="noopener">{{ t('app.license') }}</a>
  <a :href="LICENSES_URL" target="_blank" rel="noopener">{{ t('app.thirdParty') }}</a>
  <a v-if="legalLinks.imprint_url" :href="legalLinks.imprint_url" target="_blank" rel="noopener">{{ t('app.imprint') }}</a>
  <a v-if="legalLinks.privacy_url" :href="legalLinks.privacy_url" target="_blank" rel="noopener">{{ t('app.privacy') }}</a>
  <!-- Sprachwahl für Besucher (Angemeldete: im Benutzermenü) -->
  <span v-if="!user" class="footer-lang">
    <i class="pi pi-globe" aria-hidden="true" />
    <button v-for="l in availableLocales" :key="l.value" type="button" :class="{ active: locale === l.value }"
      :aria-pressed="locale === l.value" :lang="l.value" @click="setLocale(l.value)">{{ l.name }}</button>
  </span>
</footer>

<FamilyModal
  v-if="familyPerson"
  :person="familyPerson"
  :initial-adding="familyAdding"
  @close="closeFamily"
  @changed="onFamilyChanged"
  @edit-family="openFamilyEditor"
/>

<TreeOpenDialog v-model:visible="showOpen" :current-id="currentTreeId"
  @open="openTree" @changed="loadTrees" @deleted="onTreeDeleted" />
<LoginDialog v-model:visible="showLogin" :setup-mode="needsSetup" @done="onLoggedIn" />
<PasswordDialog v-model:visible="showPassword" />
<UserAdminDialog v-if="isAdmin" v-model:visible="showUsers" />
<SettingsDialog v-if="isAdmin" v-model:visible="showSettings" />
<ChangeLogDialog v-if="canEdit" />
<MediaLightbox />
<CheckDialog v-if="canEdit" />
<DuplicateDialog v-if="canEdit" />
<GedcomExportDialog v-if="canEdit" :tree="currentTree" />
<RelationshipDialog />
<ReportDialog />
<UpdateDialog v-if="isAdmin" />
<TreeNewDialog v-model:visible="showNew" @created="openTree" />
<RelativesTreeDialog v-model:visible="showRelatives" :person="relativesPerson" @open="tree => { loadTrees(); openTree(tree) }" />
<GedcomImportDialog v-model:visible="showImport" :current-tree-id="currentTreeId" @imported="loadTrees" @open="openTree" />

<Toast position="bottom-right" />
<UndoBar />
<ConfirmDialog :style="{ width: '26rem' }" />

</template>
