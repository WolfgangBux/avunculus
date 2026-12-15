<?php

declare(strict_types=1);

class SourceController extends TreeScopedController
{
    private const MAX_EVENTS = 300;

    /** Pfarrei: ein vorhandener Ort (Orte gelten für alle Stammbäume) */
    private function placeOrNull(int $id): ?int
    {
        if ($id <= 0) return null;
        $stmt = $this->db->prepare('SELECT 1 FROM places WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetchColumn() ? $id : null;
    }

    /** Archiv-ID nur übernehmen, wenn das Archiv zu diesem Baum gehört */
    private function repositoryInTree(int $id): ?int
    {
        return $this->inTree('repositories', $id) ? $id : null;
    }

    // GET /api/sources/search?q=&limit=&offset=  –  Quellenliste und Quellenauswahl; jedes Wort muss in Titel,
    // Kurztitel, Autor, Archiv oder Signatur vorkommen. Treffer am Anfang von Kurztitel/Titel zuerst.
    public function search(): void
    {
        $limit  = max(1, min(200, (int) ($_GET['limit'] ?? 50)));
        $offset = max(0, (int) ($_GET['offset'] ?? 0));
        $words  = array_slice(preg_split('/\s+/', trim((string) ($_GET['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY), 0, 6);

        $where  = '';
        $params = [];
        foreach ($words as $w) {
            $where   .= " AND CONCAT_WS(' ', s.title, s.abbreviation, s.author, r.name, s.call_number) LIKE ?";
            $params[] = '%' . addcslashes($w, '%_\\') . '%';
        }
        $from = 'FROM sources s LEFT JOIN repositories r ON r.id = s.repository_id WHERE s.tree_id = ?' . $where;

        $count = $this->db->prepare("SELECT COUNT(*) $from");
        $count->execute([$this->treeId, ...$params]);

        $first = $words ? addcslashes($words[0], '%_\\') . '%' : '%';
        $stmt  = $this->db->prepare("
            SELECT s.id, s.title, s.abbreviation, s.author, s.call_number, r.name AS repository_name
            $from
            ORDER BY (s.abbreviation LIKE ? OR s.title LIKE ?) DESC, s.title, s.id
            LIMIT $limit OFFSET $offset
        ");
        $stmt->execute([$this->treeId, ...$params, $first, $first]);
        $this->json([
            'total' => (int) $count->fetchColumn(),
            'items' => array_map(fn($r) => [...$r, 'id' => (int) $r['id']], $stmt->fetchAll()),
        ]);
    }

    public function show(int $id): void
    {
        $this->json($this->full($id));
    }

    /** Quelle mit den verknüpften Medien (z. B. Scans) */
    private function full(int $id): array
    {
        $source = $this->findOrFail($id);
        $source['media'] = (new MediaLinks($this->db, $this->treeId))->fetch('source', [$id])[$id] ?? [];
        [$source['events'], $source['event_total']] = $this->events($id);
        // weitere Archive mit Signatur (das erste steht in der Quelle selbst) und erfasste Angaben (DATA.EVEN)
        $stmt = $this->db->prepare('SELECT x.id, x.repository_id, r.name AS repository_name, x.call_number, x.media_type, x.notes
                                    FROM source_repositories x LEFT JOIN repositories r ON r.id = x.repository_id
                                    WHERE x.source_id = ? ORDER BY x.sort_order, x.id');
        $stmt->execute([$id]);
        $source['repositories'] = array_map(fn($r) => [...$r, 'id' => (int) $r['id'],
            'repository_id' => $r['repository_id'] !== null ? (int) $r['repository_id'] : null], $stmt->fetchAll());
        $stmt = $this->db->prepare('SELECT id, events, date_period, place FROM source_data_events WHERE source_id = ? ORDER BY sort_order, id');
        $stmt->execute([$id]);
        $source['data_events'] = array_map(fn($r) => [...$r, 'id' => (int) $r['id']], $stmt->fetchAll());
        $source['identifiers'] = (new Identifiers($this->db))->fetch('source', [$id])[$id] ?? [];
        return $source;
    }

    /** Weitere Archive und erfasste Angaben abgleichen – nur, wenn die Eingabe sie mitbringt */
    private function saveDetails(int $id, array $data): void
    {
        if (array_key_exists('identifiers', $data)) (new Identifiers($this->db))->save('source', $id, $data['identifiers']);
        if (array_key_exists('repositories', $data)) {
            $sync = new RowSync($this->db, 'source_repositories', 'source_id', $id);
            $i = 0;
            foreach ((array) $data['repositories'] as $r) {
                if (!is_array($r)) continue;
                $str = fn(string $k, int $max) => is_scalar($r[$k] ?? null) && ($v = trim((string) $r[$k])) !== '' ? mb_substr($v, 0, $max) : null;
                $row = [
                    'repository_id' => $this->repositoryInTree((int) ($r['repository_id'] ?? 0)),
                    'call_number'   => $str('call_number', 250),
                    'media_type'    => in_array($r['media_type'] ?? '', GedcomTags::MEDIA_TYPES, true) ? $r['media_type'] : null,
                    'notes'         => $str('notes', 65000),
                ];
                if (!array_filter($row)) continue;
                $sync->save($r['id'] ?? null, [...$row, 'sort_order' => min($i++, 255)]);
            }
            $sync->deleteRest();
        }
        if (array_key_exists('data_events', $data)) {
            $sync = new RowSync($this->db, 'source_data_events', 'source_id', $id);
            $i = 0;
            foreach ((array) $data['data_events'] as $e) {
                if (!is_array($e)) continue;
                $str = fn(string $k, int $max) => is_scalar($e[$k] ?? null) && ($v = trim((string) $e[$k])) !== '' ? mb_substr($v, 0, $max) : null;
                $date = $str('date_period', 100);
                $row  = ['events' => $str('events', 250), 'date_period' => $date !== null ? GedcomDate::normalize($date) : null,
                         'place' => $str('place', 500)];
                if (!array_filter($row)) continue;
                $sync->save($e['id'] ?? null, [...$row, 'sort_order' => min($i++, 255)]);
            }
            $sync->deleteRest();
        }
    }

    /**
     * Ereignisse dieses Stammbaums, die diese Quelle zitieren (höchstens MAX_EVENTS), chronologisch
     * @return array{0: list<array>, 1: int}
     */
    private function events(int $sourceId): array
    {
        $person = "FROM event_citations c JOIN person_events e ON e.id = c.event_id JOIN persons o ON o.id = e.person_id
                   WHERE c.source_id = ? AND o.tree_id = ?" . Privacy::personSql('o') . Privacy::eventSql();
        $family = "FROM family_event_citations c JOIN family_events e ON e.id = c.event_id JOIN families o ON o.id = e.family_id
                   WHERE c.source_id = ? AND o.tree_id = ?" . Privacy::familySql('o.id') . Privacy::eventSql();
        $args   = [$sourceId, $this->treeId, $sourceId, $this->treeId];

        $stmt = $this->db->prepare("SELECT (SELECT COUNT(*) $person) + (SELECT COUNT(*) $family)");
        $stmt->execute($args);
        $total = (int) $stmt->fetchColumn();
        if (!$total) return [[], 0];

        $stmt = $this->db->prepare("
            SELECT x.*, pl.full_name AS event_place FROM (
                SELECT 'person' AS kind, c.id AS citation_id, e.id, e.person_id AS owner_id, e.event_type, e.event_date, e.place_id, c.page $person
                UNION ALL
                SELECT 'family', c.id, e.id, e.family_id, e.event_type, e.event_date, e.place_id, c.page $family
            ) x LEFT JOIN places pl ON pl.id = x.place_id
            ORDER BY x.owner_id");
        $stmt->execute($args);
        // erst alle chronologisch ordnen (GEDCOM-Datum ist in SQL nicht sortierbar), dann kürzen
        // undatierte ans Ende
        $rows = $stmt->fetchAll();
        $keys = array_map(fn($r) => GedcomDate::sortKey($r['event_date']) ?? PHP_INT_MAX, $rows);
        array_multisort($keys, SORT_ASC, SORT_NUMERIC, array_keys($rows), SORT_ASC, $rows);
        $rows = array_slice($rows, 0, self::MAX_EVENTS);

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

        $events = array_map(function ($r) use ($pick, $partners) {
            $owner = (int) $r['owner_id'];
            return [
                'kind'        => $r['kind'],
                'id'          => (int) $r['citation_id'],
                'event_id'    => (int) $r['id'],
                'owner_id'    => $owner,
                'event_type'  => $r['event_type'],
                'event_date'  => $r['event_date'],
                'event_place' => $r['event_place'],
                'page'        => $r['page'],
                'persons'     => array_values(array_filter($r['kind'] === 'person'
                    ? [$pick($owner)]
                    : array_map($pick, $partners[$owner] ?? []))),
            ];
        }, $rows);
        return [$events, $total];
    }

    private function saveMedia(int $id, array $data): void
    {
        if (array_key_exists('media', $data)) (new MediaLinks($this->db, $this->treeId))->save('source', $id, (array) $data['media']);
    }

    public function store(): void
    {
        $data   = $this->body();
        $errors = $this->validate($data);
        if ($errors) { $this->json(['errors' => $errors], 422); return; }

        $stmt = $this->db->prepare('
            INSERT INTO sources (tree_id, title, abbreviation, author, publication, repository_id, parish_id, call_number, media_type,
                                 repository_notes, data_agency, data_notes, source_text, notes)
            VALUES (:tree_id, :title, :abbreviation, :author, :publication, :repository_id, :parish_id, :call_number, :media_type,
                    :repository_notes, :data_agency, :data_notes, :source_text, :notes)
        ');
        $stmt->execute([...$this->params($data), 'tree_id' => $this->treeId]);
        $id = (int) $this->db->lastInsertId();
        $this->saveMedia($id, $data);
        $this->saveDetails($id, $data);
        $this->json($this->full($id), 201);
    }

    public function update(int $id): void
    {
        $old    = $this->findOrFail($id);
        // neuere Angaben bleiben, wenn ein älterer Aufrufer sie nicht kennt (nicht mitschickt)
        $data   = $this->body() + array_intersect_key($old, array_flip(['repository_notes', 'data_agency', 'data_notes']));
        $errors = $this->validate($data);
        if ($errors) { $this->json(['errors' => $errors], 422); return; }

        $stmt = $this->db->prepare('
            UPDATE sources SET
                title        = :title,
                abbreviation = :abbreviation,
                author       = :author,
                publication  = :publication,
                repository_id = :repository_id,
                parish_id    = :parish_id,
                call_number  = :call_number,
                media_type   = :media_type,
                repository_notes = :repository_notes,
                data_agency  = :data_agency,
                data_notes   = :data_notes,
                source_text  = :source_text,
                notes        = :notes
            WHERE id = :id
        ');
        $stmt->execute([...$this->params($data), 'id' => $id]);
        $this->saveMedia($id, $data);
        $this->saveDetails($id, $data);
        $this->json($this->full($id));
    }

    public function destroy(int $id): void
    {
        $this->findOrFail($id);
        $this->db->prepare('DELETE FROM sources WHERE id = ?')->execute([$id]);
        http_response_code(204);
    }

    /** Tabellen mit Verweisen auf eine Quelle (außer source_media, das gesondert umgehängt wird) */
    private const REFERENCES = [
        ['event_citations', 'source_id'], ['family_event_citations', 'source_id'],
        ['person_citations', 'source_id'], ['family_citations', 'source_id'], ['place_name_citations', 'source_id'], ['place_citations', 'source_id'],
        ['person_name_citations', 'source_id'], ['media_citations', 'source_id'],
    ];

    // POST /api/sources/{id}/merge  –  body: { target_id }; liefert die Zielquelle.
    // Doppelt erfasste Quelle: Quellenangaben und Medien wandern zur Zielquelle, deren leere Angaben werden
    // ergänzt (Abschrift und Notizen angehängt), dann entfällt diese Quelle.
    public function merge(int $id): void
    {
        $src    = $this->findOrFail($id);
        $target = (int) ($this->body()['target_id'] ?? 0);
        if ($target === $id) { $this->json(['error' => 'Eine Quelle kann nicht mit sich selbst zusammengeführt werden.'], 422); return; }
        $dst = $this->findOrFail($target);

        $this->db->beginTransaction();
        try {
            foreach ([...self::REFERENCES, ...Modules::references('sources')] as [$table, $col]) {
                $this->db->prepare("UPDATE $table SET $col = ? WHERE $col = ?")->execute([$target, $id]);
            }
            $this->moveMedia($id, $target);
            (new Identifiers($this->db))->move('source', $id, $target);
            // weitere Archive und erfasste Angaben hinter die der Zielquelle
            foreach (['source_repositories', 'source_data_events'] as $t) {
                $this->db->prepare("UPDATE $t SET source_id = ?, sort_order = LEAST(255, sort_order + 100) WHERE source_id = ?")->execute([$target, $id]);
            }
            // Archiv mit Signatur als Einheit: hat die Zielquelle schon ein anderes, wird das der Quelle ein weiteres
            $repoOf  = fn(array $s) => [$s['repository_id'], $s['call_number'] ?? ''];
            $hasRepo = fn(array $s) => $s['repository_id'] !== null || ($s['call_number'] ?? '') !== '';
            $extra   = $hasRepo($src) && $hasRepo($dst) && $repoOf($src) !== $repoOf($dst);
            if ($extra) {
                $this->db->prepare('INSERT INTO source_repositories (source_id, repository_id, call_number, media_type, notes, sort_order) VALUES (?, ?, ?, ?, ?, 99)')
                    ->execute([$target, $src['repository_id'], $src['call_number'], $src['media_type'], $src['repository_notes']]);
            }
            $repoFrom = $hasRepo($dst) || !$hasRepo($src) ? $dst : $src;

            $fill = fn(string $f) => ($dst[$f] ?? '') !== '' ? $dst[$f] : $src[$f];
            $join = fn(string $f) => match (true) {
                ($src[$f] ?? '') === '' || $src[$f] === $dst[$f] => $dst[$f],
                ($dst[$f] ?? '') === ''                          => $src[$f],
                default                                          => $dst[$f] . "\n\n" . $src[$f],
            };
            $this->db->prepare('
                UPDATE sources SET abbreviation = ?, author = ?, publication = ?, repository_id = ?, parish_id = ?, call_number = ?,
                       media_type = ?, repository_notes = ?, data_agency = ?, data_notes = ?, source_text = ?, notes = ?
                WHERE id = ?
            ')->execute([$fill('abbreviation'), $fill('author'), $fill('publication'), $repoFrom['repository_id'], $fill('parish_id'),
                         $repoFrom['call_number'], $repoFrom['media_type'], $extra ? $dst['repository_notes'] : $join('repository_notes'), $fill('data_agency'), $join('data_notes'),
                         $join('source_text'), $join('notes'), $target]);
            $this->db->prepare('DELETE FROM sources WHERE id = ?')->execute([$id]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->json($this->full($target));
    }

    /** Medien der Quelle hinter die der Zielquelle hängen; schon verknüpfte entfallen */
    private function moveMedia(int $from, int $to): void
    {
        $stmt = $this->db->prepare('SELECT media_id, sort_order FROM source_media WHERE source_id = ? ORDER BY sort_order, id');
        $stmt->execute([$to]);
        $have  = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $order = $have ? max($have) + 1 : 0;
        $stmt->execute([$from]);
        $upd = $this->db->prepare('UPDATE source_media SET source_id = ?, sort_order = ? WHERE source_id = ? AND media_id = ?');
        $del = $this->db->prepare('DELETE FROM source_media WHERE source_id = ? AND media_id = ?');
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $mediaId => $_) {
            if (isset($have[$mediaId])) { $del->execute([$from, $mediaId]); continue; }
            $upd->execute([$to, min($order++, 255), $from, $mediaId]);
            $have[$mediaId] = true;
        }
    }

    // -------------------------------------------------------------------------

    private function findOrFail(int $id): array
    {
        return $this->rowOrFail('
            SELECT s.*, r.name AS repository_name, pa.full_name AS parish_name
            FROM sources s LEFT JOIN repositories r ON r.id = s.repository_id LEFT JOIN places pa ON pa.id = s.parish_id
            WHERE s.id = ? AND s.tree_id = ?
        ', [$id, $this->treeId], 'Quelle nicht gefunden');
    }

    private function params(array $data): array
    {
        $str = fn(string $key): ?string =>
            ($v = trim($data[$key] ?? '')) !== '' ? $v : null;
        return [
            'title'        => trim($data['title'] ?? ''),
            'abbreviation' => $str('abbreviation'),
            'author'       => $str('author'),
            'publication'  => $str('publication'),
            'repository_id' => $this->repositoryInTree((int) ($data['repository_id'] ?? 0)),
            'parish_id'     => $this->placeOrNull((int) ($data['parish_id'] ?? 0)),
            'call_number'   => ($v = $str('call_number')) !== null ? mb_substr($v, 0, 250) : null,
            'media_type'    => in_array($data['media_type'] ?? '', GedcomTags::MEDIA_TYPES, true) ? $data['media_type'] : null,
            'repository_notes' => $str('repository_notes'),
            'data_agency'   => ($v = $str('data_agency')) !== null ? mb_substr($v, 0, 250) : null,
            'data_notes'    => $str('data_notes'),
            'source_text'  => $str('source_text'),
            'notes'        => $str('notes'),
        ];
    }

    private function validate(array $data): array
    {
        $errors = [];
        if (empty(trim($data['title'] ?? ''))) {
            $errors['title'] = 'Titel ist erforderlich';
        }
        return $errors;
    }
}
