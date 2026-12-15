<?php

declare(strict_types=1);

/**
 * Daten für Ausdrucke und Berichte (Ahnentafel, Nachkommen, Familienblatt, Listen).
 * Das Frontend setzt daraus eine druckfertige HTML-Seite zusammen; als PDF speichert der Browser.
 *
 * Personen kommen als „Fakten“: schlanke Person (PersonQuery::slim, für Besucher anonymisiert)
 * plus Taufe (mit Paten), Begräbnis und Berufe. Listen filtern private Personen/Familien für Besucher heraus.
 */
class ReportController extends TreeScopedController
{
    /** Höchstzahl der Zeilen einer Liste bzw. Personen eines Nachkommenberichts */
    private const LIST_LIMIT        = 5000;
    private const DESCENDANT_LIMIT  = 3000;
    private const MAX_ANCESTOR_GENS = 12;
    private const MAX_DESC_GENS     = 10;
    private const BOOK_LIMIT        = 1500;

    // GET /api/reports/ancestors?person=&generations=
    // Ahnentafel nach Kekule: 1 = Person, 2n = Vater, 2n+1 = Mutter von n.
    public function ancestors(): void
    {
        $root = $this->rootPerson();
        $gens = max(1, min(self::MAX_ANCESTOR_GENS, (int) ($_GET['generations'] ?? 5)));

        $entries   = [['n' => 1, 'gen' => 1, 'person_id' => $root]];
        $numberOf  = [$root => 1];   // erste Nummer je Person (Ahnenschwund: weitere verweisen darauf)
        $frontier  = [1 => $root];
        $marriages = [];             // Nummer des Vaters → Heirat der Eltern
        for ($g = 2; $g <= $gens && $frontier; $g++) {
            $parents = $this->parentFamilies(array_values($frontier));
            $next = [];
            foreach ($frontier as $n => $pid) {
                $fam = $parents[$pid] ?? null;
                if (!$fam) continue;
                [$father, $mother] = $fam['parents'];
                foreach ([2 * $n => $father, 2 * $n + 1 => $mother] as $num => $parent) {
                    if (!$parent) continue;
                    $entry = ['n' => $num, 'gen' => $g, 'person_id' => $parent];
                    if (isset($numberOf[$parent])) {
                        $entry['same_as'] = $numberOf[$parent];   // schon weiter vorn – nicht noch einmal aufklappen
                    } else {
                        $numberOf[$parent] = $num;
                        $next[$num] = $parent;
                    }
                    $entries[] = $entry;
                }
                $marriages[$fam['family_id']][] = 2 * $n;
            }
            $frontier = $next;
        }
        usort($entries, fn($a, $b) => $a['n'] <=> $b['n']);

        $byNumber = [];
        foreach ($this->marriages(array_keys($marriages)) as $fid => $m) {
            foreach ($marriages[$fid] as $n) $byNumber[$n] = $m;
        }
        $this->json([
            'root'        => $root,
            'generations' => $gens,
            'entries'     => $entries,
            'marriages'   => (object) $byNumber,
            'persons'     => $this->facts(array_keys($numberOf)),
        ]);
    }

    // GET /api/reports/descendants?person=&generations=
    // Je Person ihre Verbindungen (Partner, Heirat, Kinder) – das Frontend nummeriert nach d'Aboville.
    public function descendants(): void
    {
        $root = $this->rootPerson();
        $gens = max(1, min(self::MAX_DESC_GENS, (int) ($_GET['generations'] ?? 4)));

        $unions    = [];
        $persons   = [$root => true];
        $frontier  = [$root];
        $truncated = false;
        for ($g = 1; $g <= $gens && $frontier && !$truncated; $g++) {
            $in   = implode(',', array_fill(0, count($frontier), '?'));
            $stmt = $this->db->prepare("
                SELECT fm.person_id, fm.family_id FROM family_members fm JOIN families f ON f.id = fm.family_id
                WHERE f.tree_id = ? AND fm.role <> 'CHIL' AND fm.person_id IN ($in)
                ORDER BY fm.person_id, fm.family_id
            ");
            $stmt->execute([$this->treeId, ...$frontier]);
            $own = [];   // Familie → Nachkomme, um den es geht
            foreach ($stmt->fetchAll() as $r) $own[(int) $r['family_id']][] = (int) $r['person_id'];
            if (!$own) break;

            $members = $this->members(array_keys($own));
            $marr    = $this->marriages(array_keys($own));
            $next    = [];
            foreach ($own as $fid => $descendants) {
                $m = $members[$fid] ?? ['partners' => [], 'children' => []];
                foreach ($descendants as $pid) {
                    $partner = current(array_filter($m['partners'], fn($x) => $x !== $pid)) ?: null;
                    $unions[$pid][] = ['family_id' => $fid, 'partner_id' => $partner, 'marriage' => $marr[$fid] ?? null,
                                       'children' => $m['children']];
                    if ($partner) $persons[$partner] = true;
                }
                foreach ($m['children'] as $c) {
                    if (isset($persons[$c])) continue;   // schon erfasst (z. B. Kind zweier Nachkommen)
                    $persons[$c] = true;
                    $next[] = $c;
                }
            }
            if (count($persons) > self::DESCENDANT_LIMIT) $truncated = true;
            $frontier = $next;
        }
        // Kinder der letzten Generation werden genannt, aber nicht weiter aufgeklappt
        $this->json([
            'root'        => $root,
            'generations' => $gens,
            'unions'      => (object) array_map([$this, 'byMarriage'], $unions),
            'persons'     => $this->facts(array_keys($persons)),
            'truncated'   => $truncated,
        ]);
    }

    // GET /api/reports/family/{id}
    // Familienblatt: Partner mit Eltern, Ereignisse der Familie, Kinder mit ihren Partnern.
    public function family(int $id): void
    {
        if (!$this->inTree('families', $id)) throw new HttpError(404, 'Familie nicht gefunden');
        $m = $this->members([$id])[$id] ?? ['partners' => [], 'children' => [], 'pedigree' => []];

        $stmt = $this->db->prepare("
            SELECT e.id, e.event_type, e.event_date, pl.full_name AS place, e.event_value, e.event_descriptor
            FROM family_events e LEFT JOIN places pl ON pl.id = e.place_id
            WHERE e.family_id = ?" . Privacy::familySql('e.family_id') . Privacy::eventSql() . " ORDER BY e.sort_order, e.id
        ");
        $stmt->execute([$id]);
        $events = GedcomDate::sortEvents($this->withAssociations('family_event_associations', $stmt->fetchAll()));

        $ids     = [...$m['partners'], ...$m['children']];
        $parents = [];
        foreach ($this->parentFamilies($m['partners']) as $pid => $fam) {
            $parents[$pid] = $fam['parents'];
            array_push($ids, ...array_filter($fam['parents']));
        }
        // Partner der Kinder (mit Heirat)
        $spouses = $this->unionsOf($m['children']);
        foreach ($spouses as $list) foreach ($list as $u) if ($u['spouse_id']) $ids[] = $u['spouse_id'];

        $this->json([
            'id'       => $id,
            'partners' => $m['partners'],
            'children' => array_map(fn($c) => ['person_id' => $c, 'pedigree' => $m['pedigree'][$c] ?? null], $m['children']),
            'events'   => $events,
            'parents'  => (object) $parents,
            'spouses'  => (object) $spouses,
            'persons'  => $this->facts($ids),
        ]);
    }

    // GET /api/reports/list?kind=births|baptisms|deaths|burials|marriages|occupations&from=&to=&place=&filter=
    public function list(): void
    {
        $kind  = (string) ($_GET['kind'] ?? '');
        $types = ['births' => ['BIRT'], 'baptisms' => ['CHR', 'BAPM'], 'deaths' => ['DEAT'],
                  'burials' => ['BURI', 'CREM'], 'occupations' => ['OCCU'], 'marriages' => ['MARR']][$kind]
                 ?? throw new HttpError(400, 'Unbekannte Liste');
        $from  = (int) ($_GET['from'] ?? 0) ?: null;
        $to    = (int) ($_GET['to'] ?? 0) ?: null;
        $place = trim((string) ($_GET['place'] ?? ''));

        $year   = "CAST(REGEXP_SUBSTR(e.event_date, '[0-9]{3,4}') AS UNSIGNED)";
        $where  = 'e.event_type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
        $params = $types;
        if ($from) { $where .= " AND $year >= ?"; $params[] = $from; }
        if ($to)   { $where .= " AND $year <= ?"; $params[] = $to; }
        if ($place !== '') { $where .= ' AND pl.full_name LIKE ?'; $params[] = '%' . addcslashes($place, '%_\\') . '%'; }
        // nur Treffer einer gespeicherten Suche: Personen bzw. bei Heiraten die Familien (Personensuche: ein Partner ist Treffer)
        if ($f = $this->filterSets()) {
            $where .= $kind === 'marriages' ? ' AND e.family_id IN (' . $f['marriageFamilies'] . ')' : ' AND e.person_id IN (' . $f['persons'] . ')';
        }
        $limit = self::LIST_LIMIT + 1;

        if ($kind === 'marriages') {
            $stmt = $this->db->prepare("
                SELECT e.family_id, e.event_date, pl.full_name AS place,
                       (SELECT person_id FROM family_members WHERE family_id = e.family_id AND role = 'HUSB' ORDER BY id LIMIT 1) AS husband_id,
                       (SELECT person_id FROM family_members WHERE family_id = e.family_id AND role = 'WIFE' ORDER BY id LIMIT 1) AS wife_id
                FROM family_events e JOIN families f ON f.id = e.family_id LEFT JOIN places pl ON pl.id = e.place_id
                WHERE f.tree_id = ? AND $where" . Privacy::familySql('e.family_id') . Privacy::eventSql() . "
                ORDER BY $year IS NULL, $year, e.id LIMIT $limit
            ");
            $stmt->execute([$this->treeId, ...$params]);
            $rows = array_map(fn($r) => [
                'family_id'  => (int) $r['family_id'], 'date' => $r['event_date'], 'place' => $r['place'],
                'husband_id' => $r['husband_id'] !== null ? (int) $r['husband_id'] : null,
                'wife_id'    => $r['wife_id'] !== null ? (int) $r['wife_id'] : null,
            ], $stmt->fetchAll());
            $ids = array_merge(array_column($rows, 'husband_id'), array_column($rows, 'wife_id'));
        } else {
            $order = match ($kind) {
                'occupations' => "e.event_value IS NULL OR e.event_value = '', e.event_value, $year IS NULL, $year",
                'burials'     => "pl.full_name IS NULL, pl.full_name, $year IS NULL, $year",
                default       => "$year IS NULL, $year",
            };
            $stmt = $this->db->prepare("
                SELECT e.person_id, e.event_type, e.event_date, pl.full_name AS place, e.event_value, e.agency
                FROM person_events e JOIN persons p ON p.id = e.person_id LEFT JOIN places pl ON pl.id = e.place_id
                WHERE p.tree_id = ? AND $where" . Privacy::personSql('p') . Privacy::eventSql() . "
                ORDER BY $order, e.id LIMIT $limit
            ");
            $stmt->execute([$this->treeId, ...$params]);
            $rows = array_map(fn($r) => [
                'person_id' => (int) $r['person_id'], 'type' => $r['event_type'], 'date' => $r['event_date'],
                'place' => $r['place'], 'value' => $r['event_value'], 'agency' => $r['agency'],
            ], $stmt->fetchAll());
            $ids = array_column($rows, 'person_id');
        }

        $truncated = count($rows) > self::LIST_LIMIT;
        $rows      = array_slice($rows, 0, self::LIST_LIMIT);
        // Gruppen (Beruf, Friedhof) in der Reihenfolge aus SQL; darin genau nach Datum (SQL kennt nur das Jahr)
        $group = fn($r) => match ($kind) { 'occupations' => (string) $r['value'], 'burials' => (string) $r['place'], default => '' };
        $rank  = [];
        foreach ($rows as $r) $rank[$group($r)] ??= count($rank);
        $keyed = array_map(fn($r, $i) => [$rank[$group($r)], GedcomDate::sortKey($r['date']) ?? PHP_INT_MAX, $i, $r], $rows, array_keys($rows));
        usort($keyed, fn($a, $b) => array_slice($a, 0, 3) <=> array_slice($b, 0, 3));
        $rows = array_column($keyed, 3);

        $this->json([
            'kind'      => $kind,
            'rows'      => $rows,
            'truncated' => $truncated,
            'limit'     => self::LIST_LIMIT,
            'persons'   => $this->facts(array_filter($ids)),
        ]);
    }

    // GET /api/reports/familybook?from=&to=&place=&surname=&filter=
    // Familienbuch: jede Familie ein Block mit Nummer; Herkunft der Partner und Familien der Kinder als Verweise.
    // Ort: Familienereignis oder Geburt/Taufe eines Kindes dort. Jahr: Heirat, ersatzweise Geburt des ersten Kindes.
    public function familyBook(): void
    {
        $from    = (int) ($_GET['from'] ?? 0) ?: null;
        $to      = (int) ($_GET['to'] ?? 0) ?: null;
        $place   = trim((string) ($_GET['place'] ?? ''));
        $surname = trim((string) ($_GET['surname'] ?? ''));
        $like    = fn(string $v) => '%' . addcslashes($v, '%_\\') . '%';

        $where  = '';
        $params = [$this->treeId];
        if ($place !== '') {
            $where .= " AND (EXISTS (SELECT 1 FROM family_events e JOIN places pl ON pl.id = e.place_id
                                     WHERE e.family_id = f.id AND pl.full_name LIKE ?" . Privacy::eventSql() . ")
                          OR EXISTS (SELECT 1 FROM family_members c JOIN person_events e ON e.person_id = c.person_id
                                     JOIN places pl ON pl.id = e.place_id
                                     WHERE c.family_id = f.id AND c.role = 'CHIL' AND e.event_type IN ('BIRT', 'CHR', 'BAPM')
                                       AND pl.full_name LIKE ?" . Privacy::eventSql() . "))";
            array_push($params, $like($place), $like($place));
        }
        if ($surname !== '') {
            $where .= " AND EXISTS (SELECT 1 FROM family_members m JOIN person_names n ON n.person_id = m.person_id
                                    WHERE m.family_id = f.id AND m.role <> 'CHIL' AND n.surname LIKE ?)";
            $params[] = $like($surname);
        }
        // nur die Familien einer gespeicherten Familiensuche bzw. die, in denen ein Treffer einer Personensuche Partner ist
        if ($f = $this->filterSets()) $where .= ' AND f.id IN (' . $f['marriageFamilies'] . ')';
        $stmt = $this->db->prepare("SELECT f.id FROM families f WHERE f.tree_id = ? $where" . Privacy::familySql('f.id') . ' ORDER BY f.id');
        $stmt->execute($params);
        $candidates = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        // Reihenfolge: Familienname, Vorname des Mannes (sonst der Frau), dann Jahr – erst nur Schlüssel, chunkweise
        $order = [];
        foreach (array_chunk($candidates, 1000) as $chunk) {
            $members = $this->members($chunk);
            $marr    = $this->marriages($chunk);
            $heads   = [];
            $firstChild = [];
            foreach ($chunk as $fid) {
                $m = $members[$fid] ?? null;
                $heads[$fid] = $m ? ($m['parents'][0] ?? $m['parents'][1] ?? $m['partners'][0] ?? null) : null;
                if (!GedcomDate::sortKey($marr[$fid]['date'] ?? null) && !empty($m['children'])) $firstChild[$fid] = $m['children'][0];
            }
            $names  = $this->sortNames(array_filter($heads));
            $births = $this->birthKeys(array_values($firstChild));
            foreach ($chunk as $fid) {
                $key  = GedcomDate::sortKey($marr[$fid]['date'] ?? null)
                     ?? (isset($firstChild[$fid]) ? ($births[$firstChild[$fid]] ?? null) : null);
                $year = $key !== null ? intdiv($key, 100000) : null;
                if (($from || $to) && ($year === null || ($from && $year < $from) || ($to && $year > $to))) continue;
                [$sur, $given] = $names[$heads[$fid]] ?? ['', ''];
                $order[] = [$sur === '' ? 1 : 0, $sur, $given, $key ?? PHP_INT_MAX, $fid];
            }
        }
        usort($order, fn($a, $b) => $a <=> $b);
        $total     = count($order);
        $truncated = $total > self::BOOK_LIMIT;
        $ids       = array_column(array_slice($order, 0, self::BOOK_LIMIT), 4);
        unset($order, $candidates);

        $members = $this->members($ids);
        $events  = [];
        if ($ids) {
            $in   = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->db->prepare("
                SELECT e.id, e.family_id, e.event_type, e.event_date, pl.full_name AS place, e.event_value, e.event_descriptor
                FROM family_events e LEFT JOIN places pl ON pl.id = e.place_id
                WHERE e.family_id IN ($in)" . Privacy::eventSql() . " ORDER BY e.family_id, e.sort_order, e.id
            ");
            $stmt->execute($ids);
            foreach ($this->withAssociations('family_event_associations', $stmt->fetchAll()) as $r) {
                $fid = (int) $r['family_id'];
                unset($r['family_id']);
                $events[$fid][] = $r;
            }
        }

        $persons  = [];
        $partners = [];
        $children = [];
        $families = [];
        foreach ($ids as $fid) {
            $m = $members[$fid] ?? ['partners' => [], 'parents' => [null, null], 'children' => [], 'pedigree' => []];
            array_push($partners, ...$m['partners']);
            array_push($children, ...$m['children']);
            $families[] = [
                'id'       => $fid,
                'partners' => array_values(array_filter($m['parents'])) ?: $m['partners'],
                'events'   => GedcomDate::sortEvents($events[$fid] ?? []),
                'children' => array_map(fn($c) => ['person_id' => $c, 'pedigree' => $m['pedigree'][$c] ?? null], $m['children']),
            ];
        }
        array_push($persons, ...$partners, ...$children);

        // Herkunft der Partner (Elternfamilie mit Vater, Mutter)
        $origins = $this->parentFamilies($partners);
        foreach ($origins as $o) array_push($persons, ...array_filter($o['parents']));

        // Eigene Familien der Kinder (mit Partner und Heirat) – im Buch als Verweis, sonst ausgeschrieben
        $unions = $this->unionsOf($children);
        foreach ($unions as $list) foreach ($list as $u) if ($u['spouse_id']) $persons[] = $u['spouse_id'];

        $this->json([
            'families'  => $families,
            'origins'   => (object) $origins,
            'unions'    => (object) $unions,
            'persons'   => $this->facts($persons),
            'total'     => $total,
            'truncated' => $truncated,
            'limit'     => self::BOOK_LIMIT,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Familien, in denen die Personen Partner sind, mit dem anderen Partner und der Heirat – nach Heiratsdatum.
     * @return array<int, list<array{family_id: int, spouse_id: ?int, marriage: ?array}>>
     */
    private function unionsOf(array $personIds): array
    {
        $personIds = array_values(array_unique(array_filter(array_map('intval', $personIds))));
        $out = [];
        foreach (array_chunk($personIds, 1000) as $chunk) {
            $in   = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->prepare("
                SELECT a.person_id AS person, a.family_id, b.person_id AS spouse
                FROM family_members a JOIN families f ON f.id = a.family_id
                LEFT JOIN family_members b ON b.family_id = a.family_id AND b.role <> 'CHIL' AND b.person_id <> a.person_id
                WHERE f.tree_id = ? AND a.role <> 'CHIL' AND a.person_id IN ($in)
                ORDER BY a.person_id, a.family_id
            ");
            $stmt->execute([$this->treeId, ...$chunk]);
            $rows = $stmt->fetchAll();
            $marr = $this->marriages(array_map(fn($r) => (int) $r['family_id'], $rows));
            foreach ($rows as $r) {
                $out[(int) $r['person']][] = ['family_id' => (int) $r['family_id'],
                                              'spouse_id' => $r['spouse'] !== null ? (int) $r['spouse'] : null,
                                              'marriage'  => $marr[(int) $r['family_id']] ?? null];
            }
        }
        return array_map([$this, 'byMarriage'], $out);
    }

    /** @return array<int, array{0: string, 1: string}> Nachname und Vorname zum Sortieren (klein, ohne Akzente; Besucher: leer bei Verborgenen) */
    private function sortNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $fold = function (?string $s): string {
            $s = mb_strtolower(trim((string) $s));
            $s = strtr($s, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss']);
            if (class_exists('Normalizer')) $s = preg_replace('/\p{Mn}/u', '', Normalizer::normalize($s, Normalizer::FORM_D)) ?? $s;
            return $s;
        };
        $in   = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare("SELECT person_id, surname, given_name FROM person_names
                                    WHERE person_id IN ($in) ORDER BY person_id, sort_order, id");
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $pid = (int) $r['person_id'];
            if (Privacy::hides($pid)) { $out[$pid] = ['', '']; continue; }
            if (!isset($out[$pid])) $out[$pid] = [$fold($r['surname']), $fold($r['given_name'])];
            elseif ($out[$pid][0] === '' && trim((string) $r['surname']) !== '') $out[$pid][0] = $fold($r['surname']);
        }
        return $out;
    }

    /** Ehen einer Person nach Heiratsdatum (ohne Datum: Reihenfolge der Erfassung) */
    private function byMarriage(array $list): array
    {
        $keys = array_map(fn($u, $i) => [GedcomDate::sortKey($u['marriage']['date'] ?? null) ?? PHP_INT_MAX, $i], $list, array_keys($list));
        array_multisort($keys, $list);
        return $list;
    }

    /** Ausgangsperson aus ?person= (muss zum Baum gehören) */
    private function rootPerson(): int
    {
        $id = (int) ($_GET['person'] ?? 0);
        if (!$this->inTree('persons', $id)) throw new HttpError(404, 'Person nicht gefunden');
        return $id;
    }

    /**
     * Erste Elternfamilie je Person (wie die Stammbaum-Ansicht) mit [Vater, Mutter].
     * @return array<int, array{family_id: int, parents: array{0: ?int, 1: ?int}}>
     */
    private function parentFamilies(array $personIds): array
    {
        $personIds = array_values(array_unique(array_filter(array_map('intval', $personIds))));
        if (!$personIds) return [];
        $in   = implode(',', array_fill(0, count($personIds), '?'));
        $stmt = $this->db->prepare("
            SELECT fm.person_id AS child, MIN(fm.family_id) AS family_id
            FROM family_members fm JOIN families f ON f.id = fm.family_id
            WHERE f.tree_id = ? AND fm.role = 'CHIL' AND fm.person_id IN ($in)
            GROUP BY fm.person_id
        ");
        $stmt->execute([$this->treeId, ...$personIds]);
        $childFam = [];
        foreach ($stmt->fetchAll() as $r) $childFam[(int) $r['child']] = (int) $r['family_id'];
        $members = $this->members(array_values(array_unique($childFam)));

        $out = [];
        foreach ($childFam as $child => $fid) {
            $out[$child] = ['family_id' => $fid, 'parents' => $members[$fid]['parents'] ?? [null, null]];
        }
        return $out;
    }

    /**
     * Mitglieder je Familie: partners (Reihenfolge HUSB, WIFE), parents [Vater, Mutter], children, pedigree je Kind.
     * @return array<int, array{partners: list<int>, parents: array{0: ?int, 1: ?int}, children: list<int>, pedigree: array<int,?string>}>
     */
    private function members(array $familyIds): array
    {
        $familyIds = array_values(array_unique(array_filter(array_map('intval', $familyIds))));
        if (!$familyIds) return [];
        $in   = implode(',', array_fill(0, count($familyIds), '?'));
        $stmt = $this->db->prepare("
            SELECT fm.family_id, fm.person_id, fm.role, fm.pedigree, p.sex
            FROM family_members fm JOIN persons p ON p.id = fm.person_id
            WHERE p.tree_id = ? AND fm.family_id IN ($in)
            ORDER BY fm.family_id, FIELD(fm.role, 'HUSB', 'WIFE', 'CHIL'), fm.id
        ");
        $stmt->execute([$this->treeId, ...$familyIds]);
        $out = [];
        $kids = [];
        foreach ($stmt->fetchAll() as $r) {
            $fid = (int) $r['family_id'];
            $pid = (int) $r['person_id'];
            $out[$fid] ??= ['partners' => [], 'parents' => [null, null], 'children' => [], 'pedigree' => []];
            if ($r['role'] === 'CHIL') {
                $out[$fid]['children'][] = $pid;
                $out[$fid]['pedigree'][$pid] = $r['pedigree'];
                $kids[$fid][] = $pid;
                continue;
            }
            $out[$fid]['partners'][] = $pid;
            // Platz als Vater/Mutter: nach Rolle, bei gleichgeschlechtlichen Paaren der nächste freie
            $slot = $r['role'] === 'WIFE' || ($r['role'] !== 'HUSB' && $r['sex'] === 'F') ? 1 : 0;
            if ($out[$fid]['parents'][$slot] !== null) $slot = 1 - $slot;
            if ($out[$fid]['parents'][$slot] === null) $out[$fid]['parents'][$slot] = $pid;
        }
        // Kinder nach Geburt ordnen (ohne Datum: Reihenfolge der Erfassung)
        $births = $this->birthKeys(array_merge([], ...array_values($kids)));
        foreach ($kids as $fid => $list) {
            $pos = array_flip($list);
            usort($list, fn($a, $b) => [$births[$a] ?? PHP_INT_MAX, $pos[$a]] <=> [$births[$b] ?? PHP_INT_MAX, $pos[$b]]);
            $out[$fid]['children'] = $list;
        }
        return $out;
    }

    /** @return array<int,int> Sortierschlüssel des Geburtsdatums (ersatzweise Taufe) je Person */
    private function birthKeys(array $ids): array
    {
        if (!$ids) return [];
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
            $in   = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->prepare("SELECT person_id, event_type, event_date FROM person_events
                                        WHERE person_id IN ($in) AND event_type IN ('BIRT', 'CHR', 'BAPM')" . Privacy::eventSql('person_events') . "
                                        ORDER BY event_type = 'BIRT' DESC, sort_order, id");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll() as $r) {
                $key = GedcomDate::sortKey($r['event_date']);
                if ($key !== null && !isset($out[(int) $r['person_id']])) $out[(int) $r['person_id']] = $key;
            }
        }
        return $out;
    }

    /** @return array<int, array{date: ?string, place: ?string}> erste Heirat je Familie (Besucher: nicht bei privaten Familien) */
    private function marriages(array $familyIds): array
    {
        $familyIds = array_values(array_unique(array_filter(array_map('intval', $familyIds))));
        if (!$familyIds) return [];
        $in   = implode(',', array_fill(0, count($familyIds), '?'));
        $stmt = $this->db->prepare("
            SELECT e.family_id, e.event_date, pl.full_name AS place
            FROM family_events e LEFT JOIN places pl ON pl.id = e.place_id
            WHERE e.event_type = 'MARR' AND e.family_id IN ($in)" . Privacy::familySql('e.family_id') . Privacy::eventSql() . "
            ORDER BY e.family_id, e.sort_order, e.id
        ");
        $stmt->execute($familyIds);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[(int) $r['family_id']] ??= ['date' => $r['event_date'], 'place' => $r['place']];
        }
        return $out;
    }

    /** Ereignisse mit ihren Beteiligten (associations), ohne interne ID */
    private function withAssociations(string $table, array $events): array
    {
        $assos = $this->associations($table, array_map(fn($e) => (int) $e['id'], $events));
        return array_map(function (array $e) use ($assos): array {
            $e['associations'] = $assos[(int) $e['id']] ?? [];
            unset($e['id']);
            return $e;
        }, $events);
    }

    /**
     * Beteiligte Personen je Ereignis (Pate, Trauzeuge …) mit Namen „Nachname, Vorname“ – für Besucher anonymisiert.
     * Beteiligte nur mit Namen (_WITN, _GODP) haben keine person_id.
     * @return array<int, list<array{person_id: ?int, display_name: string, role: ?string, role_phrase: ?string}>>
     */
    private function associations(string $table, array $eventIds): array
    {
        $eventIds = array_values(array_unique(array_filter($eventIds)));
        $out = [];
        foreach (array_chunk($eventIds, 1000) as $chunk) {
            $in   = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->prepare("
                SELECT a.event_id, a.person_id, a.name, a.role, a.role_phrase,
                       (SELECT CONCAT_WS(', ', NULLIF(TRIM(CONCAT_WS(' ', n.surname_prefix, n.surname)), ''), NULLIF(n.given_name, ''))
                        FROM person_names n WHERE n.person_id = a.person_id ORDER BY n.sort_order, n.id LIMIT 1) AS display_name
                FROM $table a LEFT JOIN persons p ON p.id = a.person_id
                WHERE (p.tree_id = ? OR a.person_id IS NULL) AND a.event_id IN ($in)
                ORDER BY a.event_id, a.sort_order, a.id
            ");
            $stmt->execute([$this->treeId, ...$chunk]);
            foreach ($stmt->fetchAll() as $r) {
                if ($r['person_id'] === null) {
                    $out[(int) $r['event_id']][] = ['person_id' => null, 'display_name' => $r['name'] ?: '–',
                                                    'role' => $r['role'], 'role_phrase' => $r['role_phrase']];
                    continue;
                }
                $out[(int) $r['event_id']][] = Privacy::maskRef([
                    'person_id'    => (int) $r['person_id'],
                    'display_name' => $r['display_name'] ?: '–',
                    'role'         => $r['role'],
                    'role_phrase'  => $r['role_phrase'],
                ]);
            }
        }
        return $out;
    }

    /**
     * Personen für Berichte: schlanke Daten + Taufe, Begräbnis/Einäscherung, Berufe.
     * @return object  Personen-ID → Fakten (als Objekt, damit JSON auch bei Lücken ein Objekt bleibt)
     */
    private function facts(array $ids): object
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $out = [];
        $pq  = new PersonQuery($this->db, $this->treeId);
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($pq->slim($chunk) as $p) {
                $out[$p['id']] = [...$p, 'baptism' => null, 'burial' => null, 'occupations' => []];
            }
            $visible = array_values(array_filter($chunk, fn($id) => isset($out[$id]) && empty($out[$id]['private'])));
            if (!$visible) continue;
            $in   = implode(',', array_fill(0, count($visible), '?'));
            $stmt = $this->db->prepare("
                SELECT e.id, e.person_id, e.event_type, e.event_date, pl.full_name AS place, e.event_value
                FROM person_events e LEFT JOIN places pl ON pl.id = e.place_id
                WHERE e.person_id IN ($in) AND e.event_type IN ('CHR', 'BAPM', 'BURI', 'CREM', 'OCCU')" . Privacy::eventSql() . "
                ORDER BY e.person_id, e.sort_order, e.id
            ");
            $stmt->execute($visible);
            $rows = $stmt->fetchAll();
            // Beteiligte (Paten …) nur bei der Taufe, die im Bericht steht – sie kommt als erste
            $baptisms = [];
            foreach ($rows as $r) if (in_array($r['event_type'], ['CHR', 'BAPM'], true)) $baptisms[(int) $r['person_id']] ??= $r;
            $assos = $this->associations('event_associations', array_map(fn($r) => (int) $r['id'], $baptisms));
            foreach ($rows as $r) {
                $p = &$out[(int) $r['person_id']];
                $ev = ['type' => $r['event_type'], 'date' => $r['event_date'], 'place' => $r['place']];
                if (in_array($r['event_type'], ['CHR', 'BAPM'], true)) $ev['associations'] = $assos[(int) $r['id']] ?? [];
                if ($r['event_type'] === 'OCCU') {
                    $value = trim((string) $r['event_value']);
                    if ($value !== '' && !in_array($value, $p['occupations'], true)) $p['occupations'][] = $value;
                } elseif (in_array($r['event_type'], ['CHR', 'BAPM'], true)) {
                    $p['baptism'] ??= $ev;
                } else {
                    $p['burial'] ??= $ev;
                }
                unset($p);
            }
        }
        return (object) $out;
    }

    /**
     * filter=<gespeicherte Suche>: { persons, marriageFamilies } als SQL-Listen für „IN (…)“ (Zahlen, daher direkt eingesetzt).
     * persons: Treffer einer Personensuche bzw. Partner und Kinder der Familien einer Familiensuche;
     * marriageFamilies: Familien einer Familiensuche bzw. die, in denen ein Treffer einer Personensuche Partner ist.
     * null ohne Filter bzw. für Besucher (gespeicherte Suchen gibt es nur für Angemeldete).
     */
    private function filterSets(): ?array
    {
        $id = (int) ($_GET['filter'] ?? 0);
        if (!$id || Auth::isGuest()) return null;
        $r = (new PersonFilter($this->db, $this->treeId, (int) (Auth::user()['id'] ?? 0)))->resolve($id);
        $families = $r['families'];
        if ($r['kind'] === 'person' && $r['persons']) {
            $in   = implode(',', array_map('intval', array_keys($r['persons'])));
            $stmt = $this->db->query("SELECT DISTINCT family_id FROM family_members WHERE role <> 'CHIL' AND person_id IN ($in)");
            $families = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
        } elseif ($r['kind'] === 'person') {
            $families = [];
        }
        $list = fn(array $set) => $set ? implode(',', array_map('intval', array_keys($set))) : '0';
        return ['persons' => $list($r['persons']), 'marriageFamilies' => $list($families)];
    }
}
