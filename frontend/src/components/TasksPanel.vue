<script setup>
// Aufgaben des Stammbaums (Reiter am rechten Rand, EdgeSidebar.vue): offene nach Erinnerung (fällige zuerst) und
// Priorität, auf Wunsch auch die erledigten. Ein Klick öffnet die Person bzw. Familie, dort wird die Aufgabe bearbeitet.
import { computed } from 'vue'
import RecordLink from './RecordLink.vue'
import { openTasks, openTotal, doneTasks, loadTasks } from '../composables/tasks.js'
import { t } from '../i18n/index.js'
import { taskDate, isDue, priorityLevel, priorityLabel } from '../tasks.js'

const emit = defineEmits(['open'])

const showDone = computed(() => doneTasks.value !== null)
const toggleDone = () => showDone.value ? (doneTasks.value = null) : loadTasks({ done: true })
const due = computed(() => openTasks.value.filter(isDue).length)
</script>

<template>
  <div class="tasks-panel">
    <p v-if="!openTasks.length" class="tasks-empty">{{ t('tasks.panelEmpty') }}</p>
    <p v-else-if="due" class="tasks-due-note"><i class="pi pi-bell" /> {{ t('tasks.dueCount', { n: due }) }}</p>
    <ul>
      <li v-for="task in openTasks" :key="task.id" class="tasks-item">
        <RecordLink :type="task.owner.type" :id="task.owner.id" class="tasks-link" @click="emit('open', task.owner)">
          <span class="tasks-desc">
            <span v-if="priorityLevel(task.priority) === 'high'" class="tasks-high" :title="priorityLabel(task.priority)">!</span>
            {{ task.description }}
          </span>
          <span class="tasks-meta">
            <span :class="['tasks-owner', task.owner.sex && 'sex-' + task.owner.sex]">
              <i :class="['pi', task.owner.type === 'family' ? 'pi-users' : 'pi-user']" /> {{ task.owner.label }}</span>
            <span v-if="task.reminder_date" :class="['tasks-date', { 'tasks-overdue': isDue(task) }]">
              <i class="pi pi-bell" /> {{ taskDate(task.reminder_date) }}</span>
          </span>
        </RecordLink>
      </li>
    </ul>
    <p v-if="openTotal > openTasks.length" class="tasks-empty">{{ t('tasks.more', { n: openTotal - openTasks.length }) }}</p>

    <button type="button" class="tasks-toggle" @click="toggleDone">
      <i :class="['pi', showDone ? 'pi-chevron-up' : 'pi-chevron-down']" /> {{ t(showDone ? 'tasks.hideDone' : 'tasks.showDone') }}
    </button>
    <ul v-if="showDone">
      <li v-for="task in doneTasks" :key="task.id" class="tasks-item tasks-item-done">
        <RecordLink :type="task.owner.type" :id="task.owner.id" class="tasks-link" @click="emit('open', task.owner)">
          <span class="tasks-desc">{{ task.description }}</span>
          <span class="tasks-meta">
            <span class="tasks-owner"><i :class="['pi', task.owner.type === 'family' ? 'pi-users' : 'pi-user']" /> {{ task.owner.label }}</span>
            <span v-if="task.completed_date" class="tasks-date"><i class="pi pi-check" /> {{ taskDate(task.completed_date) }}</span>
          </span>
        </RecordLink>
      </li>
      <li v-if="!doneTasks.length" class="tasks-empty">{{ t('tasks.noneDone') }}</li>
    </ul>
  </div>
</template>

<style scoped>
.tasks-panel { padding: .5rem .3rem; }
.tasks-panel ul { list-style: none; margin: 0; padding: 0; }
.tasks-empty { font-size: .82rem; color: var(--color-muted); padding: 0 .6rem; margin: .3rem 0; }
.tasks-due-note { font-size: .8rem; color: var(--color-error); padding: 0 .6rem; margin: .2rem 0 .4rem; }
.tasks-item { border-radius: var(--radius-sm); }
.tasks-item:hover { background: var(--color-surface); }
.tasks-link { display: flex; flex-direction: column; gap: .1rem; padding: .35rem .6rem; color: var(--color-text); text-decoration: none; }
.tasks-desc { font-size: .85rem; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
.tasks-high { display: inline-block; margin-right: .2rem; color: var(--color-error); font-weight: 700; }
.tasks-meta { display: flex; gap: .6rem; font-size: .74rem; color: var(--color-muted); min-width: 0; }
.tasks-owner { flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tasks-owner .pi, .tasks-date .pi { font-size: .65rem; }
.tasks-date { flex-shrink: 0; white-space: nowrap; }
.tasks-overdue { color: var(--color-error); font-weight: 600; }
.tasks-item-done .tasks-desc { text-decoration: line-through; color: var(--color-muted); }
.tasks-toggle { display: flex; align-items: center; gap: .35rem; margin: .6rem .3rem .2rem; padding: .25rem .3rem; border: 0; background: none;
                color: var(--color-muted); font: inherit; font-size: .78rem; cursor: pointer; border-radius: var(--radius-sm); }
.tasks-toggle:hover { color: var(--color-text); background: var(--color-surface); }
.tasks-toggle .pi { font-size: .65rem; }
</style>
