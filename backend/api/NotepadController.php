<?php

declare(strict_types=1);

/**
 * Notizblock in der Seitenleiste: Notizen des angemeldeten Benutzers im aktuellen Stammbaum (Tabelle user_notes),
 * dazu die Notizen anderer, die sie für alle Bearbeiter freigegeben haben (nur lesen).
 *
 * GET    /notepad                          → { items }   eigene zuerst, je neueste oben
 * POST   /notepad       { title, body, shared }  → Notiz (201)
 * PUT    /notepad/{id}  { title?, body?, shared? } → Notiz   (nur eigene)
 * DELETE /notepad/{id}                     → 204           (eigene; Admins auch fremde freigegebene)
 *
 * Notiz: { id, title, body, shared, mine, owner, updated_at }; body ist bereinigtes HTML (NoteHtml).
 */
final class NotepadController extends TreeScopedController
{
    private const SELECT = "SELECT n.id, n.title, n.body, n.shared, n.user_id, n.updated_at,
                                   COALESCE(NULLIF(u.display_name, ''), u.username) AS owner
                            FROM user_notes n LEFT JOIN users u ON u.id = n.user_id";

    public function index(): void
    {
        $stmt = $this->db->prepare(self::SELECT . ' WHERE n.tree_id = ? AND (n.user_id = ? OR n.shared = 1)
                                    ORDER BY n.user_id = ? DESC, n.created_at DESC, n.id DESC');
        $stmt->execute([$this->treeId, $this->userId(), $this->userId()]);
        $this->json(['items' => array_map($this->item(...), $stmt->fetchAll())]);
    }

    public function store(): void
    {
        $data = $this->body();
        $this->db->prepare('INSERT INTO user_notes (tree_id, user_id, title, body, shared) VALUES (?, ?, ?, ?, ?)')
                 ->execute([$this->treeId, $this->userId(), self::title($data['title'] ?? ''),
                            NoteHtml::clean((string) ($data['body'] ?? '')), empty($data['shared']) ? 0 : 1]);
        $this->json($this->fetch((int) $this->db->lastInsertId()), 201);
    }

    public function update(int $id): void
    {
        $this->ownOrFail($id);
        $data = $this->body();
        $set = []; $args = [];
        if (array_key_exists('title', $data))  { $set[] = 'title = ?';  $args[] = self::title($data['title']); }
        if (array_key_exists('body', $data))   { $set[] = 'body = ?';   $args[] = NoteHtml::clean((string) $data['body']); }
        if (array_key_exists('shared', $data)) { $set[] = 'shared = ?'; $args[] = $data['shared'] ? 1 : 0; }
        if ($set) $this->db->prepare('UPDATE user_notes SET ' . implode(', ', $set) . ' WHERE id = ?')->execute([...$args, $id]);
        $this->json($this->fetch($id));
    }

    public function destroy(int $id): void
    {
        $this->ownOrFail($id, Auth::user()['role'] === 'admin');
        $this->db->prepare('DELETE FROM user_notes WHERE id = ?')->execute([$id]);
        http_response_code(204);
    }

    private function userId(): int
    {
        return (int) (Auth::user()['id'] ?? 0);
    }

    private static function title(mixed $title): string
    {
        return mb_substr(trim((string) $title), 0, 200);
    }

    /** eigene Notiz dieses Baums (bzw. mit $sharedToo auch eine fremde freigegebene), sonst 404/403 */
    private function ownOrFail(int $id, bool $sharedToo = false): void
    {
        $stmt = $this->db->prepare('SELECT user_id, shared FROM user_notes WHERE id = ? AND tree_id = ?');
        $stmt->execute([$id, $this->treeId]);
        $row = $stmt->fetch();
        $mine = $row && (int) $row['user_id'] === $this->userId();
        if (!$row || (!$mine && !$row['shared'])) throw new HttpError(404, 'Notiz nicht gefunden');
        if (!$mine && !$sharedToo) throw new HttpError(403, 'Nur eigene Notizen lassen sich ändern');
    }

    private function fetch(int $id): array
    {
        $stmt = $this->db->prepare(self::SELECT . ' WHERE n.id = ?');
        $stmt->execute([$id]);
        return $this->item($stmt->fetch());
    }

    private function item(array $n): array
    {
        return ['id' => (int) $n['id'], 'title' => $n['title'], 'body' => $n['body'], 'shared' => (bool) $n['shared'],
                'mine' => (int) $n['user_id'] === $this->userId(), 'owner' => $n['owner'], 'updated_at' => $n['updated_at']];
    }
}
