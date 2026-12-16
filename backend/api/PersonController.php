<?php

declare(strict_types=1);

class PersonController extends TreeScopedController
{
    use MergeHelpers;

    private const VALID_SEX        = ['M', 'F', 'X', 'U'];
    private const VALID_ROLES      = GedcomTags::ASSO_ROLES;

    // GET /api/persons/search?q=&limit=&offset=&exclude=1,2&around=<Person>&filter=<gespeicherte Suche (nur Angemeldete)>
    public function search(): void
    {
        $limit   = max(1, min(200, (int) ($_GET['limit'] ?? 50)));
        $offset  = max(0, (int) ($_GET['offset'] ?? 0));
        $exclude = array_filter(explode(',', (string) ($_GET['exclude'] ?? '')), 'is_numeric');
        $around  = (int) ($_GET['around'] ?? 0) ?: null;   // Seite, auf der diese Person steht (Antwort: offset)
        $surname = isset($_GET['surname']) ? trim((string) $_GET['surname']) : null;   // '' = ohne Nachnamen
        $only    = null;
        if (($filterId = (int) ($_GET['filter'] ?? 0)) && !Auth::isGuest()) {
            $only = (new PersonFilter($this->db, $this->treeId, (int) (Auth::user()['id'] ?? 0)))->resolve($filterId)['persons'];
        }
        $this->json((new PersonQuery($this->db, $this->treeId))->search((string) ($_GET['q'] ?? ''), $limit, $offset, $exclude, $around, $surname, $only));
    }

    public function show(int $id): void
    {
        $this->json(Privacy::hides($id) ? Privacy::maskFull($this->findPersonOrFail($id)) : $this->full($id));
    }

    /** Person mit Namen, Ereignissen, Quellenangaben, Medien und Rückverweisen */
    private function full(int $id): array
    {
        $person             = $this->findPersonOrFail($id);
        unset($person['sort_surname'], $person['sort_given'], $person['sort_nosurname']);   // nur für die Sortierung der Liste
        $person['names']    = $this->namesWithDetails($this->fetchNames($id));
        $person['events']   = $this->fetchEvents($id);
        $person['citations'] = $this->fetchCitations($id);
        $person['associations']  = $this->fetchAssociations($id);
        $person['associated_in'] = $this->fetchAssociatedIn($id);
        $person['media']    = $this->media()->fetch('person', [$id])[$id] ?? [];
        return $person;
    }

    private function media(): MediaLinks
    {
        return new MediaLinks($this->db, $this->treeId);
    }

    public function store(): void
    {
        $data   = $this->body();
        $errors = $this->validate($data);
        if ($errors) { $this->json(['errors' => $errors], 422); return; }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('INSERT INTO persons (tree_id, sex, restriction, notes) VALUES (:tree_id, :sex, :restriction, :notes)');
            $stmt->execute([...$this->personParams($data), 'tree_id' => $this->treeId]);
            $id = (int) $this->db->lastInsertId();
            $this->saveNames($id, $data['names'] ?? []);
            $this->saveEvents($id, $data['events'] ?? []);
            if (array_key_exists('citations', $data)) $this->saveCitations($id, (array) $data['citations']);
            if (array_key_exists('media', $data))     $this->media()->save('person', $id, (array) $data['media']);
            if (array_key_exists('associations', $data)) $this->saveAssociations($id, (array) $data['associations']);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $this->json($this->full($id), 201);
    }

    public function update(int $id): void
    {
        $this->findPersonOrFail($id);
        $data   = $this->body();
        $errors = $this->validate($data);
        if ($errors) { $this->json(['errors' => $errors], 422); return; }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('UPDATE persons SET sex = :sex, restriction = :restriction, notes = :notes WHERE id = :id');
            $stmt->execute([...$this->personParams($data), 'id' => $id]);
            $this->saveNames($id, $data['names'] ?? []);
            $this->saveEvents($id, $data['events'] ?? []);
            if (array_key_exists('citations', $data)) $this->saveCitations($id, (array) $data['citations']);
            if (array_key_exists('media', $data))     $this->media()->save('person', $id, (array) $data['media']);
            if (array_key_exists('associations', $data)) $this->saveAssociations($id, (array) $data['associations']);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $this->json($this->full($id));
    }

    public function destroy(int $id): void
    {
        $this->findPersonOrFail($id);
        $this->db->prepare('DELETE FROM persons WHERE id = ?')->execute([$id]);
        http_response_code(204);
    }

    /** Ereignisse, die eine Person nur einmal hat: bei gleichem oder fehlendem Datum zusammenlegen */
    private const SINGLE_EVENTS = ['BIRT', 'CHR', 'BAPM', 'DEAT', 'BURI', 'CREM'];

    /**
     * POST /persons/{id}/merge  –  body: { target_id }
     * Doppelt erfasste Person: diese geht in der Zielperson auf und entfällt. Namen, Ereignisse, Quellenangaben, Medien,
     * Beziehungen, Familienrollen und Verweise (Pate, Zeuge …) wandern zur Zielperson; Doppeltes entfällt, leere Angaben
     * dort werden ergänzt, Notizen angehängt. Geburt, Taufe, Tod … mit gleichem oder fehlendem Datum werden ein Ereignis;
     * bei abweichendem Datum bleiben beide stehen (zum Prüfen).
     */
    public function merge(int $id): void
    {
        $src    = $this->findPersonOrFail($id);
        $target = (int) ($this->body()['target_id'] ?? 0);
        if ($target === $id) { $this->json(['error' => 'Eine Person kann nicht mit sich selbst zusammengeführt werden.'], 422); return; }
        $dst = $this->findPersonOrFail($target);

        // in derselben Familie in verschiedenen Rollen (z. B. Vater und Kind): nicht zusammenführbar
        $stmt = $this->db->prepare('
            SELECT COUNT(*) FROM family_members a JOIN family_members b ON b.family_id = a.family_id
            WHERE a.person_id = ? AND b.person_id = ? AND a.role <> b.role
        ');
        $stmt->execute([$id, $target]);
        if ((int) $stmt->fetchColumn()) {
            $this->json(['error' => 'Die beiden Personen gehören derselben Familie in verschiedenen Rollen an (z. B. Elternteil und Kind) und lassen sich nicht zusammenführen.'], 422);
            return;
        }

        $this->db->beginTransaction();
        try {
            $this->mergeNames($id, $target);
            $this->mergeEventRows(['events' => 'person_events', 'owner' => 'person_id', 'citations' => 'event_citations',
                                   'citationMedia' => 'event_citation_media', 'media' => 'event_media', 'associations' => 'event_associations'],
                                  $id, $target, self::SINGLE_EVENTS,
                                  ['event_date', 'place_id', 'event_value', 'event_descriptor', 'age', 'cause', 'agency', 'religion', 'event_time',
                                   ...array_keys(GedcomTags::ADDRESS_FIELDS), 'restriction', ...array_keys(GedcomTags::LDS_FIELDS), 'famc_id', 'adopted_by']);
            $this->moveCitations('person_citations', 'person_id', $id, $target, 'person_citation_media');
            $this->moveMediaLinks('person_media', 'person_id', $id, $target, true);

            // Beziehungen: eigene wandern mit, Verweise auf diese Person zeigen auf die Zielperson; Bezug auf sich selbst entfällt
            $this->db->prepare('UPDATE person_associations SET person_id = ? WHERE person_id = ?')->execute([$target, $id]);
            $this->db->prepare('UPDATE person_associations SET associate_id = ? WHERE associate_id = ?')->execute([$target, $id]);
            $this->db->prepare('DELETE FROM person_associations WHERE person_id = associate_id AND person_id = ?')->execute([$target]);
            // Pate, Zeuge, Geistlicher … an Ereignissen
            foreach (['event_associations', 'family_event_associations'] as $table) {
                $this->db->prepare("UPDATE $table SET person_id = ? WHERE person_id = ?")->execute([$target, $id]);
            }

            // Familien: gleiche Rolle in derselben Familie entfällt, sonst übernimmt die Zielperson die Rolle
            $this->db->prepare('
                DELETE a FROM family_members a JOIN family_members b ON b.family_id = a.family_id AND b.role = a.role
                WHERE a.person_id = ? AND b.person_id = ?
            ')->execute([$id, $target]);
            $this->db->prepare('UPDATE family_members SET person_id = ? WHERE person_id = ?')->execute([$target, $id]);

            $this->db->prepare('UPDATE trees SET start_person_id = ? WHERE start_person_id = ?')->execute([$target, $id]);
            foreach (Modules::references('persons') as [$table, $col]) {
                $this->db->prepare("UPDATE $table SET $col = ? WHERE $col = ?")->execute([$target, $id]);
            }

            // Angaben der Person: Geschlecht ergänzen, Datenschutz-Kennzeichen vereinigen, Notizen anhängen
            $sex   = in_array($dst['sex'], ['M', 'F', 'X'], true) ? $dst['sex'] : $src['sex'];
            $resn  = GedcomTags::restriction(implode(',', array_filter([$dst['restriction'], $src['restriction']])));
            $notes = self::joinText($dst['notes'], $src['notes']);
            $this->db->prepare('UPDATE persons SET sex = ?, restriction = ?, notes = ? WHERE id = ?')->execute([$sex, $resn, $notes, $target]);

            $this->db->prepare('DELETE FROM persons WHERE id = ?')->execute([$id]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->json($this->full($target));
    }

    /**
     * POST /persons/{id}/events/{eventId}/transfer  –  body: { target_id, copy }
     * Ein Ereignis samt Quellenangaben, Medien und Beteiligten zu einer anderen Person verschieben (z. B. falsch
     * zugeordnete Taufe) oder dorthin kopieren. Ist die Zielperson selbst als Beteiligte eingetragen, entfällt das.
     * Antwort: beide Personen { source, target }.
     */
    public function transferEvent(int $id, int $eventId): void
    {
        $this->findPersonOrFail($id);
        $body   = $this->body();
        $target = (int) ($body['target_id'] ?? 0);
        $copy   = !empty($body['copy']);
        $stmt = $this->db->prepare('SELECT * FROM person_events WHERE id = ? AND person_id = ?');
        $stmt->execute([$eventId, $id]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$event) { $this->json(['error' => 'Ereignis nicht gefunden.'], 404); return; }
        if ($target === $id) { $this->json(['error' => 'Das Ereignis gehört bereits zu dieser Person.'], 422); return; }
        $this->findPersonOrFail($target);

        $stmt = $this->db->prepare('SELECT COALESCE(MAX(sort_order) + 1, 0) FROM person_events WHERE person_id = ?');
        $stmt->execute([$target]);
        $order = min((int) $stmt->fetchColumn(), 255);

        $this->db->beginTransaction();
        try {
            if ($copy) {
                $newId = $this->copyRow('person_events', $event, ['person_id' => $target, 'sort_order' => $order]);
                foreach ($this->rows('event_citations', 'event_id', $eventId) as $c) {
                    $cid = $this->copyRow('event_citations', $c, ['event_id' => $newId]);
                    foreach ($this->rows('event_citation_media', 'citation_id', (int) $c['id']) as $m) {
                        $this->copyRow('event_citation_media', $m, ['citation_id' => $cid]);
                    }
                }
                foreach (['event_media', 'event_associations'] as $table) {
                    foreach ($this->rows($table, 'event_id', $eventId) as $r) $this->copyRow($table, $r, ['event_id' => $newId]);
                }
                $eventId = $newId;
            } else {
                $this->db->prepare('UPDATE person_events SET person_id = ?, sort_order = ? WHERE id = ?')->execute([$target, $order, $eventId]);
            }
            // niemand ist an seinem eigenen Ereignis beteiligt
            $this->db->prepare('DELETE FROM event_associations WHERE event_id = ? AND person_id = ?')->execute([$eventId, $target]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->json(['source' => $this->full($id), 'target' => $this->full($target), 'event_type' => $event['event_type']]);
    }

    /** Zeilen einer Tabelle zu einem Fremdschlüssel (in ihrer Reihenfolge) */
    private function rows(string $table, string $col, int $id): array
    {
        $stmt = $this->db->prepare("SELECT * FROM $table WHERE $col = ? ORDER BY id");
        $stmt->execute([$id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Zeile als neue Zeile einfügen (ohne ID, mit geänderten Feldern); liefert die neue ID */
    private function copyRow(string $table, array $row, array $set): int
    {
        unset($row['id']);
        $row  = array_merge($row, $set);
        $cols = array_keys($row);
        $stmt = $this->db->prepare("INSERT INTO $table (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
        $stmt->execute(array_values($row));
        return (int) $this->db->lastInsertId();
    }

    /** Namen anhängen; schon vorhandene (gleiche Schreibweise) entfallen */
    private function mergeNames(int $from, int $to): void
    {
        $key  = fn(array $n) => mb_strtolower(implode('|', array_map(fn($f) => trim((string) ($n[$f] ?? '')),
                    ['name_prefix', 'given_name', 'nickname', 'surname_prefix', 'surname', 'name_suffix'])));
        $have = [];
        foreach ($this->fetchNames($to) as $n) $have[$key($n)] ??= $n;
        $order = count($have);
        $upd = $this->db->prepare('UPDATE person_names SET person_id = ?, sort_order = ? WHERE id = ?');
        $del = $this->db->prepare('DELETE FROM person_names WHERE id = ?');
        foreach ($this->fetchNames($from) as $n) {
            $same = $have[$key($n)] ?? null;
            if ($same) {
                // gleicher Name: Quellenangaben und Umschriften wandern mit, die Notiz wird angehängt
                $this->moveCitations('person_name_citations', 'name_id', (int) $n['id'], (int) $same['id'], 'person_name_citation_media');
                $this->db->prepare('UPDATE person_name_variants SET name_id = ? WHERE name_id = ?')->execute([$same['id'], $n['id']]);
                if (trim((string) $n['notes']) !== '' && !str_contains((string) $same['notes'], trim((string) $n['notes']))) {
                    $same['notes'] = trim(((string) $same['notes']) . "\n\n" . trim((string) $n['notes']));
                    $this->db->prepare('UPDATE person_names SET notes = ? WHERE id = ?')->execute([$same['notes'], $same['id']]);
                    $have[$key($n)] = $same;
                }
                if (($same['call_name'] ?? '') === '' && ($n['call_name'] ?? '') !== '') {
                    $this->db->prepare('UPDATE person_names SET call_name = ? WHERE id = ?')->execute([$n['call_name'], $same['id']]);
                    $same['call_name'] = $n['call_name'];
                    $have[$key($n)] = $same;
                }
                $del->execute([$n['id']]);
                continue;
            }
            $have[$key($n)] = $n;
            $upd->execute([$to, min($order++, 255), $n['id']]);
        }
        PersonQuery::refreshSortNames($this->db, [$to]);   // hatte die Zielperson keinen Namen, ist es jetzt einer der übernommenen
    }

    // -------------------------------------------------------------------------

    private function findPersonOrFail(int $id): array
    {
        return $this->rowOrFail('SELECT * FROM persons WHERE id = ? AND tree_id = ?', [$id, $this->treeId], 'Person nicht gefunden');
    }

    private function fetchNames(int $id): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM person_names WHERE person_id = ? ORDER BY sort_order ASC, id ASC'
        );
        $stmt->execute([$id]);
        return $stmt->fetchAll();
    }

    /** Bestandteile eines Namens (auch einer Umschrift) aus der Eingabe, mit Höchstlängen wie in der Tabelle */
    private const NAME_PARTS = ['name_prefix' => 30, 'given_name' => 100, 'nickname' => 100,
                                'surname_prefix' => 30, 'surname' => 100, 'name_suffix' => 30];

    /** Umschriften eines Namens (ROMN, FONE, TRAN) */
    public const VARIANT_KINDS = ['ROMN', 'FONE', 'TRAN'];

    private static function nameParts(array $n): array
    {
        $out = [];
        foreach (self::NAME_PARTS as $k => $max) $out[$k] = self::cut(is_scalar($n[$k] ?? null) && ($v = trim((string) $n[$k])) !== '' ? $v : null, $max);
        return $out;
    }

    /** Namen um Quellenangaben (mit Medien) und Umschriften ergänzen */
    private function namesWithDetails(array $names): array
    {
        $ids  = array_map(fn($n) => (int) $n['id'], $names);
        $cits = $this->readCitations('person_name_citations', 'name_id', $ids);
        $vars = [];
        if ($ids) {
            $stmt = $this->db->query('SELECT * FROM person_name_variants WHERE name_id IN (' . implode(',', $ids) . ') ORDER BY sort_order, id');
            foreach ($stmt->fetchAll() as $v) $vars[(int) $v['name_id']][] = [...$v, 'id' => (int) $v['id']];
        }
        return array_map(fn($n) => [...$n, 'citations' => $cits[(int) $n['id']] ?? [], 'variants' => $vars[(int) $n['id']] ?? []], $names);
    }

    /**
     * Namen abgleichen (Reihenfolge = Rangfolge, der erste ist der Hauptname). Quellenangaben und Umschriften
     * eines Namens werden nur abgeglichen, wenn die Eingabe sie mitbringt (ältere Aufrufer lassen sie unberührt).
     */
    private function saveNames(int $personId, array $names): void
    {
        $sync  = new RowSync($this->db, 'person_names', 'person_id', $personId);
        $valid = $this->idsInTree('sources', array_merge([], ...array_map(
            fn($n) => is_array($n) ? array_column((array) ($n['citations'] ?? []), 'source_id') : [], $names)));
        foreach (array_values($names) as $i => $name) {
            if (!is_array($name)) continue;
            $type   = in_array($name['name_type'] ?? '', GedcomTags::NAME_TYPES, true) ? $name['name_type'] : 'BIRTH';
            $phrase = self::cut(is_scalar($name['name_type_phrase'] ?? null) && ($v = trim((string) $name['name_type_phrase'])) !== '' ? $v : null, 120);
            $nameId = $sync->save($name['id'] ?? null, [
                'name_type'        => $type === 'OTHER' && $phrase === null ? 'BIRTH' : $type,
                'name_type_phrase' => $phrase,
                ...self::nameParts($name),
                'call_name'  => self::cut(is_scalar($name['call_name'] ?? null) && ($v = trim((string) $name['call_name'])) !== '' ? $v : null, 100),
                'notes'      => is_scalar($name['notes'] ?? null) && ($v = trim((string) $name['notes'])) !== '' ? $v : null,
                'sort_order' => min($i, 255),
            ]);
            if (array_key_exists('citations', $name)) {
                $this->writeCitations('person_name_citations', 'name_id', $nameId, (array) $name['citations'], $valid);
            }
            if (array_key_exists('variants', $name)) {
                $vsync = new RowSync($this->db, 'person_name_variants', 'name_id', $nameId);
                foreach (array_values((array) $name['variants']) as $j => $v) {
                    if (!is_array($v)) continue;
                    $parts = self::nameParts($v);
                    if (!array_filter($parts)) continue;
                    $vsync->save($v['id'] ?? null, [
                        'kind'       => in_array($v['kind'] ?? '', self::VARIANT_KINDS, true) ? $v['kind'] : 'ROMN',
                        'method'     => self::cut(is_scalar($v['method'] ?? null) && ($m = trim((string) $v['method'])) !== '' ? $m : null, 120),
                        ...$parts,
                        'sort_order' => min($j, 255),
                    ]);
                }
                $vsync->deleteRest();
            }
        }
        $sync->deleteRest();
        PersonQuery::refreshSortNames($this->db, [$personId]);
    }

    /** Name „Nachname, Vorname“ einer Person (SQL-Ausdruck, erster Name) */
    private static function nameSql(string $personIdExpr): string
    {
        return "(SELECT CONCAT_WS(', ', NULLIF(TRIM(CONCAT_WS(' ', n.surname_prefix, n.surname)), ''), NULLIF(n.given_name, ''))
                 FROM person_names n WHERE n.person_id = $personIdExpr ORDER BY n.sort_order, n.id LIMIT 1)";
    }

    /** Verknüpfte Personen direkt an der Person (INDI.ASSO), z. B. Taufpate, Weggefährte */
    private function fetchAssociations(int $personId): array
    {
        $stmt = $this->db->prepare('
            SELECT a.id, a.associate_id, a.role, a.role_phrase, a.notes, p.sex, ' . self::nameSql('a.associate_id') . ' AS display_name
            FROM person_associations a JOIN persons p ON p.id = a.associate_id
            WHERE a.person_id = ?
            ORDER BY a.sort_order, a.id
        ');
        $stmt->execute([$personId]);
        return array_map(fn(array $r) => Privacy::maskRef([
            'id'           => (int) $r['id'],
            'person_id'    => (int) $r['associate_id'],
            'role'         => $r['role'],
            'role_phrase'  => $r['role_phrase'],
            'notes'        => $r['notes'],
            'sex'          => $r['sex'],
            'display_name' => $r['display_name'] ?: '–',
        ]), $stmt->fetchAll());
    }

    /** Verknüpfte Personen der Person ersetzen; nur Personen aus diesem Baum, nicht sie selbst */
    private function saveAssociations(int $personId, array $list): void
    {
        $sync  = new RowSync($this->db, 'person_associations', 'person_id', $personId);
        $valid = $this->idsInTree('persons', array_column($list, 'person_id'));
        $order = 0;
        foreach ($list as $a) {
            $pid = (int) ($a['person_id'] ?? 0);
            if (!isset($valid[$pid]) || $pid === $personId) continue;
            $role = in_array($a['role'] ?? '', self::VALID_ROLES, true) ? $a['role'] : null;
            $sync->save($a['id'] ?? null, [
                'associate_id' => $pid,
                'role'         => $role,
                'role_phrase'  => $role === 'OTHER' && ($v = trim((string) ($a['role_phrase'] ?? ''))) !== '' ? mb_substr($v, 0, 200) : null,
                'notes'        => ($v = trim((string) ($a['notes'] ?? ''))) !== '' ? $v : null,
                'sort_order'   => min($order++, 255),
            ]);
        }
        $sync->deleteRest();
    }

    /**
     * Rückrichtung der Verknüpfungen: wo diese Person bei anderen eingetragen ist –
     * an deren Ereignissen (Taufpate bei der Taufe von X), direkt an der Person (INDI.ASSO)
     * oder an Familienereignissen (Trauzeuge bei der Heirat von X & Y).
     * scope: event | person | family; bei family zeigt person_id nicht auf eine Person, sondern family_id.
     */
    private function fetchAssociatedIn(int $personId): array
    {
        $stmt = $this->db->prepare("
            SELECT 'event' AS scope, a.role, a.role_phrase, e.id AS event_id, e.event_type, e.event_descriptor, e.event_date,
                   e.place_id, pl.full_name AS event_place, e.person_id AS target_id, p.sex,
                   " . self::nameSql('e.person_id') . " AS display_name
            FROM event_associations a
            JOIN person_events e ON e.id = a.event_id
            JOIN persons p       ON p.id = e.person_id
            LEFT JOIN places pl  ON pl.id = e.place_id
            WHERE a.person_id = ? AND p.tree_id = ?" . Privacy::eventSql() . "
            UNION ALL
            SELECT 'person', a.role, a.role_phrase, NULL, NULL, NULL, NULL, NULL, NULL, a.person_id, p.sex, " . self::nameSql('a.person_id') . "
            FROM person_associations a JOIN persons p ON p.id = a.person_id
            WHERE a.associate_id = ? AND p.tree_id = ?
            UNION ALL
            SELECT 'family', a.role, a.role_phrase, e.id, e.event_type, e.event_descriptor, e.event_date,
                   e.place_id, pl.full_name, e.family_id, NULL,
                   (SELECT GROUP_CONCAT(CONCAT_WS(' ', n.given_name, n.surname_prefix, n.surname)
                                        ORDER BY FIELD(fm.role, 'HUSB', 'WIFE') SEPARATOR ' & ')
                    FROM family_members fm JOIN person_names n ON n.id = (
                        SELECT id FROM person_names WHERE person_id = fm.person_id ORDER BY sort_order, id LIMIT 1)
                    WHERE fm.family_id = e.family_id AND fm.role IN ('HUSB', 'WIFE'))
            FROM family_event_associations a
            JOIN family_events e ON e.id = a.event_id
            JOIN families f      ON f.id = e.family_id
            LEFT JOIN places pl  ON pl.id = e.place_id
            WHERE a.person_id = ? AND f.tree_id = ?" . Privacy::familySql('e.family_id') . Privacy::eventSql() . "
            ORDER BY event_date IS NULL, event_date
        ");
        $stmt->execute([$personId, $this->treeId, $personId, $this->treeId, $personId, $this->treeId]);
        return array_map(function (array $r): array {
            $row = [
                'scope'        => $r['scope'],
                'person_id'    => $r['scope'] === 'family' ? null : (int) $r['target_id'],
                'family_id'    => $r['scope'] === 'family' ? (int) $r['target_id'] : null,
                'display_name' => $r['display_name'] ?: '–',
                'sex'          => $r['sex'],
                'event_id'     => $r['event_id'] !== null ? (int) $r['event_id'] : null,
                'event_type'   => $r['event_type'],
                'event_descriptor' => $r['event_descriptor'],
                'event_date'   => $r['event_date'],
                'place_id'     => $r['place_id'] !== null ? (int) $r['place_id'] : null,
                'event_place'  => $r['event_place'],
                'role'         => $r['role'],
                'role_phrase'  => $r['role_phrase'],
            ];
            return $r['scope'] === 'family' ? $row
                : Privacy::maskRef($row, 'person_id', ['event_type', 'event_descriptor', 'event_date', 'place_id', 'event_place']);
        }, $stmt->fetchAll());
    }

    /** Verlässlichkeit einer Quellenangabe (GEDCOM QUAY 0–3), sonst null */
    public static function quality(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v >= 0 && (int) $v <= 3 ? (int) $v : null;
    }

    /** Quellenangaben je Besitzer (z. B. Name) mit Titel der Quelle und Medien; $table/$ownerCol fest im Code */
    private function readCitations(string $table, string $ownerCol, array $ownerIds): array
    {
        $ownerIds = array_values(array_filter(array_map('intval', $ownerIds)));
        if (!$ownerIds) return [];
        $stmt = $this->db->prepare("
            SELECT c.*, c.$ownerCol AS owner_id, s.title AS source_title, s.abbreviation AS source_abbreviation
            FROM $table c LEFT JOIN sources s ON s.id = c.source_id
            WHERE c.$ownerCol IN (" . implode(',', array_fill(0, count($ownerIds), '?')) . ")
            ORDER BY c.$ownerCol, c.sort_order, c.id
        ");
        $stmt->execute($ownerIds);
        $rows  = $stmt->fetchAll();
        $media = $this->media()->fetch(MediaLinks::CITATION_KINDS[$table], array_column($rows, 'id'));
        $out   = [];
        foreach ($rows as $c) {
            $out[(int) $c['owner_id']][] = [
                'id'        => (int) $c['id'],
                'source_id' => $c['source_id'] !== null ? (int) $c['source_id'] : null,
                'page'      => $c['page'], 'transcription' => $c['transcription'], 'url' => $c['url'],
                ...GedcomTags::citationDetailsOf($c),
                'quality'   => $c['quality'] !== null ? (int) $c['quality'] : null,
                'source_title' => $c['source_title'], 'source_abbreviation' => $c['source_abbreviation'],
                'media'     => $media[(int) $c['id']] ?? [],
            ];
        }
        return $out;
    }

    /** Quellenangaben eines Besitzers abgleichen (siehe RowSync); $valid: Quellen dieses Baums (idsInTree) */
    private function writeCitations(string $table, string $ownerCol, int $ownerId, array $citations, array $valid): void
    {
        $sync  = new RowSync($this->db, $table, $ownerCol, $ownerId);
        $links = $this->media();
        $order = 0;
        foreach ($citations as $c) {
            if (!is_array($c)) continue;
            $str      = fn(string $k, int $max) => is_scalar($c[$k] ?? null) && ($v = trim((string) $c[$k])) !== '' ? mb_substr($v, 0, $max) : null;
            $sourceId = isset($valid[(int) ($c['source_id'] ?? 0)]) ? (int) $c['source_id'] : null;
            $row      = ['source_id' => $sourceId, 'page' => $str('page', 250), 'transcription' => $str('transcription', 65000),
                         'url' => $str('url', 500), ...GedcomTags::citationDetails($c)];
            if (!array_filter($row) && empty($c['media'])) continue;
            $cid = $sync->save($c['id'] ?? null, [...$row, 'quality' => self::quality($c['quality'] ?? null), 'sort_order' => min($order++, 255)]);
            $links->saveForCitation($table, $cid, $c);
        }
        $sync->deleteRest();
    }

    /** Quellenangaben direkt an der Person (INDI.SOUR), mit Titel der Quelle */
    private function fetchCitations(int $personId): array
    {
        $stmt = $this->db->prepare('
            SELECT c.id, c.source_id, c.page, c.transcription, c.url, c.quality,
                   c.entry_date, c.cited_event, c.cited_role, c.notes,
                   s.title AS source_title, s.abbreviation AS source_abbreviation
            FROM person_citations c LEFT JOIN sources s ON s.id = c.source_id
            WHERE c.person_id = ?
            ORDER BY c.sort_order, c.id
        ');
        $stmt->execute([$personId]);
        return $this->media()->attachToCitations('person_citations', array_map(fn($c) => [
            ...$c,
            'id'        => (int) $c['id'],
            'source_id' => $c['source_id'] !== null ? (int) $c['source_id'] : null,
            'quality'   => $c['quality'] !== null ? (int) $c['quality'] : null,
        ], $stmt->fetchAll()));
    }

    /** Quellenangaben der Person ersetzen; nur Quellen aus diesem Baum, leere werden übergangen */
    private function saveCitations(int $personId, array $citations): void
    {
        $valid = $this->idsInTree('sources', array_column(array_filter($citations, 'is_array'), 'source_id'));
        $this->writeCitations('person_citations', 'person_id', $personId, $citations, $valid);
    }

    private function fetchEvents(int $personId): array
    {
        $stmt = $this->db->prepare('
            SELECT e.id AS eid, e.event_type, e.event_date, e.place_id, pl.full_name AS event_place, e.sort_order AS esort,
                   e.event_value, e.event_descriptor, e.age, e.cause, e.agency, e.religion, e.event_time, e.notes AS event_notes,
                   e.address, e.postal_code, e.city, e.state, e.country, e.phone, e.email, e.fax, e.website, e.restriction,
                   e.temple, e.ordinance_status, e.status_date, e.famc_id, e.adopted_by,
                   c.id AS cid, c.source_id, c.page, c.transcription, c.url, c.quality, c.sort_order AS csort,
                   c.entry_date AS c_entry_date, c.cited_event AS c_cited_event, c.cited_role AS c_cited_role, c.notes AS c_notes,
                   s.title AS source_title, s.abbreviation AS source_abbreviation
            FROM person_events e
            LEFT JOIN places pl ON pl.id = e.place_id
            LEFT JOIN event_citations c ON c.event_id = e.id
            LEFT JOIN sources s ON s.id = c.source_id
            WHERE e.person_id = ?' . Privacy::eventSql() . '
            ORDER BY e.sort_order ASC, e.id ASC, c.sort_order ASC, c.id ASC
        ');
        $stmt->execute([$personId]);

        $events = [];
        $index  = [];
        foreach ($stmt->fetchAll() as $row) {
            $eid = (int) $row['eid'];
            if (!isset($index[$eid])) {
                $index[$eid] = count($events);
                $events[] = [
                    'id'           => $eid,
                    'event_type'   => $row['event_type'],
                    'event_date'   => $row['event_date'],
                    'place_id'     => $row['place_id'] !== null ? (int) $row['place_id'] : null,
                    'event_place'  => $row['event_place'],
                    'event_value'      => $row['event_value'],
                    'event_descriptor' => $row['event_descriptor'],
                    'age'              => $row['age'],
                    'cause'            => $row['cause'],
                    'agency'           => $row['agency'],
                    'religion'         => $row['religion'],
                    'event_time'       => $row['event_time'],
                    'notes'            => $row['event_notes'],
                    ...array_intersect_key($row, GedcomTags::ADDRESS_FIELDS),
                    'restriction'      => $row['restriction'],
                    ...array_intersect_key($row, GedcomTags::LDS_FIELDS),
                    'famc_id'      => $row['famc_id'] !== null ? (int) $row['famc_id'] : null,
                    'adopted_by'   => $row['adopted_by'],
                    'sort_order'   => (int) $row['esort'],
                    'citations'    => [],
                    'associations' => [],
                    'media'        => [],
                ];
            }
            if ($row['cid'] !== null) {
                $events[$index[$eid]]['citations'][] = [
                    'id'                  => (int) $row['cid'],
                    'source_id'           => $row['source_id'],
                    'page'                => $row['page'],
                    'transcription'       => $row['transcription'],
                    'url'                 => $row['url'],
                    ...GedcomTags::citationDetailsOf($row, 'c_'),
                    'quality'             => $row['quality'] !== null ? (int) $row['quality'] : null,
                    'sort_order'          => (int) $row['csort'],
                    'source_title'        => $row['source_title'],
                    'source_abbreviation' => $row['source_abbreviation'],
                ];
            }
        }

        // Associations fetched separately to avoid cross-product with citations
        $aStmt = $this->db->prepare('
            SELECT a.id AS aid, a.event_id, a.person_id AS assoc_id, a.name,
                   a.role, a.role_phrase, a.notes, a.sort_order, ap.sex,
                   n.given_name, n.surname, n.surname_prefix
            FROM event_associations a
            JOIN person_events e ON e.id = a.event_id
            LEFT JOIN persons ap ON ap.id = a.person_id
            LEFT JOIN person_names n ON n.id = (
                SELECT id FROM person_names WHERE person_id = a.person_id
                ORDER BY sort_order ASC, id ASC LIMIT 1
            )
            WHERE e.person_id = ?' . Privacy::eventSql() . '
            ORDER BY a.event_id ASC, a.sort_order ASC, a.id ASC
        ');
        $aStmt->execute([$personId]);
        foreach ($aStmt->fetchAll() as $row) {
            $eid = (int) $row['event_id'];
            if (!isset($index[$eid])) continue;
            $base = ['id' => (int) $row['aid'], 'role' => $row['role'], 'role_phrase' => $row['role_phrase'], 'notes' => $row['notes']];
            if ($row['assoc_id'] === null) {
                // nur mit Namen bekannt (_WITN, _GODP)
                $events[$index[$eid]]['associations'][] = [...$base, 'person_id' => null, 'name' => $row['name'], 'sex' => null,
                                                            'display_name' => $row['name'] ?? '–'];
                continue;
            }
            $surname = trim(($row['surname_prefix'] ?? '') . ' ' . ($row['surname'] ?? ''));
            $parts   = array_filter([$surname ?: null, $row['given_name'] ?: null]);
            $events[$index[$eid]]['associations'][] = Privacy::maskRef([
                ...$base,
                'person_id'    => (int) $row['assoc_id'],
                'name'         => null,
                'sex'          => $row['sex'],
                'display_name' => $parts ? implode(', ', $parts) : '–',
            ]);
        }

        foreach ($this->media()->fetch('event', array_keys($index)) as $eid => $list) {
            $events[$index[$eid]]['media'] = $list;
        }
        // Familie des Ereignisses (FAMC) mit den Namen der Eltern zum Anzeigen – verborgene Personen anonymisiert
        $famcIds = array_values(array_unique(array_filter(array_column($events, 'famc_id'))));
        if ($famcIds) {
            $stmt = $this->db->prepare('SELECT fm.family_id, fm.person_id, ' . self::nameSql('fm.person_id') . ' AS name
                                        FROM family_members fm WHERE fm.role IN (\'HUSB\', \'WIFE\')
                                        AND fm.family_id IN (' . implode(',', array_fill(0, count($famcIds), '?')) . ')
                                        ORDER BY fm.family_id, fm.role');
            $stmt->execute($famcIds);
            $labels = [];
            foreach ($stmt->fetchAll() as $r) {
                $labels[(int) $r['family_id']][] = Privacy::hides((int) $r['person_id']) ? Privacy::LABEL : ($r['name'] ?: '–');
            }
            foreach ($events as &$e) {
                if ($e['famc_id']) $e['famc_label'] = implode(' & ', $labels[$e['famc_id']] ?? []) ?: null;
            }
            unset($e);
        }
        // Medien der Quellenangaben in einer Abfrage für alle Ereignisse
        $citMedia = $this->media()->fetch('event_citation', array_merge([], ...array_map(fn($e) => array_column($e['citations'], 'id'), $events)));
        foreach ($events as &$e) {
            foreach ($e['citations'] as &$c) $c['media'] = $citMedia[$c['id']] ?? [];
            unset($c);
        }
        unset($e);
        return GedcomDate::sortEvents($events);
    }

    /**
     * Ereignisse abgleichen (siehe RowSync): bekannte IDs bleiben, damit Verweise darauf stabil sind.
     * Quellenangaben und Beteiligte je Ereignis ebenso; Medien-Verknüpfungen werden ersetzt
     * (sie haben außer Medium und Reihenfolge nichts Eigenes). Gelöschte Ereignisse nehmen ihre
     * Quellenangaben, Beteiligten und Medien-Verknüpfungen per Fremdschlüssel mit.
     */
    private function saveEvents(int $personId, array $events): void
    {
        // Nur Quellen und Personen aus dem eigenen Baum dürfen verknüpft werden
        $validSources = $this->idsInTree('sources', array_merge([], ...array_map(
            fn($e) => array_column($e['citations'] ?? [], 'source_id'), $events)));
        $validPersons = $this->idsInTree('persons', array_merge([], ...array_map(
            fn($e) => array_column($e['associations'] ?? [], 'person_id'), $events)));

        $sync       = new RowSync($this->db, 'person_events', 'person_id', $personId);
        $places     = new PlaceIndex($this->db);
        $mediaLinks = $this->media();
        foreach (array_values($events) as $i => $event) {
            $str = fn(string $k): ?string => ($v = trim($event[$k] ?? '')) !== '' ? $v : null;
            $type = in_array($event['event_type'] ?? '', GedcomTags::personTypes(), true) ? $event['event_type'] : 'EVEN';
            // LDS: Tempel, Status, Statusdatum
            $lds  = GedcomTags::ldsInput($event, $type);
            // Familie des Ereignisses (Eltern bei Geburt/Taufe, Adoptiveltern, Siegelung) aus diesem Baum
            $fid  = (int) ($event['famc_id'] ?? 0);
            $by   = $event['adopted_by'] ?? null;
            if (in_array($type, GedcomTags::FAMC_EVENTS, true) && !array_key_exists('famc_id', $event) && !empty($event['id'])) {
                // älterer Aufrufer ohne das Feld: die Familie bleibt
                $old = $this->db->prepare('SELECT famc_id, adopted_by FROM person_events WHERE id = ? AND person_id = ?');
                $old->execute([(int) $event['id'], $personId]);
                [$fid, $by] = $old->fetch(PDO::FETCH_NUM) ?: [0, null];
                $fid = (int) $fid;
            }
            // immer gesetzt: RowSync braucht in jeder Zeile dieselben Spalten
            $lds['famc_id'] = in_array($type, GedcomTags::FAMC_EVENTS, true) && $fid > 0 && $this->inTree('families', $fid) ? $fid : null;
            $lds['adopted_by'] = $type === 'ADOP' && $lds['famc_id'] && in_array($by, GedcomTags::ADOPTERS, true) ? $by : null;
            $eventId = $sync->save($event['id'] ?? null, [
                'event_type'       => $type,
                'event_date'       => $str('event_date'),
                ...GedcomDate::columns($str('event_date')),
                'place_id'         => $places->fromInput($event['place_id'] ?? null, $str('event_place')),
                'event_value'      => $str('event_value'),
                'event_descriptor' => self::cut($str('event_descriptor'), 120),
                'age'              => self::cut($str('age'), 30),
                'cause'            => self::cut($str('cause'), 250),
                'agency'           => self::cut($str('agency'), 250),
                'religion'         => self::cut($str('religion'), 120),
                'event_time'       => $str('event_date') !== null ? self::cut($str('event_time'), 20) : null,
                'notes'            => $str('notes'),
                ...GedcomTags::addressInput($event),
                'restriction'      => GedcomTags::restriction(is_scalar($event['restriction'] ?? null) ? (string) $event['restriction'] : null),
                ...$lds,
                'sort_order'       => min($i, 255),
            ]);

            $mediaLinks->save('event', $eventId, (array) ($event['media'] ?? []));

            $citations = new RowSync($this->db, 'event_citations', 'event_id', $eventId);
            foreach (array_values($event['citations'] ?? []) as $j => $c) {
                if (!is_array($c)) continue;
                $cStr     = fn(string $k): ?string => ($v = trim($c[$k] ?? '')) !== '' ? $v : null;
                $sourceId = !empty($c['source_id']) && isset($validSources[(int) $c['source_id']]) ? (int) $c['source_id'] : null;
                $details  = GedcomTags::citationDetails($c);
                if (!$sourceId && !$cStr('page') && !$cStr('transcription') && !$cStr('url') && !array_filter($details) && empty($c['media'])) continue;
                $cid = $citations->save($c['id'] ?? null, [
                    'source_id'     => $sourceId,
                    'page'          => $cStr('page'),
                    'transcription' => $cStr('transcription'),
                    'url'           => $cStr('url'),
                    ...$details,
                    'quality'       => self::quality($c['quality'] ?? null),
                    'sort_order'    => min($j, 255),
                ]);
                $mediaLinks->saveForCitation('event_citations', $cid, $c);
            }
            $citations->deleteRest();

            $assos = new RowSync($this->db, 'event_associations', 'event_id', $eventId);
            foreach (array_values($event['associations'] ?? []) as $j => $a) {
                $pid  = !empty($a['person_id']) ? (int) $a['person_id'] : 0;
                $name = $pid > 0 ? null : self::cut(is_scalar($a['name'] ?? null) && ($v = trim((string) $a['name'])) !== '' ? $v : null, 250);
                if ($pid > 0 ? !isset($validPersons[$pid]) : $name === null) continue;
                $role = in_array($a['role'] ?? '', self::VALID_ROLES, true) ? $a['role'] : null;
                $assos->save($a['id'] ?? null, [
                    'person_id'   => $pid ?: null,
                    'name'        => $name,
                    'role'        => $role,
                    'role_phrase' => ($role === 'OTHER' && ($v = trim($a['role_phrase'] ?? '')) !== '') ? $v : null,
                    'notes'       => is_scalar($a['notes'] ?? null) && ($v = trim((string) $a['notes'])) !== '' ? $v : null,
                    'sort_order'  => min($j, 255),
                ]);
            }
            $assos->deleteRest();
        }
        $sync->deleteRest();
    }

    private function personParams(array $data): array
    {
        $str = fn(string $key): ?string =>
            ($v = trim($data[$key] ?? '')) !== '' ? $v : null;
        return [
            'sex'         => in_array($data['sex'] ?? '', self::VALID_SEX, true) ? $data['sex'] : 'U',
            'restriction' => GedcomTags::restriction($data['restriction'] ?? null),
            'notes'       => $str('notes'),
        ];
    }

    private static function cut(?string $s, int $max): ?string
    {
        return $s === null ? null : mb_substr($s, 0, $max);
    }

    private function validate(array $data): array
    {
        $errors = [];

        if (!in_array($data['sex'] ?? '', self::VALID_SEX, true)) {
            $errors['sex'] = 'Ungültiges Geschlecht (erwartet: M, F, X oder U)';
        }

        $names = $data['names'] ?? [];
        if (empty($names)) {
            $errors['names'] = 'Mindestens ein Name ist erforderlich';
        } else {
            $primary = $names[0];
            if (empty(trim($primary['given_name'] ?? '')) && empty(trim($primary['surname'] ?? ''))) {
                $errors['names_0'] = 'Hauptname: Vorname oder Nachname ist erforderlich';
            }
        }

        $birthYear = null;
        $deathYear = null;
        foreach (($data['events'] ?? []) as $i => $event) {
            $val = trim($event['event_date'] ?? '');
            if ($val !== '' && !GedcomDate::isValid($val)) {
                $errors["event_{$i}_date"] = 'Ereignis ' . ($i + 1) . ': Ungültiges GEDCOM-Datum';
            }
            $type = $event['event_type'] ?? '';
            if ($type === 'BIRT' && $val !== '') $birthYear = $birthYear ?? GedcomDate::extractYear($val);
            if ($type === 'DEAT' && $val !== '') $deathYear = $deathYear ?? GedcomDate::extractYear($val);
        }

        if ($birthYear && $deathYear && $birthYear > $deathYear) {
            $errors['event_years'] = 'Sterbejahr muss nach dem Geburtsjahr liegen';
        }

        return $errors;
    }

    /**
     * GET /api/persons/{id}/places  –  Orte der Person für die Karte: eigene Ereignisse, Ereignisse
     * der Familien, in denen sie Partner ist (Heirat …), und Ereignisse anderer, bei denen sie beteiligt war
     * (scope asso: Pate, Trauzeuge …). Je Ort die Ereignisse; Orte ohne Koordinaten getrennt.
     */
    public function places(int $id): void
    {
        $this->findPersonOrFail($id);
        if (Privacy::hides($id)) { $this->json(['places' => [], 'without_coords' => []]); return; }

        $stmt = $this->db->prepare("
            SELECT 'person' AS scope, e.event_type, e.event_date, e.event_descriptor, e.place_id, NULL AS family_id, e.sort_order, e.id
            FROM person_events e
            WHERE e.person_id = ? AND e.place_id IS NOT NULL" . Privacy::eventSql() . "
            UNION ALL
            SELECT 'family', e.event_type, e.event_date, e.event_descriptor, e.place_id, e.family_id, e.sort_order, e.id
            FROM family_events e
            JOIN family_members fm ON fm.family_id = e.family_id AND fm.person_id = ? AND fm.role <> 'CHIL'
            WHERE e.place_id IS NOT NULL" . Privacy::familySql('e.family_id') . Privacy::eventSql() . "
            ORDER BY sort_order, id
        ");
        $stmt->execute([$id, $id]);
        $events = array_map(fn($e) => $e + ['generation' => 0, 'person_id' => null], $stmt->fetchAll());

        // Beteiligungen: Pate bei der Taufe von X, Trauzeuge bei der Heirat von X & Y – die Person war dort
        foreach ($this->fetchAssociatedIn($id) as $a) {
            if ($a['scope'] === 'person' || !$a['place_id'] || !empty($a['private'])) continue;
            $events[] = ['scope' => 'asso', 'event_type' => $a['event_type'], 'event_date' => $a['event_date'],
                         'event_descriptor' => $a['event_descriptor'], 'place_id' => $a['place_id'], 'family_id' => null,
                         'generation' => 0, 'person_id' => null,
                         'asso' => ['of' => $a['scope'], 'name' => $a['display_name'], 'role' => $a['role'], 'role_phrase' => $a['role_phrase'],
                                    'person_id' => $a['person_id'], 'family_id' => $a['family_id']]];
        }

        // Auf Wunsch Vorfahren: Generation 1 = Eltern, 2 = Großeltern – je ihre eigenen Ereignisse
        // und die Ereignisse der Elternfamilie (Heirat der Eltern gehört zu Generation 1)
        $generations = max(0, min(2, (int) ($_GET['ancestors'] ?? 0)));
        $children    = [$id];
        $ancestorIds = [];
        for ($g = 1; $g <= $generations && $children; $g++) {
            $in = implode(',', array_fill(0, count($children), '?'));
            $q  = $this->db->prepare("
                SELECT DISTINCT c.family_id FROM family_members c
                WHERE c.role = 'CHIL' AND c.person_id IN ($in)" . Privacy::familySql('c.family_id'));
            $q->execute($children);
            $families = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            if (!$families) break;
            $fin = implode(',', array_fill(0, count($families), '?'));

            $q = $this->db->prepare("SELECT DISTINCT person_id FROM family_members WHERE family_id IN ($fin) AND role <> 'CHIL'");
            $q->execute($families);
            $children = array_values(array_filter(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)),
                                                  fn($p) => !Privacy::hides($p) && !isset($ancestorIds[$p])));
            foreach ($children as $p) $ancestorIds[$p] = $g;

            $q = $this->db->prepare("
                SELECT 'family' AS scope, e.event_type, e.event_date, e.event_descriptor, e.place_id, e.family_id, e.sort_order, e.id,
                       $g AS generation, NULL AS person_id
                FROM family_events e WHERE e.family_id IN ($fin) AND e.place_id IS NOT NULL" . Privacy::eventSql() . "
                ORDER BY e.sort_order, e.id");
            $q->execute($families);
            array_push($events, ...$q->fetchAll());

            if ($children) {
                $pin = implode(',', array_fill(0, count($children), '?'));
                $q = $this->db->prepare("
                    SELECT 'person' AS scope, e.event_type, e.event_date, e.event_descriptor, e.place_id, NULL AS family_id, e.sort_order, e.id,
                           $g AS generation, e.person_id
                    FROM person_events e WHERE e.person_id IN ($pin) AND e.place_id IS NOT NULL" . Privacy::eventSql() . "
                    ORDER BY e.person_id, e.sort_order, e.id");
                $q->execute($children);
                array_push($events, ...$q->fetchAll());
            }
        }

        // Namen der Vorfahren
        $ancestorNames = [];
        if ($ancestorIds) {
            $ids = array_keys($ancestorIds);
            $in  = implode(',', array_fill(0, count($ids), '?'));
            $q   = $this->db->prepare("SELECT p.id AS person_id, " . self::nameSql('p.id') . " AS display_name FROM persons p WHERE p.id IN ($in)");
            $q->execute($ids);
            foreach ($q->fetchAll() as $r) $ancestorNames[(int) $r['person_id']] = Privacy::maskRef($r)['display_name'];
        }

        // Partner je Familie (für „Heirat mit …“; bei Vorfahren-Familien beide Partner)
        $partners = [];
        $familyIds = array_values(array_unique(array_filter(array_map(fn($e) => (int) $e['family_id'], $events))));
        if ($familyIds) {
            $in = implode(',', array_fill(0, count($familyIds), '?'));
            $q  = $this->db->prepare("
                SELECT fm.family_id, fm.person_id, " . self::nameSql('fm.person_id') . " AS display_name
                FROM family_members fm
                WHERE fm.family_id IN ($in) AND fm.role <> 'CHIL' AND fm.person_id <> ?
            ");
            $q->execute([...$familyIds, $id]);
            foreach ($q->fetchAll() as $r) {
                $r = Privacy::maskRef($r);
                $partners[(int) $r['family_id']][] = $r['display_name'];
            }
        }

        $placeIds = array_values(array_unique(array_map(fn($e) => (int) $e['place_id'], $events)));
        $coords   = (new PlaceIndex($this->db))->coordinates($placeIds);
        $names    = [];
        if ($placeIds) {
            $in = implode(',', array_fill(0, count($placeIds), '?'));
            $q  = $this->db->prepare("SELECT id, name, full_name FROM places WHERE id IN ($in)");
            $q->execute($placeIds);
            foreach ($q->fetchAll() as $r) $names[(int) $r['id']] = $r;
        }

        $places = []; $without = [];
        foreach ($events as $e) {
            $pid = (int) $e['place_id'];
            $ev  = [
                'scope'      => $e['scope'],
                'event_type' => $e['event_type'],
                'event_date' => $e['event_date'],
                'event_descriptor' => $e['event_descriptor'],
                'family_id'  => $e['family_id'] !== null ? (int) $e['family_id'] : null,
                'partner'    => $e['family_id'] !== null ? implode((int) $e['generation'] ? ' & ' : ', ', $partners[(int) $e['family_id']] ?? []) : null,
                'generation' => (int) $e['generation'],
                'person'     => $e['person_id'] !== null ? ($ancestorNames[(int) $e['person_id']] ?? '') : null,
                'person_id'  => $e['person_id'] !== null ? (int) $e['person_id'] : null,
            ];
            if (isset($e['asso'])) $ev['asso'] = $e['asso'];
            if (isset($coords[$pid])) {
                [$lat, $lon, $approx] = $coords[$pid];
                $places[$pid] ??= ['id' => $pid, 'name' => $names[$pid]['name'] ?? '', 'full_name' => $names[$pid]['full_name'] ?? '',
                                   'lat' => $lat, 'lon' => $lon, 'approx' => $approx, 'events' => []];
                $places[$pid]['events'][] = $ev;
            } else {
                $without[$pid] ??= ['id' => $pid, 'full_name' => $names[$pid]['full_name'] ?? '', 'events' => []];
                $without[$pid]['events'][] = $ev;
            }
        }
        $this->json(['places' => array_values($places), 'without_coords' => array_values($without)]);
    }

    // -------------------------------------------------------------------------
}
