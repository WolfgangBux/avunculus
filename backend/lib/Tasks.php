<?php

declare(strict_types=1);

/**
 * Aufgaben an Personen und Familien: was noch zu erforschen, anzufragen oder zu klären ist, und was dabei
 * herauskam. In GEDCOM als _TODO nach dem Entscheidungsvorschlag der Gedcom-L (GenWiki „GEDCOM/TODO-Tag“),
 * kompatibel zu Legacy, RootsMagic und Brother's Keeper:
 *
 *   1 _TODO                    (ein Wert hier gilt als Beschreibung, wenn DESC fehlt)
 *   2 DESC <Beschreibung>      description
 *   2 _CAT <Kategorie>         category
 *   2 _PRTY <0…8>              priority (0 hoch, 5 mittel, 8 niedrig; Legacy schreibt PRTY)
 *   2 TYPE <0…2>               task_type (0 Forschung, 1 Briefverkehr, 2 Sonstiges)
 *   2 DATE <angelegt>          created_date
 *   2 NOTE <Aufgabe>           details
 *   2 DATA <Lösung>            solution
 *   2 STAT open|completed|auto status
 *   2 _CDATE <erledigt>        completed_date
 *   2 _RDATE <Erinnerung>      reminder_date
 *   2 REPO @R1@                repository_id
 *   2 _UID <GUID>              uid
 *
 *   $tasks = new Tasks($db, $treeId);
 *   $tasks->fetch('person', [12, 13]);     // [12 => [[…], …], …]
 *   $tasks->save('person', 12, $rows);     // abgleichen (IDs bleiben)
 *   $tasks->move('person', 13, 12);        // beim Zusammenführen
 */
final class Tasks
{
    /** Besitzer → Spalte (Namen kommen nur aus dem Code) */
    public const OWNERS = ['person' => 'person_id', 'family' => 'family_id'];

    public const STATUSES = ['open', 'completed', 'auto'];
    public const TYPES    = [0, 1, 2];

    /** Felder einer Aufgabe, wie sie die API liefert und annimmt (ohne id) */
    private const COLUMNS = ['description', 'category', 'priority', 'task_type', 'status', 'created_date', 'completed_date',
                             'reminder_date', 'details', 'solution', 'repository_id', 'uid'];

    public function __construct(private readonly PDO $db, private readonly int $treeId) {}

    /** @return array<int, list<array>> Besitzer-ID → Aufgaben (mit repository_name) */
    public function fetch(string $owner, array $ids): array
    {
        $col = self::OWNERS[$owner];
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) return [];
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $stmt = $this->db->prepare("SELECT t.*, t.$col AS owner, r.name AS repository_name FROM tasks t
                                        LEFT JOIN repositories r ON r.id = t.repository_id
                                        WHERE t.$col IN (" . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY t.sort_order, t.id');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int) $r['owner']][] = self::row($r);
        }
        return $out;
    }

    /** Zeile der Datenbank → API */
    public static function row(array $r): array
    {
        return [
            'id'              => (int) $r['id'],
            'description'     => $r['description'],
            'category'        => $r['category'],
            'priority'        => $r['priority'] !== null ? (int) $r['priority'] : null,
            'task_type'       => $r['task_type'] !== null ? (int) $r['task_type'] : null,
            'status'          => $r['status'],
            'created_date'    => $r['created_date'],
            'completed_date'  => $r['completed_date'],
            'reminder_date'   => $r['reminder_date'],
            'details'         => $r['details'],
            'solution'        => $r['solution'],
            'repository_id'   => $r['repository_id'] !== null ? (int) $r['repository_id'] : null,
            'repository_name' => $r['repository_name'] ?? null,
            'uid'             => $r['uid'],
        ];
    }

    /** Eingabe → gültige Zeilen; ohne Beschreibung entfällt eine Aufgabe. Archive nur aus diesem Baum. */
    public function clean(mixed $rows): array
    {
        $rows = array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
        $repos = array_filter(array_map(fn($r) => (int) ($r['repository_id'] ?? 0), $rows));
        $valid = [];
        if ($repos) {
            $in   = implode(',', array_fill(0, count($repos), '?'));
            $stmt = $this->db->prepare("SELECT id FROM repositories WHERE tree_id = ? AND id IN ($in)");
            $stmt->execute([$this->treeId, ...array_values($repos)]);
            $valid = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
        }
        $out = [];
        foreach ($rows as $r) {
            $desc = self::line($r['description'] ?? null, 500);
            if ($desc === null) continue;
            $status = in_array($r['status'] ?? null, self::STATUSES, true) ? $r['status'] : 'open';
            $repo   = (int) ($r['repository_id'] ?? 0);
            $out[] = [
                'id'             => $r['id'] ?? null,
                'description'    => $desc,
                'category'       => self::line($r['category'] ?? null, 120),
                'priority'       => is_numeric($r['priority'] ?? null) ? max(0, min(8, (int) $r['priority'])) : null,
                'task_type'      => is_numeric($r['task_type'] ?? null) && in_array((int) $r['task_type'], self::TYPES, true) ? (int) $r['task_type'] : null,
                'status'         => $status,
                'created_date'   => self::sqlDate($r['created_date'] ?? null),
                'completed_date' => self::sqlDate($r['completed_date'] ?? null),
                'reminder_date'  => self::sqlDate($r['reminder_date'] ?? null),
                'details'        => self::text($r['details'] ?? null),
                'solution'       => self::text($r['solution'] ?? null),
                'repository_id'  => isset($valid[$repo]) ? $repo : null,
                'uid'            => self::line($r['uid'] ?? null, 100),
            ];
        }
        return $out;
    }

    /** Aufgaben eines Datensatzes abgleichen (IDs bleiben) */
    public function save(string $owner, int $ownerId, mixed $rows): void
    {
        $sync = new RowSync($this->db, 'tasks', ['tree_id' => $this->treeId, self::OWNERS[$owner] => $ownerId]);
        foreach ($this->clean($rows) as $i => $r) {
            $id = $r['id'];
            unset($r['id']);
            $sync->save($id, [...$r, 'sort_order' => min($i, 255)]);
        }
        $sync->deleteRest();
    }

    /** Aufgaben ergänzen (Import in einen bestehenden Baum); solche mit gleicher Beschreibung entfallen */
    public function add(string $owner, int $ownerId, array $rows): int
    {
        $col  = self::OWNERS[$owner];
        $stmt = $this->db->prepare("SELECT description, sort_order FROM tasks WHERE $col = ?");
        $stmt->execute([$ownerId]);
        $have  = [];
        $order = 0;
        foreach ($stmt->fetchAll() as $t) {
            $have[mb_strtolower($t['description'])] = true;
            $order = max($order, (int) $t['sort_order'] + 1);
        }
        $ins = $this->db->prepare('INSERT INTO tasks (tree_id, ' . $col . ', ' . implode(', ', self::COLUMNS) . ', sort_order)
                                   VALUES (' . implode(', ', array_fill(0, count(self::COLUMNS) + 3, '?')) . ')');
        $n = 0;
        foreach ($this->clean($rows) as $r) {
            $key = mb_strtolower($r['description']);
            if (isset($have[$key])) continue;
            $have[$key] = true;
            unset($r['id']);
            $ins->execute([$this->treeId, $ownerId, ...array_values($r), min($order++, 255)]);
            $n++;
        }
        return $n;
    }

    /** Aufgaben von $from hinter die von $to hängen (Zusammenführen) */
    public function move(string $owner, int $from, int $to): void
    {
        $col = self::OWNERS[$owner];
        $this->db->prepare("UPDATE tasks SET $col = ?, sort_order = LEAST(255, sort_order + 100) WHERE $col = ?")->execute([$to, $from]);
    }

    /** Text für Verlauf und Vergleich: „Kirchenbuch Musterstadt anfragen [offen]“ */
    public static function label(array $r): string
    {
        return $r['description'] . ' [' . $r['status'] . ']';
    }

    // ── GEDCOM ──────────────────────────────────────────

    /** _PRTY bzw. PRTY → 0…8 (auch als Wort, wie es manche Programme schreiben) */
    public static function priorityFromGedcom(string $v): ?int
    {
        $v = mb_strtolower(trim($v));
        if ($v === '') return null;
        if (preg_match('/^\d+$/', $v)) return min(8, (int) $v);
        return match (true) {
            in_array($v, ['high', 'hoch', 'h'], true)                    => 0,
            in_array($v, ['medium', 'normal', 'mittel', 'm'], true)      => 5,
            in_array($v, ['low', 'niedrig', 'gering', 'l'], true)        => 8,
            default                                                      => null,
        };
    }

    /** TYPE → 0 Forschung, 1 Briefverkehr, 2 Sonstiges */
    public static function typeFromGedcom(string $v): ?int
    {
        $v = mb_strtolower(trim($v));
        if ($v === '') return null;
        if (preg_match('/^[0-2]$/', $v)) return (int) $v;
        return match (true) {
            str_starts_with($v, 'research') || str_starts_with($v, 'forsch')                      => 0,
            str_starts_with($v, 'corresp') || str_starts_with($v, 'brief') || str_starts_with($v, 'letter') => 1,
            default                                                                                => 2,
        };
    }

    /** STAT → open, completed, auto */
    public static function statusFromGedcom(string $v): string
    {
        $v = mb_strtolower(trim($v));
        return match (true) {
            in_array($v, ['completed', 'complete', 'closed', 'done', 'erledigt', 'abgeschlossen', 'c', 'y'], true) => 'completed',
            $v === 'auto'                                                                                          => 'auto',
            default                                                                                                => 'open',
        };
    }

    private const MONTHS = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6,
                            'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];

    /** Tagesdatum als YYYY-MM-DD: GEDCOM („12 MAR 2023“), ISO („2023-03-12“) oder deutsch („12.03.2023“); sonst null */
    public static function sqlDate(mixed $v): ?string
    {
        if (!is_scalar($v)) return null;
        $v = strtoupper(trim((string) $v));
        if ($v === '') return null;
        if (preg_match('/^(\d{1,2})\s+([A-Z]{3})\s+(\d{4})$/', $v, $m) && isset(self::MONTHS[$m[2]])) {
            [$d, $mo, $y] = [(int) $m[1], self::MONTHS[$m[2]], (int) $m[3]];
        } elseif (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $v, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $v, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }
        return checkdate($mo, $d, $y) && $y >= 1000 ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** YYYY-MM-DD → „12 MAR 2023“ */
    public static function gedcomDate(?string $sql): ?string
    {
        if ($sql === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $sql, $m)) return null;
        return (int) $m[3] . ' ' . array_search((int) $m[2], self::MONTHS, true) . ' ' . $m[1];
    }

    // ── Helfer ──────────────────────────────────────────

    private static function line(mixed $v, int $max): ?string
    {
        if (!is_scalar($v)) return null;
        $v = trim(preg_replace('/\s+/u', ' ', (string) $v));
        return $v !== '' ? mb_substr($v, 0, $max) : null;
    }

    private static function text(mixed $v): ?string
    {
        if (!is_scalar($v)) return null;
        $v = trim(str_replace(["\r\n", "\r"], "\n", (string) $v));
        return $v !== '' ? mb_substr($v, 0, 65000) : null;
    }
}
