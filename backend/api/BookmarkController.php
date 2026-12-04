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
            $found = $this->labels($type, $list);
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

    /** @return array<int, array{label: string, detail: ?string, sex: ?string}> */
    private function labels(string $type, array $ids): array
    {
        if (!$ids || !in_array($type, self::TYPES, true)) return [];
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        switch ($type) {
            case 'person':
                foreach ((new PersonQuery($this->db, $this->treeId))->slim($ids) as $p) {
                    $out[$p['id']] = ['label' => self::personName($p), 'detail' => self::lifeSpan($p), 'sex' => $p['sex']];
                }
                break;
            case 'family':
                $stmt = $this->db->prepare("SELECT f.id, fm.person_id FROM families f
                                            LEFT JOIN family_members fm ON fm.family_id = f.id AND fm.role IN ('HUSB', 'WIFE')
                                            WHERE f.tree_id = ? AND f.id IN ($in) ORDER BY f.id, fm.role");
                $stmt->execute([$this->treeId, ...$ids]);
                $partners = [];
                foreach ($stmt->fetchAll() as $r) {
                    $partners[(int) $r['id']] ??= [];
                    if ($r['person_id'] !== null) $partners[(int) $r['id']][] = (int) $r['person_id'];
                }
                $people = [];
                foreach ((new PersonQuery($this->db, $this->treeId))->slim(array_merge([], ...array_values($partners))) as $p) $people[$p['id']] = $p;
                foreach ($partners as $fid => $pids) {
                    $names = array_map(fn($pid) => isset($people[$pid]) ? self::personName($people[$pid]) : '–', $pids);
                    $out[$fid] = ['label' => implode(' + ', $names) ?: '#' . $fid, 'detail' => null, 'sex' => null];
                }
                break;
            case 'place':
                $stmt = $this->db->prepare("SELECT id, name, full_name FROM places WHERE id IN ($in)");
                $stmt->execute($ids);
                foreach ($stmt->fetchAll() as $r) {
                    $rest = trim(mb_substr((string) $r['full_name'], mb_strlen((string) $r['name'])), ', ');
                    $out[(int) $r['id']] = ['label' => $r['name'], 'detail' => $rest !== '' ? $rest : null, 'sex' => null];
                }
                break;
            default:
                [$table, $label, $detail] = match ($type) {
                    'source'     => ['sources', 'title', 'abbreviation'],
                    'repository' => ['repositories', 'name', 'NULL'],
                    'media'      => ['media', "COALESCE(NULLIF(title, ''), original_name, file_name)", 'NULL'],
                };
                $stmt = $this->db->prepare("SELECT id, $label AS label, $detail AS detail FROM $table WHERE tree_id = ? AND id IN ($in)");
                $stmt->execute([$this->treeId, ...$ids]);
                foreach ($stmt->fetchAll() as $r) $out[(int) $r['id']] = ['label' => (string) $r['label'], 'detail' => $r['detail'], 'sex' => null];
        }
        return $out;
    }

    /** „Nachname, Vorname“ wie in der Personenliste */
    private static function personName(array $p): string
    {
        $surname = trim(($p['surname_prefix'] ?? '') . ' ' . ($p['surname'] ?? ''));
        if ($surname === '' && !empty($p['alt_surname'])) return trim(($p['given_name'] ?: '–') . ' (' . $p['alt_surname'] . ')');
        return implode(', ', array_filter([$surname, $p['given_name'] ?? ''], fn($v) => $v !== '')) ?: '–';
    }

    private static function lifeSpan(array $p): ?string
    {
        $b = GedcomDate::extractYear((string) ($p['birth_date'] ?? ''));
        $d = GedcomDate::extractYear((string) ($p['death_date'] ?? ''));
        return match (true) { $b && $d => "$b – $d", (bool) $b => "* $b", (bool) $d => "† $d", default => null };
    }
}
