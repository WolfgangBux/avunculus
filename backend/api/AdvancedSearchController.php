<?php

declare(strict_types=1);

/**
 * Erweiterte Suche nach Personen über Regeln (ausgewertet von PersonFilter, dort auch das Regelwerk),
 * und gespeicherte Suchen. Gespeicherte Suchen dienen auch als Filter in Personenliste, Berichten und Export.
 *
 * POST   /search/advanced        { definition, offset?, limit? } → { total, offset, items }
 * GET    /saved-searches         → { items: [{ id, name, definition, shared, mine, owner }] }
 * POST   /saved-searches         { name, definition, shared }   → gespeicherte Suche
 * PUT    /saved-searches/{id}    { name?, definition?, shared? } (nur eigene)
 * DELETE /saved-searches/{id}    (nur eigene; Administratoren alle)
 */
final class AdvancedSearchController extends TreeScopedController
{
    // ── Suchen ────────────────────────────────────────────────

    public function search(): void
    {
        $data   = $this->body();
        $def    = PersonFilter::normalize($data['definition'] ?? null);
        $limit  = max(1, min(500, (int) ($data['limit'] ?? 100)));
        $offset = max(0, (int) ($data['offset'] ?? 0));

        $ids     = (new PersonFilter($this->db, $this->treeId, $this->userId()))->evaluate($def);
        $ordered = array_values(array_filter($this->orderedPersonIds(), fn($id) => isset($ids[$id])));
        $page    = array_slice($ordered, $offset, $limit);
        $this->json([
            'total'  => count($ordered),
            'offset' => $offset,
            'items'  => (new PersonQuery($this->db, $this->treeId))->slim($page),
        ]);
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
            SELECT s.id, s.name, s.definition, s.shared, s.user_id, COALESCE(NULLIF(u.display_name, ''), u.username) AS owner
            FROM saved_searches s LEFT JOIN users u ON u.id = s.user_id
            WHERE s.tree_id = ? AND (s.user_id = ? OR s.shared = 1)
            ORDER BY s.name, s.id
        ");
        $stmt->execute([$this->treeId, $this->userId()]);
        $this->json(['items' => array_map(fn($s) => [
            'id' => (int) $s['id'], 'name' => $s['name'], 'definition' => json_decode($s['definition'], true),
            'shared' => (bool) $s['shared'], 'mine' => (int) $s['user_id'] === $this->userId(), 'owner' => $s['owner'],
        ], $stmt->fetchAll())]);
    }

    public function savedStore(): void
    {
        $data = $this->body();
        $name = $this->savedName($data);
        $def  = PersonFilter::normalize($data['definition'] ?? null);
        $this->db->prepare('INSERT INTO saved_searches (tree_id, user_id, name, definition, shared) VALUES (?, ?, ?, ?, ?)')
                 ->execute([$this->treeId, $this->userId(), $name, json_encode($def, JSON_UNESCAPED_UNICODE), empty($data['shared']) ? 0 : 1]);
        $this->json(['id' => (int) $this->db->lastInsertId(), 'name' => $name, 'definition' => $def, 'shared' => !empty($data['shared']), 'mine' => true], 201);
    }

    public function savedUpdate(int $id): void
    {
        $this->savedOwnOrFail($id);
        $data = $this->body();
        $set = []; $args = [];
        if (array_key_exists('name', $data))       { $set[] = 'name = ?';       $args[] = $this->savedName($data); }
        if (array_key_exists('definition', $data)) { $set[] = 'definition = ?'; $args[] = json_encode(PersonFilter::normalize($data['definition']), JSON_UNESCAPED_UNICODE); }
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

    private function savedOwnOrFail(int $id, bool $anyOwner = false): void
    {
        $stmt = $this->db->prepare('SELECT user_id FROM saved_searches WHERE id = ? AND tree_id = ?');
        $stmt->execute([$id, $this->treeId]);
        $row = $stmt->fetch();
        if (!$row) throw new HttpError(404, 'Gespeicherte Suche nicht gefunden');
        if (!$anyOwner && (int) $row['user_id'] !== $this->userId()) throw new HttpError(403, 'Nur eigene Suchen lassen sich ändern');
    }
}
