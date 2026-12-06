<?php

declare(strict_types=1);

/**
 * Erweiterte Suche nach Personen über Regeln (ausgewertet von PersonFilter, dort auch das Regelwerk),
 * und gespeicherte Suchen. Gespeicherte Suchen dienen auch als Filter in Personenliste, Berichten und Export.
 *
 * POST   /search/advanced        { kind?, definition, offset?, limit? } → { total, offset, items }
 *        kind 'person' (Standard): items = schlanke Personen; kind 'family' (FamilyFilter): items = Familien
 *        { id, partners: [Person], children, marriage: { date, place } | null }
 * GET    /saved-searches         → { items: [{ id, name, kind, definition, shared, mine, owner }] }
 * POST   /saved-searches         { name, kind, definition, shared }   → gespeicherte Suche
 * PUT    /saved-searches/{id}    { name?, definition?, shared? } (nur eigene)
 * DELETE /saved-searches/{id}    (nur eigene; Administratoren alle)
 */
final class AdvancedSearchController extends TreeScopedController
{
    // ── Suchen ────────────────────────────────────────────────

    public function search(): void
    {
        $data   = $this->body();
        $limit  = max(1, min(500, (int) ($data['limit'] ?? 100)));
        $offset = max(0, (int) ($data['offset'] ?? 0));
        if (($data['kind'] ?? 'person') === 'family') { $this->searchFamilies($data, $offset, $limit); return; }
        $def    = PersonFilter::normalize($data['definition'] ?? null);

        $ids     = (new PersonFilter($this->db, $this->treeId, $this->userId()))->evaluate($def);
        $ordered = array_values(array_filter($this->orderedPersonIds(), fn($id) => isset($ids[$id])));
        $page    = array_slice($ordered, $offset, $limit);
        $this->json([
            'total'  => count($ordered),
            'offset' => $offset,
            'items'  => (new PersonQuery($this->db, $this->treeId))->slim($page),
        ]);
    }

    private function searchFamilies(array $data, int $offset, int $limit): void
    {
        $def = FamilyFilter::normalize($data['definition'] ?? null);
        $ids = (new FamilyFilter($this->db, $this->treeId, $this->userId()))->evaluate($def);

        // wie in der Familienliste: nach dem Namen des ersten Partners (Mann, sonst Frau)
        $stmt = $this->db->prepare("
            SELECT f.id FROM families f WHERE f.tree_id = ?
            ORDER BY (
                SELECT CONCAT_WS(' ', n.surname, n.given_name) FROM family_members fm JOIN person_names n ON n.person_id = fm.person_id
                WHERE fm.family_id = f.id AND fm.role IN ('HUSB', 'WIFE') ORDER BY FIELD(fm.role, 'HUSB', 'WIFE'), n.sort_order, n.id LIMIT 1
            ) IS NULL, (
                SELECT CONCAT_WS(' ', n.surname, n.given_name) FROM family_members fm JOIN person_names n ON n.person_id = fm.person_id
                WHERE fm.family_id = f.id AND fm.role IN ('HUSB', 'WIFE') ORDER BY FIELD(fm.role, 'HUSB', 'WIFE'), n.sort_order, n.id LIMIT 1
            ), f.id
        ");
        $stmt->execute([$this->treeId]);
        $ordered = array_values(array_filter(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), fn($id) => isset($ids[$id])));
        $page    = array_slice($ordered, $offset, $limit);

        $items = [];
        if ($page) {
            $in = implode(',', $page);   // Zahlen
            $members = [];
            foreach ($this->db->query("SELECT family_id, person_id, role FROM family_members WHERE family_id IN ($in)
                                       ORDER BY FIELD(role, 'HUSB', 'WIFE', 'CHIL'), id") as $m) {
                $members[(int) $m['family_id']][] = $m;
            }
            $marriage = [];
            foreach ($this->db->query("SELECT e.family_id, e.event_date, pl.full_name AS place FROM family_events e
                                       LEFT JOIN places pl ON pl.id = e.place_id
                                       WHERE e.event_type = 'MARR' AND e.family_id IN ($in) ORDER BY e.sort_order, e.id") as $e) {
                $marriage[(int) $e['family_id']] ??= ['date' => $e['event_date'], 'place' => $e['place']];
            }
            $partnerIds = [];
            foreach ($members as $list) foreach ($list as $m) if ($m['role'] !== 'CHIL') $partnerIds[] = (int) $m['person_id'];
            $people = [];
            foreach ((new PersonQuery($this->db, $this->treeId))->slim($partnerIds) as $p) $people[$p['id']] = $p;
            foreach ($page as $fid) {
                $list = $members[$fid] ?? [];
                $items[] = [
                    'id'       => $fid,
                    'partners' => array_values(array_filter(array_map(fn($m) => $m['role'] !== 'CHIL' ? ($people[(int) $m['person_id']] ?? null) : null, $list))),
                    'children' => count(array_filter($list, fn($m) => $m['role'] === 'CHIL')),
                    'marriage' => $marriage[$fid] ?? null,
                ];
            }
        }
        $this->json(['total' => count($ordered), 'offset' => $offset, 'items' => $items]);
    }

    /** Alle Personen des Baums wie in der Personenliste geordnet: Nachname, Vorname (ohne Nachnamen zuletzt) */
    private function orderedPersonIds(): array
    {
        $stmt = $this->db->prepare("
            SELECT p.id FROM persons p
            LEFT JOIN (
                SELECT person_id, given_name, surname FROM (
                    SELECT n.person_id, n.given_name, n.surname,
                           ROW_NUMBER() OVER (PARTITION BY n.person_id ORDER BY n.sort_order, n.id) AS rn
                    FROM person_names n JOIN persons p2 ON p2.id = n.person_id WHERE p2.tree_id = ?
                ) x WHERE rn = 1
            ) fn ON fn.person_id = p.id
            WHERE p.tree_id = ?
            ORDER BY COALESCE(fn.surname, '') = '', COALESCE(fn.surname, ''), COALESCE(fn.given_name, ''), p.id
        ");
        $stmt->execute([$this->treeId, $this->treeId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    // ── Gespeicherte Suchen ───────────────────────────────────

    private function userId(): int
    {
        return (int) (Auth::user()['id'] ?? 0);
    }

    public function savedIndex(): void
    {
        $stmt = $this->db->prepare("
            SELECT s.id, s.name, s.kind, s.definition, s.shared, s.user_id, COALESCE(NULLIF(u.display_name, ''), u.username) AS owner
            FROM saved_searches s LEFT JOIN users u ON u.id = s.user_id
            WHERE s.tree_id = ? AND (s.user_id = ? OR s.shared = 1)
            ORDER BY s.name, s.id
        ");
        $stmt->execute([$this->treeId, $this->userId()]);
        $this->json(['items' => array_map(fn($s) => [
            'id' => (int) $s['id'], 'name' => $s['name'], 'kind' => $s['kind'], 'definition' => json_decode($s['definition'], true),
            'shared' => (bool) $s['shared'], 'mine' => (int) $s['user_id'] === $this->userId(), 'owner' => $s['owner'],
        ], $stmt->fetchAll())]);
    }

    public function savedStore(): void
    {
        $data = $this->body();
        $name = $this->savedName($data);
        $kind = ($data['kind'] ?? 'person') === 'family' ? 'family' : 'person';
        $def  = $this->normalizeOf($kind, $data['definition'] ?? null);
        $this->db->prepare('INSERT INTO saved_searches (tree_id, user_id, name, kind, definition, shared) VALUES (?, ?, ?, ?, ?, ?)')
                 ->execute([$this->treeId, $this->userId(), $name, $kind, json_encode($def, JSON_UNESCAPED_UNICODE), empty($data['shared']) ? 0 : 1]);
        $this->json(['id' => (int) $this->db->lastInsertId(), 'name' => $name, 'kind' => $kind, 'definition' => $def,
                     'shared' => !empty($data['shared']), 'mine' => true], 201);
    }

    public function savedUpdate(int $id): void
    {
        $kind = $this->savedOwnOrFail($id);
        $data = $this->body();
        $set = []; $args = [];
        if (array_key_exists('name', $data))       { $set[] = 'name = ?';       $args[] = $this->savedName($data); }
        if (array_key_exists('definition', $data)) { $set[] = 'definition = ?'; $args[] = json_encode($this->normalizeOf($kind, $data['definition']), JSON_UNESCAPED_UNICODE); }
        if (array_key_exists('shared', $data))     { $set[] = 'shared = ?';     $args[] = empty($data['shared']) ? 0 : 1; }
        if ($set) $this->db->prepare('UPDATE saved_searches SET ' . implode(', ', $set) . ' WHERE id = ?')->execute([...$args, $id]);
        $this->json(['ok' => true]);
    }

    public function savedDestroy(int $id): void
    {
        $this->savedOwnOrFail($id, Auth::user()['role'] === 'admin');
        $this->db->prepare('DELETE FROM saved_searches WHERE id = ?')->execute([$id]);
        http_response_code(204);
    }

    private function savedName(array $data): string
    {
        $name = mb_substr(trim((string) ($data['name'] ?? '')), 0, 120);
        if ($name === '') throw new HttpError(422, 'Bitte einen Namen angeben');
        return $name;
    }

    /** Prüft, ob der Benutzer die Suche ändern darf; liefert ihre Art */
    private function savedOwnOrFail(int $id, bool $anyOwner = false): string
    {
        $stmt = $this->db->prepare('SELECT user_id, kind FROM saved_searches WHERE id = ? AND tree_id = ?');
        $stmt->execute([$id, $this->treeId]);
        $row = $stmt->fetch();
        if (!$row) throw new HttpError(404, 'Gespeicherte Suche nicht gefunden');
        if (!$anyOwner && (int) $row['user_id'] !== $this->userId()) throw new HttpError(403, 'Nur eigene Suchen lassen sich ändern');
        return $row['kind'];
    }

    private function normalizeOf(string $kind, mixed $def): array
    {
        return $kind === 'family' ? FamilyFilter::normalize($def) : PersonFilter::normalize($def);
    }
}
