<?php

declare(strict_types=1);

/**
 * Orte: Hierarchie (Oberort → Unterorte), Pfarrei, Koordinaten, GOV, Wikidata, andere Namen.
 * Die Ortsbasis ist für alle Stammbäume gemeinsam; Zählungen und Ereignislisten beziehen sich
 * auf den aktuellen Stammbaum. Ereignisse verweisen per place_id auf einen Ort (siehe PlaceIndex).
 */
class PlaceController extends TreeScopedController
{
    private const MAX_EVENTS = 300;

    // GET /api/places  –  alle Orte mit Anzahl der Ereignisse dieses Stammbaums
    public function index(): void
    {
        $index  = new PlaceIndex($this->db);
        $counts = $index->counts($this->treeId);
        $used   = $index->usedAnywhere();

        $stmt = $this->db->prepare('
            SELECT p.id, p.place_type, p.latitude IS NOT NULL AS has_coords, p.gov_id IS NOT NULL AS has_gov,
                   p.wikidata_id,
                   (SELECT GROUP_CONCAT(n.name ORDER BY n.sort_order SEPARATOR \' · \') FROM place_names n WHERE n.place_id = p.id) AS alt_names
            FROM places p
        ');
        $stmt->execute();
        $extra = array_column($stmt->fetchAll(), null, 'id');

        $out = [];
        foreach ($index->nodes() as $id => $n) {
            $x = $extra[$id] ?? [];
            $out[] = [
                'id'           => $id,
                'parent_id'    => $n['parent_id'],
                'name'         => $n['name'],
                'place_type'   => $x['place_type'] ?? null,
                'count'        => $counts['own'][$id] ?? 0,
                'total'        => $counts['total'][$id] ?? 0,
                'used'         => isset($used[$id]),   // in irgendeinem Stammbaum
                'has_coords'   => (bool) ($x['has_coords'] ?? false),
                'has_gov'      => (bool) ($x['has_gov'] ?? false),
                'has_wikidata' => ($x['wikidata_id'] ?? null) !== null,
                'wikidata_id'  => $x['wikidata_id'] ?? null,
                'alt_names'    => $x['alt_names'] ?? null,
            ];
        }
        $this->json($out);
    }

    // GET /api/places/search?q=…&limit=…&parish=1  –  für die Ortsauswahl; jedes Wort muss in der Ortsangabe
    // oder einem anderen Namen vorkommen. Genaue Treffer und häufig benutzte Orte zuerst
    // (gezählt über alle Stammbäume); mit parish=1 religiöse Einheiten vor allen anderen (Pfarreien zuerst),
    // mit parish=2 übergeordnete Einheiten (Dekanat, Bistum …) zuerst – Auswahl für eine Pfarrei.
    public function search(): void
    {
        $q     = trim((string) ($_GET['q'] ?? ''));
        $limit = max(1, min(50, (int) ($_GET['limit'] ?? 20)));
        $words = array_slice(array_filter(preg_split('/[\s,]+/u', $q)), 0, 6);

        $where  = ['1'];
        $params = [];
        foreach ($words as $w) {
            $like     = '%' . addcslashes($w, '%_\\') . '%';
            $where[]  = '(p.full_name LIKE ? OR EXISTS (SELECT 1 FROM place_names n WHERE n.place_id = p.id AND n.name LIKE ?))';
            $params[] = $like;
            $params[] = $like;
        }
        $first  = $words ? addcslashes($words[0], '%_\\') . '%' : '%';
        $parish = match ((string) ($_GET['parish'] ?? '')) {
            '', '0' => '',
            '2'     => "COALESCE(p.place_type, '') REGEXP '" . Parishes::UPPER_REGEXP . "' DESC, "
                     . "COALESCE(p.place_type, '') REGEXP '" . Parishes::LOCAL_REGEXP . "' DESC, ",
            default => "COALESCE(p.place_type, '') REGEXP '" . Parishes::LOCAL_REGEXP . "' DESC, "
                     . "COALESCE(p.place_type, '') REGEXP '" . Parishes::UPPER_REGEXP . "' DESC, ",
        };
        $stmt   = $this->db->prepare('
            SELECT p.id, p.name, p.full_name, p.place_type,
                   (SELECT COUNT(*) FROM person_events e WHERE e.place_id = p.id)
                 + (SELECT COUNT(*) FROM family_events e WHERE e.place_id = p.id) AS uses
            FROM places p
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY ' . $parish . 'p.full_name = ? DESC, p.name LIKE ? DESC, uses DESC, CHAR_LENGTH(p.full_name), p.full_name
            LIMIT ' . $limit);
        $stmt->execute([...$params, $q, $first]);
        $this->json(array_map(fn($r) => [...$r, 'id' => (int) $r['id'], 'uses' => (int) $r['uses']], $stmt->fetchAll()));
    }

    // GET /api/places/by-wikidata?ids=Q1,Q2  –  Orte mit diesen Wikidata-Kennungen: [{id, full_name, wikidata_id}]
    // (bei mehreren Orten mit derselben Kennung der mit der kleinsten id)
    public function byWikidata(): void
    {
        $ids = array_values(array_unique(array_filter(array_map(
            fn($v) => self::wikidataId(trim($v)), explode(',', (string) ($_GET['ids'] ?? ''))))));
        $ids = array_slice($ids, 0, 50);
        if (!$ids) { $this->json([]); return; }
        $stmt = $this->db->prepare('SELECT MIN(id) AS id, UPPER(wikidata_id) AS wikidata_id FROM places
                                    WHERE UPPER(wikidata_id) IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
                                    GROUP BY UPPER(wikidata_id)');
        $stmt->execute($ids);
        $rows = $stmt->fetchAll();
        $name = $this->db->prepare('SELECT full_name FROM places WHERE id = ?');
        $this->json(array_map(function ($r) use ($name) {
            $name->execute([(int) $r['id']]);
            return ['id' => (int) $r['id'], 'full_name' => $name->fetchColumn(), 'wikidata_id' => $r['wikidata_id']];
        }, $rows));
    }

    // GET /api/places/{id}  –  mit Pfad, Unterorten, anderen Namen und Ereignissen
    public function show(int $id, int $status = 200): void
    {
        $place = $this->findOrFail($id);
        $index = new PlaceIndex($this->db);

        $stmt = $this->db->prepare('SELECT id, name, language, variant, method, date_period FROM place_names WHERE place_id = ? ORDER BY sort_order, id');
        $stmt->execute([$id]);
        $place['names'] = array_map(fn($n) => [...$n, 'id' => (int) $n['id'], 'citations' => []], $stmt->fetchAll());
        // Quellenangaben zu den Namen – nur die dieses Stammbaums (Orte gelten für alle, Quellen gehören zu einem)
        $cits = $this->citations('place_name_citations', 'place_name_id', array_column($place['names'], 'id'));
        foreach ($place['names'] as &$n) $n['citations'] = $cits[$n['id']] ?? [];
        unset($n);
        // Quellenangaben zum Ort, seinem Namen und seiner Art; weitere Angaben und Zugehörigkeiten samt ihren
        $place['citations'] = $this->citations('place_citations', 'place_id', [$id], "AND c.part IN ('PLACE', 'NAME', 'TYPE')")[$id] ?? [];
        $stmt = $this->db->prepare('SELECT id, fact, place_name_id, value, kind, date_period, notes FROM place_facts WHERE place_id = ? ORDER BY sort_order, id');
        $stmt->execute([$id]);
        $place['facts'] = array_map(fn($f) => [...$f, 'id' => (int) $f['id'],
            'place_name_id' => $f['place_name_id'] !== null ? (int) $f['place_name_id'] : null], $stmt->fetchAll());
        $cits = $this->citations('place_citations', 'fact_id', array_column($place['facts'], 'id'));
        foreach ($place['facts'] as &$f) $f['citations'] = $cits[$f['id']] ?? [];
        unset($f);
        $stmt = $this->db->prepare('SELECT j.id, j.parent_id, p.full_name AS parent_name, j.kind, j.date_period
                                    FROM place_jurisdictions j JOIN places p ON p.id = j.parent_id WHERE j.place_id = ? ORDER BY j.sort_order, j.id');
        $stmt->execute([$id]);
        $place['jurisdictions'] = array_map(fn($j) => [...$j, 'id' => (int) $j['id'], 'parent_id' => (int) $j['parent_id']], $stmt->fetchAll());
        $cits = $this->citations('place_citations', 'jurisdiction_id', array_column($place['jurisdictions'], 'id'));
        foreach ($place['jurisdictions'] as &$j) $j['citations'] = $cits[$j['id']] ?? [];
        unset($j);
        // Orte, die (zeitweise) zu diesem gehören
        $stmt = $this->db->prepare('SELECT DISTINCT p.id, p.full_name FROM place_jurisdictions j JOIN places p ON p.id = j.place_id
                                    WHERE j.parent_id = ? AND j.place_id <> ? ORDER BY p.full_name');
        $stmt->execute([$id, $id]);
        $place['jurisdiction_members'] = array_map(fn($r) => ['id' => (int) $r['id'], 'full_name' => $r['full_name']], $stmt->fetchAll());

        // Unterorte mit Zahl der Ereignisse dieses Stammbaums (samt ihren Unterorten) und ob sie Koordinaten haben
        $stmt = $this->db->prepare('SELECT id, name, place_type, latitude IS NOT NULL AS has_coords,
                                           EXISTS (SELECT 1 FROM places k WHERE k.parent_id = places.id) AS has_children
                                    FROM places WHERE parent_id = ? ORDER BY name');
        $stmt->execute([$id]);
        $totals = $stmt->rowCount() ? $index->counts($this->treeId)['total'] : [];
        $place['children'] = array_map(fn($c) => ['id' => (int) $c['id'], 'name' => $c['name'], 'place_type' => $c['place_type'],
            'has_coords' => (bool) $c['has_coords'], 'has_children' => (bool) $c['has_children'], 'total' => $totals[(int) $c['id']] ?? 0],
            $stmt->fetchAll());

        $place['path'] = $index->path($id);
        // Pfarrei: eigene Zuordnung bzw. die geerbte des nächsten Oberorts; ist der Ort selbst Pfarrei,
        // die eingepfarrten Orte und Quellen dieses Stammbaums
        $parishes = new Parishes($this->db);
        $place['parishes']           = $parishes->forPlace($id);
        $place['parishes_inherited'] = $place['parishes'] ? null : $parishes->inherited($id, $index);
        $place['parish_members']     = $parishes->members($id);
        $place['parish_sources']     = $this->parishSources($id);
        $place['parish_refs']        = $parishes->references($id);   // alle Stammbäume – solange > 0, nicht löschbar
        $subtree       = $index->subtree($id);
        $ev = $this->events($subtree);
        [$place['events'], $place['event_total'], $place['event_types']] = [$ev['events'], $ev['total'], $ev['types']];
        $place['other_total'] = $this->countEvents($subtree) - $place['event_total'];   // in anderen Stammbäumen
        $place['map'] = $this->mapPoints($subtree);
        // keine Unterorte mit Koordinaten: Nachbarorte zur Orientierung (und als Ausschnitt, falls der Ort selbst keine hat)
        $hasSubs = (bool) array_filter($place['map'], fn($p) => $p[0] !== $id);
        $place['map_near'] = $hasSubs ? null : $this->mapNear($index, $id, $subtree);
        $this->json($place, $status);
    }

    // GET /api/places/{id}/events?type=&offset=  –  Ereignisse an Ort und Unterorten, nach Datum, optional nur einer Art
    public function eventList(int $id): void
    {
        $this->findOrFail($id);
        $type = preg_match('/^[A-Z_]{1,10}$/', (string) ($_GET['type'] ?? '')) ? $_GET['type'] : '';
        $this->json($this->events((new PlaceIndex($this->db))->subtree($id), $type, max(0, (int) ($_GET['offset'] ?? 0))));
    }

    // POST /api/places  –  body: { name, parent_id }
    public function store(): void
    {
        $data = $this->body();
        $this->guard(function () use ($data) {
            $id = (new PlaceIndex($this->db))->create(self::intOrNull($data['parent_id'] ?? null), (string) ($data['name'] ?? ''));
            $this->show($id, 201);
        });
    }

    // PUT /api/places/{id}  –  Name, Oberort, Angaben, andere Namen und Pfarreien (die Listen ersetzen die bisherigen)
    public function update(int $id): void
    {
        $current = $this->findOrFail($id);
        $data    = $this->body();
        $errors  = [];

        $str = function (string $field, int $max) use ($data): ?string {
            $v = trim((string) ($data[$field] ?? ''));
            return $v !== '' ? mb_substr($v, 0, $max) : null;
        };
        $coord = function (string $field, float $limit) use ($data, &$errors): ?string {
            $v = trim(str_replace(',', '.', (string) ($data[$field] ?? '')));
            if ($v === '') return null;
            if (!is_numeric($v) || abs((float) $v) > $limit) { $errors[$field] = 'invalid'; return null; }
            return number_format((float) $v, 6, '.', '');
        };

        $params = [
            'place_type'  => $str('place_type', 60),
            'latitude'    => $coord('latitude', 90),
            'longitude'   => $coord('longitude', 180),
            'gov_id'      => self::govId($str('gov_id', 300)),
            'wikidata_id' => self::wikidataId($str('wikidata_id', 300)),
            'notes'       => $str('notes', 65000),
        ];
        // Angaben aus GEDCOM-L-Ortsdatensätzen – nur, wenn mitgeschickt (ältere Formulare kennen sie nicht)
        foreach (['name_language' => 40, 'name_date' => 100, 'type_date' => 100, 'religion' => 120] as $field => $max) {
            if (array_key_exists($field, $data)) $params[$field] = $str($field, $max);
        }
        if (($params['latitude'] === null) !== ($params['longitude'] === null) && !$errors) {
            $errors[$params['latitude'] === null ? 'latitude' : 'longitude'] = 'missing';
        }
        if ($str('gov_id', 300) !== null && $params['gov_id'] === null)           $errors['gov_id'] = 'invalid';
        if ($str('wikidata_id', 300) !== null && $params['wikidata_id'] === null) $errors['wikidata_id'] = 'invalid';
        if ($errors) { $this->json(['errors' => $errors], 422); return; }

        $this->guard(function () use ($id, $current, $data, $params) {
            $this->db->beginTransaction();
            try {
                // Name und Oberort nur ändern, wenn mitgeschickt
                $name   = array_key_exists('name', $data) ? (string) $data['name'] : $current['name'];
                $parent = array_key_exists('parent_id', $data) ? self::intOrNull($data['parent_id']) : $current['parent_id'];
                (new PlaceIndex($this->db))->rename($id, $name, $parent);

                $this->db->prepare('UPDATE places SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($params))) . ' WHERE id = ?')
                    ->execute([...array_values($params), $id]);

                // andere Namen abgleichen (nur, wenn mitgeschickt): vorhandene behalten ihre ID (daran hängen
                // Quellenangaben), leere entfallen
                $sync  = array_key_exists('names', $data) ? new RowSync($this->db, 'place_names', 'place_id', $id) : null;
                $order = 0;
                foreach ($sync ? (array) $data['names'] : [] as $n) {
                    $nm = trim((string) ($n['name'] ?? ''));
                    if ($nm === '') continue;
                    $lang   = trim((string) ($n['language'] ?? ''));
                    $period = trim((string) ($n['date_period'] ?? ''));
                    $row = [
                        'name' => mb_substr($nm, 0, 200), 'language' => $lang !== '' ? mb_substr($lang, 0, 40) : null,
                        'date_period' => $period !== '' ? mb_substr($period, 0, 100) : null, 'sort_order' => min($order++, 255),
                    ];
                    // Umschrift der Ortsangabe (ROMN/FONE mit Verfahren, TRAN = Übersetzung) – nur, wenn mitgeschickt
                    if (array_key_exists('variant', (array) $n)) {
                        $variant = in_array($n['variant'], ['ROMN', 'FONE', 'TRAN'], true) ? $n['variant'] : null;
                        $method  = trim((string) ($n['method'] ?? ''));
                        $row += ['variant' => $variant,
                                 'method'  => in_array($variant, ['ROMN', 'FONE'], true) && $method !== '' ? mb_substr($method, 0, 120) : null];
                    }
                    $nameId = $sync->save($n['id'] ?? null, $row);
                    if (array_key_exists('citations', (array) $n)) $this->saveCitations('place_name_citations', ['place_name_id' => $nameId], (array) $n['citations']);
                }
                $sync?->deleteRest();
                // Quellenangaben zum Ort, seinem Namen und seiner Art (je Angabe ihr Teil)
                if (array_key_exists('citations', $data)) {
                    $this->saveCitations('place_citations', ['place_id' => $id, 'fact_id' => null, 'jurisdiction_id' => null],
                                         (array) $data['citations'], ['PLACE', 'NAME', 'TYPE']);
                }
                if (array_key_exists('facts', $data)) $this->saveFacts($id, (array) $data['facts']);
                if (array_key_exists('jurisdictions', $data)) $this->saveJurisdictions($id, (array) $data['jurisdictions']);
                if (array_key_exists('parishes', $data)) (new Parishes($this->db))->save($id, (array) $data['parishes']);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
            $this->show($id);
        });
    }

    // POST /api/places/{id}/merge  –  body: { target_id }; liefert den Zielort
    /**
     * POST /places/{id}/names  –  body: { name, language?, citation?: { source_id, page, url, transcription, quality } }
     * Eine Schreibweise (z. B. aus dem Kirchenbuch) als anderen Namen ergänzen, falls neu, und die Quellenangabe dazu,
     * falls dieser Stammbaum sie für den Namen noch nicht hat (gleicher Link bzw. gleiche Quelle und Seite).
     * Gleich dem Hauptnamen: nichts zu tun. Ändert sonst nichts am Ort (anders als PUT, das alle Angaben schreibt).
     */
    public function addName(int $id): void
    {
        $place = $this->findOrFail($id);
        $data  = $this->body();
        $name  = mb_substr(trim((string) ($data['name'] ?? '')), 0, 200);
        if ($name === '') { $this->json(['errors' => ['name' => 'required']], 422); return; }
        if (mb_strtolower($name) === mb_strtolower($place['name'])) { $this->show($id); return; }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('SELECT id FROM place_names WHERE place_id = ? AND LOWER(name) = LOWER(?) ORDER BY sort_order, id LIMIT 1');
            $stmt->execute([$id, $name]);
            $nameId = (int) $stmt->fetchColumn();
            if (!$nameId) {
                $stmt = $this->db->prepare('SELECT COUNT(*) FROM place_names WHERE place_id = ?');
                $stmt->execute([$id]);
                $lang = trim((string) ($data['language'] ?? ''));
                $this->db->prepare('INSERT INTO place_names (place_id, name, language, sort_order) VALUES (?, ?, ?, ?)')
                         ->execute([$id, $name, $lang !== '' ? mb_substr($lang, 0, 40) : null, min((int) $stmt->fetchColumn(), 255)]);
                $nameId = (int) $this->db->lastInsertId();
            }
            $c = (array) ($data['citation'] ?? []);
            $str      = fn(string $k, int $max) => ($v = trim((string) ($c[$k] ?? ''))) !== '' ? mb_substr($v, 0, $max) : null;
            $sourceId = $this->inTree('sources', (int) ($c['source_id'] ?? 0)) ? (int) $c['source_id'] : null;
            [$page, $url, $text] = [$str('page', 250), $str('url', 500), $str('transcription', 65000)];
            if ($sourceId || $page || $url || $text) {
                $stmt = $this->db->prepare('
                    SELECT COUNT(*) FROM place_name_citations
                    WHERE place_name_id = ? AND tree_id = ? AND (url <=> ? AND (? IS NOT NULL OR (source_id <=> ? AND page <=> ?)))
                ');
                $stmt->execute([$nameId, $this->treeId, $url, $url, $sourceId, $page]);
                if (!(int) $stmt->fetchColumn()) {
                    $max = $this->db->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM place_name_citations WHERE place_name_id = ?');
                    $max->execute([$nameId]);
                    $this->db->prepare('INSERT INTO place_name_citations (place_name_id, tree_id, source_id, page, transcription, url,
                                        entry_date, cited_event, cited_role, notes, quality, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                             ->execute([$nameId, $this->treeId, $sourceId, $page, $text, $url, ...array_values(GedcomTags::citationDetails($c)),
                                        PersonController::quality($c['quality'] ?? null), min((int) $max->fetchColumn(), 255)]);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->show($id);
    }

    public function merge(int $id): void
    {
        $this->findOrFail($id);
        $target = (int) ($this->body()['target_id'] ?? 0);
        $this->findOrFail($target);
        $this->guard(function () use ($id, $target) {
            $this->db->beginTransaction();
            try {
                (new PlaceIndex($this->db))->merge($id, $target);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
            $this->show($target);
        });
    }

    // POST /api/places/wikidata  –  Ergebnis des Wikidata-Abgleichs übernehmen
    // body: { items: [{ id, wikidata_id, latitude?, longitude?, gov_id?, place_type? }] }
    // Vorhandene Angaben bleiben unverändert; es werden nur leere Felder gefüllt.
    public function applyWikidata(): void
    {
        $items = (array) ($this->body()['items'] ?? []);
        $stmt  = $this->db->prepare('
            UPDATE places SET wikidata_id = COALESCE(wikidata_id, ?),
                   -- Breite/Länge gibt es nur gemeinsam; jede Spalte nur auf sich selbst prüfen,
                   -- weil MariaDB die Zuweisungen der Reihe nach mit den neuen Werten auswertet
                   latitude  = IF(latitude IS NULL, ?, latitude),
                   longitude = IF(longitude IS NULL, ?, longitude),
                   gov_id = COALESCE(gov_id, ?), place_type = COALESCE(place_type, ?)
            WHERE id = ?
        ');
        $updated = 0;
        $this->db->beginTransaction();
        foreach ($items as $it) {
            $qid = self::wikidataId((string) ($it['wikidata_id'] ?? ''));
            if (!$qid || (int) ($it['id'] ?? 0) <= 0) continue;
            $lat = is_numeric($it['latitude'] ?? null)  && abs((float) $it['latitude'])  <= 90  ? (float) $it['latitude']  : null;
            $lon = is_numeric($it['longitude'] ?? null) && abs((float) $it['longitude']) <= 180 ? (float) $it['longitude'] : null;
            if ($lat === null || $lon === null) $lat = $lon = null;
            $gov  = self::govId(($g = trim((string) ($it['gov_id'] ?? ''))) !== '' ? $g : null);
            $type = ($ty = trim((string) ($it['place_type'] ?? ''))) !== '' ? mb_substr($ty, 0, 60) : null;
            $stmt->execute([$qid, $lat, $lon, $gov, $type, (int) $it['id']]);
            $updated += $stmt->rowCount();
        }
        $this->db->commit();
        $this->json(['updated' => $updated]);
    }

    // DELETE /api/places/{id}  –  nur Orte ohne Unterorte, die in keinem Stammbaum benutzt werden
    public function destroy(int $id): void
    {
        $this->findOrFail($id);
        $this->guard(function () use ($id) {
            (new PlaceIndex($this->db))->delete($id);
            http_response_code(204);
        });
    }

    // POST /api/places/delete-unused  –  alle Orte löschen, die in keinem Stammbaum benutzt werden
    public function destroyUnused(): void
    {
        $this->db->beginTransaction();
        try {
            $n = (new PlaceIndex($this->db))->deleteUnused();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->json(['deleted' => $n]);
    }

    // -------------------------------------------------------------------------

    /** Namenskonflikte u. Ä. als 409 mit Meldung (und ggf. dem vorhandenen Ort) */
    private function guard(callable $fn): void
    {
        try {
            $fn();
        } catch (PlaceConflict $e) {
            $this->json(['error' => $e->getMessage(), 'existing_id' => $e->existingId], 409);
        }
    }

    private static function intOrNull(mixed $v): ?int
    {
        return $v === null || $v === '' || (int) $v <= 0 ? null : (int) $v;
    }

    /** GOV-Kennung aus Kennung oder Link (…/item/show/WALHE1JN68TR) */
    public static function govId(?string $v): ?string
    {
        if ($v === null) return null;
        if (preg_match('#gov\.genealogy\.net/.*?(?:item/show/|id=)([A-Za-z0-9_-]+)#i', $v, $m)) return $m[1];
        return preg_match('/^[A-Za-z0-9_-]{2,60}$/', $v) ? $v : null;
    }

    /** Wikidata-Kennung aus Q-Nummer oder Link (…/wiki/Q505961) */
    public static function wikidataId(?string $v): ?string
    {
        if ($v === null) return null;
        return preg_match('/(?:^|[\/=:])(Q\d{1,12})\b/i', $v, $m) ? strtoupper($m[1]) : null;
    }

    /** Ereignisse an diesen Orten – nur dieser Stammbaum oder ($treeId = null) alle */
    private const MAX_MAP_POINTS = 5000;

    /**
     * Ort und Unterorte (alle Ebenen) mit Koordinaten für die Karte der Ortsansicht, höchstens MAX_MAP_POINTS:
     * [[id, name, lat, lon, n]] – n = Zahl der Ereignisse dieses Stammbaums genau an diesem Ort.
     * @param list<int> $placeIds  der Ort zuerst
     */
    private function mapPoints(array $placeIds): array
    {
        $in   = implode(',', array_map('intval', $placeIds));
        $rows = $this->db->query("SELECT id, name, latitude, longitude FROM places
                                  WHERE id IN ($in) AND latitude IS NOT NULL AND longitude IS NOT NULL
                                  ORDER BY id = " . (int) $placeIds[0] . " DESC, id LIMIT " . self::MAX_MAP_POINTS)->fetchAll();
        if (!$rows) return [];
        $counts = [];
        if ($this->treeId) {
            $stmt = $this->db->prepare("
                SELECT e.place_id, COUNT(*) FROM person_events e JOIN persons o ON o.id = e.person_id
                 WHERE e.place_id IN ($in) AND o.tree_id = ? GROUP BY e.place_id
                UNION ALL
                SELECT e.place_id, COUNT(*) FROM family_events e JOIN families o ON o.id = e.family_id
                 WHERE e.place_id IN ($in) AND o.tree_id = ? GROUP BY e.place_id
            ");
            $stmt->execute([$this->treeId, $this->treeId]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$pid, $n]) $counts[(int) $pid] = ($counts[(int) $pid] ?? 0) + (int) $n;
        }
        return array_map(fn($r) => [(int) $r['id'], $r['name'], (float) $r['latitude'], (float) $r['longitude'], $counts[(int) $r['id']] ?? 0], $rows);
    }

    private const MAX_NEAR_POINTS = 400;

    /**
     * Nachbarorte für die Karte eines Orts ohne Unterorte mit Koordinaten: die übrigen Orte mit Koordinaten im nächsten
     * Oberort, der welche hat (dieselbe Gemeinde, derselbe Landkreis …). { bounds: [[S, W], [N, O]], points: [[id, name, lat, lon]] };
     * gibt es keine, nur bounds über alle Orte (Ausschnitt für das Setzen der Koordinaten) bzw. null.
     */
    private function mapNear(PlaceIndex $index, int $id, array $subtree): ?array
    {
        $own = array_flip($subtree);
        foreach (array_reverse(array_slice($index->path($id), 0, -1)) as $ancestor) {
            $ids = array_values(array_filter($index->subtree($ancestor['id']), fn($p) => !isset($own[$p])));
            if (!$ids) continue;
            $rows = $this->db->query('SELECT id, name, latitude, longitude FROM places WHERE latitude IS NOT NULL AND longitude IS NOT NULL
                                      AND id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY id LIMIT ' . self::MAX_NEAR_POINTS)->fetchAll();
            if (!$rows) continue;
            $lats = array_map(fn($r) => (float) $r['latitude'], $rows);
            $lons = array_map(fn($r) => (float) $r['longitude'], $rows);
            return ['bounds' => [[min($lats), min($lons)], [max($lats), max($lons)]],
                    'points' => array_map(fn($r) => [(int) $r['id'], $r['name'], (float) $r['latitude'], (float) $r['longitude']], $rows)];
        }
        $r = $this->db->query('SELECT MIN(latitude), MIN(longitude), MAX(latitude), MAX(longitude), COUNT(*) FROM places
                               WHERE latitude IS NOT NULL AND longitude IS NOT NULL')->fetch(PDO::FETCH_NUM);
        return $r && $r[4] ? ['bounds' => [[(float) $r[0], (float) $r[1]], [(float) $r[2], (float) $r[3]]], 'points' => []] : null;
    }

    private function countEvents(array $placeIds, ?int $treeId = null): int
    {
        if (!$placeIds) return 0;
        $in = implode(',', array_map('intval', $placeIds));
        if ($treeId === null) {
            return (int) $this->db->query("
                SELECT (SELECT COUNT(*) FROM person_events WHERE place_id IN ($in))
                     + (SELECT COUNT(*) FROM family_events WHERE place_id IN ($in))
            ")->fetchColumn();
        }
        $stmt = $this->db->prepare("
            SELECT (SELECT COUNT(*) FROM person_events e JOIN persons o ON o.id = e.person_id WHERE e.place_id IN ($in) AND o.tree_id = ?)
                 + (SELECT COUNT(*) FROM family_events e JOIN families o ON o.id = e.family_id WHERE e.place_id IN ($in) AND o.tree_id = ?)
        ");
        $stmt->execute([$treeId, $treeId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Ereignisse dieses Stammbaums an diesen Orten (Ort und Unterorte) nach Datum (undatierte zuletzt), optional nur einer Art;
     * je Aufruf höchstens MAX_EVENTS ab $offset. { events, total (mit Filter), types: { Art: Anzahl } (ohne Filter) }
     * @param list<int> $placeIds
     */
    private function events(array $placeIds, string $type = '', int $offset = 0): array
    {
        if (!$placeIds) return ['events' => [], 'total' => 0, 'types' => (object) []];
        $in = implode(',', array_map('intval', $placeIds));
        $person = "FROM person_events e JOIN persons o ON o.id = e.person_id WHERE e.place_id IN ($in) AND o.tree_id = ?"
                . Privacy::personSql('o') . Privacy::eventSql();
        $family = "FROM family_events e JOIN families o ON o.id = e.family_id WHERE e.place_id IN ($in) AND o.tree_id = ?"
                . Privacy::familySql('o.id') . Privacy::eventSql();

        // Anzahl je Art (ohne Filter), daraus die Gesamtzahl mit Filter
        $stmt = $this->db->prepare("SELECT event_type, SUM(n) FROM (
                SELECT e.event_type, COUNT(*) AS n $person GROUP BY e.event_type
                UNION ALL
                SELECT e.event_type, COUNT(*) $family GROUP BY e.event_type
            ) x GROUP BY event_type");
        $stmt->execute([$this->treeId, $this->treeId]);
        $types = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        $total = $type !== '' ? ($types[$type] ?? 0) : array_sum($types);

        // nur die gezeigte Seite: nach Datum (date_sort), undatierte zuletzt
        $only = $type !== '' ? ' AND e.event_type = ?' : '';
        $args = $type !== '' ? [$this->treeId, $type, $this->treeId, $type] : [$this->treeId, $this->treeId];
        $rows = [];
        if ($total > $offset) {
            $stmt = $this->db->prepare("
                SELECT 'person' AS kind, e.id, e.person_id AS owner_id, e.event_type, e.event_date, e.place_id, e.date_sort $person$only
                UNION ALL
                SELECT 'family', e.id, e.family_id, e.event_type, e.event_date, e.place_id, e.date_sort $family$only
                ORDER BY date_sort IS NULL, date_sort, owner_id, id
                LIMIT " . self::MAX_EVENTS . ' OFFSET ' . max(0, $offset));
            $stmt->execute($args);
            $rows = $stmt->fetchAll();
        }

        $placeNames = [];
        if ($rows) {
            $ids = implode(',', array_unique(array_map(fn($r) => (int) $r['place_id'], $rows)));
            $placeNames = array_column($this->db->query("SELECT id, full_name FROM places WHERE id IN ($ids)")->fetchAll(), 'full_name', 'id');
        }
        // Namen: Person bzw. Partner der Familie
        $famIds = array_values(array_unique(array_map(fn($r) => (int) $r['owner_id'], array_filter($rows, fn($r) => $r['kind'] === 'family'))));
        $partners = [];
        if ($famIds) {
            $q = $this->db->prepare('SELECT family_id, person_id FROM family_members WHERE role IN (\'HUSB\', \'WIFE\') AND family_id IN ('
                                  . implode(',', array_fill(0, count($famIds), '?')) . ') ORDER BY role');
            $q->execute($famIds);
            foreach ($q->fetchAll() as $m) $partners[(int) $m['family_id']][] = (int) $m['person_id'];
        }
        $personIds = array_map(fn($r) => (int) $r['owner_id'], array_filter($rows, fn($r) => $r['kind'] === 'person'));
        $slim = array_column((new PersonQuery($this->db, $this->treeId))->slim(array_merge($personIds, ...array_values($partners))), null, 'id');
        $pick = fn(int $pid) => isset($slim[$pid]) ? array_intersect_key($slim[$pid],
            array_flip(['id', 'sex', 'given_name', 'surname', 'surname_prefix', 'alt_surname'])) : null;

        $events = array_map(function ($r) use ($pick, $partners, $placeNames) {
            $owner = (int) $r['owner_id'];
            return [
                'kind'        => $r['kind'],
                'id'          => (int) $r['id'],
                'owner_id'    => $owner,
                'event_type'  => $r['event_type'],
                'event_date'  => $r['event_date'],
                'place_id'    => (int) $r['place_id'],
                'event_place' => $placeNames[(int) $r['place_id']] ?? null,
                'persons'     => array_values(array_filter($r['kind'] === 'person'
                    ? [$pick($owner)]
                    : array_map($pick, $partners[$owner] ?? []))),
            ];
        }, $rows);
        return ['events' => $events, 'total' => $total, 'types' => (object) $types];
    }

    /** Quellen dieses Stammbaums, die diesen Ort als Pfarrei nennen (z. B. Kirchenbücher) */
    private function parishSources(int $placeId): array
    {
        $stmt = $this->db->prepare('SELECT id, title, abbreviation FROM sources WHERE parish_id = ? AND tree_id = ? ORDER BY title, id');
        $stmt->execute([$placeId, $this->treeId]);
        return array_map(fn($r) => [...$r, 'id' => (int) $r['id']], $stmt->fetchAll());
    }

    /** Weitere Angaben abgleichen (place_facts); leere entfallen. Abkürzungen nur zu Namen dieses Orts. */
    private function saveFacts(int $id, array $facts): void
    {
        $stmt = $this->db->prepare('SELECT id FROM place_names WHERE place_id = ?');
        $stmt->execute([$id]);
        $names = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
        $str   = fn(array $r, string $k, int $max) => ($v = trim((string) ($r[$k] ?? ''))) !== '' ? mb_substr($v, 0, $max) : null;
        $sync  = new RowSync($this->db, 'place_facts', 'place_id', $id);
        $order = 0;
        foreach ($facts as $f) {
            $f    = (array) $f;
            $fact = in_array($f['fact'] ?? null, self::FACTS, true) ? $f['fact'] : null;
            $row  = ['fact' => $fact, 'value' => $str($f, 'value', 250), 'kind' => $str($f, 'kind', 120),
                     'date_period' => $str($f, 'date_period', 100), 'notes' => $str($f, 'notes', 65000)];
            if ($fact === null || ($row['value'] === null && $row['kind'] === null && $row['notes'] === null)) continue;
            $nameId = (int) ($f['place_name_id'] ?? 0);
            $row['place_name_id'] = $fact === 'ABBR' && isset($names[$nameId]) ? $nameId : null;
            $row['sort_order']    = min($order++, 255);
            $factId = $sync->save($f['id'] ?? null, $row);
            if (array_key_exists('citations', $f)) {
                $this->saveCitations('place_citations', ['place_id' => $id, 'part' => 'FACT', 'fact_id' => $factId, 'jurisdiction_id' => null],
                                     (array) $f['citations']);
            }
        }
        $sync->deleteRest();
    }

    /** Zugehörigkeiten abgleichen (place_jurisdictions); ohne gültigen übergeordneten Ort entfallen sie */
    private function saveJurisdictions(int $id, array $rows): void
    {
        $wanted = array_map(fn($r) => (int) (((array) $r)['parent_id'] ?? 0), $rows);
        $known  = [];
        if (array_filter($wanted)) {
            $ids  = array_values(array_unique(array_filter($wanted)));
            $stmt = $this->db->prepare('SELECT id FROM places WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute($ids);
            $known = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
        }
        $sync  = new RowSync($this->db, 'place_jurisdictions', 'place_id', $id);
        $order = 0;
        foreach ($rows as $r) {
            $r      = (array) $r;
            $parent = (int) ($r['parent_id'] ?? 0);
            if (!isset($known[$parent]) || $parent === $id) continue;
            $period = trim((string) ($r['date_period'] ?? ''));
            $jid = $sync->save($r['id'] ?? null, [
                'parent_id' => $parent, 'kind' => in_array($r['kind'] ?? null, self::KINDS, true) ? $r['kind'] : 'POLI',
                'date_period' => $period !== '' ? mb_substr($period, 0, 100) : null, 'sort_order' => min($order++, 255),
            ]);
            if (array_key_exists('citations', $r)) {
                $this->saveCitations('place_citations', ['place_id' => $id, 'part' => 'JURIS', 'fact_id' => null, 'jurisdiction_id' => $jid],
                                     (array) $r['citations']);
            }
        }
        $sync->deleteRest();
    }

    /** Arten weiterer Angaben (place_facts.fact) und von Zugehörigkeiten (place_jurisdictions.kind) */
    public const FACTS = ['TYPE', 'POST', 'DMGD', 'AIDN', 'ABBR', 'EVEN'];
    public const KINDS = ['POLI', 'RELI', 'GEOG', 'CULT'];

    /**
     * Quellenangaben dieses Stammbaums aus $table (place_name_citations, place_citations): Wert von $keyCol → Liste
     * (mit Titel der Quelle). $extra: weitere Bedingung, fest im Code.
     */
    private function citations(string $table, string $keyCol, array $ids, string $extra = ''): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return [];
        $in   = implode(',', array_fill(0, count($ids), '?'));
        $part = $table === 'place_citations' ? 'c.part' : "'' AS part";
        $stmt = $this->db->prepare("
            SELECT c.id, c.$keyCol AS owner, $part, c.source_id, c.page, c.transcription, c.url, c.quality,
                   c.entry_date, c.cited_event, c.cited_role, c.notes,
                   s.title AS source_title, s.abbreviation AS source_abbreviation
            FROM $table c LEFT JOIN sources s ON s.id = c.source_id
            WHERE c.tree_id = ? AND c.$keyCol IN ($in) $extra
            ORDER BY c.$keyCol, c.sort_order, c.id
        ");
        $stmt->execute([$this->treeId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll() as $c) {
            $out[(int) $c['owner']][] = [
                'id' => (int) $c['id'], 'source_id' => $c['source_id'] !== null ? (int) $c['source_id'] : null,
                'page' => $c['page'], 'transcription' => $c['transcription'], 'url' => $c['url'], ...GedcomTags::citationDetailsOf($c),
                'quality' => $c['quality'] !== null ? (int) $c['quality'] : null,
                'source_title' => $c['source_title'], 'source_abbreviation' => $c['source_abbreviation'], 'media' => [],
            ] + ($c['part'] !== '' ? ['part' => $c['part']] : []);
        }
        return $out;
    }

    /**
     * Quellenangaben abgleichen – nur die dieses Stammbaums; die anderer Stammbäume bleiben unberührt.
     * $scope: Spalten, die die Angaben festlegen (z. B. place_name_id). $parts: die Angaben tragen ihren Teil (part)
     * selbst, einer von diesen. Nur Quellen aus diesem Baum; leere Angaben werden übergangen.
     */
    private function saveCitations(string $table, array $scope, array $citations, array $parts = []): void
    {
        $where  = implode(' AND ', array_map(fn($c) => "$c <=> ?", array_keys($scope)));
        $params = array_values($scope);
        if ($parts) {
            $where .= ' AND part IN (' . implode(',', array_fill(0, count($parts), '?')) . ')';
            $params = [...$params, ...$parts];
        }
        $stmt = $this->db->prepare("SELECT id FROM $table WHERE $where AND tree_id = ?");
        $stmt->execute([...$params, $this->treeId]);
        $existing = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
        $valid = $this->idsInTree('sources', array_map(fn($c) => ((array) $c)['source_id'] ?? 0, $citations));
        $kept  = [];
        $order = 0;
        foreach ($citations as $c) {
            $c        = (array) $c;
            $str      = fn(string $k, int $max) => ($v = trim((string) ($c[$k] ?? ''))) !== '' ? mb_substr($v, 0, $max) : null;
            $sourceId = isset($valid[(int) ($c['source_id'] ?? 0)]) ? (int) $c['source_id'] : null;
            $row = ['source_id' => $sourceId, 'page' => $str('page', 250), 'transcription' => $str('transcription', 65000),
                    'url' => $str('url', 500), ...GedcomTags::citationDetails($c),
                    'quality' => PersonController::quality($c['quality'] ?? null), 'sort_order' => min($order++, 255)];
            if (!$row['source_id'] && !$row['page'] && !$row['transcription'] && !$row['url'] && !$row['notes']
                && !$row['entry_date'] && !$row['cited_event'] && !$row['cited_role']) continue;
            if ($parts) $row['part'] = in_array($c['part'] ?? null, $parts, true) ? $c['part'] : $parts[0];
            $cid = (int) ($c['id'] ?? 0);
            $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($row)));
            if ($cid && isset($existing[$cid]) && !isset($kept[$cid])) {
                $this->db->prepare("UPDATE $table SET $set WHERE id = ?")->execute([...array_values($row), $cid]);
            } else {
                $this->db->prepare("INSERT INTO $table SET $set, " . implode(', ', array_map(fn($k) => "$k = ?", array_keys($scope))) . ', tree_id = ?')
                         ->execute([...array_values($row), ...array_values($scope), $this->treeId]);
                $cid = (int) $this->db->lastInsertId();
            }
            $kept[$cid] = true;
        }
        $gone = array_diff_key($existing, $kept);
        if ($gone) {
            $this->db->prepare("DELETE FROM $table WHERE id IN (" . implode(',', array_fill(0, count($gone), '?')) . ')')
                     ->execute(array_map('intval', array_keys($gone)));
        }
    }

    private function findOrFail(int $id): array
    {
        $place = $this->rowOrFail('SELECT id, parent_id, name, name_language, name_date, full_name, place_type, type_date, religion,
                                          latitude, longitude, gov_id, wikidata_id, notes
                                   FROM places WHERE id = ?', [$id], 'Ort nicht gefunden');
        return [...$place, 'id' => (int) $place['id'], 'parent_id' => $place['parent_id'] !== null ? (int) $place['parent_id'] : null];
    }
}
