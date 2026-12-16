<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/GedcomImporter.php';
require_once __DIR__ . '/../lib/GedcomExporter.php';
require_once __DIR__ . '/../lib/MediaStore.php';

class TreeController extends BaseController
{
    private const MAX_IMPORT_BYTES = 200 * 1024 * 1024;   // 200 MB – GEDCOM-Datei (wird ganz eingelesen)
    private const MAX_ZIP_BYTES    = 4 * 1024 * 1024 * 1024;   // 4 GB – ZIP samt Medien (werden gestreamt)
    private const CHUNK_LIMIT      = 4 * 1024 * 1024;     // je Upload-Stück (unter post_max_size)

    // GET /api/trees  –  Besucher sehen nur öffentliche Bäume
    public function index(): void
    {
        $trees = $this->fetchTrees();
        if (Auth::isGuest()) $trees = array_values(array_filter($trees, fn($t) => $t['is_public']));
        $this->json($trees);
    }

    // POST /api/trees  –  body: { name }
    public function store(): void
    {
        $name = $this->validName($this->body()['name'] ?? '');
        if ($name === null) return;

        $this->db->prepare('INSERT INTO trees (name) VALUES (?)')->execute([$name]);
        $this->json($this->fetchTrees((int) $this->db->lastInsertId())[0], 201);
    }

    // PUT /api/trees/{id}  –  body: { name?, is_public?, start_person_id?, description?, copyright?, language? }
    public function update(int $id): void
    {
        $this->findOrFail($id);
        $data = $this->body();
        if (array_key_exists('name', $data)) {
            $name = $this->validName($data['name']);
            if ($name === null) return;
            $this->db->prepare('UPDATE trees SET name = ? WHERE id = ?')->execute([$name, $id]);
        }
        if (array_key_exists('is_public', $data)) {
            $public = (bool) $data['is_public'];
            // vor der Freigabe Datenschutz berechnen, damit der erste Besucher nicht warten muss
            if ($public) Privacy::recompute($this->db, $id);
            $this->db->prepare('UPDATE trees SET is_public = ? WHERE id = ?')->execute([(int) $public, $id]);
        }
        // Beschreibung (HEAD.NOTE), Urheberrechtsvermerk (HEAD.COPR), Sprache der Angaben (HEAD.LANG)
        foreach (['description' => 65000, 'copyright' => 500, 'language' => 40] as $col => $max) {
            if (!array_key_exists($col, $data)) continue;
            $v = is_scalar($data[$col]) ? trim((string) $data[$col]) : '';
            if ($col === 'language') $v = (string) GedcomTags::languageCode($v);
            $this->db->prepare("UPDATE trees SET $col = ? WHERE id = ?")->execute([$v !== '' ? mb_substr($v, 0, $max) : null, $id]);
        }
        if (array_key_exists('start_person_id', $data)) {
            $pid = $data['start_person_id'] === null ? null : (int) $data['start_person_id'];
            if ($pid !== null && !$this->personInTree($pid, $id)) { $this->json(['error' => 'Person nicht gefunden'], 422); return; }
            $this->db->prepare('UPDATE trees SET start_person_id = ? WHERE id = ?')->execute([$pid, $id]);
        }
        $this->json($this->fetchTrees($id)[0]);
    }

    // DELETE /api/trees/{id}  –  löscht den Baum mit allen Personen, Familien und Quellen
    public function destroy(int $id): void
    {
        $this->findOrFail($id);
        $this->db->prepare('DELETE FROM trees WHERE id = ?')->execute([$id]);
        MediaStore::deleteTree($id);
        http_response_code(204);
    }

    // GET /api/trees/{id}/export[?version=7.0][&media=1][&filter=<gespeicherte Suche>]  –  GEDCOM 5.5.1 bzw. 7.0
    // (UTF-8) als Download, mit media=1 als ZIP samt Mediendateien (bei 7.0 als GEDZIP, .gdz). filter: nur die
    // Treffer einer gespeicherten Suche – Personen mit ihren Familien (als Partner oder Kind) bzw. Familien mit
    // Partnern und Kindern –, dazu die benutzten Quellen, Archive und Medien.
    public function export(int $id): void
    {
        $this->findOrFail($id);
        $tree    = $this->fetchTrees($id)[0];
        $version = ($_GET['version'] ?? '') === '7.0' ? '7.0' : '5.5.1';
        self::longRunning();
        $limit = null;
        if ($filterId = (int) ($_GET['filter'] ?? 0)) {
            $r     = (new PersonFilter($this->db, $id, (int) (Auth::user()['id'] ?? 0)))->resolve($filterId);
            $limit = [array_keys($r['persons']), array_keys($r['families'])];
        }
        if (!empty($_GET['media'])) { $this->exportZip($id, $tree['name'], $version, $limit); return; }

        $file = GedcomExporter::fileName($tree['name']);
        $ascii = preg_replace('/[^A-Za-z0-9 ._-]/', '_', $file);
        header('Content-Type: text/plain; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($file));
        header('Cache-Control: no-store');

        // gepuffert in Blöcken ausgeben – schneller als jede Zeile einzeln
        $buffer = "\u{FEFF}";
        $out = function (string $line) use (&$buffer) {
            $buffer .= $line;
            if (strlen($buffer) > 65536) { echo $buffer; $buffer = ''; }
        };
        $exp = (new GedcomExporter($this->db, $id, $out))->version($version);
        if ($limit) $exp->limitTo(...$limit);
        $exp->run($tree['name']);
        echo $buffer;
    }

    // GET /api/trees/{id}/relatives?person=<id>  –  Vorschau: wie groß würde der Teilbaum?
    public function relativesPreview(int $id): void
    {
        $this->findOrFail($id);
        $personId = (int) ($_GET['person'] ?? 0);
        if (!$this->personInTree($personId, $id)) { $this->json(['error' => 'Person nicht gefunden'], 404); return; }
        $r = Relatives::collect($this->db, $id, $personId);
        $this->json([...$r, 'persons' => count($r['persons']), 'families' => count($r['families'])]);
    }

    /**
     * POST /api/trees/{id}/relatives  –  body: { person_id, name }
     * Neuer Stammbaum mit allen Blutsverwandten der Person und deren Partnern. Weg über GEDCOM:
     * Teilexport (nur benutzte Quellen, Archive, Medien) und Import in den neuen Baum – so gilt
     * genau dieselbe Abbildung wie bei Export/Import, einschließlich der Mediendateien.
     */
    public function relativesTree(int $id): void
    {
        $this->findOrFail($id);
        $data     = $this->body();
        $personId = (int) ($data['person_id'] ?? 0);
        if (!$this->personInTree($personId, $id)) { $this->json(['error' => 'Person nicht gefunden'], 404); return; }
        $name = $this->validName($data['name'] ?? '');
        if ($name === null) return;

        self::longRunning();
        $rel = Relatives::collect($this->db, $id, $personId);
        $this->copyIntoNewTree($id, $rel['persons'], $rel['families'], $name, $personId);
    }

    /**
     * POST /api/trees/{id}/from-search  –  body: { name, kind, definition, preview? } oder { name, search, preview? }
     * Neuer Stammbaum aus den Treffern einer erweiterten Suche (Regelwerk oder gespeicherte Suche), Weg wie bei relativesTree.
     * Personensuche: die Treffer und die Familien, in denen sie Partner oder Kind sind; Familiensuche: die Familien mit
     * Partnern und Kindern (wie beim gefilterten Export). preview: nur zählen.
     */
    public function fromSearch(int $id): void
    {
        $this->findOrFail($id);
        $tree   = $this->fetchTrees($id)[0];
        $data   = $this->body();
        $filter = new PersonFilter($this->db, $id, (int) (Auth::user()['id'] ?? 0));
        $r = ($search = (int) ($data['search'] ?? 0))
            ? $filter->resolve($search)
            : $filter->resolveDefinition((string) ($data['kind'] ?? 'person'), $data['definition'] ?? null);
        if (!$r['persons'] && !$r['families']) { $this->json(['error' => 'Die Suche hat keine Treffer'], 422); return; }
        if (!empty($data['preview'])) { $this->json(['persons' => count($r['persons']), 'families' => count($r['families'])]); return; }

        $name = $this->validName($data['name'] ?? '');
        if ($name === null) return;
        self::longRunning();
        // Startperson des Ausgangsbaums übernehmen, wenn sie dabei ist
        $start = (int) ($tree['start_person_id'] ?? 0);
        $this->copyIntoNewTree($id, array_keys($r['persons']), array_keys($r['families']), $name,
                               isset($r['persons'][$start]) ? $start : null);
    }

    /**
     * Personen und Familien eines Baums in einen neuen Baum kopieren: Teilexport (nur benutzte Quellen, Archive, Medien)
     * und Import in den neuen Baum – so gilt genau dieselbe Abbildung wie bei Export/Import, einschließlich der Mediendateien.
     * Antwortet mit 201 und dem neuen Baum.
     */
    private function copyIntoNewTree(int $id, array $persons, array $families, string $name, ?int $startPersonId): void
    {
        $ged = tempnam(sys_get_temp_dir(), 'avunculus-extract-');
        $zipFile = $ged . '.zip';
        try {
            // 1. Teilexport
            $fh  = fopen($ged, 'wb');
            $exp = (new GedcomExporter($this->db, $id, fn(string $line) => fwrite($fh, $line)))
                ->limitTo($persons, $families);
            $exp->run($name);
            fclose($fh);

            // 2. Mediendateien in ein ZIP (der Import sucht sie dort unter dem FILE-Pfad)
            $zipPath = null;
            if ($used = $exp->usedMedia()) {
                $zip = new ZipArchive();
                if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                    throw new RuntimeException('ZIP-Archiv kann nicht angelegt werden.');
                }
                foreach (GedcomExporter::zipEntries($this->db, $id, $used) as $e) $zip->addFile($e['path'], $e['entry']);
                $zip->close();
                $zipPath = is_file($zipFile) ? $zipFile : null;
            }

            // 3. Import in einen neuen Baum
            $this->db->beginTransaction();
            try {
                $this->db->prepare('INSERT INTO trees (name) VALUES (?)')->execute([$name]);
                $newId  = (int) $this->db->lastInsertId();
                $importer = new GedcomImporter($this->db);
                $result   = $importer->import(file_get_contents($ged), $newId, [], false, $zipPath);
                // Links der Personen gehen nicht über GEDCOM – direkt übertragen
                $links = $this->db->prepare('SELECT person_id, label, url, sort_order FROM person_links l JOIN persons p ON p.id = l.person_id
                                             WHERE p.tree_id = ? ORDER BY l.person_id, l.sort_order, l.id');
                $links->execute([$id]);
                $copy = $this->db->prepare('INSERT INTO person_links (person_id, label, url, sort_order) VALUES (?, ?, ?, ?)');
                foreach ($links->fetchAll() as $l) {
                    $to = $importer->importedPersonId("@I{$l['person_id']}@");
                    if ($to) $copy->execute([$to, $l['label'], $l['url'], $l['sort_order']]);
                }
                // Ausgangsperson wird Startperson des neuen Baums
                if ($startPersonId) $this->db->prepare('UPDATE trees SET start_person_id = ? WHERE id = ?')
                    ->execute([$importer->importedPersonId("@I$startPersonId@"), $newId]);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                MediaStore::discardWritten();
                throw $e;
            }
        } finally {
            @unlink($ged);
            @unlink($zipFile);
        }

        $this->json(['tree' => $this->fetchTrees($newId)[0], 'stats' => $result['stats'], 'warnings' => $result['warnings']], 201);
    }

    private function personInTree(int $personId, int $treeId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM persons WHERE id = ? AND tree_id = ?');
        $stmt->execute([$personId, $treeId]);
        return (bool) $stmt->fetchColumn();
    }

    /** GEDZIP-Archiv (bei 5.5.1 ein ZIP gleichen Aufbaus): gedcom.ged und die Mediendateien unter media/ (wie FILE in der GEDCOM-Datei) */
    private function exportZip(int $id, string $treeName, string $version, ?array $limit = null): void
    {
        $ged = tempnam(sys_get_temp_dir(), 'avunculus-export-');
        $zipFile = $ged . '.zip';
        try {
            $fh = fopen($ged, 'wb');
            fwrite($fh, "\u{FEFF}");
            $exp = (new GedcomExporter($this->db, $id, fn(string $line) => fwrite($fh, $line)))->version($version);
            if ($limit) $exp->limitTo(...$limit);
            $exp->run($treeName);
            fclose($fh);
            $onlyMedia = $limit ? array_fill_keys($exp->usedMedia(), true) : null;

            $zip = new ZipArchive();
            if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('ZIP-Archiv kann nicht angelegt werden.');
            }
            $zip->addFile($ged, 'gedcom.ged');
            foreach (GedcomExporter::zipEntries($this->db, $id, $onlyMedia !== null ? array_keys($onlyMedia) : null) as $e) {
                $zip->addFile($e['path'], $e['entry']);
                // Bilder und PDFs sind schon komprimiert
                if (preg_match('#^(image/(jpeg|png|gif|webp)|application/pdf|video/|audio/mpeg)#', $e['mime'])) {
                    $zip->setCompressionName($e['entry'], ZipArchive::CM_STORE);
                }
            }
            $zip->close();

            $file  = GedcomExporter::fileName($treeName, $version === '7.0' ? 'gdz' : 'zip');
            $ascii = preg_replace('/[^A-Za-z0-9 ._-]/', '_', $file);
            header('Content-Type: application/zip');
            header('Content-Length: ' . filesize($zipFile));
            header("Content-Disposition: attachment; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($file));
            header('Cache-Control: no-store');
            readfile($zipFile);
        } finally {
            @unlink($ged);
            @unlink($zipFile);
        }
    }

    /**
     * POST /api/trees/import?upload=<token>&chunk=<n>[&final=1&(name=<Baumname> | target=<Baum-ID>)]
     *
     * Die Datei kommt in Stücken als Roh-Body, damit PHP-Limits (upload_max_filesize,
     * post_max_size) keine Rolle spielen. Mit final=1:
     *   name=…   → neuer Baum, sofort importieren
     *   target=… → Dublettenprüfung gegen den Baum; die Datei bleibt liegen, bis
     *              /api/trees/import/commit die Entscheidungen bringt
     */
    public function import(): void
    {
        $this->collectGarbage();

        $token = $_GET['upload'] ?? '';
        $chunk = (int) ($_GET['chunk'] ?? -1);
        if (!preg_match('/^[a-f0-9]{32}$/', $token) || $chunk < 0) {
            $this->json(['error' => 'Ungültige Upload-Parameter'], 400); return;
        }

        $file = $this->uploadPath($token);
        $body = file_get_contents('php://input');
        if (strlen($body) > self::CHUNK_LIMIT) {
            $this->json(['error' => 'Upload-Stück zu groß'], 413); return;
        }
        if ($chunk > 0 && !is_file($file)) {
            $this->json(['error' => 'Upload unvollständig – bitte erneut versuchen'], 409); return;
        }
        file_put_contents($file, $body, $chunk === 0 ? 0 : FILE_APPEND);

        if (!$this->checkSize($file)) return;

        if (empty($_GET['final'])) {
            $this->json(['received' => filesize($file)]); return;
        }
        $this->processUpload($token, $file, isset($_GET['target']) ? (int) $_GET['target'] : null, (string) ($_GET['name'] ?? ''));
    }

    /** Größengrenzen (GEDCOM-Datei bzw. ZIP-Archiv); zu große Dateien werden gelöscht und mit 413 gemeldet */
    private function checkSize(string $file): bool
    {
        clearstatcache(true, $file);
        $isZip = $this->zipPath($file) !== null;
        if (filesize($file) > ($isZip ? self::MAX_ZIP_BYTES : self::MAX_IMPORT_BYTES)) {
            @unlink($file);
            $this->json(['error' => $isZip ? 'Das ZIP-Archiv ist zu groß (max. 4 GB).' : 'Die Datei ist zu groß (max. 200 MB).'], 413);
            return false;
        }
        return true;
    }

    /**
     * Vollständig vorliegende Datei (uploadPath) importieren: mit $targetId erst die Dublettenprüfung
     * (die Datei bleibt bis commitImport liegen), sonst sofort in einen neuen Baum namens $name.
     */
    private function processUpload(string $token, string $file, ?int $targetId, string $name): void
    {
        self::longRunning();   // viele Mediendateien zu übernehmen kann dauern

        // Import in bestehenden Baum: erst Dubletten suchen
        if ($targetId !== null) {
            $this->findOrFail($targetId);
            try {
                $analysis = (new GedcomImporter($this->db))->analyze($this->readGedcom($file), $targetId);
            } catch (InvalidArgumentException $e) {
                $this->discardUpload($file);
                $this->json(['error' => $e->getMessage()], 422); return;
            }
            $this->json(['upload' => $token, 'tree' => $this->fetchTrees($targetId)[0], ...$analysis]);
            return;
        }

        try {
            $raw = $this->readGedcom($file);
        } catch (InvalidArgumentException $e) {
            $this->discardUpload($file);
            $this->json(['error' => $e->getMessage()], 422); return;
        }

        $name = trim($name) ?: 'Importierter Stammbaum';
        $name = mb_substr($name, 0, 200);

        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO trees (name) VALUES (?)')->execute([$name]);
            $treeId = (int) $this->db->lastInsertId();
            $result = (new GedcomImporter($this->db))->import($raw, $treeId, [], false, $this->zipPath($file), $this->mediaDir($file));
            $this->db->commit();
        } catch (InvalidArgumentException $e) {
            $this->db->rollBack();
            MediaStore::discardWritten();
            $this->json(['error' => $e->getMessage()], 422); return;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            MediaStore::discardWritten();
            throw $e;
        } finally {
            $this->discardUpload($file);
        }

        $this->json(['tree' => $this->fetchTrees($treeId)[0], ...$result], 201);
    }

    /**
     * POST /api/trees/import/commit  –  body: { upload, target, decisions: { xref: personId | null } }
     * Importiert eine zuvor analysierte Datei in den bestehenden Baum.
     */
    public function commitImport(): void
    {
        $data     = $this->body();
        $token    = (string) ($data['upload'] ?? '');
        $targetId = (int) ($data['target'] ?? 0);
        $file     = $this->uploadPath($token);

        if (!preg_match('/^[a-f0-9]{32}$/', $token) || !is_file($file)) {
            $this->json(['error' => 'Die hochgeladene Datei ist nicht mehr vorhanden – bitte den Import neu starten.'], 410); return;
        }
        $this->findOrFail($targetId);

        // Nur Zuordnungen zu Personen dieses Baums zulassen
        $decisions = array_filter((array) ($data['decisions'] ?? []), fn($v) => is_numeric($v) && (int) $v > 0);
        $mapping   = [];
        if ($decisions) {
            $ids  = array_values(array_unique(array_map('intval', $decisions)));
            $in   = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->db->prepare("SELECT id FROM persons WHERE tree_id = ? AND id IN ($in)");
            $stmt->execute([$targetId, ...$ids]);
            $valid = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
            foreach ($decisions as $xref => $id) {
                if (isset($valid[(int) $id]) && preg_match('/^@[^@]+@$/', (string) $xref)) $mapping[$xref] = (int) $id;
            }
        }

        try {
            $raw = $this->readGedcom($file);
        } catch (InvalidArgumentException $e) {
            $this->json(['error' => $e->getMessage()], 422); return;
        }
        self::longRunning();
        $this->db->beginTransaction();
        try {
            $result = (new GedcomImporter($this->db))->import($raw, $targetId, $mapping, true, $this->zipPath($file), $this->mediaDir($file));
            $this->db->commit();
            Privacy::markStale($this->db, $targetId);
        } catch (InvalidArgumentException $e) {
            $this->db->rollBack();
            MediaStore::discardWritten();
            $this->json(['error' => $e->getMessage()], 422); return;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            MediaStore::discardWritten();
            throw $e;
        }
        $this->discardUpload($file);

        $this->json(['tree' => $this->fetchTrees($targetId)[0], ...$result]);
    }

    /** Ordner für GEDCOM-Dateien, die per FTP o. Ä. auf den Webspace geladen wurden (wird nie ausgeliefert, siehe router.php) */
    public static function importDir(): string
    {
        return dirname(__DIR__, 2) . '/data/import';
    }

    private const SERVER_FILE_PATTERN = '/^[^\/\\\\]+\.(ged|gedcom|zip|gdz)$/i';

    /**
     * GET /api/trees/import/server  –  GEDCOM-Dateien und ZIP-Archive im Ordner data/import/ der Installation.
     * Legt den Ordner an, falls er fehlt – dann sieht man ihn im FTP-Programm.
     */
    public function serverFiles(): void
    {
        $dir = self::importDir();
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $files = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $f) {
            $path = "$dir/$f";
            if ($f[0] === '.' || !preg_match(self::SERVER_FILE_PATTERN, $f) || !is_file($path)) continue;
            $files[] = ['name' => $f, 'size' => filesize($path), 'modified' => date('c', filemtime($path))];
        }
        usort($files, fn($a, $b) => strcmp($b['modified'], $a['modified']));
        $this->json(['dir' => 'data/import', 'exists' => is_dir($dir), 'files' => $files]);
    }

    /**
     * POST /api/trees/import/server  –  body: { file, name | target }
     * Wie der letzte Teil eines Uploads, nur liegt die Datei schon in data/import/. Sie wird für den Import
     * kopiert (bzw. verlinkt) und bleibt selbst liegen.
     */
    public function importServerFile(): void
    {
        $this->collectGarbage();
        $data = $this->body();
        $name = (string) ($data['file'] ?? '');
        $src  = self::importDir() . '/' . $name;
        // nur ein Dateiname aus dem Ordner selbst, kein Pfad
        if (!preg_match(self::SERVER_FILE_PATTERN, $name) || $name[0] === '.' || !is_file($src)) {
            $this->json(['error' => 'Die Datei wurde im Ordner data/import nicht gefunden.'], 404); return;
        }
        $token = bin2hex(random_bytes(16));
        $file  = $this->uploadPath($token);
        if (!@link($src, $file) && !@copy($src, $file)) {
            $this->json(['error' => 'Die Datei konnte nicht gelesen werden – bitte die Zugriffsrechte prüfen.'], 500); return;
        }
        if (!$this->checkSize($file)) return;
        touch($file . self::FROM_SERVER);   // Mediendateien auch im Ordner data/import suchen (mediaDir)
        $this->processUpload($token, $file, isset($data['target']) ? (int) $data['target'] : null,
                             (string) ($data['name'] ?? '') ?: preg_replace('/\.(ged|gedcom|zip|gdz)$/i', '', $name));
    }

    /** Begleitdatei zu einem Upload: die Datei kam aus data/import, ihre Medien können daneben liegen */
    private const FROM_SERVER = '.server';

    /** Ordner, in dem Mediendateien zur hochgeladenen Datei außerdem gesucht werden: data/import beim Import von dort */
    private function mediaDir(string $file): ?string
    {
        return is_file($file . self::FROM_SERVER) ? self::importDir() : null;
    }

    /** Upload samt Begleitdatei entfernen */
    private function discardUpload(string $file): void
    {
        @unlink($file);
        @unlink($file . self::FROM_SERVER);
    }

    /** Pfad der hochgeladenen Datei, wenn sie ein ZIP-Archiv ist (Quelle für Mediendateien), sonst null */
    private function zipPath(string $file): ?string
    {
        $fh    = fopen($file, 'rb');
        $magic = fread($fh, 4);
        fclose($fh);
        return $magic === "PK\x03\x04" ? $file : null;
    }

    /**
     * Inhalt der hochgeladenen GEDCOM-Datei. ZIP-Archive (.ged.zip, GEDZIP/.gdz) werden erkannt
     * und die enthaltene .ged-Datei gelesen; die Medien darin übernimmt der Import (OBJE).
     */
    private function readGedcom(string $file): string
    {
        $fh    = fopen($file, 'rb');
        $magic = fread($fh, 4);
        fclose($fh);
        if ($magic !== "PK\x03\x04") return file_get_contents($file);

        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new InvalidArgumentException('Das ZIP-Archiv konnte nicht geöffnet werden.');
        }
        try {
            // .ged-Dateien im Archiv (ohne macOS-Metadaten); GEDZIP nennt sie „gedcom.ged“
            $candidates = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'];
                if (str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/') || str_contains($name, '/._')) continue;
                if (preg_match('/\.(ged|gedcom)$/i', $name)) $candidates[] = $stat;
            }
            if (!$candidates) {
                throw new InvalidArgumentException('Im ZIP-Archiv wurde keine GEDCOM-Datei (.ged) gefunden.');
            }
            usort($candidates, fn($a, $b) => (strcasecmp(basename($a['name']), 'gedcom.ged') !== 0) <=> (strcasecmp(basename($b['name']), 'gedcom.ged') !== 0)
                                             ?: $b['size'] <=> $a['size']);
            $entry = $candidates[0];
            if ($entry['size'] > self::MAX_IMPORT_BYTES) {
                throw new InvalidArgumentException('Die GEDCOM-Datei im ZIP-Archiv ist zu groß (max. 200 MB).');
            }
            $raw = $zip->getFromIndex($entry['index']);
            if ($raw === false) {
                throw new InvalidArgumentException('Die GEDCOM-Datei im ZIP-Archiv konnte nicht gelesen werden.');
            }
            return $raw;
        } finally {
            $zip->close();
        }
    }

    /**
     * Für Import, Export und Verwandten-Baum: keine Zeitgrenze und mehr Speicher, soweit der Hoster es erlaubt.
     * Ein frischer Import kommt auch mit 128 MB aus; das Zusammenführen großer Bäume braucht mehr.
     */
    private static function longRunning(): void
    {
        @set_time_limit(0);
        $limit = ini_get('memory_limit');
        $bytes = static fn(string $v): int => (int) $v * match (strtolower(substr(trim($v), -1))) { 'g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10, default => 1 };
        if ($limit !== false && $limit !== '-1' && $bytes($limit) < 512 << 20) @ini_set('memory_limit', '512M');
    }

    private function uploadPath(string $token): string
    {
        return sys_get_temp_dir() . "/avunculus-import-$token.ged";
    }

    /** Liegengebliebene Uploads (abgebrochene Importe) nach 24 Stunden entfernen */
    private function collectGarbage(): void
    {
        foreach (glob(sys_get_temp_dir() . '/avunculus-import-*.ged') ?: [] as $f) {
            if (filemtime($f) < time() - 86400) $this->discardUpload($f);
        }
        foreach (glob(sys_get_temp_dir() . '/avunculus-import-*.ged' . self::FROM_SERVER) ?: [] as $f) {
            if (!is_file(substr($f, 0, -strlen(self::FROM_SERVER)))) @unlink($f);
        }
    }

    // -------------------------------------------------------------------------

    private function fetchTrees(?int $id = null): array
    {
        $stmt = $this->db->prepare('
            SELECT t.id, t.name, t.description, t.copyright, t.language, t.is_public, t.created_at, t.updated_at,
                   (SELECT sp.id FROM persons sp WHERE sp.id = t.start_person_id AND sp.tree_id = t.id) AS start_person_id,
                   (SELECT COUNT(*) FROM persons  p WHERE p.tree_id = t.id) AS person_count,
                   (SELECT COUNT(*) FROM families f WHERE f.tree_id = t.id) AS family_count,
                   (SELECT COUNT(*) FROM sources  s WHERE s.tree_id = t.id) AS source_count,
                   (SELECT COUNT(*) FROM media    m WHERE m.tree_id = t.id) AS media_count
            FROM trees t
            WHERE (? IS NULL OR t.id = ?)
            ORDER BY t.name
        ');
        $stmt->execute([$id, $id]);
        return array_map(fn($t) => [
            ...$t,
            'id'           => (int) $t['id'],
            'is_public'    => (bool) $t['is_public'],
            'start_person_id' => $t['start_person_id'] !== null ? (int) $t['start_person_id'] : null,
            'person_count' => (int) $t['person_count'],
            'family_count' => (int) $t['family_count'],
            'source_count' => (int) $t['source_count'],
            'media_count'  => (int) $t['media_count'],
        ], $stmt->fetchAll());
    }

    private function findOrFail(int $id): void
    {
        if (!$this->fetchTrees($id)) throw new HttpError(404, 'Stammbaum nicht gefunden');
    }

    private function validName(mixed $name): ?string
    {
        $name = trim((string) $name);
        if ($name === '') {
            $this->json(['errors' => ['name' => 'Name ist erforderlich']], 422);
            return null;
        }
        return mb_substr($name, 0, 200);
    }
}
