<?php

declare(strict_types=1);

/**
 * Module: Erweiterungen, die neben Avunculus im Ordner modules/<name>/ liegen (nicht im Release-Paket,
 * das Update fasst den Ordner nicht an). Ein Modul beschreibt sich in modules/<name>/module.php:
 *
 *   return [
 *       'name'       => 'beispiel',                 // = Ordnername: a–z, 0–9, _
 *       'title'      => 'Beispiel',
 *       'version'    => '0.1.0',
 *       'role'       => 'editor',                   // ab dieser Rolle lädt die Oberfläche das Modul (guest|editor|admin)
 *       'files'      => ['backend/BeispielController.php'],   // PHP-Dateien (Controller, Hilfsklassen)
 *       'routes'     => [                           // wie backend/routes.php; Pfad unter /api/modules/<name>/
 *           ['GET', 'things/{id}', BeispielController::class, 'show', 'editor'],
 *       ],
 *       'migrations' => 'backend/migrations',       // NNNN_*.php wie im Kern, eigener Zähler je Modul
 *       'frontend'   => ['script' => 'frontend/dist/module.js', 'style' => 'frontend/dist/module.css'],
 *   ];
 *
 * Ein Modul, das sich nicht laden lässt (Fehler in module.php, einer Datei oder einer Migration), wird
 * übergangen und im Server-Log gemeldet – Avunculus selbst läuft weiter. Details: modules/README.md.
 */
final class Modules
{
    private const LOCK = 'avunculus_migrate_modules';

    /** @var array<string, array>|null geladene Module dieser Anfrage */
    private static ?array $loaded = null;

    public static function dir(): string
    {
        $env = getenv('MODULES_DIR');
        return rtrim($env !== false && $env !== '' ? $env : AppInfo::root() . '/modules', '/');
    }

    /** Beschreibungen aller Module (ohne sie zu laden); fehlerhafte werden übergangen */
    public static function manifests(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/*/module.php') ?: [] as $file) {
            $name = basename(dirname($file));
            if (!preg_match('/^[a-z][a-z0-9_]{0,40}$/', $name)) continue;
            try {
                $m = (static fn() => require $file)();
                if (!is_array($m) || ($m['name'] ?? '') !== $name) throw new RuntimeException("'name' muss '$name' sein");
                $out[$name] = [...$m, 'dir' => dirname($file)];
            } catch (\Throwable $e) {
                error_log("[Avunculus] Modul $name übergangen: " . $e->getMessage());
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Module laden: Dateien einbinden, fehlende Migrationen ausführen. Einmal je Anfrage (index.php).
     * @return array<string, array>
     */
    public static function boot(PDO $db): array
    {
        if (self::$loaded !== null) return self::$loaded;
        self::$loaded = [];
        foreach (self::manifests() as $name => $m) {
            try {
                foreach ((array) ($m['files'] ?? []) as $f) require_once self::path($m, $f);
                self::migrate($db, $m);
                self::$loaded[$name] = $m;
            } catch (\Throwable $e) {
                error_log("[Avunculus] Modul $name übergangen: " . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            }
        }
        return self::$loaded;
    }

    /** Routen aller geladenen Module, Pfade mit modules/<name>/ davor */
    public static function routes(): array
    {
        $routes = [];
        foreach (self::$loaded ?? [] as $name => $m) {
            foreach ((array) ($m['routes'] ?? []) as $r) {
                if (!is_array($r) || count($r) < 5) continue;
                $r[1] = "modules/$name/" . ltrim((string) $r[1], '/');
                $routes[] = $r;
            }
        }
        return $routes;
    }

    /**
     * Spalten geladener Module, die auf eine Kerntabelle zeigen (module.php: 'references' => [Tabelle => ['tabelle.spalte']]).
     * Beim Zusammenführen von Quellen, Archiven und Orten werden sie umgehängt, statt durch ON DELETE SET NULL zu verfallen.
     * @return list<array{0: string, 1: string}> [Tabelle, Spalte]
     */
    public static function references(string $table): array
    {
        $out = [];
        foreach (self::$loaded ?? [] as $m) {
            foreach ((array) (((array) ($m['references'] ?? []))[$table] ?? []) as $ref) {
                if (is_string($ref) && preg_match('/^([a-z][a-z0-9_]{0,63})\.([a-z][a-z0-9_]{0,63})$/', $ref, $x)) $out[] = [$x[1], $x[2]];
            }
        }
        return $out;
    }

    /** Für die Oberfläche: Module, die die aktuelle Rolle sehen darf, mit Adressen ihrer Dateien */
    public static function forFrontend(): array
    {
        $out = [];
        foreach (self::$loaded ?? [] as $name => $m) {
            if (!Auth::can((string) ($m['role'] ?? 'editor'))) continue;
            $fe    = (array) ($m['frontend'] ?? []);
            $asset = fn(string $key) => !empty($fe[$key]) && is_file(self::path($m, $fe[$key]))
                ? "modules/$name/" . ltrim($fe[$key], '/') . '?v=' . filemtime(self::path($m, $fe[$key])) : null;
            $out[] = [
                'name'    => $name,
                'title'   => (string) ($m['title'] ?? $name),
                'version' => (string) ($m['version'] ?? ''),
                'script'  => $asset('script'),
                'style'   => $asset('style'),
            ];
        }
        return $out;
    }

    /**
     * Datei der Oberfläche eines Moduls für router.php: nur, was module.php unter 'frontend' nennt,
     * und was im selben Ordner daneben liegt (z. B. nachgeladene Teile des Bundles). null = gibt es nicht.
     */
    public static function asset(string $name, string $rel): ?string
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,40}$/', $name)) return null;
        $m = self::manifests()[$name] ?? null;
        if (!$m) return null;
        $file = realpath($m['dir'] . '/' . $rel);
        if ($file === false || !is_file($file)) return null;
        foreach ((array) ($m['frontend'] ?? []) as $declared) {
            $dir = realpath(dirname($m['dir'] . '/' . ltrim((string) $declared, '/')));
            if ($dir !== false && str_starts_with($file, $dir . DIRECTORY_SEPARATOR)) return $file;
        }
        return null;
    }

    private static function path(array $m, string $rel): string
    {
        if (str_contains($rel, '..')) throw new RuntimeException("Ungültiger Pfad $rel");
        return $m['dir'] . '/' . ltrim($rel, '/');
    }

    /** Migrationen eines Moduls (Zähler in settings: module.<name>.schema_version) */
    private static function migrate(PDO $db, array $m): void
    {
        if (empty($m['migrations'])) return;
        $files = [];
        foreach (glob(self::path($m, $m['migrations']) . '/[0-9][0-9][0-9][0-9]_*.php') ?: [] as $f) {
            $files[(int) substr(basename($f), 0, 4)] = $f;
        }
        if (!$files) return;
        ksort($files);
        $key    = "module.{$m['name']}.schema_version";
        $latest = (int) array_key_last($files);
        if ((int) (Settings::get($db, $key) ?? 0) >= $latest) return;

        if ((int) $db->query("SELECT GET_LOCK('" . self::LOCK . "', 30)")->fetchColumn() !== 1) {
            throw new RuntimeException('Migration läuft gerade in einer anderen Anfrage');
        }
        try {
            $current = (int) (Settings::get($db, $key) ?? 0);
            foreach ($files as $n => $file) {
                if ($n <= $current) continue;
                $migrate = require $file;
                $migrate($db);
                Settings::set($db, $key, (string) $n);
                error_log(sprintf('[Avunculus] Modul %s: Migration %04d ausgeführt (%s)', $m['name'], $n, basename($file)));
            }
        } finally {
            $db->query("SELECT RELEASE_LOCK('" . self::LOCK . "')");
        }
    }
}
