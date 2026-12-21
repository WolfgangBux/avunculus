[![Latest release](https://img.shields.io/github/v/release/WolfgangBux/avunculus)](https://github.com/WolfgangBux/avunculus/releases/latest)
[![License: AGPL v3](https://img.shields.io/badge/license-AGPL--3.0--or--later-blue)](LICENSE)
[![CI](https://github.com/WolfgangBux/avunculus/actions/workflows/ci.yml/badge.svg)](https://github.com/WolfgangBux/avunculus/actions/workflows/ci.yml)

[Deutsch](README.de.md) · **English**

# Avunculus — online collaborative genealogy

Avunculus is a web application for recording, researching and sharing family history. It runs on an ordinary web hosting package with PHP and MariaDB, works in any modern browser, and exchanges data with other genealogy programs through GEDCOM. It is built for large family trees (in use with more than 50,000 people in a single tree) and for several people working on the same data.

*Avunculus* is Latin for a maternal uncle.

**Key features**

- **Several family trees** in one installation, each with its own people, families, sources and media. Places are shared by all trees.
- **People** with multiple names (each with its own note, citations and transcriptions into other scripts), events and facts (birth, baptism, occupation, residence …), citations with page, transcription, date of the entry, cited event and role, note, the original (scan or photo of the entry, with the transcribed area marked), link and quality rating, associated people (godparents, witnesses) and media. A godparent or witness who is not yet in the tree can be created right from the event, and so can a missing father, mother, partner or child from the person's relations. Each person's events can show the events of others they took part in (godparent at the baptism of X, witness at a wedding), in order and on their map; a dated involvement also counts as evidence that they lived then, so they are not hidden from visitors as possibly living. A citation can be copied from another event – birth and baptism, death and burial usually rest on the same church book entry, so the related event is offered first – and an event entered for the wrong person can be moved or copied to another one, with its citations, originals, media and associated people. All forms save automatically as you type; removing a name, event or citation can be undone, and the person form can be used entirely with the keyboard.
- **Surname overview** as the way into large trees: surnames by initial letter with counts, a cloud of the most common names, everyone bearing a name, and its branches (the descendants who carry the name on, with their partners). Typing in the search jumps to the matching surname.
- **Quick search** (Ctrl+K) for people, families, places, sources and media from anywhere in the app. Names and places can be combined ("Raab Hobelsberg" finds the Raabs who lived in Hobelsberg), families are found by the names of both partners, people and families also by their number.
- **Advanced search** with filters in the style of Gramps: rules for name, sex, parents, events and facts (type, years, place including the places within it, value, with or without a citation), cited by a source – a single one or all whose title contains a text, such as every church book of a parish –, ancestors, descendants and blood relatives of a person (optionally with their partners), combined in groups with *all / any / none* and nested. Searches for families work the same way (family events, number of children, partners, partners from a person search), and person and family searches can be combined. Searches are saved per tree, privately or for all editors, can build on each other and serve as a filter in the person and family lists, the reports and the GEDCOM export. The results can become a new tree of their own.
- **Families** with partners, children in order of birth (including pedigree such as adoption), family events and their own citations.
- **Tree view** with ancestors, siblings and descendants, and a map of each person's places with their course of life, optionally with parents and grandparents.
- **Fan chart** of a person's ancestors, descendants or both (ancestors above, descendants below), over 2 to 8 generations and a fan of 180°, 270° or 360°. Clicking a person puts them in the centre.
- **Relationship graph** (under *More*): people and families as a graph laid out with Graphviz, with ancestors over all parent families, so pedigree collapse shows as one person with several lines and is marked. The number of generations of ancestors and descendants can be chosen, collateral lines (siblings, uncles, aunts, cousins …) added, and the direction is top-down or left-to-right. The graph can be moved and zoomed and saved as SVG or as a Graphviz file (DOT). It shows at most 600 people.
- **Sources and repositories**, with a list of every event that cites a source. A source can be kept in several repositories under several call numbers, and you can note which events it records for which period and area.
- **Place hierarchy** (village → municipality → district …) with alternative names and spellings, each with its own citations ("Waltkirchen" as written in a church book), coordinates, GOV identifiers and Wikidata matching. Names taken over from Wikidata cite it as their source. In addition: further or former parent places with kind and period (“belonged to the district of Marienwerder 1818–1920”), former place types, postal codes, population figures, official identifiers and citations for the place itself. Each place shows a map of itself and all places within it with coordinates, those with events in the tree highlighted, and an approximate outline of the area. Coordinates are set by clicking the map or dragging the marker, and a place without sub-places shows its neighbours. Each place lists its events by date, filtered by type, and the list can be turned into an advanced search. Without a selected place, an overview counts the places without coordinates, without parent place, without a GOV or Wikidata link and those not used in this tree or in any tree; clicking a count filters the list.
- **Religious units** (parish, congregation, Jewish community …): besides its political parent, a place can belong to one or more religious units – e.g. a Catholic and a Protestant parish, or only for a period of years if it changed. Sub-places without their own entry inherit this from their parent, and places listed under a parish in the place hierarchy belong to it. The unit is itself a place and lists the places that belong to it; a parish in turn can belong to a deanery, diocese or regional church. When taking data from Wikidata, its ecclesiastical units (P5607, P708) are assigned too – units not yet in the database can be created with one click. Sources such as church books name their unit.
- **Bookmarks and notes** in tabs on the right edge of the window that open when the mouse moves over them: bookmarked people, families, sources, repositories, places and media, and a notepad with a heading and simply formatted text (bold, italic, lists, links) per note – private per user and tree, or shared with all editors.
- **Identifiers and online profiles** for every person: FamilySearch, WikiTree, Find a Grave and Wikidata from a list, with the number linking to the profile, plus numbers from other programs and card indexes with a type of your own. In GEDCOM they are written as `EXID` (7.0), `_FSFTID`, `REFN` or `IDNO`. Also links of your own, such as the entry in your tree on MyHeritage; they are not exported and only visible to signed-in users. “Search online” opens the search on FamilySearch, Ancestry, MyHeritage, Geneanet, genealogy.net (metasearch), Geni, WikiTree, Find a Grave or Wikidata, filled in with name, dates and place; provider and number are taken from the address of the profile you find.
- **Tasks** on people and families: what is still to be researched, requested or clarified, with status, priority, type (research, correspondence, other), category, repository, reminder date and the result. A tab on the right edge lists the open tasks of the whole tree, due ones first. Visitors don't see tasks. In GEDCOM they are written as `_TODO` (see below).
- **Merging duplicates**: people, families, sources, repositories and places entered twice can be merged. People and families are first shown side by side, with differing details marked; names, events, citations, media, relations and family roles move to the record that is kept, duplicates are dropped.
- **Finding duplicates**: searches the whole tree for people, families, sources, repositories and places that were probably entered twice – people by name together with dates, birthplace, parents and partners (siblings of the same name are recognised by their birth dates), families by their partners, sources and repositories by title or name including typos, places by name, spelling variant, incomplete place names (“Grub” next to “Grub, Nürnberger Land, …”), GOV ID and coordinates. Each pair can be compared and merged right away or marked as “not a duplicate” so it is not reported again.
- **Media library** for photos, scans, PDFs, audio and video, linked to people, families, events, sources and citations. Media open in a zoomable lightbox. With its mark tool, people are marked on a photo with a rectangle or oval, and further people can be picked from the person list and linked to the photo in one go; their thumbnail then shows just that part. Markings from Lightroom, digiKam and other programs (XMP regions) are offered as suggestions, markings made in Avunculus are written into JPEG files, and GEDCOM 7 `CROP` is imported. GEDCOM media stay where they are in the file: on a citation (`SOUR.OBJE`), an event or a person.
- **GEDCOM import** (5.5, 5.5.1, 7.0; also ZIP/GEDZIP with media files) into a new tree or merged into an existing one, with duplicate detection and manual matching. Files too large to upload through the browser can be copied by FTP into the folder `data/import/` of the installation and imported from there.
- **GEDCOM export** as 5.5.1 (read by almost every program) or 7.0 (godparents and witnesses as roles, photo regions as `CROP`), UTF-8, optionally with all media as a ZIP or GEDZIP archive. Browsers that support it (Chrome, Edge) ask where to save the file.
- **Relatives tree**: create a new tree from all blood relatives of a person and their partners – or from the results of an advanced search.
- **Calendar**: all events on a day, in a month, a year or at a place, freely combined – every 4th, every August, August 1723, 2 August 1723, 2 August in all years. A place includes the places within it; the list can be filtered by sex and event type.
- **Statistics** with charts, a map and word clouds of surnames, given names and places that can be saved as PNG or SVG.
- **Reports for printing or PDF**: ancestor list with Kekulé numbers (Ahnenliste), pedigree chart, descendant report, family group sheet, individual sheet, a family book in the style of a German *Ortsfamilienbuch* (numbered families with cross-references and an index of names), and lists of births, baptisms, deaths, marriages, occupations and cemeteries. Godparents and witnesses appear in the family book, the family group sheet and the individual sheet. Family book and lists can be limited to years and a place, the family book also to a surname. Each report opens as a print view in a new tab; the browser saves it as a PDF.
- **Users and privacy**: administrators and editors. Visitors who are not logged in only see trees that an administrator has published (tree menu → *Publish*), with living people hidden. Anything marked as confidential or private in GEDCOM (`RESN CONFIDENTIAL` or `PRIVACY`) is hidden from them as well: the whole person, the event, or a family's events, notes and media (`LOCKED` only means "do not change").
- **Change log**: who changed what and when, down to individual fields ("Birth – date: 1788 → ABT 1788").
- **Relationship calculator**: names how two people are related (great-uncle, second cousin once removed, half-sister, brother-in-law, stepmother …) and draws the path through their closest common ancestors – in German with the usual terms (Onkel 2. Grades, Ururgroßvater). Pedigree collapse shows every way they are related.
- **Error search**: finds implausible dates such as a mother who is too young or too old, a child born after a parent's death, death before birth or a marriage after death. Approximate dates (about, before, between) never cause false alarms.
- User interface in **English and German**, usable down to phone size: what does not fit in the menu bar moves into a *More* menu. Records, search suggestions and menu tabs are real links: the middle mouse button or the context menu opens them in a new browser tab.

This software is licensed under the GNU Affero General Public License v3 or later. See [LICENSE](LICENSE) for the full text.
The web interface bundles open-source libraries under MIT, BSD and ISC licenses; their notices are collected in `THIRD-PARTY-LICENSES.txt` (in the release archive and linked in the app's footer). If you run a modified version on a public server, the AGPL requires you to offer its source code to your users: set `SOURCE_URL` in `frontend/src/about.js` to your repository.

## Getting started

### Download

Download `avunculus-<version>.zip` from the [latest release](https://github.com/WolfgangBux/avunculus/releases/latest). This archive is ready to upload; nothing needs to be built.

The green "Code → Download ZIP" button on GitHub gives you the source code instead, which needs Node.js to build the user interface (see [Building from source](#building-from-source)).

### Server requirements

| Component | Requirement |
|---|---|
| Web server | Apache with `mod_rewrite` and `.htaccess` files enabled (standard on most web hosts) |
| PHP | 8.1 to 8.5. We recommend 8.3 or later: PHP 8.1 no longer receives security updates, and 8.2 only until the end of 2026. |
| Database | MariaDB (developed with 11.4). MySQL 8 should work but is untested. |
| Address | Its own (sub)domain, e.g. `https://genealogy.example.com/`, or a subfolder of an existing website, e.g. `https://example.com/genealogy/` |

Required PHP extensions: `pdo_mysql`, `mbstring`, `gd`, `exif`, `zip`, `fileinfo`. Recommended: `intl` (better matching of names in other alphabets when looking for duplicates).

A PHP memory limit of 128 MB is enough to import a GEDCOM file with more than 50,000 people into a new tree. Merging a large file into a large existing tree needs more; Avunculus raises the limit for imports by itself where the host allows it.

HTTPS is strongly recommended, because passwords are sent when logging in.

Uploads (GEDCOM files, media) are sent in small pieces, so the host's upload limits do not matter. Importing a GEDCOM file with tens of thousands of people can take several minutes, though. Some hosts stop PHP scripts after 30 or 60 seconds (`max_execution_time`). If an import is cut off, raise that limit in your hosting control panel, or import locally and transfer the database.

### Installation

1. Create a database in your hosting control panel and note its name, user, password and server.
2. Open the database in phpMyAdmin (or your host's equivalent), choose **Import** and import `database/schema.sql` from the archive.
3. Rename `backend/.env.example` to `backend/.env` and enter the database details (see [Configuration](#configuration)).
4. Upload the contents of the archive to the folder your (sub)domain points to, or to a new subfolder of your website (e.g. `genealogy/`). Avunculus finds out by itself where it is installed.
5. Open the address in your browser and create the first administrator account. This is only possible while no user exists. Then create a tree with **Choose a tree → New tree** at the top left, or import one with **Choose a tree → Import GEDCOM**.

Avunculus stores media files in `data/media/`. PHP needs write permission there; the folder is created on the first upload. Large GEDCOM files or ZIP archives can be put into `data/import/` (by FTP or your host's file manager) and imported with **Import GEDCOM → From web space**; the folder is created the first time that option is opened. Like everything under `data/`, it is never served to the web.

Media files come along with a GEDCOM import in two ways:

- **In an archive** with the GEDCOM file: a GEDZIP file (`.gdz`, GEDCOM 7) or an ordinary ZIP archive containing the `.ged` file and the media files.
- **In `data/import/`**: copy the GEDCOM file and its media files there (by FTP, also in subfolders) and import with **From web space**. Avunculus copies the media files it needs and leaves the originals where they are. If you import a ZIP archive from there, files missing from the archive are looked for in the folder.

The folder structure does not matter in either case. Each `FILE` path in the GEDCOM file is matched against the available files by its end, down to the bare file name, so absolute Windows paths such as `C:\Photos\Grandma.jpg` are found too. Copying media files into `data/media/` yourself has no effect, because Avunculus keeps track of its media in the database.

If the file of a media item is missing, Avunculus imports the item anyway: with title, type, date, notes, citations, identifiers and all links, and with the original `FILE` path, which the export writes back. A `FILE` that is a web address stays a link. In the media library, the filter *Without file* lists these items. The file can be uploaded on the item with **Add file**, or an administrator puts the files into `data/import/` and chooses **Add from data/import**. A later merging import that brings the files along also adds them to the existing items.

The `.htaccess` file sends every request through `router.php`, which only serves the user interface and the API, never `backend/.env`, media files or source code. If `mod_rewrite` is not available, the `.htaccess` file blocks all access rather than exposing anything. Up to version 1.7.0, the rewrite rule used the `[END]` flag, which gives "404 Not Found" for every address on hosts that run PHP through FastCGI with an internal redirect, such as Strato. There, replace the line `RewriteRule ^ router.php [END]` with `RewriteRule !^router\.php$ router.php [L]` by hand; later releases ship that rule.

### Configuration

`backend/.env`:

| Setting | Meaning | Default |
|---|---|---|
| `DB_HOST`, `DB_PORT` | Database server (often `localhost` on web hosts) | `localhost`, `3306` |
| `DB_NAME` | Database name | `avunculus` |
| `DB_USER`, `DB_PASS` | Database user and password | `root`, empty |
| `MEDIA_DIR` | Where media files are stored (one subfolder per tree) | `data/media` in the installation folder |
| `UPDATE_CHECK` | Check for new releases once a day (`0` to turn off) | `1` |
| `USAGE_STATS` | Let the update check count this installation (`0` to turn off, see [External services](#external-services)) | `1` |

Environment variables, where set, take precedence over `backend/.env`.

#### Site name

Sign in as administrator, open *Settings…* in the user menu and enter a name for your site, e.g. "Smith family history". It appears next to the logo and as the title in the browser tab. Leave it empty to show "Avunculus".

#### Legal notice and privacy policy

Whoever runs an installation is responsible for its legal notice (imprint) and privacy policy. If you run Avunculus publicly, sign in as administrator, open *Settings…* in the user menu and enter the addresses of your pages. The links then appear in the footer and in the sign-in dialog. Leave a field empty for no link.

#### Your own server settings

Some hosts need extra settings, for example to write a PHP error log. Put them in `.htaccess` **below the line `# END Avunculus`**: updates only replace the part between `# BEGIN Avunculus` and `# END Avunculus` and keep everything else. Settings that are purely PHP (`error_log`, `memory_limit` …) can also go into a file `.user.ini` in the installation folder, if your host supports it; Avunculus never ships or changes that file.

### Upgrading

Avunculus checks GitHub for new releases at most once a day. When one is available, administrators see a dot on their user menu and an entry **Update to … available**. The update dialog shows the release notes and installs the new version with one click:

1. The release archive is downloaded and checked against its SHA-256 checksum.
2. The program files are replaced. `backend/.env`, `data/` (your media files) and your own entries in `.htaccess` are kept, and the previous version is kept in `data/updates/previous/`. If anything goes wrong, the previous version is restored.
3. The page reloads, and any database changes the new version needs are applied automatically.

Please back up your database (phpMyAdmin → **Export**) before updating; the dialog asks you to confirm this.

The automatic installation needs PHP to be allowed to change the program files and to download files (`curl` or `allow_url_fopen`). If that is not possible on your host, the dialog says so. Then update by hand: download the new release and upload all files, overwriting the old ones. Keep your `backend/.env` and `data/`, and copy your own lines from the old `.htaccess` (below `# END Avunculus`) into the new one. Database changes are applied automatically on the next page load in this case too.

To turn off the update check, set `UPDATE_CHECK=0` in `backend/.env`. To keep it but not be counted, set `USAGE_STATS=0`.

### External services

Map tiles are loaded by the browser from OpenStreetMap. The place matching tool queries Wikidata, and only when you use it. Places link to the GOV gazetteer (gov.genealogy.net). “Search online” for a person consists of links; a provider receives name, dates and place only when you open its link. The server connects to the outside world only for updates:

- **Checking for new releases** (at most once a day, only when an administrator is logged in): the request goes to the Avunculus homepage (`avunculus.wolfgang-baumgartner.de`), which passes on the answer from GitHub. It sends a random identifier of the installation, created on the first check, and the Avunculus and PHP versions – no content, no names. The address of the installation is sent only if at least one tree is published (the site is then public anyway) or an administrator agreed to it under *Settings…*; local addresses (localhost, IP addresses, home network names such as `.local` or `fritz.box`) are never sent. This tells the project how many installations are in use and which versions they run; the homepage stores no IP addresses for it. With `USAGE_STATS=0` the check goes straight to GitHub instead, and if the homepage cannot be reached, it does so too. `UPDATE_CHECK=0` turns the check off altogether. The update dialog shows which applies.
- **Installing an update**: the release archive is downloaded from GitHub when an administrator installs it.

The page also names itself in a `<meta name="generator">` tag (e.g. "Avunculus 1.0.4"), like many web applications.

## GEDCOM compatibility

- **Import**: GEDCOM 5.5, 5.5.1 and 7.0 in UTF-8, UTF-16 or ANSI (ANSEL approximately), as a plain file, a ZIP archive or GEDZIP (`.gdz`). From GEDCOM 7, Avunculus reads `SNOTE`, `ASSO` with `ROLE`/`PHRASE` (also below events), `CROP`, `PHRASE` on dates and `EXID` on people. An `EXID` on a person becomes an identification number (`IDNO`) with the URI as its type, and so do the FamilySearch ID `_FSFTID`, `REFN` (as type *Referenznummer*), `AFN`, `RFN` and `UID`/`_UID`; the export writes them back as they came. Families, sources, repositories and media keep their identifiers (`REFN` with `TYPE`, `UID`/`_UID`, `EXID`). Birth, christening and adoption keep their family (`FAMC`), an adoption also who adopted (`ADOP HUSB`/`WIFE`/`BOTH`); the child is also marked as adopted in that family. Participants in events keep their note; witnesses and godparents given only by name (`_WITN`, `_GODP`, in GEDCOM 7 `ASSO @VOID@`) become participants without a person in the tree and are exported that way again. Events keep their address and contact details (`ADDR`, `PHON`, `EMAIL`, `FAX`, `WWW`) and restriction (`RESN`); families keep `RESN` and the number of children (`NCHI`), and notes on `FAMC`/`FAMS` become notes on the membership. Names keep their notes, citations and transcriptions (`ROMN`, `FONE`; `TRAN` in GEDCOM 7), the call name (`_RUFNAME`) as a field of its own next to the nickname, and their type, including maiden name and custom types such as “adopted” or “pseudonym”. Citations keep everything GEDCOM provides for them: page, cited event and role (`EVEN`, `ROLE`), date and text of the entry (`DATA`), quality, notes, link and media. A source keeps all its repositories with every call number and medium (several `REPO` and `CALN`, notes at `REPO`) and what it records (`DATA` with `EVEN`, period, area, `AGNC` and notes). Media keep their kind (`FILE.FORM.TYPE`, 7.0 `MEDI`) and their citations (`OBJE.SOUR`); if an `OBJE` has several `FILE`s (such as the front and back of a photo), the others become further files of the same media item, each with its title and kind. Places keep romanized and phonetic spellings (`ROMN`, `FONE`; `TRAN` in GEDCOM 7). Note, copyright and language in the header (`HEAD.NOTE`, `COPR`, `LANG`) become details of the tree (editable under “Manage family trees”), and `ALIA` pointers are written back as `ALIA`. LDS ordinances (`BAPL`, `CONL`, `ENDL`, `INIL`, `SLGC`, `SLGS`) are kept as events with temple, status and status date, and a sealing to parents keeps its family; GEDCOM 5.5.1 has no `INIL`, so it is written as `_INIL` there.
- **GEDCOM-L and common extensions**: `_GOV` and complete `_LOC` place records (names with date, language, abbreviations and citations, place types with date and citations, postal codes (`_POST`), GOV ID, coordinates, denomination (`RELI`), events at the place, parent places with kind (political, religious, geographical, cultural), period and citations, population and other figures (`_DMGD`), official identifiers (`_AIDN`), note, citations and `EXID` for GOV and Wikidata), `_ASSO`/`RELA`, `_RUFNAME`, `_MARNM`, `_AKA`, `_FREL`/`_MREL`, `_PRIM`, tasks (`_TODO` on people and families) following the [GEDCOM-L proposal](https://wiki-de.genealogy.net/GEDCOM/TODO-Tag), compatible with Legacy, RootsMagic and Brother's Keeper (description, category, priority `_PRTY` or `PRTY`, type, date, note, solution `DATA`, status, completion and reminder dates `_CDATE`/`_RDATE`, repository and `_UID`; a value directly on `_TODO` is taken as the description), plus some vendor extensions from MyHeritage and others.
- **Places**: the place hierarchy comes from the comma-separated parts of `PLAC`. `PLAC.FORM` or `HEAD.PLAC.FORM` set the place types when the number of parts matches, and notes on `PLAC` become place notes. Empty levels (“Sydney, , , Australia”) are dropped; instead, the export writes the structure as `FORM` on the place (“Sydney, Australia” with “City, Country”), and in the header only if all places share it. `_LOC` records are matched to the levels of the place by their names. Records that are not a level of any place (such as a former administrative district) become places of their own. Further or temporary parent places become memberships of the place, and religious ones by whole years become parish assignments. The export writes a `_LOC` record for every place used, its parent places and memberships, and points to it from `PLAC`. Deliberately dropped: the FOKO postal code `_FPOST` (deprecated by GEDCOM-L), the Maidenhead locator (follows from the coordinates) and the GOV type number in front of the place type (“39 Ort” becomes “Ort”).
- **What is not imported** is listed after the import, by tag and with the places where it occurs (e.g. `_STAT in FAM`). Only change dates (`CHAN`, `_UPD`), internal record numbers (`RIN`), what the header says about the file itself (program, date, file name, character set) and information that follows from other data (file format of media, relatives that are also given through families) are left out without being listed.
- **Export**: GEDCOM 5.5.1 (with `_ASSO`/`RELA`, `_GOV` and `_LOC`) or GEDCOM 7.0 (`ASSO`/`ROLE`, `CROP`, `EXID`), optionally as ZIP or GEDZIP with the media files.

## Technical architecture

### Project structure

```
.htaccess            Apache: send every request to router.php
router.php           serves public/ and forwards /api/ to the backend
backend/
  index.php          API entry point: session, tree (header X-Tree-Id), permissions, change log
  routes.php         every endpoint: method, path, controller, action, required role
  api/               controllers (Person, Family, Source, Place, Media, Tree, User, Change …)
  lib/               GEDCOM import/export, privacy, place hierarchy, media storage, row synchronisation
                     (RowSync), change log (ChangeLog, ChangeDiff), migrations, updater …
  migrations/        numbered database changes, applied automatically
database/schema.sql  complete schema for a new installation
VERSION              version number of this release
frontend/            Vue source code, built into public/
  src/api/           one module per API area
  src/components/    Vue components (lists, forms, dialogs, tree view, maps)
  src/composables/   shared logic (paged search, address routing, menus …)
  src/i18n/          translations
  src/assets/main.css  global styles; all adjustments to the UI library at the end
public/              built user interface (not in Git; included in releases)
scripts/             release build
modules/             optional add-ons, one folder each (not in Git or in releases; see modules/README.md)
```

### Technology

| Part | Used |
|---|---|
| Frontend | Vue 3, Vite 5, [OpenVue](https://www.npmjs.com/package/openvue) 1.1 (MIT fork of PrimeVue 4) with the Aura theme, Leaflet |
| Backend | PHP without a framework: PDO and a small REST API |
| Database | MariaDB |

The PHP backend has no third-party dependencies, so there is no Composer step.

### Request handling

1. `.htaccess` (or `php -S … router.php` during development) passes every request to `router.php`.
2. `router.php` serves files from `public/`, falls back to `public/index.html` for the single-page app, and forwards `/api/…` to `backend/index.php`.
3. `backend/index.php` checks the session and the origin of write requests, matches the route in `routes.php`, checks the required role and, for tree data, the tree given in the `X-Tree-Id` header.
4. The controller action runs. Every successful write request is recorded in the change log.

### Modules

Features that are not part of Avunculus can be added as modules in `modules/<name>/`: their own API endpoints, database tables and views in the main navigation. Updates leave this folder alone. See [modules/README.md](modules/README.md).

### Database

`database/schema.sql` is the complete schema for a new installation. It contains no `CREATE DATABASE`, `USE` or `DROP TABLE`, so it can be imported into any empty database and fails on an existing one instead of deleting data. Every table uses `utf8mb4`.

Changes to the schema are numbered migrations in `backend/migrations/`. The database records the number of the last migration it has run (`settings.schema_version`), and missing migrations run automatically on the first request after an update. A new installation starts at the newest number.

### Building from source

Requirements: Node.js 18 or later, PHP and MariaDB as above.

```bash
cd frontend && npm install && npm run build   # writes the user interface to public/
php -S localhost:8000 router.php              # http://localhost:8000
```

See [CONTRIBUTING.md](CONTRIBUTING.md) for setting up a development environment.

### Releases

The version number is in the file `VERSION`. `scripts/build-release.sh` builds `dist/avunculus-<version>.zip` (the built user interface, the backend, the schema and the documentation) and a `.sha256` checksum file. Pushing a tag such as `v1.1.0` runs the same script on GitHub Actions and attaches both files to a new GitHub release, where installations find them.

## Contributing

Bug reports, ideas and pull requests are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md).
