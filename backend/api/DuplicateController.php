<?php

declare(strict_types=1);

/** Dublettensuche im aktuellen Stammbaum (nur Bearbeiter, siehe DuplicateFinder) */
class DuplicateController extends TreeScopedController
{
    /** höchstens so viele Paare in der Antwort (die besten) */
    private const LIMIT = 500;

    private const TABLES = ['persons' => 'persons', 'families' => 'families', 'sources' => 'sources', 'repositories' => 'repositories'];   // Orte: placesExist()

    // GET /api/duplicates?kind=persons|families|sources|repositories|places
    //   { kind, items: [{ a, b, score, sure }], total, ignored, records: { id: Anzeige }, persons?: { id: schlanke Personendaten } }
    //   records: families → { husb, wife, children, marriage }; sources → { title, abbreviation, author, repository, call_number };
    //            repositories → { name, city, sources }; places → { full_name, place_type, gov_id, has_coords, events, depth }
    //            (events = Ereignisse dieses Baums hier und in Unterorten); persons → leer (Anzeige über persons)
    public function index(): void
    {
        $kind  = $this->kind((string) ($_GET['kind'] ?? 'persons'));
        $all   = (new DuplicateFinder($this->db, $this->treeId))->find($kind);
        $items = array_slice($all, 0, self::LIMIT);

        $ids = [];
        foreach ($items as $i) { $ids[$i['a']] = true; $ids[$i['b']] = true; }
        $ids = array_keys($ids);

        $records = [];
        $persons = [];
        if ($kind === 'persons') {
            $persons = $this->slim($ids);
        } elseif ($kind === 'families') {
            $records = $this->families($ids);
            $partners = [];
            foreach ($records as $f) foreach ([$f['husb'], $f['wife']] as $p) if ($p) $partners[$p] = true;
            $persons = $this->slim(array_keys($partners));
        } elseif ($kind === 'sources') {
            $records = $this->records('
                SELECT s.id, s.title, s.abbreviation, s.author, r.name AS repository, s.call_number
                FROM sources s LEFT JOIN repositories r ON r.id = s.repository_id
                WHERE s.tree_id = ? AND s.id IN', $ids);
        } elseif ($kind === 'places') {
            $records = $this->places($ids);
        } else {
            $records = $this->records('
                SELECT r.id, r.name, r.city, (SELECT COUNT(*) FROM sources s WHERE s.repository_id = r.id
                        OR EXISTS (SELECT 1 FROM source_repositories x WHERE x.source_id = s.id AND x.repository_id = r.id)) AS sources
                FROM repositories r WHERE r.tree_id = ? AND r.id IN', $ids);
        }

        $stmt = $this->db->prepare('SELECT COUNT(*) FROM duplicate_ignores WHERE tree_id = ? AND kind = ?');
        $stmt->execute([$this->treeId, $kind]);

        $this->json([
            'kind'    => $kind,
            'items'   => $items,
            'total'   => count($all),
            'ignored' => (int) $stmt->fetchColumn(),
            'records' => (object) $records,
            'persons' => (object) $persons,
        ]);
    }

    // POST /api/duplicates/ignore  { kind, a, b }  –  Paar als „keine Dublette“ markieren
    public function ignore(): void
    {
        $body = $this->body();
        $kind = $this->kind((string) ($body['kind'] ?? ''));
        $a = (int) ($body['a'] ?? 0);
        $b = (int) ($body['b'] ?? 0);
        $valid = $kind === 'places' ? $this->placesExist([$a, $b]) : count($this->idsInTree(self::TABLES[$kind], [$a, $b])) === 2;
        if ($a === $b || !$valid) {
            throw new HttpError(422, 'Ungültiges Paar');
        }
        $this->db->prepare('REPLACE INTO duplicate_ignores (tree_id, kind, id_a, id_b) VALUES (?, ?, ?, ?)')
                 ->execute([$this->treeId, $kind, min($a, $b), max($a, $b)]);
        $this->json(['ok' => true]);
    }

    // DELETE /api/duplicates/ignore?kind=…  –  alle Markierungen dieser Art aufheben
    public function unignore(): void
    {
        $kind = $this->kind((string) ($_GET['kind'] ?? ''));
        $this->db->prepare('DELETE FROM duplicate_ignores WHERE tree_id = ? AND kind = ?')->execute([$this->treeId, $kind]);
        $this->json(['ok' => true]);
    }

    private function kind(string $kind): string
    {
        if (!in_array($kind, DuplicateFinder::KINDS, true)) throw new HttpError(422, 'Unbekannte Art');
        return $kind;
    }

    /** Orte gelten für alle Stammbäume (keine Spalte tree_id) */
    private function placesExist(array $ids): bool
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM places WHERE id IN (?, ?)');
        $stmt->execute($ids);
        return (int) $stmt->fetchColumn() === 2;
    }

    /** Orte: ganze Ortsangabe, Art, GOV, Koordinaten, Ereignisse dieses Baums (mit Unterorten), Tiefe in der Hierarchie */
    private function places(array $ids): array
    {
        if (!$ids) return [];
        $counts = (new PlaceIndex($this->db))->counts($this->treeId)['total'];
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $stmt = $this->db->prepare('
                SELECT id, full_name, place_type, gov_id, latitude IS NOT NULL AS has_coords FROM places
                WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
            ');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll() as $r) {
                $id = (int) $r['id'];
                $out[$id] = [...$r, 'id' => $id, 'has_coords' => (bool) $r['has_coords'], 'events' => $counts[$id] ?? 0,
                             'depth' => substr_count($r['full_name'], ',')];
            }
        }
        return $out;
    }

    private function slim(array $ids): array
    {
        $out   = [];
        $query = new PersonQuery($this->db, $this->treeId);
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($query->slim($chunk) as $p) $out[$p['id']] = $p;
        }
        return $out;
    }

    /** Zeilen je ID; $sql endet mit „… IN“ */
    private function records(string $sql, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $stmt = $this->db->prepare($sql . ' (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute([$this->treeId, ...$chunk]);
            foreach ($stmt->fetchAll() as $r) $out[(int) $r['id']] = [...$r, 'id' => (int) $r['id']];
        }
        return $out;
    }

    /** Familien: Partner, Zahl der Kinder, erstes Heiratsdatum */
    private function families(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $in   = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->prepare("
                SELECT f.id,
                       (SELECT person_id FROM family_members WHERE family_id = f.id AND role = 'HUSB' ORDER BY id LIMIT 1) AS husb,
                       (SELECT person_id FROM family_members WHERE family_id = f.id AND role = 'WIFE' ORDER BY id LIMIT 1) AS wife,
                       (SELECT COUNT(*) FROM family_members WHERE family_id = f.id AND role = 'CHIL') AS children,
                       (SELECT event_date FROM family_events WHERE family_id = f.id AND event_type = 'MARR'
                        ORDER BY sort_order, id LIMIT 1) AS marriage
                FROM families f WHERE f.tree_id = ? AND f.id IN ($in)
            ");
            $stmt->execute([$this->treeId, ...$chunk]);
            foreach ($stmt->fetchAll() as $r) {
                $out[(int) $r['id']] = ['id' => (int) $r['id'], 'husb' => $r['husb'] ? (int) $r['husb'] : null,
                                        'wife' => $r['wife'] ? (int) $r['wife'] : null, 'children' => (int) $r['children'],
                                        'marriage' => $r['marriage']];
            }
        }
        return $out;
    }
}
