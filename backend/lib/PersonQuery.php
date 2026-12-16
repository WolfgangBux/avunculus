<?php

declare(strict_types=1);

/**
 * Lese-Abfragen für Personenlisten, die auch bei sehr großen Bäumen (50.000+ Personen) schnell bleiben.
 *
 * „Schlanke“ Personen enthalten nur, was Listen, Suche und Stammbaum anzeigen:
 * id, sex, Hauptname, Anzahl Namen, Geburt und Tod (Datum, Ort), Hauptbild (photo_id) mit Ausschnitt
 * der Person darauf (photo_crop „l,t,w,h“ als Anteile, für media/{id}/thumb?crop=… – null = ganzes Bild).
 */
final class PersonQuery
{
    public function __construct(private readonly PDO $db, private readonly int $treeId) {}

    /**
     * Schlanke Daten dieser Personen des Baums (Reihenfolge wie in $ids). Absichtlich nur mit
     * IDs: große Bäume (50.000+ Personen) nie komplett laden, sondern über search().
     */
    public function slim(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) return [];
        $in     = ' AND p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $params = $ids;

        // Erster Name und erstes Geburts-/Sterbeereignis je Person per Fensterfunktion statt Unterabfragen
        $stmt = $this->db->prepare("
            WITH fn AS (
                SELECT * FROM (
                    SELECT n.person_id, n.given_name, n.surname, n.surname_prefix, n.name_prefix, n.nickname,
                           ROW_NUMBER() OVER (PARTITION BY n.person_id ORDER BY n.sort_order, n.id) AS rn,
                           COUNT(*)     OVER (PARTITION BY n.person_id)                         AS cnt
                    FROM person_names n JOIN persons p ON p.id = n.person_id
                    WHERE p.tree_id = ? $in
                ) x WHERE rn = 1
            ),
            ev AS (
                SELECT * FROM (
                    SELECT e.person_id, e.event_type, e.event_date, e.place_id,
                           ROW_NUMBER() OVER (PARTITION BY e.person_id, e.event_type ORDER BY e.sort_order, e.id) AS rn
                    FROM person_events e JOIN persons p ON p.id = e.person_id
                    WHERE p.tree_id = ? $in AND e.event_type IN ('BIRT', 'DEAT')" . Privacy::eventSql() . "
                ) y WHERE rn = 1
            )
            SELECT p.id, p.sex, p.restriction,
                   fn.given_name, fn.surname, fn.surname_prefix, fn.name_prefix, fn.nickname,
                   COALESCE(fn.cnt, 0) AS name_count,
                   -- Nachname aus einem weiteren Namen, falls der Hauptname keinen hat (z. B. nur Ehename erfasst)
                   CASE WHEN COALESCE(fn.surname, '') = '' THEN (
                       SELECT n2.surname FROM person_names n2
                       WHERE n2.person_id = p.id AND COALESCE(n2.surname, '') <> ''
                       ORDER BY n2.sort_order, n2.id LIMIT 1
                   ) END AS alt_surname,
                   b.event_date AS birth_date, bp.full_name AS birth_place,
                   d.event_date AS death_date, dp.full_name AS death_place,
                   (SELECT CONCAT_WS(',', pm.media_id, pm.crop_left, pm.crop_top, pm.crop_width, pm.crop_height)
                    FROM person_media pm JOIN media pmm ON pmm.id = pm.media_id AND pmm.file_name IS NOT NULL
                    WHERE pm.person_id = p.id AND pm.is_primary = 1 LIMIT 1) AS photo
            FROM persons p
            LEFT JOIN fn      ON fn.person_id = p.id
            LEFT JOIN ev b    ON b.person_id = p.id AND b.event_type = 'BIRT'
            LEFT JOIN ev d    ON d.person_id = p.id AND d.event_type = 'DEAT'
            LEFT JOIN places bp ON bp.id = b.place_id
            LEFT JOIN places dp ON dp.id = d.place_id
            WHERE p.tree_id = ? $in
        ");
        $stmt->execute([$this->treeId, ...$params, $this->treeId, ...$params, $this->treeId, ...$params]);
        $rows = array_map(function ($r) {
            $photo = $r['photo'] !== null ? explode(',', $r['photo']) : [];
            unset($r['photo']);
            return Privacy::maskSlim([...$r, 'id' => (int) $r['id'], 'name_count' => (int) $r['name_count'],
                'photo_id'   => $photo ? (int) $photo[0] : null,
                'photo_crop' => count($photo) === 5 ? implode(',', array_map(fn($v) => round((float) $v, 4), array_slice($photo, 1))) : null]);
        }, $stmt->fetchAll());

        $byId = array_column($rows, null, 'id');
        return array_values(array_filter(array_map(fn($id) => $byId[$id] ?? null, $ids)));
    }

    /**
     * Suche mit Seitenweise-Laden.
     * Jedes Wort muss in einem Namen der Person vorkommen; 3–4-stellige Zahlen suchen
     * im Geburts-, Tauf- oder Sterbedatum („Müller 1879“).
     * $surname: nur Personen mit diesem Nachnamen in einem ihrer Namen ('' = ohne jeden Nachnamen), dann
     * nach Vornamen sortiert – für die Nachnamen-Übersicht (SurnameController zählt genauso).
     * @return array{total: int, items: list<array>}
     */
    public function search(string $q, int $limit, int $offset, array $exclude = [], ?int $around = null, ?string $surname = null, ?array $only = null): array
    {
        [$where, $params] = $this->filter($q, $exclude, $surname);
        // nur diese Personen (Treffer einer gespeicherten Suche); IDs sind Zahlen, daher direkt im SQL
        if ($only !== null) $where .= $only ? ' AND p.id IN (' . implode(',', array_map('intval', array_keys($only))) . ')' : ' AND 0';
        $order = $surname !== null ? self::ORDER_GIVEN : self::ORDER;

        $count = $this->db->prepare("SELECT COUNT(*) FROM persons p WHERE p.tree_id = ? $where");
        $count->execute([$this->treeId, ...$params]);
        $total = (int) $count->fetchColumn();

        // around: die Seite, auf der diese Person steht (mit ein paar Namen davor) – statt die Person oben anzuheften
        if ($around !== null && ($pos = $this->position($around, $where, $params, $order)) !== null) {
            $offset = max(0, $pos - self::AROUND_BEFORE);
        }

        $stmt = $this->db->prepare("
            SELECT p.id FROM persons p
            WHERE p.tree_id = ? $where
            ORDER BY " . implode(', ', $order) . "
            LIMIT $limit OFFSET $offset
        ");
        $stmt->execute([$this->treeId, ...$params]);

        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        // Personennummer („123“ oder „#123“): diese Person als ersten Treffer, sofern es sie im Baum gibt
        if ($offset === 0 && preg_match('/^#?(\d+)$/', trim($q), $m) && !in_array($m[1], $exclude, false)) {
            $byId = (int) $m[1];
            $hit  = $this->db->prepare('SELECT 1 FROM persons WHERE id = ? AND tree_id = ?');
            $hit->execute([$byId, $this->treeId]);
            if ($hit->fetchColumn()) {
                if (!in_array($byId, array_map('intval', $ids), true)) $total++;
                $ids = [$byId, ...array_values(array_filter($ids, fn($id) => (int) $id !== $byId))];
            }
        }

        return ['total' => $total, 'offset' => $offset, 'items' => $this->slim($ids)];
    }

    /** So viele Personen stehen bei „around“ noch über der gesuchten */
    private const AROUND_BEFORE = 10;

    /**
     * Alphabetisch nach Nachname, Vorname des ersten Namens; ohne Nachnamen ans Ende. Die Spalten pflegt
     * refreshSortNames(); in dieser Reihenfolge liest MariaDB eine Seite direkt aus dem Index idx_tree_sort.
     */
    public const ORDER = ['p.sort_nosurname', 'p.sort_surname', 'p.sort_given', 'p.id'];

    /** Innerhalb eines Nachnamens: nach Vorname, ohne Vornamen zuletzt */
    private const ORDER_GIVEN = ["p.sort_given = ''", 'p.sort_given', 'p.id'];

    /** Stelle (ab 0) dieser Person in der sortierten Liste; null, wenn sie nicht zur Suche passt */
    private function position(int $id, string $where, array $params, array $order): ?int
    {
        $cols = implode(', ', $order);
        $stmt = $this->db->prepare("SELECT $cols FROM persons p WHERE p.tree_id = ? $where AND p.id = ?");
        $stmt->execute([$this->treeId, ...$params, $id]);
        $key = $stmt->fetch(PDO::FETCH_NUM);
        if (!$key) return null;
        // so viele stehen davor (Zeilenvergleich in derselben Sortierfolge und Kollation wie ORDER BY)
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM persons p WHERE p.tree_id = ? $where AND ($cols) < ("
                                   . implode(', ', array_fill(0, count($order), '?')) . ')');
        $stmt->execute([$this->treeId, ...$params, ...$key]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Sortiernamen (persons.sort_surname, sort_given) aus dem jeweils ersten Namen neu setzen – nach jeder Änderung
     * an Namen: für diese Personen, für einen ganzen Baum oder (beides leer) für alle. Ändert updated_at nicht.
     * @param list<int> $personIds
     */
    public static function refreshSortNames(PDO $db, array $personIds = [], ?int $treeId = null): void
    {
        $ids = array_values(array_unique(array_map('intval', $personIds)));
        if ($ids) {
            $in   = implode(',', $ids);   // Zahlen
            $cond = ['n.person_id IN (' . $in . ')', 'p.id IN (' . $in . ')'];
            $args = [];
        } elseif ($treeId !== null) {
            $cond = ['n.person_id IN (SELECT id FROM persons WHERE tree_id = ?)', 'p.tree_id = ?'];
            $args = [$treeId, $treeId];
        } else {
            $cond = ['1', '1'];
            $args = [];
        }
        $db->prepare("
            UPDATE persons p
            LEFT JOIN (
                SELECT person_id, given_name, surname FROM (
                    SELECT n.person_id, n.given_name, n.surname,
                           ROW_NUMBER() OVER (PARTITION BY n.person_id ORDER BY n.sort_order, n.id) AS rn
                    FROM person_names n WHERE {$cond[0]}
                ) x WHERE rn = 1
            ) fn ON fn.person_id = p.id
            SET p.sort_surname = LEFT(TRIM(COALESCE(fn.surname, '')), 100),
                p.sort_given   = LEFT(TRIM(COALESCE(fn.given_name, '')), 100),
                p.updated_at   = p.updated_at
            WHERE {$cond[1]}
        ")->execute($args);
    }

    /** Erste Person (alphabetisch) – Standard-Hauptperson des Stammbaums */
    public function firstId(): ?int
    {
        $r = $this->search('', 1, 0);
        return $r['items'][0]['id'] ?? null;
    }

    public function count(): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM persons WHERE tree_id = ?');
        $stmt->execute([$this->treeId]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array{0: string, 1: array} SQL-Bedingungen (beginnen mit AND) und Parameter */
    private function filter(string $q, array $exclude, ?string $surname = null): array
    {
        $where  = Privacy::personSql('p');   // Besucher finden private Personen nicht
        $params = [];
        if ($surname === '') {
            $where .= " AND NOT EXISTS (SELECT 1 FROM person_names n WHERE n.person_id = p.id AND TRIM(n.surname) <> '')";
        } elseif ($surname !== null) {
            $where .= " AND EXISTS (SELECT 1 FROM person_names n WHERE n.person_id = p.id AND TRIM(n.surname) = ?)";
            $params[] = $surname;
        }
        // Ort: „Raidler in Waldkirchen“ bzw. „Raidler @Waldkirchen“ – alles nach „in“ (oder das Wort mit @) ist der Ort
        $tokens = preg_split('/\s+/', trim($q), -1, PREG_SPLIT_NO_EMPTY);
        $place  = [];
        foreach ($tokens as $i => $tok) {
            if (mb_strtolower($tok) !== 'in') continue;
            // „in“ am Ende (noch beim Tippen) bleibt unbeachtet; „in Waldkirchen“ allein sucht nur nach dem Ort
            $place  = array_merge($place, array_slice($tokens, $i + 1));
            $tokens = array_slice($tokens, 0, $i);
            break;
        }
        $tokens = array_values(array_filter($tokens, function ($tok) use (&$place) {
            if (str_starts_with($tok, '@') && mb_strlen($tok) > 1) { $place[] = mb_substr($tok, 1); return false; }
            return true;
        }));
        if ($place = array_slice($place, 0, 4)) {
            // Ort oder ein Ort darunter (der volle Name enthält die übergeordneten Ebenen): alle Wörter im selben Ort
            $match = implode(' AND ', array_fill(0, count($place), 'pl.full_name LIKE ?'));
            $likes = array_map(fn($w) => '%' . addcslashes($w, '%_\\') . '%', $place);
            // nicht je Person prüfen, sondern einmal die Orte und die Personen mit Ereignissen dort bestimmen
            // (als abgeleitete Tabelle: so wird die Liste einmal berechnet – mit OR zweier IN prüft MariaDB je Person neu)
            $where .= " AND p.id IN (SELECT x.person_id FROM (
                              SELECT e.person_id FROM person_events e
                               WHERE e.place_id IN (SELECT pl.id FROM places pl WHERE $match)" . Privacy::eventSql() . "
                              UNION
                              SELECT fm.person_id FROM family_members fm JOIN family_events fe ON fe.family_id = fm.family_id
                               WHERE fm.role IN ('HUSB', 'WIFE') AND fe.place_id IN (SELECT pl.id FROM places pl WHERE $match)"
                               . Privacy::eventSql('fe') . Privacy::familySql('fe.family_id') . "
                          ) x)";
            array_push($params, ...$likes, ...$likes);
        }
        $tokens    = array_slice($tokens, 0, 6);
        $nameTerms = array_values(array_filter($tokens, fn($t) => !preg_match('/^\d{3,4}$/', $t)));
        $fullName  = "CONCAT_WS(' ', n.name_prefix, n.given_name, n.nickname, n.surname_prefix, n.surname)";
        foreach ($tokens as $tok) {
            $like = '%' . addcslashes($tok, '%_\\') . '%';
            if (preg_match('/^\d{3,4}$/', $tok)) {
                $where .= " AND EXISTS (SELECT 1 FROM person_events e WHERE e.person_id = p.id
                                        AND e.event_type IN ('BIRT', 'BAPM', 'DEAT') AND e.event_date LIKE ?" . Privacy::eventSql() . ")";
                $params[] = $like;
            } elseif (count($nameTerms) === 1) {
                $where .= " AND EXISTS (SELECT 1 FROM person_names n WHERE n.person_id = p.id AND $fullName LIKE ?)";
                $params[] = $like;
            } else {
                // mehrere Wörter: jedes steht im Namen oder im Ort eines Ereignisses („Raab Hobelsberg“ findet Raab in
                // Hobelsberg und Hobelsberg in Raab) – als abgeleitete Tabelle, damit MariaDB die Liste einmal berechnet
                $where .= " AND p.id IN (SELECT x.person_id FROM (
                                  SELECT n.person_id FROM person_names n WHERE $fullName LIKE ?
                                  UNION
                                  SELECT e.person_id FROM person_events e
                                   WHERE e.place_id IN (SELECT pl.id FROM places pl WHERE pl.full_name LIKE ?)" . Privacy::eventSql() . "
                                  UNION
                                  SELECT fm.person_id FROM family_members fm JOIN family_events fe ON fe.family_id = fm.family_id
                                   WHERE fm.role IN ('HUSB', 'WIFE') AND fe.place_id IN (SELECT pl.id FROM places pl WHERE pl.full_name LIKE ?)"
                                   . Privacy::eventSql('fe') . Privacy::familySql('fe.family_id') . "
                              ) x)";
                array_push($params, $like, $like, $like);
            }
        }
        // … aber mindestens ein Wort im Namen – sonst fände „Berger Bergern“ alle aus Bergern
        if (count($nameTerms) > 1) {
            $where .= " AND EXISTS (SELECT 1 FROM person_names n WHERE n.person_id = p.id AND ("
                    . implode(' OR ', array_fill(0, count($nameTerms), "$fullName LIKE ?")) . '))';
            array_push($params, ...array_map(fn($t) => '%' . addcslashes($t, '%_\\') . '%', $nameTerms));
        }
        $exclude = array_values(array_filter(array_map('intval', $exclude)));
        if ($exclude) {
            $where .= ' AND p.id NOT IN (' . implode(',', array_fill(0, count($exclude), '?')) . ')';
            array_push($params, ...$exclude);
        }
        return [$where, $params];
    }
}
