<?php

declare(strict_types=1);

/**
 * Kalender: Ereignisse zu einem Tag, Monat und/oder Jahr – jeder Teil ist frei wählbar oder offen:
 *   nur Tag (4)             → alles an einem 4., gleich welcher Monat und welches Jahr
 *   nur Monat (AUG)         → alles im August, gleich welches Jahr
 *   Monat und Jahr          → alles im August 1723
 *   Tag, Monat und Jahr     → alles am 2. August 1723
 *   Tag und Monat           → alles am 2. August, gleich welches Jahr (Jahrestage)
 *   nur Jahr                → alles in 1723
 *
 * GET /calendar?day=&month=&year=&place=   (leer bzw. fehlend = offen; ohne jede Angabe: keine Ereignisse)
 *   place: nur Ereignisse an diesem Ort oder einem seiner Unterorte (Landkreis → alle Gemeinden darin)
 *
 * Verglichen wird mit den Teilen der Datumsangabe: ein Datum ohne Tag („AUG 1723“) passt nur, wenn kein Tag gewählt
 * ist. Ungefähre Angaben (ABT, BEF …) zählen mit ihrem Datum, bei Zeiträumen (BET … AND, FROM … TO) Anfang und Ende.
 * Angaben in fremden Kalendern (@#DJULIAN@ …) bleiben außen vor. Gefiltert (Ereignisart, Geschlecht) wird
 * im Browser. Für Besucher fehlen private Personen und Familien mit privaten Partnern (Privacy).
 *
 * Antwort: { events: [{ scope, id, owner_id, type, date, year, sort, value, descriptor, place, persons }],
 *            persons: { id: Person (PersonQuery::slim) } }
 */
final class CalendarController extends TreeScopedController
{
    public function index(): void
    {
        $part  = fn(string $key, int $max): ?int => ($v = (int) ($_GET[$key] ?? 0)) >= 1 && $v <= $max ? $v : null;
        $day   = $part('day', 31);
        $month = $part('month', 12);
        $year  = $part('year', 9999);
        $place = (int) ($_GET['place'] ?? 0) ?: null;
        if ($day === null && $month === null && $year === null && $place === null) {
            $this->json(['events' => [], 'persons' => (object) []]); return;
        }

        $dated = $day !== null || $month !== null || $year !== null;
        $match = fn(array $p): bool => ($day === null || $p[0] === $day) && ($month === null || $p[1] === $month)
                                    && ($year === null || $p[2] === $year);
        // Vorauswahl in SQL (grob, per LIKE: auch das Ende eines Zeitraums zählt), genau geprüft wird mit $match
        $where = ''; $params = [];
        if ($day !== null)   { $where .= ' AND e.event_date LIKE ?'; $params[] = "%$day %"; }
        if ($month !== null) { $where .= ' AND e.event_date LIKE ?'; $params[] = '%' . GedcomDate::MONTHS[$month - 1] . '%'; }
        if ($year !== null)  { $where .= ' AND e.event_date LIKE ?'; $params[] = "%$year%"; }
        if ($place !== null) {
            $ids    = (new PlaceIndex($this->db))->subtree($place);
            $where .= ' AND e.place_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }

        $events = [];
        $add = function (string $scope, array $r, array $persons) use (&$events, $match, $dated): void {
            // nur Ort gewählt: alle Ereignisse dort, auch ohne Datum
            $points = self::points((string) $r['event_date']);
            if (!$dated) $points = [$points[0] ?? [0, 0, 0]];
            foreach ($points as $p) {
                if (!$match($p)) continue;
                $events[] = [
                    'scope' => $scope, 'id' => (int) $r['id'], 'owner_id' => (int) $r['owner_id'], 'type' => $r['event_type'],
                    'date'  => $r['event_date'], 'year' => $p[2], 'sort' => $r['date_sort'] !== null ? (int) $r['date_sort'] : null,
                    'value' => $r['event_value'], 'descriptor' => $r['event_descriptor'], 'place' => $r['place'],
                    'persons' => $persons,
                ];
                return;   // ein Ereignis nur einmal, auch wenn Anfang und Ende passen
            }
        };

        $stmt = $this->db->prepare("
            SELECT e.id, e.person_id AS owner_id, e.event_type, e.event_date, e.date_sort, e.event_value, e.event_descriptor, pl.full_name AS place
            FROM person_events e JOIN persons p ON p.id = e.person_id LEFT JOIN places pl ON pl.id = e.place_id
            WHERE p.tree_id = ?$where" . Privacy::personSql('p') . Privacy::eventSql());
        $stmt->execute([$this->treeId, ...$params]);
        foreach ($stmt->fetchAll() as $r) $add('person', $r, [(int) $r['owner_id']]);

        $stmt = $this->db->prepare("
            SELECT e.id, e.family_id AS owner_id, e.event_type, e.event_date, e.date_sort, e.event_value, e.event_descriptor, pl.full_name AS place
            FROM family_events e JOIN families f ON f.id = e.family_id LEFT JOIN places pl ON pl.id = e.place_id
            WHERE f.tree_id = ?$where" . Privacy::familySql('f.id') . Privacy::eventSql());
        $stmt->execute([$this->treeId, ...$params]);
        $rows     = $stmt->fetchAll();
        $partners = $this->partners(array_map(fn($r) => (int) $r['owner_id'], $rows));
        foreach ($rows as $r) $add('family', $r, $partners[(int) $r['owner_id']] ?? []);

        // chronologisch, ohne Datum zuletzt
        usort($events, fn($a, $b) => [$a['sort'] ?? PHP_INT_MAX, $a['type']] <=> [$b['sort'] ?? PHP_INT_MAX, $b['type']]);

        $ids     = array_values(array_unique(array_merge([], ...array_column($events, 'persons'))));
        $persons = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ((new PersonQuery($this->db, $this->treeId))->slim($chunk) as $p) $persons[$p['id']] = $p;
        }
        $this->json(['events' => $events, 'persons' => (object) $persons]);
    }

    /**
     * Datumsteile einer Angabe als [Tag, Monat, Jahr] (0 = nicht angegeben): bei Zeiträumen Anfang und Ende,
     * bei ABT, BEF … das genannte Datum. Leer bei freiem Text oder fremdem Kalender.
     * @return list<array{0:int,1:int,2:int}>
     */
    private static function points(string $raw): array
    {
        $s = GedcomDate::normalize($raw);
        $s = preg_replace('/^@#DGREGORIAN@\s*/', '', $s);
        if ($s === '' || str_contains($s, '@#D')) return [];
        $s = trim(preg_replace('/\(.*?\)/', '', $s));
        $parts = preg_match('/^(?:BET|FROM) (.+?) (?:AND|TO) (.+)$/', $s, $m) ? [$m[1], $m[2]]
               : [preg_replace('/^(ABT|EST|CAL|BEF|AFT|FROM|TO|INT) /', '', $s)];
        $mon = implode('|', GedcomDate::MONTHS);
        $out = [];
        foreach ($parts as $part) {
            if (preg_match("/^(?:(\d{1,2}) )?(?:($mon) )?(\d{1,4})(?:\/\d{1,2})?$/", trim($part), $x)) {
                $d = (int) $x[1];
                $m = $x[2] !== '' ? array_search($x[2], GedcomDate::MONTHS, true) + 1 : 0;
                if ($d > 31 || ($d && !$m)) continue;
                $out[] = [$d, $m, (int) $x[3]];
            }
        }
        return $out;
    }

    /** Partner (Mann, Frau) je Familie */
    private function partners(array $familyIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($familyIds)), 1000) as $chunk) {
            $in   = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->prepare("SELECT family_id, person_id FROM family_members
                                        WHERE role IN ('HUSB', 'WIFE') AND family_id IN ($in) ORDER BY family_id, role, id");
            $stmt->execute($chunk);
            foreach ($stmt as $r) $out[(int) $r['family_id']][] = (int) $r['person_id'];
        }
        return $out;
    }
}
