<?php

declare(strict_types=1);

require_once __DIR__ . '/DuplicateMatcher.php';

/**
 * Dublettensuche innerhalb eines Stammbaums: Personen, Familien, Quellen, Archive – und Orte (die gelten für alle
 * Stammbäume; gesucht wird in der ganzen Ortsbasis, „keine Dublette“ merkt sich der aktuelle Baum).
 * Ergebnis je Art: Liste von Paaren [a, b, score, sure] (a < b), beste zuerst.
 * Paare, die ein Bearbeiter als „keine Dublette“ markiert hat (Tabelle duplicate_ignores), fehlen.
 *
 * Personen: Bewertung wie beim GEDCOM-Import (DuplicateMatcher). Verglichen werden nur Personen mit einem
 * gemeinsamen Nachnamen; die Profile werden blockweise geladen, damit auch Bäume mit 50.000+ Personen
 * mit 128 MB Speicher auskommen.
 *
 * Familien (Punkte): beide Partner gleich 70 / ein Partner gleich, der andere fehlt in einer der Familien 40
 *   gemeinsames Kind +20 · eine Familie ohne Kinder und Ereignisse +15 (leere Hülle mit denselben Partnern: sicher)
 *   Heiratsjahr gleich +10 / ±1 +5 / sonst −20
 *   Verschiedene Partner oder eine Person in beiden in verschiedenen Rollen schließen aus (wie beim Zusammenführen).
 *
 * Quellen und Archive (Punkte): Titel/Name gleich 80 / gleiche Wörter in anderer Reihenfolge 70 /
 *   ein Wort anders geschrieben 60 (siehe texts()); Quellen: Autor gleich +10 / verschieden −20, Archiv gleich +5 / verschieden −15,
 *   Signatur gleich +15 / verschieden −30; Archive: Ort gleich +10 / verschieden −20, E-Mail oder Website gleich +15.
 *
 * Orte (Punkte): Name gleich (auch über andere Namen) 60 / Schreibvariante 50 (siehe placeTypo());
 *   gleicher Oberort +30 / gleiche Ortsangabe unter einem anderen (doppelten) Oberort +25 / eine Ortsangabe ist eine
 *   unvollständige Form der anderen („Grub“ ↔ „Grub, Nürnberger Land, …“) +10 / sonst nur bei Koordinaten unter 2 km;
 *   Koordinaten unter 2 km +20. Gleiche GOV- oder Wikidata-Kennung samt passendem Namen: mindestens 100;
 *   die Kennung allein 70 (Zuordnungen können sich irren: „Tillbach“ ↔ „Untertillbach“ mit einem Wikidata-Objekt).
 *   Schließen aus: Ober- und Unterort, verschiedene GOV- bzw. Wikidata-Kennungen, Koordinaten über 20 km auseinander.
 */
final class DuplicateFinder
{
    public const KINDS     = ['persons', 'families', 'sources', 'repositories', 'places'];
    public const MIN_SCORE = 50;
    public const SURE      = ['persons' => DuplicateMatcher::SURE_SCORE, 'families' => 85, 'sources' => 80, 'repositories' => 80, 'places' => 85];

    /** Personen je Block, deren Profile gemeinsam geladen werden */
    private const BATCH = 2500;

    public function __construct(private readonly PDO $db, private readonly int $treeId) {}

    /** @return list<array{a: int, b: int, score: int, sure: bool}> beste zuerst */
    public function find(string $kind): array
    {
        $pairs = match ($kind) {
            'persons'      => $this->persons(),
            'families'     => $this->families(),
            'sources'      => $this->texts($this->rows('SELECT id, title AS name, author, repository_id, call_number FROM sources WHERE tree_id = ?'),
                                           $this->sourceBonus(...)),
            'repositories' => $this->texts($this->rows('SELECT id, name, city, email, website FROM repositories WHERE tree_id = ?'),
                                           $this->repositoryBonus(...)),
            'places'       => $this->places(),
            default        => throw new InvalidArgumentException("Unbekannte Art: $kind"),
        };

        $ignored = $this->ignored($kind);
        $out = [];
        foreach ($pairs as $key => $score) {
            if (isset($ignored[$key])) continue;
            [$a, $b] = array_map('intval', explode(':', $key));
            $out[] = ['a' => $a, 'b' => $b, 'score' => $score, 'sure' => $score >= self::SURE[$kind]];
        }
        usort($out, fn($x, $y) => [$y['score'], $x['a'], $x['b']] <=> [$x['score'], $y['a'], $y['b']]);
        return $out;
    }

    /** Schlüssel „a:b“ der als „keine Dublette“ markierten Paare */
    private function ignored(string $kind): array
    {
        $stmt = $this->db->prepare('SELECT id_a, id_b FROM duplicate_ignores WHERE tree_id = ? AND kind = ?');
        $stmt->execute([$this->treeId, $kind]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$a, $b]) $out[self::key((int) $a, (int) $b)] = true;
        return $out;
    }

    private function rows(string $sql, array $params = []): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$this->treeId, ...$params]);
        return $stmt->fetchAll();
    }

    private static function key(int $a, int $b): string
    {
        return $a < $b ? "$a:$b" : "$b:$a";
    }

    private static function placeholders(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }

    // ── Personen ──────────────────────────────────────────

    /** @return array<string, int> „a:b“ → Punkte */
    private function persons(): array
    {
        // Blöcke: Personen je normalisiertem Nachnamen (inkl. Geburts- und Ehenamen, mit/ohne Namenszusatz)
        $stmt = $this->db->prepare('
            SELECT n.person_id, n.surname_prefix, n.surname
            FROM person_names n JOIN persons p ON p.id = n.person_id
            WHERE p.tree_id = ? AND COALESCE(n.surname, \'\') <> \'\'
        ');
        $stmt->execute([$this->treeId]);
        $groups = [];
        while ($n = $stmt->fetch(PDO::FETCH_NUM)) {
            foreach (DuplicateMatcher::nameKeys(null, $n[1], $n[2]) as [, $surname]) {
                if ($surname !== '') $groups[$surname][(int) $n[0]] = true;
            }
        }
        $stmt = null;
        $groups = array_filter($groups, fn($g) => count($g) > 1);

        $matcher = new DuplicateMatcher(strict: true);
        $result  = [];
        $batch   = [];
        $size    = 0;
        $flush = function () use (&$batch, &$size, &$result, $matcher): void {
            if (!$batch) return;
            $ids = [];
            foreach ($batch as $g) $ids += $g;
            $profiles = $this->personProfiles(array_keys($ids));
            foreach ($batch as $g) {
                foreach (self::candidatePairs(array_keys($g), $profiles) as [$a, $b]) {
                    $key = "$a:$b";
                    if (isset($result[$key])) continue;
                    $score = $matcher->score($profiles[$a], $profiles[$b]);
                    if ($score >= self::MIN_SCORE) $result[$key] = $score;
                }
            }
            $batch = [];
            $size  = 0;
        };
        foreach ($groups as $g) {
            if ($size && $size + count($g) > self::BATCH) $flush();
            $batch[] = $g;
            $size   += count($g);
        }
        $flush();
        return $result;
    }

    /**
     * Paare [a, b] (a < b) einer Nachnamengruppe, die überhaupt passen können: mit einem gemeinsamen Vornamen-Teil
     * (sonst schließt DuplicateMatcher sie im strengen Modus aus) oder ohne Vornamen auf einer Seite.
     * Spart bei großen Gruppen (1.600 × „Bauer“) den Großteil der Vergleiche.
     * @return iterable<array{int, int}>
     */
    private static function candidatePairs(array $members, array $profiles): iterable
    {
        $byToken = [];
        $noGiven = [];
        $present = [];
        foreach ($members as $id) {
            if (!isset($profiles[$id])) continue;
            $present[] = $id;
            $tokens = [];
            foreach ($profiles[$id]['names'] as [$given]) {
                if ($given !== '') foreach (explode(' ', $given) as $tok) $tokens[$tok] = true;
            }
            if (!$tokens) $noGiven[] = $id;
            foreach (array_keys($tokens) as $tok) $byToken[$tok][] = $id;
        }
        $seen = [];
        $emit = function (int $a, int $b) use (&$seen): ?array {
            if ($a === $b) return null;
            $pair = $a < $b ? [$a, $b] : [$b, $a];
            $k = $pair[0] . ':' . $pair[1];
            if (isset($seen[$k])) return null;
            $seen[$k] = true;
            return $pair;
        };
        foreach ($byToken as $ids) {
            $n = count($ids);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) if ($p = $emit($ids[$i], $ids[$j])) yield $p;
            }
        }
        foreach ($noGiven as $a) {
            foreach ($present as $b) if ($p = $emit($a, $b)) yield $p;
        }
    }

    /** Profile für DuplicateMatcher::score() (wie GedcomImporter::existingProfiles, nur für diese Personen) */
    private function personProfiles(array $ids): array
    {
        $profiles = [];
        foreach (array_chunk($ids, 5000) as $chunk) {
            $stmt = $this->db->prepare('SELECT id, sex FROM persons WHERE tree_id = ? AND id IN (' . self::placeholders($chunk) . ')');
            $stmt->execute([$this->treeId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$id, $sex]) {
                $profiles[(int) $id] = ['sex' => $sex, 'names' => [], 'birth' => null, 'death' => null, 'birth_place' => '',
                                        'father' => [], 'mother' => [], 'spouses' => []];
            }
        }

        // Eltern und Partner
        $fams = [];
        foreach (array_chunk($ids, 5000) as $chunk) {
            $stmt = $this->db->prepare('
                SELECT DISTINCT fm.family_id, fm.person_id, fm.role
                FROM family_members fm JOIN family_members me ON me.family_id = fm.family_id
                WHERE me.person_id IN (' . self::placeholders($chunk) . ')
            ');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$fid, $pid, $role]) $fams[(int) $fid][$role][] = (int) $pid;
        }
        $parents = $spouses = $related = [];
        foreach ($fams as $f) {
            $h = $f['HUSB'][0] ?? null;
            $w = $f['WIFE'][0] ?? null;
            foreach ($f['CHIL'] ?? [] as $c) if (isset($profiles[$c])) $parents[$c] ??= [$h, $w];
            if ($h && $w) { $spouses[$h][] = $w; $spouses[$w][] = $h; }
            if ($h) $related[$h] = true;
            if ($w) $related[$w] = true;
        }
        unset($fams);

        // Namen der Personen und ihrer Eltern/Partner
        $names = [];
        foreach (array_chunk(array_keys($related + array_fill_keys($ids, true)), 5000) as $chunk) {
            $stmt = $this->db->prepare('
                SELECT person_id, given_name, surname_prefix, surname FROM person_names
                WHERE person_id IN (' . self::placeholders($chunk) . ') ORDER BY person_id, sort_order, id
            ');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$pid, $g, $pfx, $s]) {
                $names[(int) $pid] ??= [];
                array_push($names[(int) $pid], ...DuplicateMatcher::nameKeys($g, $pfx, $s));
            }
        }
        $namesOf = fn(?int $k) => $k !== null ? ($names[$k] ?? []) : [];

        // erstes Geburts-/Taufereignis bzw. Sterbe-/Begräbnisereignis
        $rank = ['BIRT' => 0, 'BAPM' => 1, 'DEAT' => 0, 'BURI' => 1];
        $best = [];
        foreach (array_chunk($ids, 5000) as $chunk) {
            $stmt = $this->db->prepare('
                SELECT e.person_id, e.event_type, e.event_date, pl.full_name
                FROM person_events e LEFT JOIN places pl ON pl.id = e.place_id
                WHERE e.person_id IN (' . self::placeholders($chunk) . ') AND e.event_type IN (\'BIRT\', \'BAPM\', \'DEAT\', \'BURI\')
                ORDER BY e.person_id, e.sort_order, e.id
            ');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$pid, $type, $date, $place]) {
                $pid  = (int) $pid;
                $kind = $type === 'BIRT' || $type === 'BAPM' ? 'birth' : 'death';
                if (!isset($profiles[$pid]) || (isset($best[$pid][$kind]) && $best[$pid][$kind] <= $rank[$type])) continue;
                $best[$pid][$kind]     = $rank[$type];
                $profiles[$pid][$kind] = $date ? GedcomDate::extractYear($date) : null;
                $profiles[$pid][$kind . '_day'] = self::exactDay($date);
                if ($kind === 'birth') $profiles[$pid]['birth_place'] = DuplicateMatcher::placeKey($place);
            }
        }

        foreach ($profiles as $id => &$p) {
            $p['names'] = $namesOf($id);
            [$father, $mother] = $parents[$id] ?? [null, null];
            $p['father']  = $namesOf($father);
            $p['mother']  = $namesOf($mother);
            $p['spouses'] = array_map($namesOf, $spouses[$id] ?? []);
        }
        unset($p);
        return $profiles;
    }

    /** Genaues Tagesdatum als Jahr mit Kommastellen (GedcomDate::range), sonst null */
    private static function exactDay(?string $date): ?float
    {
        $r = $date ? GedcomDate::range($date) : null;
        return $r && is_finite($r[0]) && is_finite($r[1]) && $r[1] - $r[0] < 2 / 365 ? $r[0] : null;
    }

    // ── Familien ──────────────────────────────────────────

    /** @return array<string, int> */
    private function families(): array
    {
        // Kandidaten: Familien mit einem gemeinsamen Partner
        $stmt = $this->db->prepare('
            SELECT DISTINCT a.family_id, b.family_id
            FROM family_members a
            JOIN family_members b ON b.person_id = a.person_id AND b.role = a.role AND b.family_id > a.family_id
            JOIN families f ON f.id = a.family_id
            WHERE f.tree_id = ? AND a.role IN (\'HUSB\', \'WIFE\')
        ');
        $stmt->execute([$this->treeId]);
        $pairs = $stmt->fetchAll(PDO::FETCH_NUM);
        if (!$pairs) return [];

        $ids = [];
        foreach ($pairs as [$a, $b]) { $ids[(int) $a] = true; $ids[(int) $b] = true; }
        $ids = array_keys($ids);

        $fam = array_fill_keys($ids, ['members' => [], 'HUSB' => [], 'WIFE' => [], 'CHIL' => [], 'events' => 0, 'marriage' => null]);
        foreach (array_chunk($ids, 5000) as $chunk) {
            $in = self::placeholders($chunk);
            $stmt = $this->db->prepare("SELECT family_id, person_id, role FROM family_members WHERE family_id IN ($in)");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$fid, $pid, $role]) {
                $fam[(int) $fid][$role][]                 = (int) $pid;
                $fam[(int) $fid]['members'][(int) $pid][] = $role;
            }
            $stmt = $this->db->prepare("
                SELECT family_id, event_type, event_date FROM family_events WHERE family_id IN ($in) ORDER BY family_id, sort_order, id
            ");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$fid, $type, $date]) {
                $fam[(int) $fid]['events']++;
                if ($type === 'MARR' && $date && $fam[(int) $fid]['marriage'] === null) {
                    $fam[(int) $fid]['marriage'] = GedcomDate::extractYear($date);
                }
            }
        }

        $result = [];
        foreach ($pairs as [$a, $b]) {
            $score = $this->familyScore($fam[(int) $a], $fam[(int) $b]);
            if ($score >= self::MIN_SCORE) $result[self::key((int) $a, (int) $b)] = $score;
        }
        return $result;
    }

    private function familyScore(array $x, array $y): int
    {
        $sharedRoles = 0;
        $missing     = 0;
        foreach (['HUSB', 'WIFE'] as $role) {
            if (!$x[$role] || !$y[$role]) { $missing++; continue; }
            if (!array_intersect($x[$role], $y[$role])) return 0;   // verschiedene Partner
            $sharedRoles++;
        }
        foreach ($x['members'] as $pid => $roles) {
            if (isset($y['members'][$pid]) && array_diff($roles, $y['members'][$pid])) return 0;   // andere Rolle
        }

        $score = $sharedRoles === 2 ? 70 : ($sharedRoles === 1 && $missing === 1 ? 40 : 0);
        if (!$score) return 0;
        if (array_intersect($x['CHIL'], $y['CHIL'])) $score += 20;
        if ((!$x['CHIL'] && !$x['events']) || (!$y['CHIL'] && !$y['events'])) $score += 15;
        if ($x['marriage'] && $y['marriage']) {
            $d = abs($x['marriage'] - $y['marriage']);
            $score += $d === 0 ? 10 : ($d === 1 ? 5 : -20);
        }
        return $score;
    }

    // ── Quellen und Archive ───────────────────────────────

    /**
     * Vergleich über den Titel bzw. Namen (Spalte name) plus Zusatzpunkte. Ähnlich heißt: gleich viele Wörter,
     * genau eines verschieden – um einen Buchstaben (mindestens 4 Buchstaben, ohne Ziffern). Mehr nicht: „Kirchenbuch
     * Gergweis 2“ ↔ „Galgweis 2“ oder „Waldkirchen 005“ ↔ „… 006“ sind verschiedene Quellen. Kandidaten über
     * Schlüssel „Wörter ohne eines“.
     * @param callable(array, array): int $bonus Zusatzpunkte
     * @return array<string, int>
     */
    private function texts(array $rows, callable $bonus): array
    {
        $items  = [];
        $blocks = [];
        foreach ($rows as $r) {
            $norm = DuplicateMatcher::normalize($r['name']);
            if ($norm === '') continue;
            $tokens = explode(' ', $norm);
            sort($tokens);
            $i = count($items);
            $items[] = ['row' => $r, 'norm' => $norm, 'tokens' => $tokens];
            foreach (array_keys($tokens) as $k) {
                $rest = $tokens;
                unset($rest[$k]);
                $blocks[count($tokens) . '|' . implode(' ', $rest)][$i] = true;
            }
        }

        $result = [];
        foreach ($blocks as $block) {
            if (count($block) < 2) continue;
            $members = array_keys($block);
            foreach ($members as $m => $i) {
                foreach (array_slice($members, $m + 1) as $j) {
                    $x = $items[$i];
                    $y = $items[$j];
                    $key = self::key((int) $x['row']['id'], (int) $y['row']['id']);
                    if (isset($result[$key])) continue;
                    if ($x['norm'] === $y['norm'])           $score = 80;
                    elseif ($x['tokens'] === $y['tokens'])   $score = 70;
                    else {
                        $u = array_values(array_diff($x['tokens'], $y['tokens']));
                        $v = array_values(array_diff($y['tokens'], $x['tokens']));
                        $score = count($u) === 1 && count($v) === 1 && self::typo($u[0], $v[0]) ? 60 : 0;
                    }
                    if (!$score) continue;
                    $score += $bonus($x['row'], $y['row']);
                    if ($score >= self::MIN_SCORE) $result[$key] = $score;
                }
            }
        }
        return $result;
    }

    /** Zwei Wörter, die sich nur durch einen Tippfehler unterscheiden (ein Buchstabe anders, zu viel oder zu wenig) */
    private static function typo(string $a, string $b): bool
    {
        if (preg_match('/\d/', $a . $b) || strlen($a) < 4 || strlen($b) < 4) return false;
        return levenshtein($a, $b) <= 1;
    }

    // ── Orte ──────────────────────────────────────────────

    /** @return array<string, int> */
    private function places(): array
    {
        $places = [];
        foreach ($this->db->query('SELECT id, parent_id, name, full_name, gov_id, wikidata_id, latitude, longitude FROM places')
                          ->fetchAll() as $r) {
            $main  = DuplicateMatcher::normalize($r['name']);
            $parts = array_map(fn($x) => DuplicateMatcher::normalize($x), explode(',', (string) $r['full_name']));
            $places[(int) $r['id']] = [
                'parent' => $r['parent_id'] !== null ? (int) $r['parent_id'] : null,
                'main'   => $main,
                'names'  => $main !== '' ? [$main => true] : [],
                'upper'  => array_values(array_filter(array_slice($parts, 1), fn($x) => $x !== '')),
                'gov'    => trim((string) $r['gov_id']) !== '' ? mb_strtolower(trim($r['gov_id'])) : null,
                'wd'     => trim((string) $r['wikidata_id']) !== '' ? strtoupper(trim($r['wikidata_id'])) : null,
                'coords' => $r['latitude'] !== null && $r['longitude'] !== null ? [(float) $r['latitude'], (float) $r['longitude']] : null,
            ];
        }
        foreach ($this->db->query('SELECT place_id, name FROM place_names')->fetchAll(PDO::FETCH_NUM) as [$pid, $name]) {
            $n = DuplicateMatcher::normalize($name);
            if ($n !== '' && isset($places[(int) $pid])) $places[(int) $pid]['names'][$n] = true;
        }

        // Kandidaten: gleicher Name, ein Buchstabe Unterschied (Schlüssel „ohne einen Buchstaben“), gleiche Kennung
        $blocks = [];
        foreach ($places as $id => $p) {
            foreach (array_keys($p['names']) as $n) $blocks["n|$n"][$id] = true;
            $m = $p['main'];
            if (strlen($m) >= 4 && !preg_match('/\d/', $m)) {
                for ($i = 0, $l = strlen($m); $i < $l; $i++) $blocks['d|' . substr($m, 0, $i) . substr($m, $i + 1)][$id] = true;
                $blocks["d|$m"][$id] = true;
            }
            if ($p['gov']) $blocks["g|{$p['gov']}"][$id] = true;
            if ($p['wd'])  $blocks["w|{$p['wd']}"][$id]  = true;
        }

        $result = [];
        foreach ($blocks as $block) {
            if (count($block) < 2) continue;
            $ids = array_keys($block);
            $n   = count($ids);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $key = self::key($ids[$i], $ids[$j]);
                    if (isset($result[$key])) continue;
                    $score = $this->placeScore($ids[$i], $ids[$j], $places);
                    if ($score >= self::MIN_SCORE) $result[$key] = $score;
                }
            }
        }
        return $result;
    }

    private function placeScore(int $a, int $b, array $places): int
    {
        $x = $places[$a];
        $y = $places[$b];
        // Ober- und Unterort (z. B. Stadt Hauzenberg ↔ Ortsteil Hauzenberg, Hauzenberg) sind verschiedene Orte
        foreach ([[$a, $b], [$b, $a]] as [$child, $ancestor]) {
            for ($p = $places[$child]['parent'], $guard = 0; $p !== null && $guard < 50; $p = $places[$p]['parent'] ?? null, $guard++) {
                if ($p === $ancestor) return 0;
            }
        }
        if ($x['gov'] && $y['gov'] && $x['gov'] !== $y['gov']) return 0;
        if ($x['wd'] && $y['wd'] && $x['wd'] !== $y['wd'])     return 0;
        $sameGov = $x['gov'] && $x['gov'] === $y['gov'];
        $sameWd  = $x['wd'] && $x['wd'] === $y['wd'];

        $score = array_intersect_key($x['names'], $y['names']) ? 60
               : (self::placeTypo($x['main'], $y['main']) ? 50 : 0);
        if (!$score) return $sameGov || $sameWd ? 70 : 0;
        $strong = $sameGov || $sameWd;

        $near = false;
        if ($x['coords'] && $y['coords']) {
            $km = self::distance($x['coords'], $y['coords']);
            if ($km > 20 && !$strong) return 0;
            if ($km < 2) { $score += 20; $near = true; }
        }

        if ($x['parent'] !== null && $x['parent'] === $y['parent']) $score += 30;
        elseif ($x['upper'] === $y['upper'])                        $score += 25;
        elseif (self::subsequence($x['upper'], $y['upper']) || self::subsequence($y['upper'], $x['upper'])) $score += 10;
        elseif (!$near && !$strong)                                 return 0;   // verschiedene Oberorte: gleichnamige Orte

        return $strong ? max(100, $score) : $score;
    }

    /**
     * Schreibvariante eines Ortsnamens: ein Buchstabe eingefügt bzw. weggelassen oder ein Vokal durch einen anderen
     * ersetzt – nicht am Anfang („Kolberg“ ↔ „Kollberg“, „Ridau“ ↔ „Riedau“, „Manhattan“ ↔ „Manhatten“).
     * Ein anderer Konsonant oder Anfangsbuchstabe ist meist ein anderer Ort („Radberg“ ↔ „Rasberg“, „Kreut“ ↔ „Reut“).
     */
    private static function placeTypo(string $a, string $b): bool
    {
        if (!self::typo($a, $b) || $a[0] !== $b[0]) return false;
        if (strlen($a) !== strlen($b)) return true;   // eingefügt/weggelassen (am Anfang schon oben ausgeschlossen)
        for ($i = 0; $i < strlen($a) && $a[$i] === $b[$i]; $i++);
        return strpbrk($a[$i] . $b[$i], 'bcdfghjklmnpqrstvwxyz ') === false;
    }

    /** Kommt $short in dieser Reihenfolge in $long vor (Lücken erlaubt)? Leer zählt als enthalten. */
    private static function subsequence(array $short, array $long): bool
    {
        $i = 0;
        foreach ($long as $part) if ($i < count($short) && $short[$i] === $part) $i++;
        return $i === count($short);
    }

    /** Entfernung in km (Haversine) */
    private static function distance(array $p, array $q): float
    {
        [$la1, $lo1, $la2, $lo2] = array_map('deg2rad', [$p[0], $p[1], $q[0], $q[1]]);
        $h = sin(($la2 - $la1) / 2) ** 2 + cos($la1) * cos($la2) * sin(($lo2 - $lo1) / 2) ** 2;
        return 2 * 6371 * asin(min(1, sqrt($h)));
    }

    /** +gleich / −verschieden, wenn beide Angaben vorhanden sind */
    private static function compare(?string $a, ?string $b, int $same, int $differ): int
    {
        $a = DuplicateMatcher::normalize($a);
        $b = DuplicateMatcher::normalize($b);
        if ($a === '' || $b === '') return 0;
        return $a === $b ? $same : $differ;
    }

    private function sourceBonus(array $a, array $b): int
    {
        $repo = $a['repository_id'] && $b['repository_id'] ? ($a['repository_id'] === $b['repository_id'] ? 5 : -15) : 0;
        return self::compare($a['author'], $b['author'], 10, -20) + $repo
             + self::compare($a['call_number'], $b['call_number'], 15, -30);
    }

    private function repositoryBonus(array $a, array $b): int
    {
        $contact = self::compare($a['email'], $b['email'], 15, 0) ?: self::compare($a['website'], $b['website'], 15, 0);
        return self::compare($a['city'], $b['city'], 10, -20) + $contact;
    }
}
