/**
 * window.Avunculus – was Module von Avunculus bekommen (siehe modules/README.md).
 *
 * Ein Modul-Bundle wird als IIFE gebaut; seine Importe von 'vue', 'openvue/<name>' und
 * 'avunculus/<bereich>' zeigen auf diese Objekte (Vite/Rollup: external + output.globals,
 * output.interop = 'esModule'). So teilen sich Modul und App dieselbe Vue-Instanz, dasselbe Theme
 * und dieselbe Anmeldung. Diese Liste ist die Schnittstelle: was hier fehlt, gibt es für Module nicht.
 */
import * as vue from 'vue'

import * as autocomplete from 'openvue/autocomplete'
import * as badge from 'openvue/badge'
import * as button from 'openvue/button'
import * as card from 'openvue/card'
import * as checkbox from 'openvue/checkbox'
import * as column from 'openvue/column'
import * as datatable from 'openvue/datatable'
import * as dialog from 'openvue/dialog'
import * as divider from 'openvue/divider'
import * as fieldset from 'openvue/fieldset'
import * as iconfield from 'openvue/iconfield'
import * as inputgroup from 'openvue/inputgroup'
import * as inputgroupaddon from 'openvue/inputgroupaddon'
import * as inputicon from 'openvue/inputicon'
import * as inputnumber from 'openvue/inputnumber'
import * as inputtext from 'openvue/inputtext'
import * as menu from 'openvue/menu'
import * as message from 'openvue/message'
import * as multiselect from 'openvue/multiselect'
import * as popover from 'openvue/popover'
import * as progressbar from 'openvue/progressbar'
import * as progressspinner from 'openvue/progressspinner'
import * as radiobutton from 'openvue/radiobutton'
import * as select from 'openvue/select'
import * as selectbutton from 'openvue/selectbutton'
import * as splitbutton from 'openvue/splitbutton'
import * as tag from 'openvue/tag'
import * as textarea from 'openvue/textarea'
import * as tieredmenu from 'openvue/tieredmenu'
import * as togglebutton from 'openvue/togglebutton'
import * as toggleswitch from 'openvue/toggleswitch'
import * as tooltip from 'openvue/tooltip'
import * as useconfirm from 'openvue/useconfirm'
import * as usetoast from 'openvue/usetoast'

import { request, apiUrl } from './api/http.js'
import * as persons from './api/persons.js'
import * as families from './api/families.js'
import * as sources from './api/sources.js'
import * as repositories from './api/repositories.js'
import * as places from './api/places.js'
import * as i18n from './i18n/index.js'
import * as auth from './auth.js'
import * as trees from './trees.js'
import * as feedback from './composables/feedback.js'
import * as format from './format.js'
import * as gedcom from './gedcom.js'
import * as personModel from './personModel.js'
import PersonPicker  from './components/PersonPicker.vue'
import PlacePicker   from './components/PlacePicker.vue'
import SourcePicker  from './components/SourcePicker.vue'
import RecordLink    from './components/RecordLink.vue'
import SexSelect     from './components/SexSelect.vue'
import QualitySelect from './components/QualitySelect.vue'
import { APP_VERSION } from './about.js'

let host = null

export function installHost() {
  if (host) return host

  let expected = null
  const pending = {}

  window.Avunculus = {
    version: APP_VERSION,
    vue,
    openvue: {
      autocomplete, badge, button, card, checkbox, column, datatable, dialog, divider, fieldset, iconfield,
      inputgroup, inputgroupaddon, inputicon, inputnumber, inputtext, menu, message, multiselect, popover,
      progressbar, progressspinner, radiobutton, select, selectbutton, splitbutton, tag, textarea, tieredmenu,
      togglebutton, toggleswitch, tooltip, useconfirm, usetoast,
    },
    api: { request, apiUrl, persons, families, sources, repositories, places },
    i18n, auth, trees, feedback, format, gedcom, personModel,
    components: { PersonPicker, PlacePicker, SourcePicker, SexSelect, QualitySelect, RecordLink },

    /**
     * Anmeldung eines Moduls, beim Laden seines Bundles:
     *   { name, messages?: { de: {…}, en: {…} },
     *     views?: [{ key: 'kleinbuchstaben', icon: 'pi pi-…', label: () => '…', component }] }
     */
    register(def) {
      const name = def?.name ?? expected
      if (!name) return
      if (def.messages) i18n.addMessages(def.messages)
      pending[name] = def
    },
  }

  host = {
    expect: name => { expected = name },
    take: name => { const d = pending[name]; delete pending[name]; expected = null; return d },
  }
  return host
}
