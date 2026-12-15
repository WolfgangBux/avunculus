<script setup>
import { ref, watch } from 'vue'
import Dialog from 'openvue/dialog'
import Button from 'openvue/button'
import InputText from 'openvue/inputtext'
import Textarea from 'openvue/textarea'
import { fetchTrees, updateTree, deleteTree, setTreePublic } from '../api/trees.js'
import { isAdmin } from '../auth.js'
import { useAsk, useNotify } from '../composables/feedback.js'
import { t } from '../i18n/index.js'

const visible = defineModel('visible', { type: Boolean, default: false })
const props   = defineProps({ currentId: { type: Number, default: null } })
const emit    = defineEmits(['open', 'changed', 'deleted'])

const ask    = useAsk()
const notify = useNotify()

const trees    = ref([])
const loading  = ref(false)
const editId   = ref(null)
const edit     = ref({ name: '', description: '', copyright: '', language: '' })

async function load() {
  loading.value = true
  try   { trees.value = await fetchTrees() }
  catch { notify.error(t('file.loadError')) }
  finally { loading.value = false }
}

watch(visible, v => { if (v) { editId.value = null; load() } })

function open(tree) {
  if (editId.value) return
  emit('open', tree)
  visible.value = false
}

/** Name und Angaben aus der GEDCOM-Kopfzeile (Beschreibung, Urheberrecht, Sprache) bearbeiten */
function startRename(tree) {
  editId.value = tree.id
  edit.value   = { name: tree.name, description: tree.description ?? '', copyright: tree.copyright ?? '', language: tree.language ?? '' }
}

async function saveRename() {
  const name = edit.value.name.trim()
  if (!name) return
  try {
    await updateTree(editId.value, { ...edit.value, name })
    editId.value = null
    await load()
    emit('changed')
  } catch {
    notify.error(t('action.saveError'))
  }
}

async function remove(tree) {
  const ok = await ask(t('file.deleteConfirm', {
    name: tree.name, persons: tree.person_count, sources: tree.source_count,
  }))
  if (!ok) return
  try {
    await deleteTree(tree.id)
    notify.success(t('file.deleted', { name: tree.name }))
    await load()
    emit('deleted', tree)
  } catch {
    notify.error(t('file.deleteError'))
  }
}

async function togglePublic(tree) {
  try {
    await setTreePublic(tree.id, !tree.is_public)
    notify.success(t(tree.is_public ? 'privacy.madePrivate' : 'privacy.madePublic', { name: tree.name }))
    await load()
    emit('changed')
  } catch {
    notify.error(t('action.saveError'))
  }
}

function formatDate(s) {
  const d = new Date(String(s).replace(' ', 'T'))
  return isNaN(d) ? '' : d.toLocaleDateString()
}
</script>

<template>
  <Dialog v-model:visible="visible" modal :draggable="false" :header="t(isAdmin ? 'file.manageTitle' : 'file.openTitle')"
    :style="{ width: '38rem' }" :breakpoints="{ '700px': '95vw' }">

    <p v-if="loading && !trees.length" class="muted">{{ t('common.loading') }}</p>

    <ul v-else class="tree-file-list">
      <li v-for="tr in trees" :key="tr.id"
        :class="['tree-file', { current: tr.id === currentId }]"
        role="button" tabindex="0" @click="open(tr)" @keydown.enter="open(tr)">
        <div class="tree-file-icon"><i class="pi pi-sitemap" /></div>

        <div class="tree-file-info">
          <template v-if="editId === tr.id">
            <div class="tree-file-edit" @click.stop @keydown.esc.stop="editId = null">
              <InputText v-model="edit.name" size="small" fluid autofocus :aria-label="t('file.name')"
                @keydown.enter.stop="saveRename" />
              <label :for="'tree-desc-' + tr.id">{{ t('file.description') }}</label>
              <Textarea :id="'tree-desc-' + tr.id" v-model="edit.description" rows="2" auto-resize fluid />
              <label :for="'tree-copr-' + tr.id">{{ t('file.copyright') }}</label>
              <InputText :id="'tree-copr-' + tr.id" v-model="edit.copyright" size="small" fluid @keydown.enter.stop="saveRename" />
              <label :for="'tree-lang-' + tr.id">{{ t('file.language') }}</label>
              <InputText :id="'tree-lang-' + tr.id" v-model="edit.language" size="small" :placeholder="t('file.languagePlaceholder')"
                @keydown.enter.stop="saveRename" />
            </div>
          </template>
          <template v-else>
            <div class="tree-file-name">
              {{ tr.name }}
              <span v-if="tr.id === currentId" class="tree-file-badge">{{ t('file.current') }}</span>
              <span v-if="tr.is_public && isAdmin" class="tree-file-badge tree-file-public" v-tooltip.top="t('privacy.publicHint')">
                <i class="pi pi-globe" /> {{ t('privacy.public') }}
              </span>
            </div>
            <div class="tree-file-meta">
              {{ t('file.meta', { persons: tr.person_count, families: tr.family_count, sources: tr.source_count }) }}
              · {{ formatDate(tr.created_at) }}
            </div>
          </template>
        </div>

        <div v-if="isAdmin" class="tree-file-actions" @click.stop>
          <template v-if="editId === tr.id">
            <Button icon="pi pi-check" text rounded size="small" :aria-label="t('action.save')" @click="saveRename" />
            <Button icon="pi pi-times" text rounded size="small" severity="secondary" :aria-label="t('action.cancel')" @click="editId = null" />
          </template>
          <template v-else>
            <Button :icon="tr.is_public ? 'pi pi-globe' : 'pi pi-lock'" text rounded size="small"
              :severity="tr.is_public ? undefined : 'secondary'"
              :aria-label="tr.is_public ? t('privacy.makePrivate') : t('privacy.makePublic')"
              v-tooltip.top="tr.is_public ? t('privacy.makePrivate') : t('privacy.makePublic')" @click="togglePublic(tr)" />
            <Button icon="pi pi-pencil" text rounded size="small" :aria-label="t('file.edit')" v-tooltip.top="t('file.edit')" @click="startRename(tr)" />
            <Button icon="pi pi-trash" text rounded size="small" severity="danger" :aria-label="t('action.delete')" v-tooltip.top="t('action.delete')" @click="remove(tr)" />
          </template>
        </div>
      </li>
    </ul>

    <template #footer>
      <Button :label="t('action.close')" severity="secondary" outlined @click="visible = false" />
    </template>
  </Dialog>
</template>
