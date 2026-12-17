<?php

declare(strict_types=1);

/**
 * Mediendateien im Dateisystem: <MEDIA_DIR>/<Baum-ID>/<Datei>, Vorschaubilder in …/thumbs/.
 * MEDIA_DIR kommt aus backend/.env, Standard ist data/media im Projektordner (außerhalb von public/).
 */
final class MediaStore
{
    public const THUMB_SIZE = 320;

    /** Endungen für gespeicherte Dateien je MIME-Typ (sonst die ursprüngliche Endung) */
    private const EXT = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'image/bmp' => 'bmp', 'image/tiff' => 'tif', 'image/svg+xml' => 'svg', 'image/heic' => 'heic',
        'application/pdf' => 'pdf', 'text/plain' => 'txt',
        'audio/mpeg' => 'mp3', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/ogg' => 'ogg',
        'video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm', 'video/x-msvideo' => 'avi',
    ];

    /** Typen, die GD verkleinern kann */
    private const THUMBABLE = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp'];

    /** In dieser Anfrage geschriebene Dateien – bei Abbruch (Rollback) wieder entfernen */
    private static array $written = [];

    public static function baseDir(): string
    {
        Database::getConnection();   // lädt .env nach $_ENV
        $dir = $_ENV['MEDIA_DIR'] ?? '';
        if ($dir === '') return dirname(__DIR__, 2) . '/data/media';
        return str_starts_with($dir, '/') ? rtrim($dir, '/') : dirname(__DIR__, 2) . '/' . trim($dir, '/');
    }

    public static function treeDir(int $treeId): string
    {
        return self::baseDir() . '/' . $treeId;
    }

    public static function path(int $treeId, string $fileName): string
    {
        return self::treeDir($treeId) . '/' . basename($fileName);
    }

    /**
     * Datei in den Medienordner übernehmen (verschieben bzw. kopieren).
     * @return array{file_name: string, mime_type: string, file_size: int, width: ?int, height: ?int, checksum: string}
     */
    public static function store(int $treeId, string $tmpFile, string $originalName, bool $move = true): array
    {
        $mime = self::mimeOf($tmpFile, $originalName);
        $ext  = self::EXT[$mime] ?? strtolower(preg_replace('/[^A-Za-z0-9]/', '', pathinfo($originalName, PATHINFO_EXTENSION)) ?: 'bin');
        $dir  = self::treeDir($treeId);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            // HttpError statt allgemeinem Serverfehler: das kann der Betreiber selbst beheben
            error_log("[Avunculus] Medienordner kann nicht angelegt werden: $dir");
            throw new HttpError(500, 'Der Medienordner kann nicht angelegt werden – bitte prüfen, ob der Webserver in „data/media“ schreiben darf.');
        }
        $name   = bin2hex(random_bytes(12)) . '.' . substr($ext, 0, 10);
        $target = "$dir/$name";
        $info   = self::describe($tmpFile, $mime);
        if (!($move ? rename($tmpFile, $target) : copy($tmpFile, $target))) {
            error_log("[Avunculus] Mediendatei kann nicht gespeichert werden: $tmpFile → $target");
            throw new HttpError(500, 'Eine Mediendatei konnte nicht gespeichert werden – bitte prüfen, ob der Webserver in „data/media“ schreiben darf und genug Platz frei ist.');
        }
        self::$written[] = $target;
        return ['file_name' => $name, 'mime_type' => $mime, ...$info];
    }

    /**
     * Datei einem Medium ohne Datei zuordnen (Import, Nachreichen): übernehmen und den Datensatz ergänzen;
     * file_ref entfällt damit. Der ursprüngliche Dateiname bleibt, wenn es schon einen gibt.
     * $table media_files: $id ist eine weitere Datei eines Mediums (siehe media_files).
     */
    public static function attach(PDO $db, int $treeId, int $id, string $tmpFile, string $originalName, bool $move = true,
                                  string $table = 'media'): array
    {
        $stored = self::store($treeId, $tmpFile, $originalName, $move);
        [$extra, $scope] = $table === 'media_files'
            ? ['', 'media_id IN (SELECT m.id FROM media m WHERE m.tree_id = ?)']
            : [', file_regions = NULL', 'tree_id = ?'];
        $db->prepare("UPDATE " . ($table === 'media_files' ? 'media_files' : 'media') . "
                      SET file_name = ?, mime_type = ?, file_size = ?, width = ?, height = ?, checksum = ?,
                          original_name = COALESCE(original_name, ?), file_ref = NULL$extra
                      WHERE id = ? AND $scope AND file_name IS NULL")
           ->execute([$stored['file_name'], $stored['mime_type'], $stored['file_size'], $stored['width'], $stored['height'],
                      $stored['checksum'], mb_substr($originalName, 0, 255), $id, $treeId]);
        return $stored;
    }

    /** @return array{file_size: int, width: ?int, height: ?int, checksum: string} */
    public static function describe(string $file, string $mime): array
    {
        $w = $h = null;
        if (str_starts_with($mime, 'image/') && ($size = @getimagesize($file))) {
            [$w, $h] = $size;
        }
        return ['file_size' => filesize($file), 'width' => $w, 'height' => $h, 'checksum' => sha1_file($file)];
    }

    public static function mimeOf(string $file, string $originalName = ''): string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file) ?: 'application/octet-stream';
        // finfo erkennt manche Formate nur grob – dann nach Endung
        if (in_array($mime, ['application/octet-stream', 'application/zip'], true)) {
            $byExt = array_search(strtolower(pathinfo($originalName, PATHINFO_EXTENSION)), self::EXT, true);
            if ($byExt !== false) return $byExt;
        }
        return $mime;
    }

    /**
     * MIME-Typ eines Mediums ohne Datei – aus FORM (7.0: MIME-Typ, 5.5.1: Endung wie „jpg“), sonst aus der
     * Endung des Pfads
     */
    public static function mimeByName(string $path, string $form = ''): string
    {
        $form = strtolower(trim($form));
        if (preg_match('#^[a-z]+/[a-z0-9.+-]+$#', $form)) return $form;
        $ext = $form !== '' ? $form : strtolower(pathinfo(parse_url($path, PHP_URL_PATH) ?: $path, PATHINFO_EXTENSION));
        $ext = ['jpeg' => 'jpg', 'jpe' => 'jpg', 'tiff' => 'tif', 'mpeg' => 'mp3', 'htm' => 'html'][$ext] ?? $ext;
        if ($ext === 'html') return 'text/html';
        return array_search($ext, self::EXT, true) ?: 'application/octet-stream';
    }

    /** Übliche Endung zu einem MIME-Typ (GEDCOM 5.5.1 FORM), null wenn unbekannt */
    public static function extFor(string $mime): ?string
    {
        return self::EXT[$mime] ?? null;
    }

    /** Ist FILE eine Webadresse (dann gibt es keine Datei zum Übernehmen, nur den Link)? */
    public static function isUrl(?string $ref): bool
    {
        return $ref !== null && preg_match('#^https?://\S+$#i', trim($ref)) === 1;
    }

    // ── Dateien zu FILE-Pfaden finden ─────────────────────────────

    /**
     * Pfadende (klein) → Pfad, für alle Dateien in einem Ordner samt Unterordnern. Versteckte Dateien und
     * symbolische Links werden übergangen – gefunden wird nur, was wirklich in diesem Ordner liegt. Unterordner,
     * die der Webserver nicht lesen darf (FTP-Rechte), werden übersprungen statt den Import abzubrechen.
     */
    public static function indexDir(string $dir): array
    {
        $index = [];
        $root  = rtrim(str_replace('\\', '/', (string) realpath($dir)), '/');
        if ($root === '' || !is_dir($root)) return [];
        $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS),
            fn(SplFileInfo $f) => !str_starts_with($f->getFilename(), '.') && !$f->isLink()
        ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $abs = str_replace('\\', '/', $f->getPathname());
            self::addTails($index, substr($abs, strlen($root) + 1), $abs);
        }
        return $index;
    }

    /** Alle Enden eines relativen Pfads (klein geschrieben) als Schlüssel auf $target eintragen; das erste gewinnt */
    public static function addTails(array &$index, string $relative, string $target): void
    {
        $parts = explode('/', mb_strtolower($relative));
        for ($k = 0, $n = count($parts); $k < $n; $k++) {
            $index[implode('/', array_slice($parts, $k))] ??= $target;
        }
    }

    /**
     * Eintrag zu einem FILE-Pfad. Programme schreiben absolute Windows-Pfade („C:\Fotos\Oma.jpg“),
     * relative Pfade oder URLs – gesucht wird daher über das Pfadende, vom längsten zum kürzesten
     * (zuletzt nur der Dateiname).
     */
    public static function lookupPath(array $index, string $path): ?string
    {
        $path = trim($path);
        if ($path === '') return null;
        foreach (array_unique([$path, rawurldecode($path)]) as $p) {
            $p = preg_replace('#^file:(//)?#i', '', str_replace('\\', '/', $p));
            $parts = array_values(array_filter(explode('/', mb_strtolower($p)), fn($x) => $x !== '' && $x !== '.'));
            for ($k = 0, $n = count($parts); $k < $n; $k++) {
                $tail = implode('/', array_slice($parts, $k));
                if (isset($index[$tail])) return $index[$tail];
            }
        }
        return null;
    }

    public static function delete(int $treeId, string $fileName): void
    {
        @unlink(self::path($treeId, $fileName));
        foreach (glob(self::thumbPath($treeId, $fileName) . '*') ?: [] as $f) @unlink($f);   // auch Ausschnitte
    }

    /** Ganzen Medienordner eines Baums entfernen */
    public static function deleteTree(int $treeId): void
    {
        $dir = self::treeDir($treeId);
        if (!is_dir($dir)) return;
        foreach (glob("$dir/thumbs/*") ?: [] as $f) @unlink($f);
        @rmdir("$dir/thumbs");
        foreach (glob("$dir/*") ?: [] as $f) if (is_file($f)) @unlink($f);
        @rmdir($dir);
    }

    /** Nach einem Rollback: in dieser Anfrage gespeicherte Dateien wieder entfernen */
    public static function discardWritten(): void
    {
        foreach (self::$written as $f) @unlink($f);
        self::$written = [];
    }

    public static function canThumb(string $mime): bool
    {
        return in_array($mime, self::THUMBABLE, true) && function_exists('imagecreatetruecolor');
    }

    /** Vorschaubild; mit Ausschnitt eine eigene Datei je Ausschnitt (…jpg.<l>-<t>-<w>-<h>.jpg) */
    private static function thumbPath(int $treeId, string $fileName, ?array $crop = null): string
    {
        $key = $crop ? '.' . implode('-', array_map(fn($v) => (int) round($v * 10000), [$crop['left'], $crop['top'], $crop['width'], $crop['height']])) . '.jpg' : '';
        return self::treeDir($treeId) . '/thumbs/' . basename($fileName) . '.jpg' . $key;
    }

    /**
     * Vorschaubild (JPEG, längste Seite THUMB_SIZE) – wird beim ersten Abruf erzeugt; null, wenn nicht möglich.
     * $crop: nur diesen Ausschnitt zeigen ({left, top, width, height} als Anteile des richtig gedrehten Bilds).
     */
    public static function thumb(int $treeId, string $fileName, string $mime, ?array $crop = null): ?string
    {
        $thumb = self::thumbPath($treeId, $fileName, $crop);
        if (is_file($thumb)) return $thumb;
        $src = self::path($treeId, $fileName);
        if (!self::canThumb($mime) || !is_file($src)) return null;

        $img = @match ($mime) {
            'image/jpeg' => imagecreatefromjpeg($src),
            'image/png'  => imagecreatefrompng($src),
            'image/gif'  => imagecreatefromgif($src),
            'image/webp' => function_exists('imagecreatefromwebp') ? imagecreatefromwebp($src) : false,
            'image/bmp'  => function_exists('imagecreatefrombmp') ? imagecreatefrombmp($src) : false,
            default      => false,
        };
        if (!$img) return null;
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) $img = self::orient($img, $src);

        $iw = imagesx($img); $ih = imagesy($img);
        [$x, $y, $w, $h] = $crop
            ? [(int) round($crop['left'] * $iw), (int) round($crop['top'] * $ih),
               max(1, (int) round($crop['width'] * $iw)), max(1, (int) round($crop['height'] * $ih))]
            : [0, 0, $iw, $ih];
        $scale = min(1, self::THUMB_SIZE / max($w, $h));
        $tw = max(1, (int) round($w * $scale)); $th = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($tw, $th);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));   // Transparenz auf Weiß
        imagecopyresampled($out, $img, 0, 0, $x, $y, $tw, $th, $w, $h);
        if (!is_dir(dirname($thumb))) @mkdir(dirname($thumb), 0775, true);
        $ok = imagejpeg($out, $thumb, 82);
        unset($img, $out);   // große Fotos sofort freigeben (imagedestroy ist seit PHP 8.0 wirkungslos, ab 8.5 veraltet)
        return $ok ? $thumb : null;
    }

    /** Größe des richtig gedrehten Bilds: bei EXIF-Orientation 5–8 sind Breite und Höhe vertauscht */
    public static function orientedSize(string $path, string $mime, ?int $w, ?int $h): array
    {
        if ($mime === 'image/jpeg' && function_exists('exif_read_data') && is_file($path)) {
            $o = (int) (@exif_read_data($path)['Orientation'] ?? 1);
            if ($o >= 5 && $o <= 8) return [$h, $w];
        }
        return [$w, $h];
    }

    /** Hochkant aufgenommene Fotos (EXIF-Orientation) richtig herum drehen */
    private static function orient(GdImage $img, string $src): GdImage
    {
        $o = (int) (@exif_read_data($src)['Orientation'] ?? 1);
        $rotated = match ($o) {
            3 => imagerotate($img, 180, 0),
            6 => imagerotate($img, -90, 0),
            8 => imagerotate($img, 90, 0),
            default => null,
        };
        return $rotated ?: $img;
    }
}
