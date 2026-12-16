<?php

declare(strict_types=1);

/**
 * Lesezeichen: Datensätze, die sich der angemeldete Benutzer im aktuellen Stammbaum merkt (Tabelle bookmarks).
 *
 * GET  /bookmarks                         → { items }
 * POST /bookmarks  { type, id, on }       → setzen (on = true) oder entfernen; Antwort wie GET
 *
 * items: [{ type, id, label, detail, sex }] – nach Art und Bezeichnung geordnet. Lesezeichen auf gelöschte
 * Datensätze entfallen dabei. Orte gelten für alle Stammbäume, ihr Lesezeichen trotzdem nur für diesen.
 */
final class BookmarkController extends TreeScopedController
{
    private const TYPES = ['person', 'family', 'source', 'repository', 'place', 'media'];
    /** Art → Tabelle mit tree_id (Orte haben keine) */
    private const TABLES = ['person' => 'persons', 'family' => 'families', 'source' => 'sources',
                            'repository' => 'repositories', 'media' => 'media'];

    public function index(): void
    {
        $this->json(['items' => $this->items()]);
    }

    public function toggle(): void
    {
        $data = $this->body();
        $type = (string) ($data['type'] ?? '');
        $id   = (int) ($data['id'] ?? 0);
        if (!in_array($type, self::TYPES, true) || $id < 1) { $this->json(['error' => 'Ungültiges Lesezeichen'], 422); return; }

        if (!empty($data['on'])) {
            if (!$this->exists($type, $id)) { $this->json(['error' => 'Datensatz nicht gefunden'], 404); return; }
            $this->db->prepare('INSERT IGNORE INTO bookmarks (user_id, tree_id, entity_type, entity_id) VALUES (?, ?, ?, ?)')
                     ->execute([$this->userId(), $this->treeId, $type, $id]);
        } else {
            $this->db->prepare('DELETE FROM bookmarks WHERE user_id = ? AND tree_id = ? AND entity_type = ? AND entity_id = ?')
                     ->execute([$this->userId(), $this->treeId, $type, $id]);
        }
        $this->json(['items' => $this->items()]);
    }

    private function userId(): int
    {
        return (int) (Auth::user()['id'] ?? 0);
    }

    private function exists(string $type, int $id): bool
    {
        if ($type === 'place') {
            $stmt = $this->db->prepare('SELECT 1 FROM places WHERE id = ?');
            $stmt->execute([$id]);
            return (bool) $stmt->fetchColumn();
        }
        return $this->inTree(self::TABLES[$type], $id);
    }

    /** Lesezeichen mit Bezeichnung; solche auf gelöschte Datensätze werden dabei entfernt */
    private function items(): array
    {
        $stmt = $this->db->prepare('SELECT entity_type, entity_id FROM bookmarks WHERE user_id = ? AND tree_id = ?');
        $stmt->execute([$this->userId(), $this->treeId]);
        $ids = [];
        foreach ($stmt->fetchAll() as $r) $ids[$r['entity_type']][] = (int) $r['entity_id'];

        $items = [];
        foreach ($ids as $type => $list) {
            $found = (new RecordLabels($this->db, $this->treeId))->labels($type, $list);
            foreach ($list as $id) {
                if (isset($found[$id])) { $items[] = ['type' => $type, 'id' => $id, ...$found[$id]]; continue; }
                $this->db->prepare('DELETE FROM bookmarks WHERE user_id = ? AND tree_id = ? AND entity_type = ? AND entity_id = ?')
                         ->execute([$this->userId(), $this->treeId, $type, $id]);
            }
        }
        $order = array_flip(self::TYPES);
        usort($items, fn($a, $b) => [$order[$a['type']] ?? 99, mb_strtolower($a['label'])] <=> [$order[$b['type']] ?? 99, mb_strtolower($b['label'])]);
        return $items;
    }
}
