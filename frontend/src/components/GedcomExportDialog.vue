<script setup>
import { ref, computed, watch } from 'vue'
import Dialog from 'openvue/dialog'
import Button from 'openvue/button'
import Checkbox from 'openvue/checkbox'
import { gedcomExportUrl } from '../api/trees.js'
import { showGedcomExport, exportFileName, canPickLocation, saveExport } from '../composables/gedcomExport.js'
import SavedSearchSelect from './SavedSearchSelect.vue'
import { savedSearches, savedSearchName } from '../composables/savedSearches.js'
import { useNotify } from '../composables/feedback.js'
import { t, locale } from '../i18n/index.js'

/**
 * GEDCOM-Export: Version (5.5.1 oder 7.0), mit oder ohne Medien, dann Speicherort wählen
 * (wo der Browser das kann, sonst Download-Ordner). Version und Medien-Wahl bleiben gespeichert.
 */
const props = defineProps({ tree: { type: Object, default: null } })   // { id, name, media_count }
const visible = showGedcomExport
const notify  = useNotify()

const PREF_KEY = 'avunculus.gedcomExport'
const readPref = () => { try { return JSON.parse(localStorage.getItem(PREF_KEY)) ?? {} } catch { return {} } }
const version  = ref(readPref().version === '7.0' ? '7.0' : '5.5.1')
const media    = ref(!!readPref().media)
const busy     = ref(false)
watch([version, media], () => { try { localStorage.setItem(PREF_KEY, JSON.stringify({ version: version.value, media: media.value })) } catch { /* egal */ } })

const mediaCount = computed(() => props.tree?.media_count ?? 0)
const withMedia  = computed(() => media.value && mediaCount.value > 0)
const ext        = computed(() => withMedia.value ? (version.value === '7.0' ? 'gdz' : 'zip') : 'ged')
const fileName   = computed(() => exportFileName(props.tree?.name, ext.value))

const VERSIONS = ['5.5.1', '7.0']
// Teilexport: nur die Treffer einer gespeicherten Suche mit ihren Familien (nicht gemerkt – jedes Mal neu wählen)
const filter = ref(null)
watch(visible, v => { if (v) filter.value = null })

async function submit() {
  if (!props.tree || busy.value) return
  const params = new URLSearchParams()
  if (version.value === '7.0') params.set('version', '7.0')
  if (withMedia.value) params.set('media', '1')
  if (filter.value) params.set('filter', String(filter.value))
  const query = params.toString()
  const url = gedcomExportUrl(props.tree.id) + (query ? '?' + query : '')
  busy.value = true
  try {
    const result = await saveExport(url, {
      name: fileName.value, ext: ext.value,
      mime: withMedia.value ? 'application/zip' : 'text/plain',
      description: t(withMedia.value ? 'gedcomExport.typeZip' : 'gedcomExport.typeGed'),
    })
    if (result === 'cancelled') return
    if (result === 'saved') notify.success(t('gedcomExport.saved', { name: fileName.value }))
    visible.value = false
  } catch (e) {
    notify.error(t('gedcomExport.error') + (e?.message ? ': ' + e.message : ''))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:visible="visible" modal :draggable="false" :header="t('gedcomExport.title')"
    :closable="!busy" :close-on-escape="!busy" :style="{ width: '34rem' }" :breakpoints="{ '600px': '95vw' }">
    <form class="gedcom-export" novalidate @submit.prevent="submit">
      <fieldset class="export-versions">
        <legend>{{ t('gedcomExport.version') }}</legend>
        <label v-for="v in VERSIONS" :key="v" :class="['export-version', { checked: version === v }]">
          <input v-model="version" type="radio" name="gedcom-version" :value="v" :disabled="busy" />
          <span>
            <strong>GEDCOM {{ v }}</strong>
            <small class="muted">{{ t('gedcomExport.hint' + v.replace(/\./g, '')) }}</small>
          </span>
        </label>
      </fieldset>

      <label :class="['export-media', { disabled: !mediaCount }]">
        <Checkbox v-model="media" binary :disabled="!mediaCount || busy" input-id="export-media" />
        <span>
          {{ !mediaCount ? t('gedcomExport.noMedia') : mediaCount === 1 ? t('gedcomExport.mediaOne')
             : t('gedcomExport.media', { n: mediaCount.toLocaleString(locale) }) }}
          <small v-if="mediaCount" class="muted">{{ t(version === '7.0' ? 'gedcomExport.mediaGdz' : 'gedcomExport.mediaZip') }}</small>
        </span>
      </label>

      <div v-if="savedSearches.length" class="export-filter">
        <label for="export-filter">{{ t('gedcomExport.filter') }}</label>
        <SavedSearchSelect v-model="filter" input-id="export-filter" size="small" />
        <small class="muted">{{ filter ? t('gedcomExport.filterHint', { name: savedSearchName(filter) }) : t('gedcomExport.filterNone') }}</small>
      </div>

      <div class="export-target">
        <div><span class="muted">{{ t('gedcomExport.file') }}</span> <strong>{{ fileName }}</strong></div>
        <small class="muted">{{ t(canPickLocation ? 'gedcomExport.pickHint' : 'gedcomExport.downloadHint') }}</small>
      </div>
      <p v-if="busy" class="muted"><i class="pi pi-spin pi-spinner" /> {{ t('gedcomExport.busy') }}</p>
      <button type="submit" hidden />
    </form>

    <template #footer>
      <Button :label="t('action.cancel')" severity="secondary" outlined :disabled="busy" @click="visible = false" />
      <Button :label="t(canPickLocation ? 'gedcomExport.saveAs' : 'gedcomExport.download')"
        :icon="canPickLocation ? 'pi pi-save' : 'pi pi-download'" :loading="busy" :disabled="!tree" @click="submit" />
    </template>
  </Dialog>
</template>

<style scoped>
.gedcom-export { display: flex; flex-direction: column; gap: .9rem; }
.export-versions { border: 0; padding: 0; margin: 0; display: grid; gap: .4rem; }
.export-versions legend { font-weight: 600; margin-bottom: .35rem; padding: 0; }
.export-version {
  display: flex; gap: .6rem; align-items: flex-start; cursor: pointer;
  padding: .55rem .7rem; border: 1px solid var(--color-border); border-radius: 8px;
}
.export-version.checked { border-color: var(--color-primary); background: var(--color-surface-alt); }
.export-version input { margin-top: .2rem; accent-color: var(--color-primary); }
.export-version span, .export-media span { display: flex; flex-direction: column; gap: .1rem; }
.export-media { display: flex; gap: .6rem; align-items: flex-start; cursor: pointer; }
.export-media.disabled { cursor: default; color: var(--color-muted); }
.export-filter { display: flex; flex-direction: column; gap: .3rem; }
.export-filter label { font-weight: 600; }
.export-target { display: flex; flex-direction: column; gap: .2rem; padding-top: .7rem; border-top: 1px solid var(--color-border); }
</style>
