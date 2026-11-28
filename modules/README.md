# Modules

A module adds features to Avunculus without changing its program files. Each module lives in its own folder here, `modules/<name>/`. This folder is not part of the release archive, and updates leave it alone, so a module survives one-click updates. Modules are not tracked in the Avunculus repository; only this README is.

A module can bring:

- **API endpoints** under `/api/modules/<name>/…`, with the same role checks, tree scope and change log as the built-in ones,
- **database tables** through its own numbered migrations,
- **a user interface**: one or more views that appear as tabs in the main navigation.

If a module fails to load (an error in `module.php`, in one of its PHP files or in a migration), Avunculus skips it and writes the reason to the server log. Avunculus itself keeps working.

## Layout

```
modules/example/
  module.php                description of the module (see below)
  backend/                  controllers and helpers, migrations/NNNN_*.php
  frontend/                 source of the user interface
    dist/module.js          built bundle (loaded by the browser)
    dist/module.css
```

Only files next to the ones named under `frontend` in `module.php` are served to the browser (here everything in `frontend/dist/`). PHP files, migrations and sources are never served.

## module.php

```php
<?php
return [
    'name'       => 'example',                 // same as the folder name: a–z, 0–9, _
    'title'      => 'Example',
    'version'    => '0.1.0',
    'role'       => 'editor',                  // lowest role that gets the user interface: guest | editor | admin
    'files'      => ['backend/ExampleController.php'],
    'routes'     => [                          // like backend/routes.php; paths below /api/modules/example/
        ['GET',  'things',      ExampleController::class, 'index', 'editor'],
        ['POST', 'things/{id}', ExampleController::class, 'save',  'editor'],
    ],
    'migrations' => 'backend/migrations',      // optional
    'references' => ['sources' => ['ex_things.source_id']],   // optional, see below
    'frontend'   => ['script' => 'frontend/dist/module.js', 'style' => 'frontend/dist/module.css'],
];
```

Controllers extend `TreeScopedController` (data of the current tree, `$this->treeId`) or `BaseController`, exactly like the built-in ones. Use table names with a prefix of your own (for example `ex_things`). Write migrations so they can run again (`CREATE TABLE IF NOT EXISTS …`). The database keeps the number of each module's last migration in `settings` as `module.<name>.schema_version`.

If a module table points to a source, repository, place, person or family, name the column under `references` (keys `sources`, `repositories`, `places`, `persons`, `families`; values `table.column`, a column holding a single ID). When a user merges two such records, Avunculus moves these columns to the record that is kept instead of letting `ON DELETE SET NULL` clear them.

## User interface

The browser asks `GET /api/modules` which modules the current user may use, then loads their `module.js` and `module.css`. The bundle registers itself:

```js
window.Avunculus.register({
  name: 'example',
  messages: { de: { ex: { nav: 'Beispiel' } }, en: { ex: { nav: 'Example' } } },   // merged into the translations
  views: [{ key: 'example', icon: 'pi pi-star', label: () => t('ex.nav'), component: ExampleView }],
})
```

A view key may contain only lower-case letters. The address is `#/<tree>/<key>[/<id>]`. The view component gets these props and events:

| | |
|---|---|
| prop `routeId` | number from the address, or `null`; emit `update:routeId` to change it |
| emits `open-person`, `open-family`, `open-source` | with an ID: show that record in its tab |
| emits `changed` | data changed: lists in the other tabs reload |

### What a module gets from Avunculus

Modules share Vue, the UI library, the theme and the login session with Avunculus. They don't bundle their own copies. Instead they import these from `window.Avunculus`:

| Import in the module | Provides |
|---|---|
| `vue` | Vue |
| `openvue/<name>` | OpenVue components: autocomplete, badge, button, card, checkbox, column, datatable, dialog, divider, fieldset, iconfield, inputgroup, inputgroupaddon, inputicon, inputnumber, inputtext, menu, message, multiselect, popover, progressbar, progressspinner, radiobutton, select, selectbutton, splitbutton, tag, textarea, tieredmenu, togglebutton, toggleswitch, tooltip, useconfirm, usetoast |
| `avunculus/api` | `request(method, path, data)`, `apiUrl(path)`, and `persons`, `families`, `sources`, `repositories`, `places` (the frontend API modules) |
| `avunculus/components` | `PersonPicker`, `PlacePicker`, `SourcePicker`, `SexSelect`, `QualitySelect`, `RecordLink` (real link to a record or view, `type` + `id`, `wrap` for whole list rows: middle click, Ctrl+click and the context menu open it in a new tab, a plain click stays in the app) |
| `avunculus/i18n`, `auth`, `trees`, `feedback`, `format`, `gedcom`, `personModel` | the corresponding frontend modules (`t`, `canEdit`, `currentTreeId`, `useNotify`/`useAsk`, display and GEDCOM helpers, person form model) |

The list is in `frontend/src/moduleHost.js`. Anything not listed there is not available to modules. Use these with care: they are internal, not a stable API. A module may need changes after an Avunculus update.

### Building a module

Build the bundle as one IIFE script. With Vite:

```js
// modules/example/frontend/vite.config.js
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

const external = id => id === 'vue' || id.startsWith('openvue/') || id.startsWith('avunculus/')
const globals  = id => id === 'vue' ? 'Avunculus.vue'
  : id.startsWith('openvue/') ? 'Avunculus.openvue.' + id.slice(8)
  : 'Avunculus.' + id.slice(10).split('/').join('.')

export default defineConfig({
  plugins: [vue()],
  define: { 'process.env.NODE_ENV': JSON.stringify('production') },
  build: {
    outDir: 'dist', emptyOutDir: true, cssCodeSplit: false,
    lib: { entry: 'src/index.js', formats: ['iife'], name: 'AvunculusExample', fileName: () => 'module.js', cssFileName: 'module' },
    rollupOptions: { external, output: { globals, interop: 'esModule', assetFileNames: 'module[extname]' } },
  },
})
```

Install `vite`, `@vitejs/plugin-vue` and `vue` as dev dependencies, with the same Vue version as Avunculus (`frontend/package.json`). `vue` is needed only for the template compiler. Then run `npx vite build`.

During development with `npm run dev` in `frontend/`, Vite forwards `/modules/…` to the PHP server, just like `/api/…`.
