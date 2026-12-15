<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/MediaStore.php';
require_once __DIR__ . '/../lib/MediaLinks.php';
require_once __DIR__ . '/../lib/XmpRegions.php';

/** Mediathek eines Stammbaums: Bilder, Fotos, Dokumente (GEDCOM OBJE) */
class MediaController extends TreeScopedController
{
    private const MAX_BYTES   = 200 * 1024 * 1024;   // je Datei
    private const CHUNK_LIMIT = 4 * 1024 * 1024;     // je Upload-Stück (unter post_max_size)

    /** Filter der Mediathek → SQL-Bedingung auf mime_type */
    private const TYPE_FILTERS = [
        'image'    => "m.mime_type LIKE 'image/%'",
        'document' => "(m.mime_type = 'application/pdf' OR m.mime_type LIKE 'text/%' OR m.mime_type LIKE 'application/%')",
        'av'       => "(m.mime_type LIKE 'audio/%' OR m.mime_type LIKE 'video/%')",
    ];

    /** Anzahl der Verknüpfungen eines Mediums (für Liste und „nicht verknüpft“) */
    private const LINK_COUNT = '(SELECT COUNT(*) FROM person_media x WHERE x.media_id = m.id)
                              + (SELECT COUNT(*) FROM family_media x WHERE x.media_id = m.id)
                              + (SELECT COUNT(*) FROM event_media x WHERE x.media_id = m.id)
                              + (SELECT COUNT(*) FROM family_event_media x WHERE x.media_id = m.id)
                              + (SELECT COUNT(*) FROM source_media x WHERE x.media_id = m.id)
                              + (SELECT COUNT(*) FROM person_citation_media x WHERE x.media_id = m.id)
                              + (SELECT COUNT(*) FROM family_citation_media x WHERE x.media_id = m.id)
                              + (SELECT COUNT(*) FROM event_citation_media x WHERE x.media_id = m.id)
                              + (SELECT COUNT(*) FROM family_event_citation_media x WHERE x.media_id = m.id)
                              + (SELECT COUNT(*) FROM person_name_citation_media x WHERE x.media_id = m.id)';

    // GET /api/media/search?q=&type=image|document|av&unlinked=1&limit=&offset=
    public function search(): void
    {
        $limit  = max(1, min(200, (int) ($_GET['limit'] ?? 60)));
        $offset = max(0, (int) ($_GET['offset'] ?? 0));
        $where  = '';
        $params = [];
        foreach (array_slice(preg_split('/\s+/', trim((string) ($_GET['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY), 0, 6) as $tok) {
            $where   .= " AND CONCAT_WS(' ', m.title, m.original_name, m.file_ref, m.notes, m.media_date) LIKE ?";
            $params[] = '%' . addcslashes($tok, '%_\\') . '%';
        }
        if ($filter = self::TYPE_FILTERS[$_GET['type'] ?? ''] ?? null) $where .= " AND $filter";
        if (!empty($_GET['unlinked'])) $where .= ' AND (' . self::LINK_COUNT . ') = 0';
        if (!empty($_GET['missing']))  $where .= ' AND (m.file_name IS NULL OR EXISTS (SELECT 1 FROM media_files x WHERE x.media_id = m.id AND x.file_name IS NULL))';

        $where .= Privacy::mediaSql('m');   // Besucher: nichts von privaten Personen/Familien

        $count = $this->db->prepare("SELECT COUNT(*) FROM media m WHERE m.tree_id = ? $where");
        $count->execute([$this->treeId, ...$params]);

        $stmt = $this->db->prepare("
            SELECT m.id, m.title, m.original_name, m.mime_type, m.width, m.height, m.file_size, m.media_date, m.file_name, m.file_ref,
                   " . self::LINK_COUNT . " AS link_count
            FROM media m WHERE m.tree_id = ? $where
            ORDER BY m.id DESC
            LIMIT $limit OFFSET $offset
        ");
        $stmt->execute([$this->treeId, ...$params]);
        $this->json([
            'total' => (int) $count->fetchColumn(),
            'items' => array_map(fn($r) => [
                ...MediaLinks::item($r),
                'original_name' => $r['original_name'],
                'file_size'     => (int) $r['file_size'],
                'media_date'    => $r['media_date'],
                'link_count'    => (int) $r['link_count'],
            ], $stmt->fetchAll()),
        ]);
    }

    // GET /api/media/{id}  –  mit allen Stellen, an denen das Medium verwendet wird
    public function show(int $id, int $status = 200, array $extra = []): void
    {
        $m = $this->findOrFail($id);
        $this->json([...$this->present($m), 'files' => $this->extraFiles($id), 'links' => $this->links($id), 'file_regions' => $this->fileRegions($m),
                     'citations' => $this->citations($id), 'identifiers' => (new Identifiers($this->db))->fetch('media', [$id])[$id] ?? [],
                     ...$extra], $status);
    }

    /**
     * POST /api/media/upload?upload=<token>&chunk=<n>[&final=1&name=<Dateiname>]
     * Datei in Stücken als Roh-Body (wie der GEDCOM-Import), damit PHP-Limits keine Rolle spielen.
     * Mit final=1 wird das Medium angelegt; ist dieselbe Datei schon in der Mediathek, kommt diese zurück.
     */
    public function upload(): void
    {
        $this->collectGarbage();
        $token = $_GET['upload'] ?? '';
        $chunk = (int) ($_GET['chunk'] ?? -1);
        if (!preg_match('/^[a-f0-9]{32}$/', $token) || $chunk < 0) {
            $this->json(['error' => 'Ungültige Upload-Parameter'], 400); return;
        }
        $file = sys_get_temp_dir() . "/avunculus-media-$token";
        $body = file_get_contents('php://input');
        if (strlen($body) > self::CHUNK_LIMIT) { $this->json(['error' => 'Upload-Stück zu groß'], 413); return; }
        if ($chunk > 0 && !is_file($file)) {
            $this->json(['error' => 'Upload unvollständig – bitte erneut versuchen'], 409); return;
        }
        file_put_contents($file, $body, $chunk === 0 ? 0 : FILE_APPEND);
        if (filesize($file) > self::MAX_BYTES) {
            @unlink($file);
            $this->json(['error' => 'Die Datei ist zu groß (max. 200 MB).'], 413); return;
        }
        if (empty($_GET['final'])) { $this->json(['received' => filesize($file)]); return; }

        $name = mb_substr(basename(str_replace('\\', '/', trim((string) ($_GET['name'] ?? '')))), 0, 255) ?: 'Datei';
        if (filesize($file) === 0) { @unlink($file); $this->json(['error' => 'Die Datei ist leer.'], 422); return; }

        // weitere Datei eines Mediums: neu hinzufügen (add=1) oder einer fehlenden zuordnen (file=<ID>)
        if (($target = (int) ($_GET['media'] ?? 0)) && (!empty($_GET['add']) || !empty($_GET['file']))) {
            $this->findOrFail($target);
            try {
                if (!empty($_GET['add'])) {
                    $stored = MediaStore::store($this->treeId, $file, $name);
                    $order  = $this->db->prepare('SELECT COALESCE(MAX(sort_order) + 1, 0) FROM media_files WHERE media_id = ?');
                    $order->execute([$target]);
                    $this->db->prepare('INSERT INTO media_files (media_id, file_name, original_name, mime_type, file_size, width, height, checksum, sort_order)
                                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                             ->execute([$target, $stored['file_name'], $name, $stored['mime_type'], $stored['file_size'], $stored['width'],
                                        $stored['height'], $stored['checksum'], min(255, (int) $order->fetchColumn())]);
                } else {
                    $f = $this->extraFile($target, (int) $_GET['file']);
                    if ($f['file_name'] !== null) { @unlink($file); throw new HttpError(409, 'Diese Datei des Mediums ist schon vorhanden.'); }
                    MediaStore::attach($this->db, $this->treeId, (int) $f['id'], $file, $name, true, 'media_files');
                }
            } catch (\Throwable $e) {
                MediaStore::discardWritten();
                @unlink($file);
                throw $e;
            }
            $this->show($target);
            return;
        }

        // Datei für ein Medium ohne Datei (Import): dem Medium zuordnen
        if ($target = (int) ($_GET['media'] ?? 0)) {
            $m = $this->findOrFail($target);
            if ($m['file_name'] !== null) { @unlink($file); throw new HttpError(409, 'Das Medium hat schon eine Datei.'); }
            if ($other = $this->findByChecksum(sha1_file($file))) {
                @unlink($file);
                throw new HttpError(409, 'Diese Datei ist schon als Medium „' . ($other['title'] ?: $other['original_name'] ?: '#' . $other['id'])
                                         . '“ in der Mediathek.');
            }
            try {
                MediaStore::attach($this->db, $this->treeId, $target, $file, $name);
            } catch (\Throwable $e) {
                MediaStore::discardWritten();
                throw $e;
            }
            $this->show($target);
            return;
        }

        // Dieselbe Datei gibt es schon → vorhandenes Medium verwenden
        $existing = $this->findByChecksum(sha1_file($file));
        if ($existing) {
            @unlink($file);
            $this->json([...$this->present($existing), 'duplicate' => true]);
            return;
        }
        $id = $this->create($file, $name, pathinfo($name, PATHINFO_FILENAME));
        $this->show($id, 201);
    }

    /**
     * POST /api/media/attach-missing  –  Dateien für Medien ohne Datei im Ordner data/import suchen (samt Unterordnern,
     * über das Pfadende wie beim Import) und zuordnen; die Dateien werden kopiert. Antwort: { attached, missing, duplicates }
     * (duplicates: die Datei gibt es schon als anderes Medium).
     */
    public function attachMissing(): void
    {
        $dir = TreeController::importDir();
        if (!is_dir($dir)) throw new HttpError(404, 'Der Ordner data/import existiert nicht.');
        $stmt = $this->db->prepare('SELECT id, file_ref FROM media WHERE tree_id = ? AND file_name IS NULL AND file_ref IS NOT NULL ORDER BY id');
        $stmt->execute([$this->treeId]);
        $out   = ['attached' => 0, 'missing' => 0, 'duplicates' => 0];
        $index = null;
        foreach ($stmt->fetchAll() as $m) {
            if (MediaStore::isUrl($m['file_ref'])) continue;
            $index ??= MediaStore::indexDir($dir);
            $src = MediaStore::lookupPath($index, $m['file_ref']);
            if ($src === null) { $out['missing']++; continue; }
            if ($this->findByChecksum(sha1_file($src))) { $out['duplicates']++; continue; }
            MediaStore::attach($this->db, $this->treeId, (int) $m['id'], $src, basename($src), false);
            $out['attached']++;
        }
        // weitere Dateien der Medien
        $stmt = $this->db->prepare('SELECT f.id, f.file_ref FROM media_files f JOIN media m ON m.id = f.media_id
                                    WHERE m.tree_id = ? AND f.file_name IS NULL AND f.file_ref IS NOT NULL ORDER BY f.id');
        $stmt->execute([$this->treeId]);
        foreach ($stmt->fetchAll() as $f) {
            if (MediaStore::isUrl($f['file_ref'])) continue;
            $index ??= MediaStore::indexDir($dir);
            $src = MediaStore::lookupPath($index, $f['file_ref']);
            if ($src === null) { $out['missing']++; continue; }
            MediaStore::attach($this->db, $this->treeId, (int) $f['id'], $src, basename($src), false, 'media_files');
            $out['attached']++;
        }
        $this->json($out);
    }

    // PUT /api/media/{id}  –  body: { title, media_date, notes, media_type?, citations?, identifiers?, files? }
    // files: weitere Dateien in Reihenfolge, je { id, title, media_type } – fehlende werden entfernt (samt Datei)
    public function update(int $id): void
    {
        $this->findOrFail($id);
        $data = $this->body();
        $str  = fn(string $k, int $max) => ($v = trim((string) ($data[$k] ?? ''))) !== '' ? mb_substr($v, 0, $max) : null;
        $date = $str('media_date', 100);
        if ($date !== null) {
            $date = GedcomDate::normalize($date);
            if (!GedcomDate::isValid($date)) {
                $this->json(['errors' => ['media_date' => 'Ungültiges GEDCOM-Datum']], 422); return;
            }
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE media SET title = ?, media_date = ?, notes = ? WHERE id = ?')
                ->execute([$str('title', 300), $date, $str('notes', 65000), $id]);
            if (array_key_exists('media_type', $data)) {
                $type = in_array($data['media_type'], GedcomTags::MEDIA_TYPES, true) ? $data['media_type'] : null;
                $this->db->prepare('UPDATE media SET media_type = ? WHERE id = ?')->execute([$type, $id]);
            }
            if (array_key_exists('citations', $data)) $this->saveCitations($id, (array) $data['citations']);
            if (array_key_exists('identifiers', $data)) (new Identifiers($this->db))->save('media', $id, $data['identifiers']);
            $removed = array_key_exists('files', $data) ? $this->saveFiles($id, (array) $data['files']) : [];
            $this->db->commit();
            foreach ($removed as $fileName) MediaStore::delete($this->treeId, $fileName);
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->show($id);
    }

    // DELETE /api/media/{id}  –  Datei und alle Verknüpfungen
    public function destroy(int $id): void
    {
        $m = $this->findOrFail($id);
        $extra = $this->db->prepare('SELECT file_name FROM media_files WHERE media_id = ? AND file_name IS NOT NULL');
        $extra->execute([$id]);
        $extra = $extra->fetchAll(PDO::FETCH_COLUMN);
        $this->db->prepare('DELETE FROM media WHERE id = ?')->execute([$id]);
        if ($m['file_name'] !== null) MediaStore::delete($this->treeId, $m['file_name']);
        foreach ($extra as $fileName) MediaStore::delete($this->treeId, $fileName);
        http_response_code(204);
    }

    // GET /api/media/{id}/file[?download=1][&f=<ID einer weiteren Datei>]
    public function file(int $id): void
    {
        $m    = $this->fileRow($id);
        if ($m['file_name'] === null) { $this->json(['error' => 'Zu diesem Medium gibt es keine Datei.'], 404); return; }
        $path = MediaStore::path($this->treeId, $m['file_name']);
        if (!is_file($path)) { $this->json(['error' => 'Die Datei fehlt im Medienordner.'], 404); return; }

        // Nur sicher darstellbare Typen im Browser öffnen, alles andere herunterladen
        $inline = empty($_GET['download']) && preg_match('#^(image/(jpeg|png|gif|webp|bmp)|application/pdf|audio/|video/|text/plain)#', $m['mime_type']);
        $name   = $this->downloadName($m);
        $ascii  = preg_replace('/[^A-Za-z0-9 ._-]/', '_', $name);
        $this->sendFile($path, $m['mime_type'], $m['checksum'], ($inline ? 'inline' : 'attachment')
            . "; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($name));
    }

    // GET /api/media/{id}/thumb[?crop=l,t,w,h][&f=<ID einer weiteren Datei>]  –  verkleinertes JPEG, auf Wunsch nur
    // ein Ausschnitt (Anteile 0–1); 404, wenn es keins gibt (Frontend zeigt dann ein Symbol)
    public function thumb(int $id): void
    {
        $m    = $this->fileRow($id);
        $crop = null;
        if (isset($_GET['crop'])) {
            $p = explode(',', (string) $_GET['crop']);
            $crop = count($p) === 4 ? MediaLinks::normalizeCrop(array_combine(['left', 'top', 'width', 'height'], $p)) : null;
        }
        $thumb = $m['file_name'] !== null ? MediaStore::thumb($this->treeId, $m['file_name'], $m['mime_type'], $crop) : null;
        if (!$thumb) { $this->json(['error' => 'Kein Vorschaubild'], 404); return; }
        $this->sendFile($thumb, 'image/jpeg', $m['checksum'] . '-t' . ($crop ? '-' . md5(basename($thumb)) : ''), 'inline');
    }

    /**
     * PUT /api/media/{id}/region  { person_id, crop: {left, top, width, height, shape} | null, link?: true }
     * Ausschnitt einer verknüpften Person auf diesem Bild setzen oder entfernen; mit link verknüpft es die
     * Person erst (Vorschlag aus der Bilddatei – wird ihr Hauptbild, wenn sie noch keins hat).
     * Bei JPEG kommen die Markierungen danach auch in die Datei (XMP, siehe XmpRegions).
     * Antwort: das Medium wie bei show, dazu file_written (true/false; null = Dateityp kann es nicht).
     */
    public function region(int $id): void
    {
        $this->findOrFail($id);
        $b        = $this->body();
        $personId = (int) ($b['person_id'] ?? 0);
        $crop     = $b['crop'] ?? null;
        if ($crop !== null && !MediaLinks::normalizeCrop($crop)) throw new HttpError(422, 'Ungültiger Ausschnitt');
        if (!$this->inTree('persons', $personId)) throw new HttpError(404, 'Person nicht gefunden');
        $links = new MediaLinks($this->db, $this->treeId);
        if (!empty($b['link'])) $links->append('person', $personId, [['id' => $id, 'is_primary' => true]]);
        if (!$links->setCrop($id, $personId, $crop)) throw new HttpError(404, 'Die Person ist mit diesem Medium nicht verknüpft.');
        $this->show($id, 200, ['file_written' => $this->writeRegions($id)]);
    }

    /**
     * Markierungen aus Avunculus in die Bilddatei schreiben (nur JPEG); danach Größe und Prüfsumme
     * neu, Vorschläge aus der Datei neu lesen. null = Dateityp kann es nicht, false = fehlgeschlagen
     * (Datei unverändert, z. B. schreibgeschützt).
     */
    private function writeRegions(int $id): ?bool
    {
        $m = $this->findOrFail($id);
        if ($m['file_name'] === null || !XmpRegions::canWrite($m['mime_type'])) return null;
        $path = MediaStore::path($this->treeId, $m['file_name']);
        if (!is_file($path) || !is_writable($path) || !is_writable(dirname($path))) return false;

        $stmt = $this->db->prepare("
            SELECT pm.person_id, pm.crop_left, pm.crop_top, pm.crop_width, pm.crop_height, pm.crop_shape,
                   (SELECT CONCAT_WS(' ', NULLIF(n.given_name, ''), NULLIF(n.surname_prefix, ''), NULLIF(n.surname, ''))
                    FROM person_names n WHERE n.person_id = pm.person_id ORDER BY n.sort_order, n.id LIMIT 1) AS name
            FROM person_media pm WHERE pm.media_id = ? AND pm.crop_width IS NOT NULL ORDER BY pm.sort_order, pm.id");
        $stmt->execute([$id]);
        $ours = array_map(fn($r) => ['person_id' => (int) $r['person_id'], 'name' => (string) $r['name'],
                                     'crop' => MediaLinks::cropFromRow($r)], $stmt->fetchAll());

        [$w, $h] = MediaStore::orientedSize($path, $m['mime_type'], $m['width'] !== null ? (int) $m['width'] : null,
                                            $m['height'] !== null ? (int) $m['height'] : null);
        if (!$w || !$h) return false;
        try {
            if (!XmpRegions::write($path, $ours, $w, $h)) return $ours ? false : true;
        } catch (\Throwable $e) {
            error_log('[Avunculus] Markierungen nicht in die Datei geschrieben: ' . $e->getMessage());
            return false;
        }
        clearstatcache(true, $path);
        $this->db->prepare('UPDATE media SET file_size = ?, checksum = ?, file_regions = NULL WHERE id = ?')
                 ->execute([filesize($path), sha1_file($path), $id]);
        return true;
    }

    /**
     * In der Datei markierte Personen, die noch keiner verknüpften Person zugeordnet sind (Vorschläge).
     * Beim ersten Abruf aus der Datei gelesen und gemerkt. Besucher sehen keine (Namen Lebender).
     * @return list<array{name: string, crop: array}>
     */
    private function fileRegions(array $m): array
    {
        if (Privacy::active() || $m['file_name'] === null || !str_starts_with($m['mime_type'], 'image/')) return [];
        $regions = $m['file_regions'] !== null ? (json_decode($m['file_regions'], true) ?: []) : null;
        if ($regions === null) {
            $regions = XmpRegions::read(MediaStore::path($this->treeId, $m['file_name']));
            $this->db->prepare('UPDATE media SET file_regions = ?, updated_at = updated_at WHERE id = ?')
                     ->execute([json_encode($regions, JSON_UNESCAPED_UNICODE), $m['id']]);
        }
        // Eigene Markierungen (avu:PersonId) dieses Bilds sind schon da
        $stmt = $this->db->prepare('SELECT person_id FROM person_media WHERE media_id = ?');
        $stmt->execute([$m['id']]);
        $linked = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
        return array_values(array_map(fn($r) => ['name' => $r['name'], 'crop' => $r['crop']],
            array_filter($regions, fn($r) => !isset($linked[(int) ($r['person_id'] ?? 0)]))));
    }

    // -------------------------------------------------------------------------

    /** Medium aus einer Datei anlegen (Upload); liefert die ID */
    private function create(string $file, string $originalName, ?string $title): int
    {
        $stored = MediaStore::store($this->treeId, $file, $originalName);
        try {
            $this->db->prepare('
                INSERT INTO media (tree_id, title, file_name, original_name, mime_type, file_size, width, height, checksum)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ')->execute([$this->treeId, $title ? mb_substr($title, 0, 300) : null, $stored['file_name'], $originalName,
                         $stored['mime_type'], $stored['file_size'], $stored['width'], $stored['height'], $stored['checksum']]);
        } catch (\Throwable $e) {
            MediaStore::discardWritten();
            throw $e;
        }
        return (int) $this->db->lastInsertId();
    }

    /** Weitere Dateien eines Mediums für die Anzeige */
    private function extraFiles(int $mediaId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM media_files WHERE media_id = ? ORDER BY sort_order, id');
        $stmt->execute([$mediaId]);
        return array_map(fn($f) => [
            'id' => (int) $f['id'], 'title' => $f['title'], 'original_name' => $f['original_name'], 'file_ref' => $f['file_ref'],
            'mime_type' => $f['mime_type'], 'media_type' => $f['media_type'], 'file_size' => (int) $f['file_size'],
            'width' => $f['width'] !== null ? (int) $f['width'] : null, 'height' => $f['height'] !== null ? (int) $f['height'] : null,
            'has_thumb' => $f['file_name'] !== null && MediaStore::canThumb($f['mime_type']), ...MediaLinks::fileState($f),
        ], $stmt->fetchAll());
    }

    private function extraFile(int $mediaId, int $fileId): array
    {
        return $this->rowOrFail('SELECT * FROM media_files WHERE id = ? AND media_id = ?', [$fileId, $mediaId], 'Datei nicht gefunden');
    }

    /** Medium bzw. (mit ?f=) eine seiner weiteren Dateien – für Datei und Vorschaubild */
    private function fileRow(int $id): array
    {
        $m = $this->findOrFail($id);
        if (!($fid = (int) ($_GET['f'] ?? 0))) return $m;
        $f = $this->extraFile($id, $fid);
        return [...$f, 'id' => $m['id'], 'title' => $f['title'] ?: $m['title'], 'file_id' => $fid];
    }

    /** Weitere Dateien: Titel, Art und Reihenfolge übernehmen, nicht genannte entfernen; liefert deren Dateinamen */
    private function saveFiles(int $mediaId, array $files): array
    {
        $keep = [];
        $upd  = $this->db->prepare('UPDATE media_files SET title = ?, media_type = ?, sort_order = ? WHERE id = ? AND media_id = ?');
        foreach (array_values($files) as $i => $f) {
            if (!is_array($f) || !($fid = (int) ($f['id'] ?? 0))) continue;
            $title = is_scalar($f['title'] ?? null) && ($t = trim((string) $f['title'])) !== '' ? mb_substr($t, 0, 300) : null;
            $type  = in_array($f['media_type'] ?? null, GedcomTags::MEDIA_TYPES, true) ? $f['media_type'] : null;
            $upd->execute([$title, $type, min($i, 255), $fid, $mediaId]);
            $keep[] = $fid;
        }
        $cond = $keep ? ' AND id NOT IN (' . implode(',', $keep) . ')' : '';
        $gone = $this->db->prepare("SELECT file_name FROM media_files WHERE media_id = ?$cond AND file_name IS NOT NULL");
        $gone->execute([$mediaId]);
        $names = $gone->fetchAll(PDO::FETCH_COLUMN);
        $this->db->prepare("DELETE FROM media_files WHERE media_id = ?$cond")->execute([$mediaId]);
        return $names;
    }

    private function findByChecksum(string $checksum): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM media WHERE tree_id = ? AND checksum = ? ORDER BY id LIMIT 1');
        $stmt->execute([$this->treeId, $checksum]);
        return $stmt->fetch() ?: null;
    }

    private function findOrFail(int $id): array
    {
        return $this->rowOrFail('SELECT * FROM media m WHERE m.id = ? AND m.tree_id = ?' . Privacy::mediaSql('m'),
                                [$id, $this->treeId], 'Medium nicht gefunden');
    }

    private function present(array $m): array
    {
        return [
            ...MediaLinks::item($m),
            'title'         => $m['title'],
            'original_name' => $m['original_name'],
            'file_size'     => (int) $m['file_size'],
            'media_date'    => $m['media_date'],
            'media_type'    => $m['media_type'],
            'notes'         => $m['notes'],
            'created_at'    => $m['created_at'],
            'has_thumb'     => $m['file_name'] !== null && MediaStore::canThumb($m['mime_type']),
            'file_ref'      => $m['file_ref'],
        ];
    }

    /** Quellenangaben zum Medium (OBJE.SOUR), mit Titel der Quelle */
    private function citations(int $mediaId): array
    {
        $stmt = $this->db->prepare('SELECT c.*, s.title AS source_title, s.abbreviation AS source_abbreviation
                                    FROM media_citations c LEFT JOIN sources s ON s.id = c.source_id
                                    WHERE c.media_id = ? ORDER BY c.sort_order, c.id');
        $stmt->execute([$mediaId]);
        return array_map(fn($c) => [
            'id'                  => (int) $c['id'],
            'source_id'           => $c['source_id'] !== null ? (int) $c['source_id'] : null,
            'page'                => $c['page'],
            'transcription'       => $c['transcription'],
            'url'                 => $c['url'],
            ...GedcomTags::citationDetailsOf($c),
            'quality'             => $c['quality'] !== null ? (int) $c['quality'] : null,
            'source_title'        => $c['source_title'],
            'source_abbreviation' => $c['source_abbreviation'],
        ], $stmt->fetchAll());
    }

    /** Quellenangaben abgleichen (siehe RowSync); nur Quellen aus diesem Baum, leere entfallen */
    private function saveCitations(int $mediaId, array $citations): void
    {
        $sync  = new RowSync($this->db, 'media_citations', 'media_id', $mediaId);
        $order = 0;
        foreach ($citations as $c) {
            if (!is_array($c)) continue;
            $str      = fn(string $k, int $max) => is_scalar($c[$k] ?? null) && ($v = trim((string) $c[$k])) !== '' ? mb_substr($v, 0, $max) : null;
            $sourceId = (int) ($c['source_id'] ?? 0);
            $sourceId = $sourceId > 0 && $this->inTree('sources', $sourceId) ? $sourceId : null;
            $row = ['source_id' => $sourceId, 'page' => $str('page', 250), 'transcription' => $str('transcription', 65000),
                    'url' => $str('url', 500), ...GedcomTags::citationDetails($c)];
            if (!array_filter($row)) continue;
            $sync->save($c['id'] ?? null, [...$row, 'quality' => PersonController::quality($c['quality'] ?? null), 'sort_order' => min($order++, 255)]);
        }
        $sync->deleteRest();
    }

    /** Dateiname für den Download: Titel bzw. ursprünglicher Name mit passender Endung */
    private function downloadName(array $m): string
    {
        $ext  = pathinfo($m['file_name'], PATHINFO_EXTENSION);
        $base = $m['original_name'] ?: ($m['title'] ?: 'medium-' . $m['id']);
        return strtolower(pathinfo($base, PATHINFO_EXTENSION)) === strtolower($ext) ? $base : "$base.$ext";
    }

    /** Wo wird das Medium verwendet? Personen, Ereignisse, Familien, Familienereignisse, Quellen – auch über Quellenangaben */
    private function links(int $mediaId): array
    {
        $personName = fn(string $pid) => "(SELECT CONCAT_WS(', ', NULLIF(TRIM(CONCAT_WS(' ', n.surname_prefix, n.surname)), ''), n.given_name)
                                           FROM person_names n WHERE n.person_id = $pid ORDER BY n.sort_order, n.id LIMIT 1)";
        $partners   = fn(string $fid) => "(SELECT GROUP_CONCAT(CONCAT_WS(' ', n.given_name, n.surname_prefix, n.surname)
                                                  ORDER BY FIELD(fm.role, 'HUSB', 'WIFE') SEPARATOR ' & ')
                                           FROM family_members fm JOIN person_names n ON n.id = (
                                               SELECT id FROM person_names WHERE person_id = fm.person_id ORDER BY sort_order, id LIMIT 1)
                                           WHERE fm.family_id = $fid AND fm.role IN ('HUSB', 'WIFE'))";
        $noCrop  = 'NULL, NULL, NULL, NULL, NULL';
        $queries = [
            'person'       => "SELECT 'person' AS kind, l.person_id AS target_id, l.is_primary, NULL AS event_type, NULL AS event_date,
                                      p.sex, {$personName('l.person_id')} AS label,
                                      l.crop_left, l.crop_top, l.crop_width, l.crop_height, l.crop_shape, 0 AS citation
                               FROM person_media l JOIN persons p ON p.id = l.person_id WHERE l.media_id = ?",
            'event'        => "SELECT 'event', e.person_id, 0, e.event_type, e.event_date, p.sex, {$personName('e.person_id')}, $noCrop, 0
                               FROM event_media l JOIN person_events e ON e.id = l.event_id JOIN persons p ON p.id = e.person_id
                               WHERE l.media_id = ?",
            'family'       => "SELECT 'family', l.family_id, 0, NULL, NULL, NULL, {$partners('l.family_id')}, $noCrop, 0
                               FROM family_media l WHERE l.media_id = ?",
            'family_event' => "SELECT 'family_event', e.family_id, 0, e.event_type, e.event_date, NULL, {$partners('e.family_id')}, $noCrop, 0
                               FROM family_event_media l JOIN family_events e ON e.id = l.event_id WHERE l.media_id = ?",
            'source'       => "SELECT 'source', s.id, 0, NULL, NULL, NULL, s.title, $noCrop, 0
                               FROM source_media l JOIN sources s ON s.id = l.source_id WHERE l.media_id = ?",
            // an einer Quellenangabe: angezeigt wie Person/Ereignis/Familie, mit Hinweis „Quellenangabe“
            'person_citation'       => "SELECT 'person', c.person_id, 0, NULL, NULL, p.sex, {$personName('c.person_id')}, $noCrop, 1
                                        FROM person_citation_media l JOIN person_citations c ON c.id = l.citation_id
                                        JOIN persons p ON p.id = c.person_id WHERE l.media_id = ?",
            'event_citation'        => "SELECT 'event', e.person_id, 0, e.event_type, e.event_date, p.sex, {$personName('e.person_id')}, $noCrop, 1
                                        FROM event_citation_media l JOIN event_citations c ON c.id = l.citation_id
                                        JOIN person_events e ON e.id = c.event_id JOIN persons p ON p.id = e.person_id
                                        WHERE l.media_id = ?",
            'family_citation'       => "SELECT 'family', c.family_id, 0, NULL, NULL, NULL, {$partners('c.family_id')}, $noCrop, 1
                                        FROM family_citation_media l JOIN family_citations c ON c.id = l.citation_id WHERE l.media_id = ?",
            'family_event_citation' => "SELECT 'family_event', e.family_id, 0, e.event_type, e.event_date, NULL, {$partners('e.family_id')}, $noCrop, 1
                                        FROM family_event_citation_media l JOIN family_event_citations c ON c.id = l.citation_id
                                        JOIN family_events e ON e.id = c.event_id WHERE l.media_id = ?",
            'person_name_citation'  => "SELECT 'person', n.person_id, 0, NULL, NULL, p.sex, {$personName('n.person_id')}, $noCrop, 1
                                        FROM person_name_citation_media l JOIN person_name_citations c ON c.id = l.citation_id
                                        JOIN person_names n ON n.id = c.name_id JOIN persons p ON p.id = n.person_id WHERE l.media_id = ?",
        ];
        $stmt = $this->db->prepare(implode("\nUNION ALL\n", $queries));
        $stmt->execute(array_fill(0, count($queries), $mediaId));
        return array_map(fn($r) => [
            'kind'       => $r['kind'],
            'target_id'  => (int) $r['target_id'],
            'label'      => $r['label'] ?: '–',
            'sex'        => $r['sex'],
            'event_type' => $r['event_type'],
            'event_date' => $r['event_date'],
            'is_primary' => (bool) $r['is_primary'],
            'citation'   => (bool) $r['citation'],
            'crop'       => $r['kind'] === 'person' && !$r['citation'] ? MediaLinks::cropFromRow($r) : null,
        ], $stmt->fetchAll());
    }

    private function sendFile(string $path, string $mime, string $etag, string $disposition): void
    {
        $etag = '"' . $etag . '"';
        header_remove('Content-Type');
        header('Cache-Control: private, max-age=86400');
        header("ETag: $etag");
        header('X-Content-Type-Options: nosniff');
        // Skripte in hochgeladenen Dateien (z. B. SVG/HTML) nie im Kontext der App ausführen;
        // der PDF-Betrachter des Browsers funktioniert mit „sandbox“ nicht, er ist selbst abgeschottet
        if ($mime !== 'application/pdf') header("Content-Security-Policy: sandbox; default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'");
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); return; }
        header("Content-Type: $mime");
        header('Content-Length: ' . filesize($path));
        header("Content-Disposition: $disposition");
        readfile($path);
    }

    /** Liegengebliebene Upload-Stücke nach 24 Stunden entfernen */
    private function collectGarbage(): void
    {
        foreach (glob(sys_get_temp_dir() . '/avunculus-media-*') ?: [] as $f) {
            if (filemtime($f) < time() - 86400) @unlink($f);
        }
    }
}
