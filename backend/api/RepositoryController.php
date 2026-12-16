<?php

declare(strict_types=1);

/** Archive / Aufbewahrungsorte (GEDCOM REPO) eines Stammbaums */
class RepositoryController extends TreeScopedController
{
    private const FIELDS = [
        'name' => 300, 'address' => 65000, 'postal_code' => 20, 'city' => 120, 'state' => 120, 'country' => 120,
        'phone' => 60, 'email' => 200, 'fax' => 250, 'website' => 500, 'notes' => 65000,
    ];

    // GET /api/repositories  –  mit Anzahl der Quellen
    public function index(): void
    {
        $stmt = $this->db->prepare('
            SELECT r.*, (SELECT COUNT(*) FROM sources s WHERE s.repository_id = r.id
                          OR EXISTS (SELECT 1 FROM source_repositories x WHERE x.source_id = s.id AND x.repository_id = r.id)) AS source_count
            FROM repositories r
            WHERE r.tree_id = ?
            ORDER BY r.name
        ');
        $stmt->execute([$this->treeId]);
        $this->json(array_map(fn($r) => [...$r, 'id' => (int) $r['id'], 'source_count' => (int) $r['source_count']], $stmt->fetchAll()));
    }

    // GET /api/repositories/{id}  –  mit den Quellen, die dort aufbewahrt werden
    public function show(int $id, int $status = 200): void
    {
        $repo = $this->findOrFail($id);
        $stmt = $this->db->prepare('
            SELECT id, title, abbreviation, author, call_number, media_type
            FROM sources WHERE repository_id = ?
            UNION ALL
            SELECT s.id, s.title, s.abbreviation, s.author, x.call_number, x.media_type
            FROM source_repositories x JOIN sources s ON s.id = x.source_id WHERE x.repository_id = ?
            ORDER BY title, id
        ');
        $stmt->execute([$id, $id]);
        $repo['sources'] = array_map(fn($s) => [...$s, 'id' => (int) $s['id']], $stmt->fetchAll());
        $repo['identifiers'] = (new Identifiers($this->db))->fetch('repository', [$id])[$id] ?? [];
        $this->json($repo, $status);
    }

    public function store(): void
    {
        $data   = $this->body();
        $params = $this->params($data);
        if ($params === null) return;
        $cols = array_keys($params);
        $this->db->prepare('INSERT INTO repositories (tree_id, ' . implode(', ', $cols) . ') VALUES (?, '
                         . implode(', ', array_fill(0, count($cols), '?')) . ')')
            ->execute([$this->treeId, ...array_values($params)]);
        $id = (int) $this->db->lastInsertId();
        if (array_key_exists('identifiers', $data)) (new Identifiers($this->db))->save('repository', $id, $data['identifiers']);
        $this->show($id, 201);
    }

    public function update(int $id): void
    {
        $this->findOrFail($id);
        $data   = $this->body();
        $params = $this->params($data);
        if ($params === null) return;
        $this->db->prepare('UPDATE repositories SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($params)))
                         . ' WHERE id = ?')
            ->execute([...array_values($params), $id]);
        if (array_key_exists('identifiers', $data)) (new Identifiers($this->db))->save('repository', $id, $data['identifiers']);
        $this->show($id);
    }

    // DELETE /api/repositories/{id}  –  Quellen bleiben erhalten, verlieren nur den Verweis
    public function destroy(int $id): void
    {
        $this->findOrFail($id);
        $this->db->prepare('DELETE FROM repositories WHERE id = ?')->execute([$id]);
        http_response_code(204);
    }

    // POST /api/repositories/{id}/merge  –  body: { target_id }; liefert das Zielarchiv.
    // Doppelt erfasstes Archiv: Quellen wandern zum Zielarchiv, dessen leere Angaben werden ergänzt
    // (Notizen angehängt), dann entfällt dieses Archiv.
    public function merge(int $id): void
    {
        $src    = $this->findOrFail($id);
        $target = (int) ($this->body()['target_id'] ?? 0);
        if ($target === $id) { $this->json(['error' => 'Ein Archiv kann nicht mit sich selbst zusammengeführt werden.'], 422); return; }
        $dst = $this->findOrFail($target);

        $set = [];
        foreach (array_keys(self::FIELDS) as $f) {
            if ($f === 'name') continue;
            $set[$f] = match (true) {
                ($src[$f] ?? '') === '' || $src[$f] === $dst[$f] => $dst[$f],
                ($dst[$f] ?? '') === ''                          => $src[$f],
                $f === 'notes'                                   => $dst[$f] . "\n\n" . $src[$f],
                default                                          => $dst[$f],
            };
        }
        $this->db->beginTransaction();
        try {
            (new Identifiers($this->db))->move('repository', $id, $target);
            foreach ([['sources', 'repository_id'], ['source_repositories', 'repository_id'], ['tasks', 'repository_id'],
                      ...Modules::references('repositories')] as [$table, $col]) {
                $this->db->prepare("UPDATE $table SET $col = ? WHERE $col = ?")->execute([$target, $id]);
            }
            $this->db->prepare('UPDATE repositories SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($set)))
                             . ' WHERE id = ?')->execute([...array_values($set), $target]);
            $this->db->prepare('DELETE FROM repositories WHERE id = ?')->execute([$id]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->show($target);
    }

    // -------------------------------------------------------------------------

    private function findOrFail(int $id): array
    {
        $repo = $this->rowOrFail('SELECT * FROM repositories WHERE id = ? AND tree_id = ?', [$id, $this->treeId], 'Archiv nicht gefunden');
        return [...$repo, 'id' => (int) $repo['id']];
    }

    /** Validiert die Eingaben; bei Fehlern 422 und null */
    private function params(array $data): ?array
    {
        $out = [];
        foreach (self::FIELDS as $field => $max) {
            $v = trim((string) ($data[$field] ?? ''));
            $out[$field] = $v !== '' ? mb_substr($v, 0, $max) : null;
        }
        if ($out['name'] === null) {
            $this->json(['errors' => ['name' => 'Name ist erforderlich']], 422);
            return null;
        }
        return $out;
    }
}
