<?php

declare(strict_types=1);

require_once __DIR__ . '/GedcomDate.php';
require_once __DIR__ . '/GedcomTags.php';
require_once __DIR__ . '/MediaStore.php';

/**
 * Stammbaum als GEDCOM 5.5.1 oder 7.0 (UTF-8) ausgeben.
 *
 * Personen und Familien werden in Blöcken gelesen, damit auch sehr große Bäume
 * (> 50 000 Personen) mit wenig Speicher auskommen. Die Ausgabe geht Zeile für
 * Zeile an $out (z. B. echo), damit der Download sofort beginnt.
 *
 * Abbildung (Gegenstück zu GedcomImporter):
 *   persons/person_names/person_events  → INDI mit NAME, Ereignissen, Merkmalen
 *   event_associations / family_event_associations → _ASSO + RELA unter dem Ereignis (5.5.1-Erweiterung)
 *   person_associations                 → ASSO + RELA (+ NOTE) unter INDI
 *   tasks                               → _TODO unter INDI bzw. FAM (Gedcom-L-Vorschlag, siehe Tasks)
 *   families/family_members/family_events → FAM, INDI.FAMS/FAMC (+ PEDI)
 *   sources / repositories              → SOUR (mit REPO/CALN/MEDI) / REPO
 *   *_citations                         → SOUR-Verweise mit PAGE, DATA.TEXT, WWW, OBJE
 *   places (Koordinaten, GOV)           → PLAC.MAP.LATI/LONG, PLAC._GOV, PLAC._LOC (GEDCOM-L)
 *   places samt place_names, place_facts, place_jurisdictions, place_parishes, place_citations
 *                                       → GEDCOM-L-Ortsdatensätze (_LOC) – für die verwendeten Orte, ihre Oberorte,
 *                                         Zugehörigkeiten und Pfarreien
 *   media + *_media                     → OBJE-Datensätze (FILE media/…) und OBJE-Verweise (_PRIM Y = Hauptbild)
 *
 * GEDCOM 7.0 (version('7.0')): Beteiligte als ASSO + ROLE (+ PHRASE) auch unter Ereignissen, Aufzählungen
 * groß (PEDI, RESN, MEDI, NAME.TYPE), keine CONC-Zeilen, FILE als URI mit Medientyp (FORM image/jpeg),
 * Ausschnitte als CROP, Quellenangaben ohne Quelle an @VOID@, Datumsangaben außerhalb der 7er-Grammatik
 * als PHRASE, EVEN/FACT/IDNO immer mit TYPE.
 */
final class GedcomExporter
{
    private const BATCH    = 2000;
    private const MAX_LINE = 200;   // Zeichen je Wert, Rest per CONC (GEDCOM erlaubt 255 inkl. Ebene/Tag)

    /** Ort des Ereignisses mit Koordinaten und GOV-Kennung (Join auf places als pl) */
    private const PLACE_COLS = 'pl.full_name AS event_place, pl.latitude AS place_lat, pl.longitude AS place_lon, pl.gov_id AS place_gov';

    /** @var callable(string): void */
    private $out;

    /** GEDCOM 7.0 statt 5.5.1 */
    private bool $v7 = false;
    /** @var array<int, ?array{0: int, 1: int}> Bildgröße (gedreht wie angezeigt) je Medium, für CROP */
    private array $mediaSize = [];

    private array $stats = ['persons' => 0, 'families' => 0, 'sources' => 0, 'repositories' => 0, 'media' => 0];

    /** Teilexport: nur diese Personen/Familien; Quellen, Archive und Medien nur, soweit benutzt */
    private ?array $onlyPersons  = null;   // person_id → true
    private ?array $onlyFamilies = null;   // family_id → true
    private array  $usedSources  = [];
    private array  $usedRepos    = [];
    private array  $usedMedia    = [];
    /** @var array<string, array<int, list<array>>> Medien der Quellenangaben des aktuellen Stapels (loadCitationMedia) */
    private array  $citationMedia = [];
    private array  $nameCits = [];   // Name-ID → Quellenangaben (je Stapel)
    private array  $nameVars = [];   // Name-ID → Umschriften (je Stapel)

    public function __construct(private readonly PDO $db, private readonly int $treeId, callable $out)
    {
        $this->out = $out;
    }

    /** '5.5.1' (Standard) oder '7.0' */
    public function version(string $version): static
    {
        $this->v7 = $version === '7.0';
        return $this;
    }

    /** Nur einen Teil des Baums ausgeben (siehe Relatives) */
    public function limitTo(array $personIds, array $familyIds): static
    {
        $this->onlyPersons  = array_fill_keys($personIds, true);
        $this->onlyFamilies = array_fill_keys($familyIds, true);
        return $this;
    }

    /** IDs der ausgegebenen Medien (für das ZIP-Archiv eines Teilexports) */
    public function usedMedia(): array
    {
        return array_keys($this->usedMedia);
    }

    private function hasPerson(int|string $id): bool { return $this->onlyPersons === null || isset($this->onlyPersons[(int) $id]); }
    private function hasFamily(int|string $id): bool { return $this->onlyFamilies === null || isset($this->onlyFamilies[(int) $id]); }

    public function run(string $treeName): array
    {
        $this->header($treeName);
        $this->persons();
        $this->families();
        $this->placeRecords();   // vor den Quellen: Quellenangaben an Orten zählen zu den verwendeten Quellen
        $this->sources();
        $this->repositories();
        $this->media();
        $this->line(0, 'TRLR');
        return $this->stats;
    }

    // ── Kopf ──────────────────────────────────────────────

    private function header(string $treeName): void
    {
        $this->line(0, 'HEAD');
        if ($this->v7) {
            // 7.0: GEDC zuerst, ohne FORM, CHAR (immer UTF-8) und FILE
            $this->line(1, 'GEDC');
            $this->line(2, 'VERS', '7.0');
        }
        $this->line(1, 'SOUR', 'AVUNCULUS');
        $this->line(2, 'NAME', 'Avunculus');
        $this->line(1, 'DATE', strtoupper(date('j M Y')));
        $this->line(2, 'TIME', date('H:i:s'));
        $this->line(1, 'SUBM', '@U1@');
        if (!$this->v7) {
            $this->line(1, 'FILE', self::fileName($treeName));
            $this->line(1, 'GEDC');
            $this->line(2, 'VERS', '5.5.1');
            $this->line(2, 'FORM', 'LINEAGE-LINKED');
            $this->line(1, 'CHAR', 'UTF-8');
        }
        // Beschreibung, Urheberrechtsvermerk und Sprache des Stammbaums
        $stmt = $this->db->prepare('SELECT description, copyright, language FROM trees WHERE id = ?');
        $stmt->execute([$this->treeId]);
        $tree = $stmt->fetch() ?: [];
        if (($tree['copyright'] ?? '') !== '') $this->text(1, 'COPR', $tree['copyright']);
        $lang = $this->v7 ? (preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{1,8})*$/i', (string) ($tree['language'] ?? '')) ? $tree['language'] : null)
                          : GedcomTags::languageName($tree['language'] ?? null);
        if ($lang) $this->line(1, 'LANG', $lang);
        // Arten der Ebenen einer Ortsangabe: im Kopf nur, wenn alle Orte dieselbe haben (sonst am jeweiligen PLAC)
        $this->headPlaceForm = $this->commonPlaceForm();
        if ($this->headPlaceForm !== null) {
            $this->line(1, 'PLAC');
            $this->line(2, 'FORM', $this->headPlaceForm);
        }
        $this->text(1, 'NOTE', ($tree['description'] ?? '') ?: null);
        $this->line(0, 'SUBM', null, '@U1@');
        $this->line(1, 'NAME', 'Avunculus');
    }

    public static function fileName(string $treeName, string $ext = 'ged'): string
    {
        $base = trim(preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $treeName)) ?: 'Stammbaum';
        return "$base.$ext";
    }

    /**
     * Pfad eines Mediums in der Ausgabe (FILE) – im ZIP-Export liegt die Datei genau dort.
     * Mit $f eine weitere Datei des Mediums (media_files): media/files/<ID>-<Name>.
     */
    public static function mediaPath(array $m, ?array $f = null): string
    {
        $r    = $f ?? $m;
        $ext  = pathinfo((string) $r['file_name'], PATHINFO_EXTENSION);
        $base = pathinfo((string) ($r['original_name'] ?: $r['title'] ?: ($m['title'] ?? null) ?: 'medium'), PATHINFO_FILENAME);
        $base = trim(preg_replace('/[^\p{L}\p{N} ._-]+/u', '_', $base), ' ._') ?: 'medium';
        return ($f ? 'media/files/' . $f['id'] : 'media/' . $m['id']) . '-' . mb_substr($base, 0, 80) . ".$ext";
    }

    /**
     * Mediendateien eines Baums für ein ZIP-Archiv – Hauptdateien und weitere Dateien, die es im Medienordner gibt;
     * $mediaIds: nur diese Medien (Teilexport). @return list<array{path: string, entry: string, mime: string}>
     */
    public static function zipEntries(PDO $db, int $treeId, ?array $mediaIds = null): array
    {
        $only = $mediaIds !== null ? ' AND m.id IN (' . (implode(',', array_map('intval', $mediaIds)) ?: '0') . ')' : '';
        $out  = [];
        $add  = function (array $m, ?array $f = null) use (&$out, $treeId): void {
            $r = $f ?? $m;
            if ($r['file_name'] === null) return;   // Datei fehlt: FILE nennt den ursprünglichen Pfad
            $path = MediaStore::path($treeId, $r['file_name']);
            if (is_file($path)) $out[] = ['path' => $path, 'entry' => self::mediaPath($m, $f), 'mime' => (string) $r['mime_type']];
        };
        $media = [];
        $stmt  = $db->prepare("SELECT m.id, m.title, m.file_name, m.original_name, m.mime_type FROM media m WHERE m.tree_id = ?$only ORDER BY m.id");
        $stmt->execute([$treeId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) { $media[(int) $m['id']] = $m; $add($m); }
        $stmt = $db->prepare("SELECT f.* FROM media_files f JOIN media m ON m.id = f.media_id WHERE m.tree_id = ?$only ORDER BY f.media_id, f.sort_order, f.id");
        $stmt->execute([$treeId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $f) $add($media[(int) $f['media_id']], $f);
        return $out;
    }

    // ── Personen ──────────────────────────────────────────

    private function persons(): void
    {
        $lastId = 0;
        $stmt = $this->db->prepare('SELECT id, sex, restriction, notes FROM persons
                                    WHERE tree_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH);
        while (true) {
            $stmt->execute([$this->treeId, $lastId]);
            $persons = $stmt->fetchAll();
            if (!$persons) break;
            $ids = array_map(fn($p) => (int) $p['id'], $persons);
            $in  = implode(',', $ids);
            $lastId = end($ids);

            $names   = $this->group("SELECT * FROM person_names WHERE person_id IN ($in) ORDER BY person_id, sort_order, id", 'person_id');
            $nameIds = implode(',', array_merge([0], ...array_map(fn($l) => array_column($l, 'id'), array_values($names))));
            $this->nameCits = $this->group("SELECT * FROM person_name_citations WHERE name_id IN ($nameIds) ORDER BY name_id, sort_order, id", 'name_id');
            $this->nameVars = $this->group("SELECT * FROM person_name_variants WHERE name_id IN ($nameIds) ORDER BY name_id, sort_order, id", 'name_id');
            $this->loadCitationMedia('person_name_citation_media', $this->nameCits);
            $events  = $this->group("SELECT e.*, " . self::PLACE_COLS . " FROM person_events e LEFT JOIN places pl ON pl.id = e.place_id
                                     WHERE e.person_id IN ($in) ORDER BY e.person_id, e.sort_order, e.id", 'person_id');
            $evIds   = implode(',', array_merge([0], ...array_map(fn($l) => array_column($l, 'id'), array_values($events))));
            $evCits  = $this->group("SELECT * FROM event_citations WHERE event_id IN ($evIds) ORDER BY event_id, sort_order, id", 'event_id');
            $assos   = $this->group("SELECT * FROM event_associations WHERE event_id IN ($evIds) ORDER BY event_id, sort_order, id", 'event_id');
            $pCits   = $this->group("SELECT * FROM person_citations WHERE person_id IN ($in) ORDER BY person_id, sort_order, id", 'person_id');
            $members = $this->group("SELECT person_id, family_id, role, pedigree, notes FROM family_members
                                     WHERE person_id IN ($in) ORDER BY person_id, id", 'person_id');
            $pAssos  = $this->group("SELECT * FROM person_associations WHERE person_id IN ($in) ORDER BY person_id, sort_order, id", 'person_id');
            $pMedia  = $this->group("SELECT person_id, media_id, is_primary, crop_left, crop_top, crop_width, crop_height FROM person_media
                                     WHERE person_id IN ($in) ORDER BY person_id, sort_order, id", 'person_id');
            $evMedia = $this->group("SELECT event_id, media_id FROM event_media WHERE event_id IN ($evIds) ORDER BY event_id, sort_order, id", 'event_id');
            $this->loadCitationMedia('event_citation_media', $evCits);
            $this->loadCitationMedia('person_citation_media', $pCits);
            $pTasks = (new Tasks($this->db, $this->treeId))->fetch('person', $ids);

            foreach ($persons as $p) {
                $id = (int) $p['id'];
                if (!$this->hasPerson($id)) continue;
                $this->line(0, 'INDI', null, "@I$id@");
                foreach ($names[$id] ?? [] as $n) $this->name($n);
                if ($p['sex'] !== 'U') $this->line(1, 'SEX', $p['sex']);
                if ($p['restriction']) $this->line(1, 'RESN', $this->v7 ? strtoupper($p['restriction']) : strtolower($p['restriction']));

                foreach ($events[$id] ?? [] as $e) {
                    // Kennungen aus EXID, _FSFTID und REFN wieder als solche, solange nichts daran hängt
                    if (self::isPlainId($e) && !isset($assos[$e['id']]) && !isset($evCits[$e['id']]) && !isset($evMedia[$e['id']])
                        && $this->identifier($e)) continue;
                    $this->event(1, $e, [
                        'AGE' => $this->age($e['age']),
                    ]);
                    foreach ($assos[$e['id']] ?? [] as $a) $this->eventAssociation($a);
                    foreach ($evCits[$e['id']] ?? [] as $c) $this->citation(2, $c, 'event_citation_media');
                    $this->mediaRefs(2, $evMedia[$e['id']] ?? []);
                }

                foreach ($members[$id] ?? [] as $m) {
                    if ($m['role'] === 'CHIL' && $this->hasFamily($m['family_id'])) {
                        $this->line(1, 'FAMC', "@F{$m['family_id']}@");
                        if ($m['pedigree']) $this->line(2, 'PEDI', $this->v7 ? strtoupper($m['pedigree']) : strtolower($m['pedigree']));
                        $this->text(2, 'NOTE', $m['notes']);
                    }
                }
                foreach ($members[$id] ?? [] as $m) {
                    if ($m['role'] === 'CHIL' || !$this->hasFamily($m['family_id'])) continue;
                    $this->line(1, 'FAMS', "@F{$m['family_id']}@");
                    $this->text(2, 'NOTE', $m['notes']);
                }

                foreach ($pAssos[$id] ?? [] as $a) {
                    if (!$this->hasPerson($a['associate_id'])) continue;
                    // aus „ALIA @I…@“ (anderer Datensatz derselben Person): wieder als ALIA – ohne Notiz, die ALIA nicht kennt
                    if ($a['role'] === 'OTHER' && mb_strtolower(trim((string) $a['role_phrase'])) === 'alias' && ($a['notes'] ?? '') === '') {
                        $this->line(1, 'ALIA', "@I{$a['associate_id']}@");
                        continue;
                    }
                    $this->association(1, 'ASSO', $a['associate_id'], $a);
                }
                foreach ($pCits[$id] ?? [] as $c) $this->citation(1, $c, 'person_citation_media');
                $this->mediaRefs(1, $pMedia[$id] ?? []);
                foreach ($pTasks[$id] ?? [] as $t) $this->task($t);
                $this->text(1, 'NOTE', $p['notes']);
                $this->stats['persons']++;
            }
        }
    }

    private function name(array $n): void
    {
        $this->line(1, 'NAME', self::nameValue($n));
        $type   = $n['name_type'] ?: 'BIRTH';
        $phrase = ($n['name_type_phrase'] ?? '') !== '' ? $n['name_type_phrase'] : null;
        if ($type === 'OTHER' && $phrase === null) $type = 'BIRTH';
        if ($type !== 'BIRTH' || $phrase !== null) {
            if (!$this->v7) {
                // 5.5.1: eigene Arten als Text („adopted“, „Künstlername“)
                $this->line(2, 'TYPE', $type === 'OTHER' ? $phrase : strtolower($type));
            } elseif (in_array($type, ['AKA', 'BIRTH', 'IMMIGRANT', 'MAIDEN', 'MARRIED', 'PROFESSIONAL'], true)) {
                $this->line(2, 'TYPE', $type);
                if ($phrase !== null) $this->line(3, 'PHRASE', $phrase);
            } else {
                // FORMAL, RELIGIOUS und eigene Arten gibt es in 7.0 nicht als Aufzählung
                $this->line(2, 'TYPE', 'OTHER');
                $this->line(3, 'PHRASE', $type === 'OTHER' ? $phrase : ucfirst(strtolower($type)));
            }
        }
        $this->nameParts(2, $n);
        foreach ($this->nameVars[$n['id']] ?? [] as $v) $this->nameVariant($v);
        foreach ($this->nameCits[$n['id']] ?? [] as $c) $this->citation(2, $c, 'person_name_citation_media');
        $this->text(2, 'NOTE', $n['notes'] ?? null);
    }

    /** NPFX, GIVN, _RUFNAME (GEDCOM-L), NICK, SPFX, SURN, NSFX eines Namens oder einer Umschrift */
    private function nameParts(int $level, array $n): void
    {
        foreach (['NPFX' => 'name_prefix', 'GIVN' => 'given_name', '_RUFNAME' => 'call_name', 'NICK' => 'nickname',
                  'SPFX' => 'surname_prefix', 'SURN' => 'surname', 'NSFX' => 'name_suffix'] as $tag => $col) {
            if (($n[$col] ?? '') !== '') $this->line($level, $tag, $n[$col]);
        }
    }

    /**
     * „Freiherr Johann /von Berg/ Jr.“ – der Wert von NAME, ROMN, FONE und TRAN. Kommas trennen in GIVN die
     * Vornamen („Max, Manfred“), in der NAME-Zeile stehen sie mit Leerzeichen.
     */
    private static function nameValue(array $n): string
    {
        $surname = trim(($n['surname_prefix'] ?? '') . ' ' . ($n['surname'] ?? ''));
        $given   = $n['given_name'] !== null ? trim(preg_replace('/\s*,\s*/', ' ', $n['given_name'])) : null;
        $value   = trim(implode(' ', array_filter([
            $n['name_prefix'] ?? null,
            $given,
            $surname !== '' || $n['given_name'] === null ? "/$surname/" : null,
            $n['name_suffix'],
        ], fn($v) => $v !== null && $v !== '')));
        return $value !== '' ? $value : '//';
    }

    /**
     * Umschrift eines Namens. 5.5.1: ROMN/FONE mit Verfahren (TYPE), eine 7.0-Umschrift als ROMN mit der Sprache als
     * Verfahren; 7.0: TRAN mit Sprache (LANG) – ROMN als „und-Latn[-x-Verfahren]“, FONE als „und-x-phonetic[-Verfahren]“ (liest der Import zurück)
     */
    private function nameVariant(array $v): void
    {
        if ($this->v7) {
            // das Verfahren (pinyin, romaji …) als privates Subtag, soweit es eines sein kann
            $priv = preg_match('/^[A-Za-z0-9]{1,8}(-[A-Za-z0-9]{1,8})*$/', (string) $v['method']) ? '-' . $v['method'] : '';
            $lang = match ($v['kind']) {
                'TRAN'  => $v['method'] ?: 'und',
                'FONE'  => 'und-x-phonetic' . $priv,
                default => 'und-Latn' . ($priv !== '' ? '-x' . $priv : ''),
            };
            $this->line(2, 'TRAN', self::nameValue($v));
            $this->line(3, 'LANG', $lang);
        } else {
            $this->line(2, $v['kind'] === 'FONE' ? 'FONE' : 'ROMN', self::nameValue($v));
            if ($v['method']) $this->line(3, 'TYPE', $v['method']);
        }
        $this->nameParts(3, $v);
    }

    // ── Familien ──────────────────────────────────────────

    private function families(): void
    {
        $lastId = 0;
        $stmt = $this->db->prepare('SELECT id, notes, restriction FROM families
                                    WHERE tree_id = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH);
        while (true) {
            $stmt->execute([$this->treeId, $lastId]);
            $families = $stmt->fetchAll();
            if (!$families) break;
            $ids = array_map(fn($f) => (int) $f['id'], $families);
            $in  = implode(',', $ids);
            $lastId = end($ids);

            // Kinder nach Geburtsjahr (soweit bekannt), sonst in Eingabereihenfolge
            $members = $this->group("
                SELECT fm.family_id, fm.person_id, fm.role,
                       (SELECT MIN(e.event_date) FROM person_events e
                         WHERE e.person_id = fm.person_id AND e.event_type IN ('BIRT','CHR','BAPM')) AS born
                FROM family_members fm WHERE fm.family_id IN ($in)
                ORDER BY fm.family_id, FIELD(fm.role, 'HUSB', 'WIFE', 'CHIL'), fm.id", 'family_id');
            $events  = $this->group("SELECT e.*, " . self::PLACE_COLS . " FROM family_events e LEFT JOIN places pl ON pl.id = e.place_id
                                     WHERE e.family_id IN ($in) ORDER BY e.family_id, e.sort_order, e.id", 'family_id');
            $evIds   = implode(',', array_merge([0], ...array_map(fn($l) => array_column($l, 'id'), array_values($events))));
            $evCits  = $this->group("SELECT * FROM family_event_citations WHERE event_id IN ($evIds) ORDER BY event_id, sort_order, id", 'event_id');
            $fCits   = $this->group("SELECT * FROM family_citations WHERE family_id IN ($in) ORDER BY family_id, sort_order, id", 'family_id');
            $evAssos = $this->group("SELECT * FROM family_event_associations WHERE event_id IN ($evIds) ORDER BY event_id, sort_order, id", 'event_id');
            $fMedia  = $this->group("SELECT family_id, media_id FROM family_media WHERE family_id IN ($in) ORDER BY family_id, sort_order, id", 'family_id');
            $evMedia = $this->group("SELECT event_id, media_id FROM family_event_media WHERE event_id IN ($evIds) ORDER BY event_id, sort_order, id", 'event_id');
            $this->loadCitationMedia('family_event_citation_media', $evCits);
            $this->loadCitationMedia('family_citation_media', $fCits);
            $fIds = (new Identifiers($this->db))->fetch('family', $ids);
            $fTasks = (new Tasks($this->db, $this->treeId))->fetch('family', $ids);

            foreach ($families as $f) {
                $id = (int) $f['id'];
                if (!$this->hasFamily($id)) continue;
                $this->line(0, 'FAM', null, "@F$id@");
                $list = array_values(array_filter($members[$id] ?? [], fn($m) => $this->hasPerson($m['person_id'])));
                $children = array_values(array_filter($list, fn($m) => $m['role'] === 'CHIL'));
                usort($children, fn($a, $b) =>
                    (GedcomDate::extractYear((string) $a['born']) ?? PHP_INT_MAX) <=> (GedcomDate::extractYear((string) $b['born']) ?? PHP_INT_MAX));
                foreach ($list as $m) {
                    if ($m['role'] !== 'CHIL') $this->line(1, $m['role'], "@I{$m['person_id']}@");
                }
                foreach ($children as $m) $this->line(1, 'CHIL', "@I{$m['person_id']}@");
                if ($f['restriction']) $this->line(1, 'RESN', $this->v7 ? strtoupper($f['restriction']) : strtolower($f['restriction']));

                foreach ($events[$id] ?? [] as $e) {
                    $this->event(1, $e, []);
                    foreach (['HUSB' => 'husb_age', 'WIFE' => 'wife_age'] as $tag => $col) {
                        if (($e[$col] ?? '') !== '') {
                            $this->line(2, $tag);
                            $this->line(3, 'AGE', $this->age($e[$col]));
                        }
                    }
                    foreach ($evAssos[$e['id']] ?? [] as $a) $this->eventAssociation($a);
                    foreach ($evCits[$e['id']] ?? [] as $c) $this->citation(2, $c, 'family_event_citation_media');
                    $this->mediaRefs(2, $evMedia[$e['id']] ?? []);
                }

                foreach ($fCits[$id] ?? [] as $c) $this->citation(1, $c, 'family_citation_media');
                $this->mediaRefs(1, $fMedia[$id] ?? []);
                $this->identifiers($fIds[$id] ?? []);
                foreach ($fTasks[$id] ?? [] as $t) $this->task($t);
                $this->text(1, 'NOTE', $f['notes']);
                $this->stats['families']++;
            }
        }
    }

    /** Aufgabe als _TODO (Aufbau siehe Tasks) – in 5.5.1 wie in 7.0, wo es eine nicht dokumentierte Erweiterung ist */
    private function task(array $t): void
    {
        $this->line(1, '_TODO');
        $this->line(2, 'DESC', $t['description']);
        if ($t['category'] !== null)  $this->line(2, '_CAT', $t['category']);
        if ($t['priority'] !== null)  $this->line(2, '_PRTY', (string) $t['priority']);
        if ($t['task_type'] !== null) $this->line(2, 'TYPE', (string) $t['task_type']);
        if ($d = Tasks::gedcomDate($t['created_date'])) $this->line(2, 'DATE', $d);
        $this->text(2, 'NOTE', $t['details']);
        if (($t['solution'] ?? '') !== '') $this->text(2, 'DATA', $t['solution']);
        $this->line(2, 'STAT', $t['status']);
        if ($d = Tasks::gedcomDate($t['completed_date'])) $this->line(2, '_CDATE', $d);
        if ($d = Tasks::gedcomDate($t['reminder_date']))  $this->line(2, '_RDATE', $d);
        if ($t['repository_id'] !== null) {
            $this->usedRepos[$t['repository_id']] = true;
            $this->line(2, 'REPO', "@R{$t['repository_id']}@");
        }
        if ($t['uid'] !== null) $this->line(2, '_UID', $t['uid']);
    }

    // ── Quellen und Archive ───────────────────────────────

    private function sources(): void
    {
        $sMedia = $this->group('SELECT l.source_id, l.media_id FROM source_media l JOIN sources s ON s.id = l.source_id
                                WHERE s.tree_id = ' . $this->treeId . ' ORDER BY l.source_id, l.sort_order, l.id', 'source_id');
        $more = $this->group('SELECT x.* FROM source_repositories x JOIN sources s ON s.id = x.source_id
                              WHERE s.tree_id = ' . $this->treeId . ' ORDER BY x.source_id, x.sort_order, x.id', 'source_id');
        $data = $this->group('SELECT x.* FROM source_data_events x JOIN sources s ON s.id = x.source_id
                              WHERE s.tree_id = ' . $this->treeId . ' ORDER BY x.source_id, x.sort_order, x.id', 'source_id');
        $sIds = $this->identifiersOf('source', 'sources');
        $stmt = $this->db->prepare('SELECT * FROM sources WHERE tree_id = ? ORDER BY id');
        $stmt->execute([$this->treeId]);
        while ($s = $stmt->fetch()) {
            if ($this->onlyPersons !== null && !isset($this->usedSources[(int) $s['id']])) continue;
            $this->line(0, 'SOUR', null, "@S{$s['id']}@");
            if ($s['title'] !== GedcomTags::UNTITLED_SOURCE) $this->text(1, 'TITL', $s['title']);
            if ($s['abbreviation']) $this->line(1, 'ABBR', $s['abbreviation']);
            $this->text(1, 'AUTH', $s['author']);
            $this->text(1, 'PUBL', $s['publication']);
            $this->sourceData($s, $data[$s['id']] ?? []);
            $this->text(1, 'TEXT', $s['source_text']);
            $first = ['repository_id' => $s['repository_id'], 'call_number' => $s['call_number'],
                      'media_type' => $s['media_type'], 'notes' => $s['repository_notes']];
            $this->sourceRepositories(array_values(array_filter([$first, ...($more[$s['id']] ?? [])],
                fn($r) => $r['repository_id'] || $r['call_number'] || $r['media_type'] || $r['notes'])));
            $this->mediaRefs(1, $sMedia[$s['id']] ?? []);
            $this->identifiers($sIds[$s['id']] ?? []);
            $this->text(1, 'NOTE', $s['notes']);
            $this->stats['sources']++;
        }
    }

    /** Erfasste Angaben der Quelle: DATA mit EVEN (DATE, PLAC) je Eintrag, AGNC, NOTE */
    private function sourceData(array $s, array $events): void
    {
        if (!$events && !$s['data_agency'] && !$s['data_notes']) return;
        $this->line(1, 'DATA');
        foreach ($events as $e) {
            $this->line(2, 'EVEN', $e['events'] ?: null);
            if ($e['date_period']) $this->date(3, $e['date_period']);
            if ($e['place'])       $this->line(3, 'PLAC', $e['place']);
        }
        if ($s['data_agency']) $this->line(2, 'AGNC', $s['data_agency']);
        $this->text(2, 'NOTE', $s['data_notes']);
    }

    /**
     * Archive einer Quelle mit Signaturen: aufeinanderfolgende Einträge desselben Archivs unter einem REPO mit
     * mehreren CALN; ohne Archiv ein leerer Verweis (7.0: @VOID@), damit die Signatur nicht verloren geht
     */
    private function sourceRepositories(array $rows): void
    {
        $prev = false;
        foreach ($rows as $r) {
            $repo = $r['repository_id'] ? (int) $r['repository_id'] : null;
            if ($repo !== $prev || $repo === null) {
                if ($repo) $this->usedRepos[$repo] = true;
                $this->line(1, 'REPO', $repo ? "@R$repo@" : ($this->v7 ? '@VOID@' : null));
                $prev = $repo;
            }
            $medi = $this->v7 ? strtoupper((string) $r['media_type']) : strtolower((string) $r['media_type']);
            if ($r['call_number']) {
                $this->line(2, 'CALN', $r['call_number']);
                if ($r['media_type']) $this->line(3, 'MEDI', $medi);
            } elseif ($r['media_type'] && !$this->v7) {
                $this->line(2, 'MEDI', $medi);   // 7.0: MEDI nur unter CALN
            }
            $this->text(2, 'NOTE', $r['notes']);
        }
    }

    private function repositories(): void
    {
        $rIds = $this->identifiersOf('repository', 'repositories');
        $stmt = $this->db->prepare('SELECT * FROM repositories WHERE tree_id = ? ORDER BY id');
        $stmt->execute([$this->treeId]);
        while ($r = $stmt->fetch()) {
            if ($this->onlyPersons !== null && !isset($this->usedRepos[(int) $r['id']])) continue;
            $this->line(0, 'REPO', null, "@R{$r['id']}@");
            $this->line(1, 'NAME', $r['name']);
            $this->address(1, $r);
            $this->identifiers($rIds[$r['id']] ?? []);
            $this->text(1, 'NOTE', $r['notes']);
            $this->stats['repositories']++;
        }
    }

    /**
     * Anschrift und Kontakt (Archiv, Ereignis): ADDR mit der Anschrift, wie sie eingetragen ist (ohne eigene Zeilen aus
     * Postleitzahl, Ort, Bundesland, Land gebildet), dazu die Teile strukturiert; PHON, EMAIL, FAX, WWW daneben, je Zeile einmal
     */
    private function address(int $level, array $r): void
    {
        $street = trim((string) ($r['address'] ?? ''));
        $lines  = $street !== '' ? [$street] : array_filter([
            trim(($r['postal_code'] ?? '') . ' ' . ($r['city'] ?? '')), $r['state'] ?? null, $r['country'] ?? null,
        ]);
        if ($lines) {
            $this->text($level, 'ADDR', implode("\n", $lines));
            foreach (['CITY' => 'city', 'STAE' => 'state', 'POST' => 'postal_code', 'CTRY' => 'country'] as $tag => $col) {
                if (($r[$col] ?? '') !== '') $this->line($level + 1, $tag, $r[$col]);
            }
        }
        foreach (['PHON' => 'phone', 'EMAIL' => 'email', 'FAX' => 'fax', 'WWW' => 'website'] as $tag => $col) {
            foreach (array_filter(array_map('trim', explode("\n", (string) ($r[$col] ?? '')))) as $v) $this->line($level, $tag, $v);
        }
    }

    /** Kennungen aller Datensätze einer Art im Baum: Besitzer-ID → Zeilen */
    private function identifiersOf(string $owner, string $parent): array
    {
        $stmt = $this->db->prepare("SELECT id FROM $parent WHERE tree_id = ?");   // $parent ist fest im Code vorgegeben
        $stmt->execute([$this->treeId]);
        return (new Identifiers($this->db))->fetch($owner, $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Kennungen eines Datensatzes: REFN (+ TYPE); UID (5.5.1: _UID); EXID (+ TYPE) – 5.5.1 kennt es nicht,
     * dort als REFN mit der URI als Art (der Import macht daraus wieder EXID)
     */
    private function identifiers(array $rows): void
    {
        foreach ($rows as $r) {
            if ($r['kind'] === 'UID') { $this->line(1, $this->v7 ? 'UID' : '_UID', $r['value']); continue; }
            $this->line(1, $r['kind'] === 'EXID' && $this->v7 ? 'EXID' : 'REFN', $r['value']);
            if (($r['type'] ?? '') !== '') $this->line(2, 'TYPE', $r['type']);
        }
    }

    /**
     * Beteiligte an einem Ereignis: verknüpfte Person (5.5.1 _ASSO, 7.0 ASSO) oder nur ein Name – 7.0 „ASSO @VOID@“ mit
     * dem Namen als PHRASE, 5.5.1 wie bei GEDCOM-L als _WITN bzw. _GODP; andere Rollen kennt 5.5.1 dafür nicht, sie
     * stehen dann als Notiz am Ereignis („Geistlicher: Pfarrer Huber“)
     */
    /** Rollen als Text für die Notiz in 5.5.1 (Beteiligte nur mit Namen, siehe eventAssociation) */
    private const ROLE_LABELS = [
        'CHIL' => 'Kind', 'CLERGY' => 'Geistlicher', 'FATH' => 'Vater', 'FRIEND' => 'Freund', 'HUSB' => 'Ehemann',
        'MOTH' => 'Mutter', 'MULTIPLE' => 'Mehrlingsgeschwister', 'NGHBR' => 'Nachbar', 'OFFICIATOR' => 'Amtsperson',
        'PARENT' => 'Elternteil', 'SPOU' => 'Ehepartner', 'WIFE' => 'Ehefrau',
    ];

    private function eventAssociation(array $a): void
    {
        if ($a['person_id'] !== null) {
            if ($this->hasPerson($a['person_id'])) $this->association(2, $this->v7 ? 'ASSO' : '_ASSO', $a['person_id'], $a);
            return;
        }
        if (($a['name'] ?? '') === '') return;
        if ($this->v7) {
            $this->line(2, 'ASSO', '@VOID@');
            $this->line(3, 'PHRASE', $a['name']);
            $role = in_array($a['role'], GedcomTags::ASSO_ROLES, true) ? $a['role'] : 'OTHER';
            $this->line(3, 'ROLE', $role);
            if ($role === 'OTHER' && ($a['role_phrase'] ?? '') !== '') $this->line(4, 'PHRASE', $a['role_phrase']);
            $this->text(3, 'NOTE', $a['notes'] ?? null);
        } elseif (in_array($a['role'], ['WITN', 'GODP'], true)) {
            $this->line(2, $a['role'] === 'GODP' ? '_GODP' : '_WITN', $a['name']);
            $this->text(3, 'NOTE', $a['notes'] ?? null);
        } else {
            $role = $a['role'] === 'OTHER' || !$a['role'] ? ($a['role_phrase'] ?: 'Beteiligt') : (self::ROLE_LABELS[$a['role']] ?? $a['role']);
            $this->text(2, 'NOTE', "$role: {$a['name']}" . (($a['notes'] ?? '') !== '' ? "\n{$a['notes']}" : ''));
        }
    }

    /** Verknüpfte Person: 5.5.1 ROLE-Kennung bzw. Freitext als RELA, 7.0 ROLE (+ PHRASE); ggf. mit Notiz */
    private function association(int $level, string $tag, int|string $personId, array $a): void
    {
        $this->line($level, $tag, "@I$personId@");
        if ($this->v7) {
            $role = in_array($a['role'], GedcomTags::ASSO_ROLES, true) ? $a['role'] : 'OTHER';
            $this->line($level + 1, 'ROLE', $role);
            if ($role === 'OTHER' && ($a['role_phrase'] ?? '') !== '') $this->line($level + 2, 'PHRASE', $a['role_phrase']);
        } else {
            $rela = $a['role'] && $a['role'] !== 'OTHER' ? $a['role'] : ($a['role_phrase'] ?: $a['role']);
            if ($rela) $this->line($level + 1, 'RELA', $rela);
        }
        $this->text($level + 1, 'NOTE', $a['notes'] ?? null);
    }

    // ── Medien ────────────────────────────────────────────

    /** OBJE-Datensätze; FILE zeigt auf media/… (so liegen die Dateien im ZIP-Export) */
    private function media(): void
    {
        $mIds  = $this->identifiersOf('media', 'media');
        $mCits = $this->group('SELECT c.* FROM media_citations c JOIN media m ON m.id = c.media_id
                               WHERE m.tree_id = ' . $this->treeId . ' ORDER BY c.media_id, c.sort_order, c.id', 'media_id');
        $files = $this->group('SELECT f.* FROM media_files f JOIN media m ON m.id = f.media_id
                               WHERE m.tree_id = ' . $this->treeId . ' ORDER BY f.media_id, f.sort_order, f.id', 'media_id');
        $stmt = $this->db->prepare('SELECT * FROM media WHERE tree_id = ? ORDER BY id');
        $stmt->execute([$this->treeId]);
        while ($m = $stmt->fetch()) {
            if ($this->onlyPersons !== null && !isset($this->usedMedia[(int) $m['id']])) continue;
            $this->usedMedia[(int) $m['id']] = true;
            $this->line(0, 'OBJE', null, "@M{$m['id']}@");
            $this->fileLines($m, $m);
            foreach ($files[$m['id']] ?? [] as $f) $this->fileLines($m, $f);   // weitere FILE
            if ($m['media_date']) $this->line(1, '_DATE', $m['media_date']);
            foreach ($mCits[$m['id']] ?? [] as $c) {
                // Teilexport: Quellen, die sonst nichts zitiert, sind schon geschrieben bzw. weggelassen
                if ($this->onlyPersons !== null && $c['source_id'] && !isset($this->usedSources[(int) $c['source_id']])) continue;
                $this->citation(1, $c, 'media_citation_media');
            }
            $this->identifiers($mIds[$m['id']] ?? []);
            $this->text(1, 'NOTE', $m['notes']);
            $this->stats['media']++;
        }
    }

    /** FILE mit FORM, Art und Titel; $r ist das Medium selbst oder eine seiner weiteren Dateien */
    private function fileLines(array $m, array $r): void
    {
        $extra = $r !== $m;
        // ohne Datei: FILE wie beim Import (Pfad bzw. URL aus file_ref), sonst der Pfad im ZIP-Export
        $ref  = $r['file_name'] === null ? (string) ($r['file_ref'] ?? $r['original_name'] ?? '') : null;
        $path = $ref === null ? self::mediaPath($m, $extra ? $r : null) : null;
        if ($this->v7) {
            // FILE ist in 7.0 eine URI (Leerzeichen, Umlaute kodiert), FORM der Medientyp
            $this->line(1, 'FILE', $ref !== null ? self::fileUri($ref) : implode('/', array_map('rawurlencode', explode('/', $path))));
            $this->line(2, 'FORM', $r['mime_type'] ?: 'application/octet-stream');
            if ($r['media_type']) $this->line(3, 'MEDI', $r['media_type']);
        } else {
            $this->line(1, 'FILE', $ref ?? $path);
            $this->line(2, 'FORM', self::fileFormat($r));
            if ($r['media_type']) $this->line(3, 'TYPE', strtolower($r['media_type']));
        }
        if ($r['title']) $this->line(2, 'TITL', $r['title']);
    }

    /** GEDCOM 7: FILE eines Mediums ohne Datei als URI – URLs bleiben, Pfade werden kodiert (Windows-Pfad → file:///C:/…) */
    private static function fileUri(string $ref): string
    {
        if ($ref === '' || preg_match('#^[a-z][a-z0-9+.-]*://#i', $ref)) return $ref;
        $path  = str_replace('\\', '/', $ref);
        $drive = preg_match('#^[A-Za-z]:/#', $path) === 1;
        $uri   = implode('/', array_map(fn($p) => $drive && preg_match('/^[A-Za-z]:$/', $p) ? $p : rawurlencode($p), explode('/', $path)));
        return $drive ? "file:///$uri" : $uri;
    }

    /** GEDCOM 5.5.1 FORM: Endung der Datei, ohne Datei die des ursprünglichen Pfads bzw. die zum MIME-Typ */
    private static function fileFormat(array $m): string
    {
        foreach ([$m['file_name'], $m['file_ref'] ?? null, $m['original_name']] as $name) {
            $ext = $name !== null ? strtolower(pathinfo(parse_url($name, PHP_URL_PATH) ?: $name, PATHINFO_EXTENSION)) : '';
            if ($ext !== '' && strlen($ext) <= 5) return $ext;
        }
        return MediaStore::extFor((string) $m['mime_type']) ?? 'bin';
    }

    /** Verweise auf Medien; das Hauptbild einer Person mit _PRIM Y (verbreitete Erweiterung), in 7.0 mit CROP */
    private function mediaRefs(int $level, array $links): void
    {
        foreach ($links as $l) {
            $this->usedMedia[(int) $l['media_id']] = true;
            $this->line($level, 'OBJE', "@M{$l['media_id']}@");
            if ($this->v7) $this->crop($level + 1, $l);
            if (!empty($l['is_primary'])) $this->line($level + 1, '_PRIM', 'Y');
        }
    }

    /** GEDCOM 7 CROP: Ausschnitt in Pixeln des Bilds (gespeichert als Anteile, siehe person_media) */
    private function crop(int $level, array $l): void
    {
        if (!isset($l['crop_width']) || $l['crop_width'] === null) return;
        $id = (int) $l['media_id'];
        if (!array_key_exists($id, $this->mediaSize)) {
            $stmt = $this->db->prepare('SELECT file_name, mime_type, width, height FROM media WHERE id = ?');
            $stmt->execute([$id]);
            $m = $stmt->fetch();
            $this->mediaSize[$id] = $m && $m['width'] && $m['height']
                ? MediaStore::orientedSize(MediaStore::path($this->treeId, $m['file_name']), $m['mime_type'], (int) $m['width'], (int) $m['height'])
                : null;
        }
        if (!($size = $this->mediaSize[$id])) return;
        [$w, $h] = $size;
        $this->line($level, 'CROP');
        $this->line($level + 1, 'TOP',    (string) (int) round((float) $l['crop_top'] * $h));
        $this->line($level + 1, 'LEFT',   (string) (int) round((float) $l['crop_left'] * $w));
        $this->line($level + 1, 'HEIGHT', (string) max(1, (int) round((float) $l['crop_height'] * $h)));
        $this->line($level + 1, 'WIDTH',  (string) max(1, (int) round((float) $l['crop_width'] * $w)));
    }

    /** Alter: 7.0 verlangt Einheiten („42y“), eine bloße Zahl gilt als Jahre */
    private function age(?string $age): ?string
    {
        return $this->v7 && $age !== null && preg_match('/^\s*\d+\s*$/', $age) ? trim($age) . 'y' : $age;
    }

    // ── Bausteine ─────────────────────────────────────────

    /** Kennnummer (IDNO) mit einzeiligem Wert und ohne weitere Angaben (Datum, Ort, Notiz …) */
    private static function isPlainId(array $e): bool
    {
        $value = (string) ($e['event_value'] ?? '');
        return $e['event_type'] === 'IDNO' && $value !== '' && !str_contains($value, "\n")
            && !array_filter([$e['event_date'] ?? null, $e['event_place'] ?? null, $e['cause'] ?? null, $e['agency'] ?? null,
                              $e['religion'] ?? null, $e['notes'] ?? null, $e['age'] ?? null, $e['restriction'] ?? null,
                              ...array_map(fn($k) => $e[$k] ?? null, array_keys(GedcomTags::ADDRESS_FIELDS))]);
    }

    /**
     * Kennnummer als die Angabe, aus der sie importiert wurde: „Referenznummer (Art)“ → REFN + TYPE; AFN, RFN, UID;
     * URI als Art → 7.0 EXID + TYPE, in 5.5.1 die FamilySearch-Kennung als _FSFTID. false: als IDNO schreiben.
     */
    private function identifier(array $e): bool
    {
        $descriptor = (string) ($e['event_descriptor'] ?? '');
        if (($type = GedcomTags::refnType($descriptor)) !== null) {
            $this->line(1, 'REFN', $e['event_value']);
            if ($type !== '') $this->line(2, 'TYPE', $type);
            return true;
        }
        // AFN und RFN gibt es nur in 5.5.1 (7.0: IDNO mit dieser Art), UID in 5.5.1 als _UID
        if ($descriptor === 'UID')                                { $this->line(1, $this->v7 ? 'UID' : '_UID', $e['event_value']); return true; }
        if (!$this->v7 && in_array($descriptor, ['AFN', 'RFN'], true)) { $this->line(1, $descriptor, $e['event_value']); return true; }
        if (!preg_match('#^https?://\S+$#i', $descriptor)) return false;
        if ($this->v7) {
            $this->line(1, 'EXID', $e['event_value']);
            $this->line(2, 'TYPE', $descriptor);
            return true;
        }
        if ($descriptor === GedcomTags::EXID_FAMILYSEARCH) {
            $this->line(1, '_FSFTID', $e['event_value']);
            return true;
        }
        return false;
    }

    /** Ereignis/Merkmal mit Wert, Art, Datum, Ort und Details */
    private function event(int $level, array $e, array $extra): void
    {
        if (in_array($e['event_type'], GedcomTags::LDS_ORDINANCES, true)) { $this->ordinance($level, $e); return; }
        $value = $e['event_value'] ?? null;
        $hasDetails = ($e['event_date'] ?? '') !== '' || ($e['event_place'] ?? '') !== ''
            || array_filter([$e['event_descriptor'] ?? null, $e['cause'] ?? null, $e['agency'] ?? null, $e['religion'] ?? null,
                             $e['notes'] ?? null, $e['age'] ?? null, $e['husb_age'] ?? null, $e['wife_age'] ?? null,
                             $e['address'] ?? null, $e['city'] ?? null, $e['country'] ?? null, $e['phone'] ?? null, $e['restriction'] ?? null]);
        // „1 DEAT Y“: Ereignis fand statt, Einzelheiten unbekannt
        if (($value === null || $value === '') && !$hasDetails && $e['event_type'] !== 'EVEN') $value = 'Y';

        $this->text($level, $e['event_type'], $value);
        $sub = $level + 1;
        if ($e['event_descriptor']) {
            $this->line($sub, 'TYPE', $e['event_descriptor']);
        } elseif ($this->v7 && in_array($e['event_type'], ['EVEN', 'FACT', 'IDNO'], true)) {
            // 7.0: TYPE ist hier Pflicht
            $this->line($sub, 'TYPE', trim(strtok((string) $value, "\n")) ?: 'Other');
        }
        if ($e['event_date']) {
            $this->date($sub, $e['event_date']);
            if ($e['event_time'] ?? null) $this->line($sub + 1, 'TIME', $e['event_time']);
        }
        if ($e['event_place'])      $this->place($sub, $e);
        $this->address($sub, $e);
        foreach ($extra as $tag => $v) if (($v ?? '') !== '') $this->line($sub, $tag, $v);
        if ($e['cause'])            $this->line($sub, 'CAUS', $e['cause']);
        if ($e['agency'])           $this->line($sub, 'AGNC', $e['agency']);
        if ($e['religion'] ?? null) $this->line($sub, 'RELI', $e['religion']);
        if ($e['restriction'] ?? null) $this->line($sub, 'RESN', $this->v7 ? strtoupper($e['restriction']) : strtolower($e['restriction']));
        // Familie des Ereignisses (Eltern bei Geburt und Taufe, Adoptiveltern) und wer adoptiert hat
        if (in_array($e['event_type'], GedcomTags::FAMC_EVENTS, true) && ($fid = $e['famc_id'] ?? null) && $this->hasFamily($fid)) {
            $this->line($sub, 'FAMC', "@F$fid@");
            if ($e['event_type'] === 'ADOP' && ($e['adopted_by'] ?? null)) $this->line($sub + 1, 'ADOP', $e['adopted_by']);
        }
        $this->text($sub, 'NOTE', $e['notes']);
    }

    /**
     * LDS-Verordnung: Datum, Tempel (TEMP), Ort, Status (STAT mit DATE), bei SLGC die Familie (FAMC), Notiz.
     * 5.5.1: Ort nur als Text, Status mit Bindestrich bzw. Schrägstrich (PRE-1970, DNS/CAN).
     */
    private function ordinance(int $level, array $e): void
    {
        // Initiatory gibt es erst in 7.0
        $this->line($level, $e['event_type'] === 'INIL' && !$this->v7 ? '_INIL' : $e['event_type']);
        $sub = $level + 1;
        if ($e['event_date'])  $this->date($sub, $e['event_date']);
        if ($e['temple'] ?? null) $this->line($sub, 'TEMP', $e['temple']);
        if ($e['event_place']) {
            if ($this->v7) $this->place($sub, $e);
            else           $this->line($sub, 'PLAC', $e['event_place']);
        }
        if ($status = $e['ordinance_status'] ?? null) {
            if (!$this->v7) $status = strtr($status, ['PRE_1970' => 'PRE-1970', 'DNS_CAN' => 'DNS/CAN']);
            $this->line($sub, 'STAT', $status);
            if ($e['status_date'] ?? null) $this->date($sub + 1, $e['status_date']);
        }
        if ($e['event_type'] === 'SLGC' && ($fid = $e['famc_id'] ?? null) && $this->hasFamily($fid)) {
            $this->line($sub, 'FAMC', "@F$fid@");
        }
        $this->text($sub, 'NOTE', $e['notes']);
    }

    /**
     * Datum; in 7.0 gibt es kein INT, keinen Freitext in Klammern und keine Kalender-Kennung @#D…@ mehr:
     * „INT 1800 (um Ostern)“ → DATE 1800 + PHRASE, sonst Ungültiges als leeres DATE mit PHRASE.
     */
    private function date(int $level, string $date): void
    {
        // Kalender in der Schreibweise von 7.0 („JULIAN 1 JAN 1700“, so übernimmt sie der Import) bzw. 5.5.1 (@#DJULIAN@)
        $cal7 = '/^(JULIAN|HEBREW|FRENCH_R|GREGORIAN)\s+/i';
        if (!$this->v7 && preg_match($cal7, $date, $m)) {
            $esc  = ['JULIAN' => '@#DJULIAN@ ', 'HEBREW' => '@#DHEBREW@ ', 'FRENCH_R' => '@#DFRENCH R@ ', 'GREGORIAN' => ''][strtoupper($m[1])];
            $date = $esc . substr($date, strlen($m[0]));
        }
        if (!$this->v7 || GedcomDate::isValid($date) || preg_match($cal7, $date)) { $this->line($level, 'DATE', $date); return; }
        $d = preg_replace('/@#D(JULIAN|HEBREW|FRENCH R)@\s*/i', '', trim($date), -1, $calendar);
        $d = preg_replace('/@#D[A-Z ]+@\s*/', '', $d);
        $phrase = null;
        if (preg_match('/^INT (.+?)\s*\((.*)\)$/i', $d, $m)) { $d = $m[1]; $phrase = $m[2]; }
        if ($calendar || !GedcomDate::isValid($d)) { $this->line($level, 'DATE'); $phrase = $date; }
        else $this->line($level, 'DATE', $d);
        if ($phrase !== null && trim($phrase) !== '') $this->line($level + 1, 'PHRASE', $phrase);
    }

    /** Ort mit Koordinaten (MAP) und GOV-Kennung (_GOV, GEDCOM-L), soweit unter „Orte“ erfasst */
    private function place(int $level, array $e): void
    {
        $this->line($level, 'PLAC', $e['event_place']);
        if ($e['place_lat'] !== null && $e['place_lon'] !== null) {
            $this->line($level + 1, 'MAP');
            $this->line($level + 2, 'LATI', self::coord((float) $e['place_lat'], 'N', 'S'));
            $this->line($level + 2, 'LONG', self::coord((float) $e['place_lon'], 'E', 'W'));
        }
        $form = $this->placeForm((int) ($e['place_id'] ?? 0));
        if ($form !== null && $form !== $this->headPlaceForm) $this->line($level + 1, 'FORM', $form);
        if ($e['place_gov']) $this->line($level + 1, '_GOV', $e['place_gov']);
        if (($e['place_id'] ?? null) !== null) {
            $this->usedPlaces[(int) $e['place_id']] = true;
            $this->line($level + 1, '_LOC', "@P{$e['place_id']}@");
        }
        foreach ($this->placeVariants((int) ($e['place_id'] ?? 0)) as $v) {
            if ($this->v7) {
                // wie bei Namen: Umschrift als „und-Latn[-x-Verfahren]“, Lautschrift als „und-x-phonetic[-Verfahren]“
                $priv = preg_match('/^[A-Za-z0-9]{1,8}(-[A-Za-z0-9]{1,8})*$/', (string) $v['method']) ? '-' . $v['method'] : '';
                $this->line($level + 1, 'TRAN', $v['name']);
                $this->line($level + 2, 'LANG', match ($v['variant']) {
                    'TRAN'  => $v['language'] ?: 'und',
                    'FONE'  => 'und-x-phonetic' . $priv,
                    default => 'und-Latn' . ($priv !== '' ? '-x' . $priv : ''),
                });
            } else {
                // 5.5.1 kennt keine Übersetzung: als Umschrift mit der Sprache als Verfahren
                $this->line($level + 1, $v['variant'] === 'FONE' ? 'FONE' : 'ROMN', $v['name']);
                $type = $v['variant'] === 'TRAN' ? $v['language'] : $v['method'];
                if ($type) $this->line($level + 2, 'TYPE', $type);
            }
        }
    }

    private ?string $headPlaceForm = null;
    private array $placeFormCache = [];

    /**
     * Arten der Ebenen einer Ortsangabe (PLAC.FORM, „Ort, Kreis, Land“) aus den Ortsarten vom Ort bis zur obersten
     * Ebene – nur, wenn jede Ebene eine Art hat
     */
    private function placeForm(int $placeId): ?string
    {
        if ($placeId <= 0) return null;
        if (array_key_exists($placeId, $this->placeFormCache)) return $this->placeFormCache[$placeId];
        $stmt  = $this->db->prepare('SELECT parent_id, place_type FROM places WHERE id = ?');
        $types = [];
        $seen  = [];
        for ($id = $placeId; $id && !isset($seen[$id]); ) {
            $seen[$id] = true;
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if (!$row || trim((string) $row['place_type']) === '') return $this->placeFormCache[$placeId] = null;
            $types[] = trim(str_replace(',', ' ', (string) $row['place_type']));
            $id = $row['parent_id'] !== null ? (int) $row['parent_id'] : null;
        }
        return $this->placeFormCache[$placeId] = implode(', ', $types);
    }

    /** Die Gliederung, die alle Orte der Ereignisse gemeinsam haben, sonst null */
    private function commonPlaceForm(): ?string
    {
        $stmt = $this->db->prepare('SELECT DISTINCT e.place_id FROM person_events e JOIN persons p ON p.id = e.person_id
                                    WHERE p.tree_id = ? AND e.place_id IS NOT NULL
                                    UNION SELECT DISTINCT e.place_id FROM family_events e JOIN families f ON f.id = e.family_id
                                    WHERE f.tree_id = ? AND e.place_id IS NOT NULL');
        $stmt->execute([$this->treeId, $this->treeId]);
        $forms = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $pid) {
            $form = $this->placeForm((int) $pid);
            if ($form === null) return null;
            $forms[$form] = true;
            if (count($forms) > 1) return null;
        }
        return $forms ? array_key_first($forms) : null;
    }

    private array $placeVariantCache = [];

    /** Umschriften und Übersetzungen der Ortsangabe (place_names mit variant) */
    private function placeVariants(int $placeId): array
    {
        if ($placeId <= 0) return [];
        if (!isset($this->placeVariantCache[$placeId])) {
            $stmt = $this->db->prepare('SELECT name, language, variant, method FROM place_names
                                        WHERE place_id = ? AND variant IS NOT NULL ORDER BY sort_order, id');
            $stmt->execute([$placeId]);
            $this->placeVariantCache[$placeId] = $stmt->fetchAll();
        }
        return $this->placeVariantCache[$placeId];
    }

    // ── Orte (GEDCOM-L _LOC) ───────────────────────────────

    /** @var array<int, true> Orte, auf die ein PLAC verweist */
    private array $usedPlaces = [];

    /**
     * Ortsdatensätze (_LOC, GEDCOM-L) der verwendeten Orte samt ihren Oberorten, Zugehörigkeiten und Pfarreien:
     * Namen mit Gültigkeit, Abkürzungen, Sprache und Quellen, Ortsarten, Postleitzahlen, GOV-Kennung, Koordinaten,
     * Konfession, Ereignisse, übergeordnete Orte (TYPE POLI/RELI/GEOG/CULT), Kennzahlen, amtliche Kennungen, Notiz
     * und Quellenangaben. Die Quellenangaben sind die dieses Stammbaums.
     */
    private function placeRecords(): void
    {
        if (!$this->usedPlaces) return;
        $up = $this->db->prepare('SELECT parent_id FROM places WHERE id = ? AND parent_id IS NOT NULL
                                  UNION SELECT parent_id FROM place_jurisdictions WHERE place_id = ?
                                  UNION SELECT parish_id FROM place_parishes WHERE place_id = ?');
        $all = [];
        for ($todo = array_keys($this->usedPlaces); $todo; ) {
            $id = array_pop($todo);
            if (isset($all[$id])) continue;
            $all[$id] = true;
            $up->execute([$id, $id, $id]);
            foreach ($up->fetchAll(PDO::FETCH_COLUMN) as $next) if (!isset($all[(int) $next])) $todo[] = (int) $next;
        }
        $ids = array_keys($all);
        sort($ids);
        $t = $this->treeId;
        foreach (array_chunk($ids, self::BATCH) as $chunk) {
            $in     = implode(',', $chunk);   // nur Zahlen
            $places = $this->group("SELECT * FROM places WHERE id IN ($in)", 'id');
            $names  = $this->group("SELECT * FROM place_names WHERE place_id IN ($in) AND variant IS NULL ORDER BY sort_order, id", 'place_id');
            $facts  = $this->group("SELECT * FROM place_facts WHERE place_id IN ($in) ORDER BY sort_order, id", 'place_id');
            $juris  = $this->group("SELECT * FROM place_jurisdictions WHERE place_id IN ($in) ORDER BY sort_order, id", 'place_id');
            $pars   = $this->group("SELECT * FROM place_parishes WHERE place_id IN ($in) ORDER BY sort_order, id", 'place_id');
            $cits   = $this->group("SELECT * FROM place_citations WHERE place_id IN ($in) AND tree_id = $t ORDER BY sort_order, id", 'place_id');
            $nameCits = $this->group("SELECT c.* FROM place_name_citations c JOIN place_names n ON n.id = c.place_name_id
                                      WHERE n.place_id IN ($in) AND c.tree_id = $t ORDER BY c.sort_order, c.id", 'place_name_id');
            foreach ($chunk as $id) {
                if (!isset($places[$id])) continue;
                $this->placeRecord($places[$id][0], $names[$id] ?? [], $facts[$id] ?? [], $juris[$id] ?? [], $pars[$id] ?? [],
                                   $cits[$id] ?? [], $nameCits);
            }
        }
    }

    private function placeRecord(array $p, array $names, array $facts, array $juris, array $parishes, array $cits, array $nameCits): void
    {
        $id     = (int) $p['id'];
        $factsOf = fn(string $fact, ?int $nameId = null) => array_filter($facts,
            fn($f) => $f['fact'] === $fact && ($f['place_name_id'] !== null ? (int) $f['place_name_id'] : null) === $nameId);
        $citsOf = fn(string $part, string $col = '', int $ownId = 0) => array_filter($cits,
            fn($c) => $c['part'] === $part && ($col === '' || (int) $c[$col] === $ownId));
        $sources = function (int $level, array $list): void {
            foreach ($list as $c) $this->citation($level, $c, 'place_citations');
        };
        $lang = fn(?string $code) => $code === null || $code === '' ? null
            : ($this->v7 ? $code : (GedcomTags::languageName($code) ?? $code));

        $this->line(0, '_LOC', null, "@P$id@");
        // Namen: der Name in der Ortsliste zuerst, dann die anderen
        $this->line(1, 'NAME', $p['name']);
        if ($p['name_date']) $this->date(2, $p['name_date']);
        foreach ($factsOf('ABBR') as $f) $this->abbr($f);
        if ($l = $lang($p['name_language'])) $this->line(2, 'LANG', $l);
        $sources(2, $citsOf('NAME'));
        foreach ($names as $n) {
            $this->line(1, 'NAME', $n['name']);
            if ($n['date_period']) $this->date(2, $n['date_period']);
            foreach ($factsOf('ABBR', (int) $n['id']) as $f) $this->abbr($f);
            if ($l = $lang($n['language'])) $this->line(2, 'LANG', $l);
            $sources(2, $nameCits[$n['id']] ?? []);
        }
        // Ortsarten: die aktuelle, dann frühere bzw. weitere
        if ($p['place_type']) {
            $this->line(1, 'TYPE', $p['place_type']);
            if ($p['type_date']) $this->date(2, $p['type_date']);
            $sources(2, $citsOf('TYPE'));
        }
        foreach ($factsOf('TYPE') as $f) $this->placeFact('TYPE', $f, $citsOf('FACT', 'fact_id', (int) $f['id']), false);
        foreach ($factsOf('POST') as $f) $this->placeFact('_POST', $f, $citsOf('FACT', 'fact_id', (int) $f['id']), false);
        if ($p['gov_id']) $this->line(1, '_GOV', $p['gov_id']);
        if ($p['latitude'] !== null && $p['longitude'] !== null) {
            $this->line(1, 'MAP');
            $this->line(2, 'LATI', self::coord((float) $p['latitude'], 'N', 'S'));
            $this->line(2, 'LONG', self::coord((float) $p['longitude'], 'E', 'W'));
        }
        if ($p['religion']) $this->line(1, 'RELI', $p['religion']);
        foreach ($factsOf('EVEN') as $f) {
            $this->line(1, 'EVEN', $f['value']);
            if ($f['kind']) $this->line(2, 'TYPE', $f['kind']);
            if ($f['date_period']) $this->date(2, $f['date_period']);
            $this->text(2, 'NOTE', $f['notes']);
            $sources(2, $citsOf('FACT', 'fact_id', (int) $f['id']));
        }
        // übergeordnete Orte: Zugehörigkeiten, Pfarreien und – zuletzt, als aktueller – der Oberort der Ortsliste
        $parent  = $p['parent_id'] !== null ? (int) $p['parent_id'] : null;
        $covered = false;
        foreach ($juris as $j) {
            $this->line(1, '_LOC', "@P{$j['parent_id']}@");
            $this->line(2, 'TYPE', $j['kind']);
            if ($j['date_period']) $this->date(2, $j['date_period']);
            $sources(2, $citsOf('JURIS', 'jurisdiction_id', (int) $j['id']));
            $covered = $covered || (int) $j['parent_id'] === $parent;
        }
        foreach ($parishes as $pp) {
            $this->line(1, '_LOC', "@P{$pp['parish_id']}@");
            $this->line(2, 'TYPE', 'RELI');
            $from = $pp['year_from'] !== null ? "FROM {$pp['year_from']}" : '';
            $to   = $pp['year_to'] !== null ? "TO {$pp['year_to']}" : '';
            if ($from !== '' || $to !== '') $this->line(2, 'DATE', trim("$from $to"));
        }
        if ($parent !== null && !$covered) {
            $this->line(1, '_LOC', "@P$parent@");
            $this->line(2, 'TYPE', 'POLI');
        }
        foreach ($factsOf('DMGD') as $f) $this->placeFact('_DMGD', $f, $citsOf('FACT', 'fact_id', (int) $f['id']), true);
        foreach ($factsOf('AIDN') as $f) $this->placeFact('_AIDN', $f, $citsOf('FACT', 'fact_id', (int) $f['id']), true);
        if ($p['wikidata_id']) {
            if ($this->v7) {
                $this->line(1, 'EXID', $p['wikidata_id']);
                $this->line(2, 'TYPE', 'http://www.wikidata.org/entity/');
            } else {
                // 5.5.1 kennt EXID nicht: als weitere Kennung (GEDCOM-L _AIDN); der Import liest beides
                $this->line(1, '_AIDN', $p['wikidata_id']);
                $this->line(2, 'TYPE', 'Wikidata');
            }
        }
        $this->text(1, 'NOTE', $p['notes']);
        $sources(1, $citsOf('PLACE'));
    }

    /** Abkürzung eines Ortsnamens (NAME.ABBR mit TYPE, z. B. ISO 3166-1) */
    private function abbr(array $f): void
    {
        if (($f['value'] ?? '') === '') return;
        $this->line(2, 'ABBR', $f['value']);
        if ($f['kind']) $this->line(3, 'TYPE', $f['kind']);
    }

    /** Angabe mit Zeitraum, Quellen und (bei Kennzahlen und Kennungen, dort Pflicht) ihrer Art */
    private function placeFact(string $tag, array $f, array $cits, bool $typed): void
    {
        $this->line(1, $tag, $f['value']);
        if ($f['date_period']) $this->date(2, $f['date_period']);
        foreach ($cits as $c) $this->citation(2, $c, 'place_citations');
        if ($typed) $this->line(2, 'TYPE', $f['kind'] ?: '–');
    }

    /** 48.7283 → „N48.7283“, -3.5 → „W3.5“ */
    private static function coord(float $v, string $pos, string $neg): string
    {
        return ($v < 0 ? $neg : $pos) . rtrim(rtrim(number_format(abs($v), 6, '.', ''), '0'), '.');
    }

    /** Medien der Quellenangaben eines Stapels (je Tabelle) → $citationMedia[Tabelle][Quellenangabe-ID] */
    private function loadCitationMedia(string $table, array $citationsByOwner): void
    {
        $ids = implode(',', array_merge([0], ...array_map(fn($l) => array_column($l, 'id'), array_values($citationsByOwner))));
        // $table ist fest im Code vorgegeben
        $this->citationMedia[$table] = $this->group("SELECT citation_id, media_id FROM $table WHERE citation_id IN ($ids)
                                                     ORDER BY citation_id, sort_order, id", 'citation_id');
    }

    /**
     * Quellenangabe: Verweis mit Seite, zitiertem Ereignis samt Rolle, Datum und Abschrift des Eintrags, Link,
     * Verlässlichkeit, Medien und Notiz – oder, ohne Quelle, als Freitext (5.5.1) bzw. mit @VOID@ (7.0)
     */
    private function citation(int $level, array $c, string $mediaTable): void
    {
        $sub   = $level + 1;
        $media = $this->citationMedia[$mediaTable][$c['id']] ?? [];
        $date  = $c['entry_date'] ?? null;
        if ($c['source_id'] || $this->v7) {
            // 7.0: SOUR muss auf eine Quelle zeigen – ohne Quelle @VOID@
            if ($c['source_id']) $this->usedSources[(int) $c['source_id']] = true;
            $this->line($level, 'SOUR', $c['source_id'] ? "@S{$c['source_id']}@" : '@VOID@');
            if ($c['page']) $this->line($sub, 'PAGE', $c['page']);
            if (!$this->v7) $this->citedEvent($sub, $c);   // 5.5.1: EVEN vor DATA, 7.0 danach
            if ($c['transcription'] || $date) {
                $this->line($sub, 'DATA');
                if ($date) $this->line($sub + 1, 'DATE', $date);
                if ($c['transcription']) $this->text($sub + 1, 'TEXT', $c['transcription']);
            }
            if ($this->v7) $this->citedEvent($sub, $c);
        } elseif ($c['transcription'] || $c['page'] || $c['url'] || ($c['notes'] ?? null)) {
            // 5.5.1 ohne Quelle: der Text steht in SOUR selbst, weitere Abschrift in TEXT
            $head = $c['transcription'] ?: ($c['page'] ?: ($c['url'] ?: '–'));
            $this->text($level, 'SOUR', $head);
            if ($c['page'] && $head !== $c['page']) $this->line($sub, 'PAGE', $c['page']);
        } else {
            $this->line($level, 'SOUR');   // nur Medien
        }
        // 7.0 kennt WWW an Quellenangaben nicht; _LINK ist eine verbreitete Erweiterung (liest auch der Import)
        if ($c['url']) $this->line($sub, $this->v7 ? '_LINK' : 'WWW', $c['url']);
        if (isset($c['quality']) && $c['quality'] !== null) $this->line($sub, 'QUAY', (string) $c['quality']);
        $this->mediaRefs($sub, $media);
        if ($c['notes'] ?? null) $this->text($sub, 'NOTE', $c['notes']);
    }

    /**
     * Zitiertes Ereignis und Rolle (EVEN, EVEN.ROLE). 5.5.1: Ereignis wie eingetragen, Rolle als Kürzel
     * (CHIL, HUSB, WIFE, MOTH, FATH, SPOU) oder in Klammern; 7.0: unbekanntes als „EVEN“ bzw. „OTHER“ mit PHRASE.
     */
    private function citedEvent(int $level, array $c): void
    {
        $event = $c['cited_event'] ?? null;
        $role  = $c['cited_role'] ?? null;
        if (!$event && !$role) return;
        $event = (string) $event;
        if ($this->v7) {
            $known = in_array($event, $this->eventTags(), true);
            $this->line($level, 'EVEN', $known ? $event : 'EVEN');
            if (!$known && $event !== '') $this->line($level + 1, 'PHRASE', $event);
        } else {
            $this->line($level, 'EVEN', $event !== '' ? $event : 'EVEN');
        }
        if (!$role) return;
        if ($this->v7) {
            $known = in_array($role, GedcomTags::ASSO_ROLES, true);
            $this->line($level + 1, 'ROLE', $known ? $role : 'OTHER');
            if (!$known) $this->line($level + 2, 'PHRASE', $role);
        } else {
            $this->line($level + 1, 'ROLE', in_array($role, ['CHIL', 'HUSB', 'WIFE', 'MOTH', 'FATH', 'SPOU'], true) ? $role : "($role)");
        }
    }

    /** Ereignis- und Merkmalskürzel, die EVEN in 7.0 als Wert erlaubt */
    private function eventTags(): array
    {
        return [...GedcomTags::personTypes(), ...GedcomTags::FAMILY_EVENTS];
    }

    /** Mehrzeiliger Text: Zeilenumbrüche als CONT (lange Zeilen teilt line() per CONC) */
    private function text(int $level, string $tag, ?string $value): void
    {
        if ($value === null || trim($value) === '') {
            // reine Textfelder ohne Inhalt weglassen, Ereignisse ohne Wert („1 EVEN“) aber ausgeben
            if (!in_array($tag, ['NOTE', 'TITL', 'AUTH', 'PUBL', 'TEXT', 'ADDR', 'SOUR'], true)) $this->line($level, $tag);
            return;
        }
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", rtrim($value)));
        foreach ($lines as $i => $l) {
            if ($i === 0) $this->line($level, $tag, $l);
            else          $this->line($level + 1, 'CONT', $l);
        }
    }

    /** Lange Zeile teilen – nicht an Leerzeichen, weil manche Programme sie an CONC-Grenzen verlieren */
    private static function split(string $s): array
    {
        $out = [];
        while (mb_strlen($s) > self::MAX_LINE) {
            $cut = self::MAX_LINE;
            while ($cut > 20 && (mb_substr($s, $cut - 1, 1) === ' ' || mb_substr($s, $cut, 1) === ' ')) $cut--;
            $out[] = mb_substr($s, 0, $cut);
            $s     = mb_substr($s, $cut);
        }
        $out[] = $s;
        return $out;
    }

    private function line(int $level, string $tag, ?string $value = null, ?string $xref = null): void
    {
        $value = $value === null ? '' : str_replace(["\r", "\n"], ' ', $value);
        // nur ein führendes „@“ verdoppeln (wie GEDCOM 7); Verweise (@I1@, @VOID@) und Kalender-Kennungen (@#DJULIAN@)
        // bleiben unverändert – „@“ mitten im Text (E-Mail) lesen fast alle Programme wörtlich
        if (str_starts_with($value, '@') && !str_starts_with($value, '@#') && !preg_match('/^@([A-Z]\d+|VOID)@$/', $value)) $value = '@' . $value;
        // 7.0 kennt kein CONC: Zeilen beliebig lang
        $chunks = $this->v7 ? [$value] : self::split($value);
        ($this->out)($level . ($xref ? " $xref" : '') . " $tag" . ($chunks[0] !== '' ? " $chunks[0]" : '') . "\r\n");
        // CONC gehört zum Element selbst – bei einer CONT-Zeile also auf deren Ebene
        $concLevel = $tag === 'CONT' ? $level : $level + 1;
        for ($i = 1, $n = count($chunks); $i < $n; $i++) ($this->out)("$concLevel CONC $chunks[$i]\r\n");
    }

    /** Zeilen einer Abfrage nach einer Spalte gruppieren */
    private function group(string $sql, string $key): array
    {
        $out = [];
        foreach ($this->db->query($sql) as $row) $out[$row[$key]][] = $row;
        return $out;
    }
}
