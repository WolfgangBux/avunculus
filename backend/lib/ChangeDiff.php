<?php

declare(strict_types=1);

/**
 * Was hat sich an einem Datensatz geändert? ChangeLog zieht vor und nach dem Speichern einen
 * Schnappschuss und speichert den Unterschied im Protokolleintrag (details.changes).
 *
 * Ein Schnappschuss ist eine Liste von Einträgen  Schlüssel => ['l' => Bezeichnung, 'p' => [Teil => Wert]]:
 *   - Schlüssel: stabil über das Speichern hinweg (Zeilen-IDs, seit RowSync abgleicht statt neu anlegt)
 *   - Bezeichnung: Kürzel, das das Frontend übersetzt (sex, notes, name, event:BIRT, fevent:MARR, title …)
 *   - Teile: bei Ereignissen date, place … und je Quellenangabe citation:<ID>; bei einfachen Feldern ein Teil ''
 * Werte sind lesbarer Text (Ortsname statt place_id, Quellentitel statt source_id).
 *
 * Unterschied: [{l, s?, o?, n?}] – nur n = hinzugefügt, nur o = entfernt, beides = geändert (s = Teil).
 */
final class ChangeDiff
{
    private const MAX_ENTRIES = 40;
    private const MAX_VALUE   = 300;

    /** Ereignisspalten → Teil-Kürzel (Reihenfolge = Anzeige) */
    private const EVENT_PARTS = [
        'event_date' => 'date', 'event_time' => 'time', 'place' => 'place', 'event_value' => 'value',
        'event_descriptor' => 'descriptor', 'age' => 'age', 'husb_age' => 'husb_age', 'wife_age' => 'wife_age',
        'cause' => 'cause', 'agency' => 'agency', 'religion' => 'religion', 'notes' => 'notes',
        'address' => 'address', 'postal_code' => 'postal_code', 'city' => 'city', 'state' => 'state', 'country' => 'country',
        'phone' => 'phone', 'email' => 'email', 'fax' => 'fax', 'website' => 'website', 'restriction' => 'restriction',
        'temple' => 'temple', 'ordinance_status' => 'ordinance_status', 'status_date' => 'status_date', 'famc_id' => 'famc',
        'adopted_by' => 'adopted_by',
    ];

    public function __construct(private readonly PDO $db) {}

    /** Schnappschuss oder null, wenn es für diesen Typ keinen gibt bzw. den Datensatz nicht (mehr) gibt */
    public function snapshot(string $type, int $id): ?array
    {
        if ($id <= 0) return null;
        return match ($type) {
            'person'     => $this->person($id),
            'family'     => $this->family($id),
            'fevent'     => $this->familyEvent($id),
            'source'     => $this->row('SELECT s.title, s.abbreviation, s.author, s.publication, r.name AS repository,
                                               pa.full_name AS parish, s.call_number, s.media_type, s.repository_notes,
                                               s.data_agency, s.data_notes, s.source_text, s.notes
                                        FROM sources s LEFT JOIN repositories r ON r.id = s.repository_id
                                             LEFT JOIN places pa ON pa.id = s.parish_id WHERE s.id = ?', $id,
                                       fn() => $this->mediaItems('source_media', 'source_id', $id) + $this->sourceDetails($id)
                                                + $this->identifierItems('source', $id)),
            'repository' => $this->row('SELECT name, address, postal_code, city, state, country, phone, email, fax, website, notes
                                        FROM repositories WHERE id = ?', $id, fn() => $this->identifierItems('repository', $id)),
            'place'      => $this->row('SELECT p.name, p.name_language, p.name_date, pp.full_name AS parent, p.place_type, p.type_date,
                                               p.religion, p.latitude, p.longitude, p.gov_id, p.wikidata_id, p.notes
                                        FROM places p LEFT JOIN places pp ON pp.id = p.parent_id WHERE p.id = ?', $id,
                                       fn() => $this->placeNames($id) + $this->placeParishes($id) + $this->placeJurisdictions($id)
                                                + $this->placeFacts($id)),
            'media'      => $this->row('SELECT title, media_date, media_type, notes FROM media WHERE id = ?', $id,
                                       fn() => $this->identifierItems('media', $id) + $this->mediaCitations($id) + $this->mediaFiles($id)),
            default      => null,
        };
    }

    /** @return list<array{l: string, s?: string, o?: string, n?: string}> */
    public static function diff(array $before, array $after): array
    {
        $out = [];
        foreach (array_keys($before + $after) as $key) {
            $a = $before[$key] ?? null;
            $b = $after[$key] ?? null;
            if (!$a) { $out[] = ['l' => $b['l'], 'n' => self::summary($b)]; continue; }
            if (!$b) { $out[] = ['l' => $a['l'], 'o' => self::summary($a)]; continue; }
            foreach (array_keys($a['p'] + $b['p']) as $part) {
                $o = $a['p'][$part] ?? '';
                $n = $b['p'][$part] ?? '';
                if ($o === $n) continue;
                $out[] = array_filter(['l' => $b['l'], 's' => explode(':', (string) $part)[0], 'o' => self::cut($o), 'n' => self::cut($n)],
                                      fn($v) => $v !== '');
            }
        }
        if (count($out) > self::MAX_ENTRIES) {
            $more = count($out) - self::MAX_ENTRIES;
            $out  = [...array_slice($out, 0, self::MAX_ENTRIES), ['l' => 'more', 'n' => (string) $more]];
        }
        return $out;
    }

    private static function summary(array $item): string
    {
        return self::cut(implode(' · ', array_filter($item['p'], fn($v) => $v !== '')));
    }

    private static function cut(string $v): string
    {
        $v = trim(preg_replace('/\s+/u', ' ', $v));
        return mb_strlen($v) > self::MAX_VALUE ? mb_substr($v, 0, self::MAX_VALUE - 1) . '…' : $v;
    }

    private static function str(mixed $v): string
    {
        return $v === null ? '' : trim((string) $v);
    }

    // ── Einfache Datensätze: jede Spalte ein Eintrag ─────────────────────────────

    private function row(string $sql, int $id, ?callable $extra = null): ?array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) return null;
        $items = [];
        foreach ($row as $col => $v) $items[$col] = ['l' => $col, 'p' => ['' => self::str($v)]];
        // leere Felder weglassen, damit „gefüllt“ als hinzugefügt und „geleert“ als entfernt erscheint
        $items = array_filter($items, fn($it) => $it['p'][''] !== '');
        return $extra ? $items + $extra() : $items;
    }

    private function placeParishes(int $placeId): array
    {
        $items = [];
        foreach ((new Parishes($this->db))->forPlace($placeId) as $r) {
            $years = $r['year_from'] || $r['year_to'] ? ' (' . ($r['year_from'] ?? '') . '–' . ($r['year_to'] ?? '') . ')' : '';
            $text  = $r['parish_name'] . $years;
            $items['parish:' . $text] = ['l' => 'parish', 'p' => ['' => $text]];
        }
        return $items;
    }

    /** Zugehörigkeiten eines Orts, nach Inhalt verglichen */
    private function placeJurisdictions(int $placeId): array
    {
        $stmt = $this->db->prepare('SELECT j.kind, j.date_period, p.full_name FROM place_jurisdictions j JOIN places p ON p.id = j.parent_id
                                    WHERE j.place_id = ? ORDER BY j.sort_order, j.id');
        $stmt->execute([$placeId]);
        $items = [];
        foreach ($stmt->fetchAll() as $r) {
            $text = "{$r['full_name']} ({$r['kind']}" . ($r['date_period'] ? ", {$r['date_period']}" : '') . ')';
            $items['jurisdiction:' . $text] = ['l' => 'jurisdiction', 'p' => ['' => $text]];
        }
        return $items;
    }

    /** Weitere Angaben eines Orts (Postleitzahl, Einwohnerzahl …), nach Inhalt verglichen */
    private function placeFacts(int $placeId): array
    {
        $stmt = $this->db->prepare('SELECT f.fact, f.value, f.kind, f.date_period, f.notes, n.name FROM place_facts f
                                    LEFT JOIN place_names n ON n.id = f.place_name_id WHERE f.place_id = ? ORDER BY f.sort_order, f.id');
        $stmt->execute([$placeId]);
        $items = [];
        foreach ($stmt->fetchAll() as $f) {
            $text = implode(', ', array_filter([$f['fact'] . ': ' . ($f['value'] ?? ''), $f['kind'], $f['date_period'], $f['name'], $f['notes']],
                                               fn($v) => ($v ?? '') !== ''));
            $items['place_fact:' . $text] = ['l' => 'place_fact', 'p' => ['' => $text]];
        }
        return $items;
    }

    /** Kennungen (REFN, UID, EXID), nach Inhalt verglichen */
    private function identifierItems(string $owner, int $id): array
    {
        $items = [];
        foreach ((new Identifiers($this->db))->fetch($owner, [$id])[$id] ?? [] as $r) {
            $text = Identifiers::label($r);
            $items['identifier:' . $text] = ['l' => 'identifier', 'p' => ['' => $text]];
        }
        return $items;
    }

    /** Aufgaben: Beschreibung als Wert, die übrigen Angaben als Teile (Status, Priorität, Daten, Notizen …) */
    private function taskItems(string $owner, int $id): array
    {
        $col  = Tasks::OWNERS[$owner];
        $stmt = $this->db->prepare("SELECT t.*, r.name AS repository FROM tasks t LEFT JOIN repositories r ON r.id = t.repository_id
                                    WHERE t.$col = ? ORDER BY t.sort_order, t.id");
        $stmt->execute([$id]);
        $items = [];
        foreach ($stmt->fetchAll() as $t) {
            $parts = ['' => self::str($t['description'])];
            foreach (['status', 'priority', 'task_type', 'category', 'created_date', 'reminder_date', 'completed_date',
                      'repository', 'details', 'solution'] as $k) {
                $parts[$k] = self::str($t[$k]);
            }
            $items['task:' . $t['id']] = ['l' => 'task', 'p' => $parts];
        }
        return $items;
    }

    /** Weitere Dateien eines Mediums (Titel bzw. Dateiname, Art; „fehlt“ ohne Datei) */
    private function mediaFiles(int $id): array
    {
        $stmt = $this->db->prepare('SELECT id, title, original_name, file_ref, media_type, file_name FROM media_files WHERE media_id = ? ORDER BY sort_order, id');
        $stmt->execute([$id]);
        $items = [];
        foreach ($stmt->fetchAll() as $f) {
            $text = implode(', ', array_filter([$f['title'] ?: ($f['original_name'] ?: $f['file_ref']), $f['media_type'],
                                                $f['file_name'] === null ? '–' : null], fn($v) => ($v ?? '') !== ''));
            $items['file:' . $f['id']] = ['l' => 'media_file', 'p' => ['' => $text]];
        }
        return $items;
    }

    /** Quellenangaben eines Mediums */
    private function mediaCitations(int $id): array
    {
        $stmt = $this->db->prepare('SELECT c.id, COALESCE(s.abbreviation, s.title) AS source, c.page FROM media_citations c
                                    LEFT JOIN sources s ON s.id = c.source_id WHERE c.media_id = ? ORDER BY c.sort_order, c.id');
        $stmt->execute([$id]);
        $items = [];
        foreach ($stmt->fetchAll() as $c) {
            $items['citation:' . $c['id']] = ['l' => 'citation', 'p' => ['' => implode(', ', array_filter([$c['source'], $c['page']]))]];
        }
        return $items;
    }

    /** Weitere Archive und erfasste Angaben einer Quelle, nach Inhalt verglichen */
    private function sourceDetails(int $sourceId): array
    {
        $items = [];
        $stmt = $this->db->prepare('SELECT r.name, x.call_number, x.media_type, x.notes FROM source_repositories x
                                    LEFT JOIN repositories r ON r.id = x.repository_id WHERE x.source_id = ? ORDER BY x.sort_order, x.id');
        $stmt->execute([$sourceId]);
        foreach ($stmt->fetchAll() as $r) {
            $text = implode(', ', array_filter([$r['name'], $r['call_number'], $r['media_type'], $r['notes']], fn($v) => ($v ?? '') !== ''));
            $items['extra_repository:' . $text] = ['l' => 'extra_repository', 'p' => ['' => $text]];
        }
        $stmt = $this->db->prepare('SELECT events, date_period, place FROM source_data_events WHERE source_id = ? ORDER BY sort_order, id');
        $stmt->execute([$sourceId]);
        foreach ($stmt->fetchAll() as $e) {
            $text = implode(', ', array_filter([$e['events'], $e['date_period'], $e['place']], fn($v) => ($v ?? '') !== ''));
            $items['data_event:' . $text] = ['l' => 'data_event', 'p' => ['' => $text]];
        }
        return $items;
    }

    private function placeNames(int $placeId): array
    {
        // Andere Namen werden beim Speichern neu angelegt → nach Inhalt vergleichen
        $stmt = $this->db->prepare('SELECT name, language, variant, method, date_period FROM place_names WHERE place_id = ? ORDER BY sort_order, id');
        $stmt->execute([$placeId]);
        $items = [];
        foreach ($stmt->fetchAll() as $n) {
            $lang = implode(' ', array_filter([$n['variant'], $n['method'], $n['language']], fn($v) => ($v ?? '') !== ''));
            $text = $n['name'] . ($lang !== '' ? " ($lang)" : '') . ($n['date_period'] ? ", {$n['date_period']}" : '');
            $items['altname:' . $text] = ['l' => 'altname', 'p' => ['' => $text]];
        }
        return $items;
    }

    // ── Person ───────────────────────────────────────────────────────────────────

    private function person(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT sex, restriction, notes FROM persons WHERE id = ?');
        $stmt->execute([$id]);
        $p = $stmt->fetch();
        if (!$p) return null;

        $items = [];
        foreach (['sex', 'restriction', 'notes'] as $f) {
            if (self::str($p[$f]) !== '') $items[$f] = ['l' => $f, 'p' => ['' => self::str($p[$f])]];
        }

        $stmt = $this->db->prepare('SELECT * FROM person_names WHERE person_id = ? ORDER BY sort_order, id');
        $stmt->execute([$id]);
        $names = $stmt->fetchAll();
        $ids   = array_map(fn($n) => (int) $n['id'], $names);
        $cits  = $this->citations('person_name_citations', 'name_id', $ids);
        $vars  = [];
        if ($ids) {
            foreach ($this->db->query('SELECT * FROM person_name_variants WHERE name_id IN (' . implode(',', $ids) . ') ORDER BY sort_order, id') as $v) {
                $vars[(int) $v['name_id']][(int) $v['id']] = self::nameText($v) . ' [' . $v['kind'] . ($v['method'] ? ", {$v['method']}" : '') . ']';
            }
        }
        foreach ($names as $n) {
            $nid   = (int) $n['id'];
            $type  = $n['name_type'] === 'OTHER' ? (string) $n['name_type_phrase']
                   : $n['name_type'] . (($n['name_type_phrase'] ?? '') !== '' ? ": {$n['name_type_phrase']}" : '');
            $parts = ['' => self::nameText($n) . ($n['name_type'] !== 'BIRTH' ? " [$type]" : ''),
                      'call_name' => self::str($n['call_name'] ?? null), 'notes' => self::str($n['notes'] ?? null)];
            foreach ($cits[$nid] ?? [] as $k => $v) $parts["citation:$k"] = $v;
            foreach ($vars[$nid] ?? [] as $k => $v) $parts["variant:$k"]  = $v;
            $items['name:' . $nid] = ['l' => 'name', 'p' => $parts];
        }

        $items += $this->events('person_events', 'person_id', $id, 'event',
            'event_citations', 'event_associations', 'event_media');

        foreach ($this->citations('person_citations', 'person_id', [$id])[$id] ?? [] as $cid => $text) {
            $items['citation:' . $cid] = ['l' => 'citation', 'p' => ['' => $text]];
        }

        $stmt = $this->db->prepare('SELECT a.id, a.associate_id, a.role, a.role_phrase, a.notes FROM person_associations a
                                    WHERE a.person_id = ? ORDER BY a.sort_order, a.id');
        $stmt->execute([$id]);
        foreach ($stmt->fetchAll() as $a) {
            $text = $this->personName((int) $a['associate_id']) . self::roleText($a['role'], $a['role_phrase'])
                  . ($a['notes'] ? ' · ' . $a['notes'] : '');
            $items['assoc:' . $a['id']] = ['l' => 'association', 'p' => ['' => $text]];
        }

        $items += $this->taskItems('person', $id);
        $stmt = $this->db->prepare('SELECT id, label, url FROM person_links WHERE person_id = ? ORDER BY sort_order, id');
        $stmt->execute([$id]);
        foreach ($stmt->fetchAll() as $l) {
            $items['link:' . $l['id']] = ['l' => 'link', 'p' => ['' => trim(($l['label'] ? "{$l['label']}: " : '') . $l['url'])]];
        }

        // Medien-Verknüpfungen werden ersetzt → nach Medium vergleichen
        $stmt = $this->db->prepare('SELECT m.id, COALESCE(NULLIF(m.title, \'\'), m.original_name) AS title, pm.is_primary
                                    FROM person_media pm JOIN media m ON m.id = pm.media_id WHERE pm.person_id = ? ORDER BY pm.sort_order, pm.id');
        $stmt->execute([$id]);
        foreach ($stmt->fetchAll() as $m) {
            $items['media:' . $m['id']] = ['l' => 'media', 'p' => ['' => $m['title'] . ($m['is_primary'] ? ' ★' : '')]];
        }
        return $items;
    }

    // ── Familie ──────────────────────────────────────────────────────────────────
    // Mitglieder und Ereignisse haben eigene Endpunkte; „Speichern“ der Familie umfasst Notiz, Quellen, Medien.

    private function family(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT notes, restriction FROM families WHERE id = ?');
        $stmt->execute([$id]);
        $f = $stmt->fetch();
        if (!$f) return null;
        $items = [];
        foreach (['notes', 'restriction'] as $k) {
            if (self::str($f[$k]) !== '') $items[$k] = ['l' => $k, 'p' => ['' => self::str($f[$k])]];
        }
        foreach ($this->citations('family_citations', 'family_id', [$id])[$id] ?? [] as $cid => $text) {
            $items['citation:' . $cid] = ['l' => 'citation', 'p' => ['' => $text]];
        }
        return $items + $this->mediaItems('family_media', 'family_id', $id) + $this->identifierItems('family', $id)
             + $this->taskItems('family', $id);
    }

    private function familyEvent(int $eventId): ?array
    {
        $familyId = $this->db->prepare('SELECT family_id FROM family_events WHERE id = ?');
        $familyId->execute([$eventId]);
        $fid = $familyId->fetchColumn();
        if ($fid === false) return null;
        $all = $this->events('family_events', 'family_id', (int) $fid, 'fevent',
            'family_event_citations', 'family_event_associations', 'family_event_media');
        return isset($all['event:' . $eventId]) ? ['event:' . $eventId => $all['event:' . $eventId]] : null;
    }

    // ── Gemeinsame Bausteine ─────────────────────────────────────────────────────

    /** Ereignisse eines Besitzers mit Quellen, Beteiligten und Medien als Teile */
    /** „Dr. Johann „Hans“ von Berg Jr.“ */
    private static function nameText(array $n): string
    {
        $given = trim(implode(' ', array_filter([$n['name_prefix'], $n['given_name'], $n['nickname'] ? "„{$n['nickname']}“" : null])));
        $sur   = trim(implode(' ', array_filter([$n['surname_prefix'], $n['surname'], $n['name_suffix']])));
        return trim("$given $sur");
    }

    private function events(string $table, string $ownerCol, int $ownerId, string $prefix,
                            string $citTable, string $assoTable, string $mediaTable): array
    {
        $stmt = $this->db->prepare("SELECT e.*, pl.full_name AS place FROM $table e LEFT JOIN places pl ON pl.id = e.place_id
                                    WHERE e.$ownerCol = ? ORDER BY e.sort_order, e.id");
        $stmt->execute([$ownerId]);
        $events = $stmt->fetchAll();
        if (!$events) return [];
        $ids = array_map(fn($e) => (int) $e['id'], $events);
        $in  = implode(',', $ids);   // Zahlen aus der Datenbank

        $cits = $this->citations($citTable, 'event_id', $ids);

        $assos = [];
        foreach ($this->db->query("SELECT id, event_id, person_id, name, role, role_phrase, notes FROM $assoTable WHERE event_id IN ($in) ORDER BY sort_order, id") as $a) {
            $who = $a['person_id'] !== null ? $this->personName((int) $a['person_id']) : (string) $a['name'];
            $assos[(int) $a['event_id']][(int) $a['id']] = $who . self::roleText($a['role'], $a['role_phrase']) . ($a['notes'] ? ' · ' . $a['notes'] : '');
        }
        $media = [];
        foreach ($this->db->query("SELECT x.event_id, m.id, COALESCE(NULLIF(m.title, ''), m.original_name) AS title
                                   FROM $mediaTable x JOIN media m ON m.id = x.media_id WHERE x.event_id IN ($in) ORDER BY x.sort_order, x.id") as $m) {
            $media[(int) $m['event_id']][(int) $m['id']] = (string) $m['title'];
        }

        $items = [];
        foreach ($events as $e) {
            $eid   = (int) $e['id'];
            $parts = [];
            // Familie des Ereignisses mit den Namen der Eltern statt der Nummer
            if (($e['famc_id'] ?? null) !== null) $e['famc_id'] = $this->familyName((int) $e['famc_id']);
            foreach (self::EVENT_PARTS as $col => $part) {
                if (array_key_exists($col, $e)) $parts[$part] = self::str($e[$col]);
            }
            // je Quellenangabe/Beteiligtem/Medium ein Teil – sonst ginge eine geänderte Seitenzahl im langen Text unter
            foreach ($cits[$eid] ?? []  as $k => $v) $parts["citation:$k"]    = $v;
            foreach ($assos[$eid] ?? [] as $k => $v) $parts["association:$k"] = $v;
            foreach ($media[$eid] ?? [] as $k => $v) $parts["media:$k"]       = $v;
            $items['event:' . $eid] = ['l' => "$prefix:{$e['event_type']}", 'p' => $parts];
        }
        return $items;
    }

    /** @return array<int, array<int, string>> Besitzer-ID → [Quellenangabe-ID → Text] */
    private function citations(string $table, string $ownerCol, array $ownerIds): array
    {
        if (!$ownerIds) return [];
        $in   = implode(',', array_map('intval', $ownerIds));
        $out  = [];
        $mediaTable = MediaLinks::KINDS[MediaLinks::CITATION_KINDS[$table]][0];
        foreach ($this->db->query("SELECT c.id, c.$ownerCol AS owner, c.page, c.transcription, c.url, c.quality,
                                          c.entry_date, c.cited_event, c.cited_role, c.notes,
                                          COALESCE(NULLIF(s.abbreviation, ''), s.title) AS source,
                                          (SELECT GROUP_CONCAT(CONCAT(COALESCE(NULLIF(m.title, ''), m.original_name),
                                                         IF(x.crop_width IS NULL, '', CONCAT(' ⬚ ', ROUND(x.crop_left, 3), ',', ROUND(x.crop_top, 3), ' ',
                                                                                              ROUND(x.crop_width, 3), '×', ROUND(x.crop_height, 3))))
                                                  ORDER BY x.sort_order, x.id SEPARATOR '; ')
                                           FROM $mediaTable x JOIN media m ON m.id = x.media_id WHERE x.citation_id = c.id) AS media
                                   FROM $table c LEFT JOIN sources s ON s.id = c.source_id
                                   WHERE c.$ownerCol IN ($in) ORDER BY c.sort_order, c.id") as $c) {
            $text = implode(', ', array_filter([
                $c['source'], $c['page'],
                $c['quality'] !== null ? str_repeat('★', (int) $c['quality']) . str_repeat('☆', 3 - (int) $c['quality']) : null,
                $c['entry_date'], trim(($c['cited_event'] ?? '') . ' ' . ($c['cited_role'] ?? '')),
                $c['url'], $c['transcription'] ? '„' . self::cut((string) $c['transcription']) . '“' : null,
                $c['notes'] !== null && $c['notes'] !== '' ? '(' . self::cut((string) $c['notes']) . ')' : null,
                $c['media'] !== null ? '[' . $c['media'] . ']' : null,
            ], fn($v) => $v !== null && $v !== ''));
            $out[(int) $c['owner']][(int) $c['id']] = $text;
        }
        return $out;
    }

    private function mediaItems(string $table, string $ownerCol, int $ownerId): array
    {
        $stmt = $this->db->prepare("SELECT m.id, COALESCE(NULLIF(m.title, ''), m.original_name) AS title
                                    FROM $table x JOIN media m ON m.id = x.media_id WHERE x.$ownerCol = ? ORDER BY x.sort_order, x.id");
        $stmt->execute([$ownerId]);
        $items = [];
        foreach ($stmt->fetchAll() as $m) $items['media:' . $m['id']] = ['l' => 'media', 'p' => ['' => (string) $m['title']]];
        return $items;
    }

    private static function roleText(?string $role, ?string $phrase): string
    {
        $r = implode(', ', array_filter([$role, $phrase]));
        return $r !== '' ? " ($r)" : '';
    }

    private array $names = [];

    /** „Vater & Mutter“ einer Familie */
    private function familyName(int $id): string
    {
        $stmt = $this->db->prepare("SELECT person_id FROM family_members WHERE family_id = ? AND role IN ('HUSB', 'WIFE') ORDER BY role");
        $stmt->execute([$id]);
        $names = array_map(fn($p) => $this->personName((int) $p), $stmt->fetchAll(PDO::FETCH_COLUMN));
        return $names ? implode(' & ', $names) : "#$id";
    }

    private function personName(int $id): string
    {
        if (!isset($this->names[$id])) {
            $stmt = $this->db->prepare("SELECT TRIM(CONCAT_WS(' ', NULLIF(given_name, ''), NULLIF(surname_prefix, ''), NULLIF(surname, '')))
                                        FROM person_names WHERE person_id = ? ORDER BY sort_order, id LIMIT 1");
            $stmt->execute([$id]);
            $this->names[$id] = (string) ($stmt->fetchColumn() ?: "#$id");
        }
        return $this->names[$id];
    }
}
