<?php

declare(strict_types=1);

/**
 * Personenfilter (erweiterte Suche): ein Regelwerk auswerten, als Menge von Personen-IDs.
 * Genutzt von der erweiterten Suche, der Personenliste, den Berichten und dem GEDCOM-Export.
 *
 * Regelwerk (so gespeichert, als JSON):
 *   { match: 'all' | 'any' | 'none', rules: [ … ] }        – alle / mindestens eine / keine Regel trifft zu
 *     { rule: 'group',   match, rules }                     – verschachtelte Gruppe (gleicher Aufbau)
 *     { rule: 'name',    given?, surname? }                 – Teil eines Vor- bzw. Nachnamens (in einem ihrer Namen)
 *     { rule: 'sex',     value: 'M' | 'F' | 'X' | 'U' }
 *     { rule: 'parents', has: bool }                        – Eltern erfasst bzw. nicht
 *     { rule: 'event',   has: bool, type?, from?, to?, place?, value?, cited? }
 *         has = true: mindestens ein Ereignis, auf das alles zutrifft; has = false: keines.
 *         type: GEDCOM-Tag (leer = beliebig); from/to: Jahre (das Datum fällt ganz oder teilweise hinein);
 *         place: Ort einschließlich Unterorten; value: Teil des Werts (Beruf „Bauer“); cited: 'yes' | 'no'
 *     { rule: 'ancestors',   person, generations?, self? }  – Vorfahren von … (bis zu n Generationen; self: sie selbst mit)
 *     { rule: 'descendants', person, generations?, self? }  – Nachkommen von …
 *     { rule: 'relatives',   person, partners? }            – Blutsverwandte von … (gemeinsamer Vorfahr), sie selbst mit;
 *                                                             partners: dazu die Partner dieser Blutsverwandten
 *     { rule: 'saved',       id }                           – Treffer einer gespeicherten Suche
 *     { rule: 'source',      source | title, page? }        – belegt durch diese Quelle (bzw. alle Quellen, deren Titel oder Kurztitel
 *                                                             title enthält): Quellenangabe an einem Ereignis,
 *                                                             an der Person oder an einer Familie bzw. einem Familienereignis,
 *                                                             in der sie Partner ist (Trauung); page: Teil der Seitenangabe
 *     { rule: 'family',      search, role: 'any' | 'partner' | 'child' } – Partner bzw. Kind einer Familie aus einer gespeicherten
 *                                                             Familiensuche (so lassen sich Personen- und Familiensuchen verbinden)
 * Abstammung zählt unabhängig von der Art (leiblich, adoptiert …), wie bei Relatives.
 */
final class PersonFilter
{
    public const MAX_RULES = 60;
    private const MAX_DEPTH = 6;   // Verschachtelung von Gruppen und gespeicherten Suchen

    private ?array $all = null;
    private ?array $graph = null;
    /** gerade ausgewertete gespeicherte Suchen (gegen Zirkelbezüge) */
    private array $savedStack = [];

    public function __construct(private readonly PDO $db, private readonly int $treeId, private readonly int $userId) {}

    // ── Auswerten ─────────────────────────────────────────────

    /** Personen-IDs, auf die das (geprüfte) Regelwerk zutrifft: [id => true] */
    public function evaluate(array $def, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) throw new HttpError(422, 'Zu tief verschachtelt');
        if (!$def['rules']) return $def['match'] === 'none' ? $this->all() : [];
        $result = null;
        foreach ($def['rules'] as $rule) {
            $set = $this->rule($rule, $depth);
            if ($result === null) $result = $set;
            elseif ($def['match'] === 'all') $result = array_intersect_key($result, $set);
            else $result += $set;   // any, none: zuerst vereinigen
        }
        return $def['match'] === 'none' ? array_diff_key($this->all(), $result) : $result;
    }

    /** Treffer einer gespeicherten Suche (eigene oder für alle freigegebene) */
    public function evaluateSaved(int $id, int $depth = 0): array
    {
        if (in_array($id, $this->savedStack, true)) throw new HttpError(422, 'Eine gespeicherte Suche verweist auf sich selbst');
        $def = $this->savedDefinition($id);
        $this->savedStack[] = $id;
        try { return $this->evaluate(self::normalize($def), $depth + 1); }
        finally { array_pop($this->savedStack); }
    }

    /** Familien, in denen eine dieser Personen Partner oder Kind ist (für einen Teilexport) */
    public function familiesOf(array $personIds): array
    {
        $out = [];
        foreach ($this->graph()['member'] as $fid => $members) {
            foreach ($members as $p) if (isset($personIds[$p])) { $out[$fid] = true; break; }
        }
        return array_keys($out);
    }

    private function rule(array $r, int $depth): array
    {
        return match ($r['rule']) {
            'group'       => $this->evaluate($r, $depth + 1),
            'name'        => $this->ruleName($r),
            'sex'         => $this->column('SELECT id FROM persons WHERE tree_id = ? AND sex = ?', [$this->treeId, $r['value']]),
            'parents'     => $this->ruleParents($r),
            'event'       => $this->ruleEvent($r),
            'ancestors'   => $this->walk($r['person'], 'parents', $r['generations'], $r['self']),
            'descendants' => $this->walk($r['person'], 'children', $r['generations'], $r['self']),
            'relatives'   => $this->relatives($r['person'], $r['partners']),
            'saved'       => $this->evaluateSaved($r['id'], $depth),
            'source'      => $this->ruleSource($r),
            'family'      => $this->ruleFamily($r, $depth),
        };
    }

    private function ruleName(array $r): array
    {
        $where = []; $args = [$this->treeId];
        foreach (['given' => 'n.given_name', 'surname' => "CONCAT_WS(' ', n.surname_prefix, n.surname)"] as $key => $col) {
            if ($r[$key] === '') continue;
            $where[] = "$col LIKE ?";
            $args[]  = '%' . addcslashes($r[$key], '%_\\') . '%';
        }
        if (!$where) return $this->all();
        return $this->column('SELECT DISTINCT n.person_id FROM person_names n JOIN persons p ON p.id = n.person_id
                              WHERE p.tree_id = ? AND ' . implode(' AND ', $where), $args);
    }

    private function ruleParents(array $r): array
    {
        $with = [];
        foreach ($this->graph()['parents'] as $child => $parents) if ($parents) $with[$child] = true;
        $with = array_intersect_key($with, $this->all());
        return $r['has'] ? $with : array_diff_key($this->all(), $with);
    }

    private function ruleEvent(array $r): array
    {
        $where = ['p.tree_id = ?']; $args = [$this->treeId];
        if ($r['type'] !== '') { $where[] = 'e.event_type = ?'; $args[] = $r['type']; }
        if ($r['value'] !== '') {
            $where[] = '(e.event_value LIKE ? OR e.event_descriptor LIKE ?)';
            $like = '%' . addcslashes($r['value'], '%_\\') . '%';
            array_push($args, $like, $like);
        }
        if ($r['place'] !== null) {
            $places  = (new PlaceIndex($this->db))->subtree($r['place']);
            $where[] = 'e.place_id IN (' . implode(',', array_fill(0, count($places), '?')) . ')';
            array_push($args, ...$places);
        }
        if ($r['cited'] !== null) {
            $where[] = ($r['cited'] === 'yes' ? '' : 'NOT ') . 'EXISTS (SELECT 1 FROM event_citations c WHERE c.event_id = e.id)';
        }
        $stmt = $this->db->prepare('SELECT e.person_id, e.event_date FROM person_events e JOIN persons p ON p.id = e.person_id WHERE '
                                   . implode(' AND ', $where));
        $stmt->execute($args);

        $dated = $r['from'] !== null || $r['to'] !== null;
        $lo = $r['from'] ?? -INF;
        $hi = $r['to'] !== null ? $r['to'] + 1 : INF;
        $found = [];
        foreach ($stmt as $row) {
            if ($dated) {
                $range = GedcomDate::range($row['event_date']);
                if (!$range || $range[1] <= $lo || $range[0] >= $hi) continue;
            }
            $found[(int) $row['person_id']] = true;
        }
        return $r['has'] ? $found : array_diff_key($this->all(), $found);
    }

    private function ruleSource(array $r): array
    {
        [$cond, $one] = self::sourceCondition($r, $this->treeId);
        $stmt = $this->db->prepare("
            SELECT e.person_id FROM event_citations c JOIN person_events e ON e.id = c.event_id WHERE $cond
            UNION SELECT c.person_id FROM person_citations c WHERE $cond
            UNION SELECT n.person_id FROM person_name_citations c JOIN person_names n ON n.id = c.name_id WHERE $cond
            UNION SELECT m.person_id FROM family_event_citations c JOIN family_events e ON e.id = c.event_id
                  JOIN family_members m ON m.family_id = e.family_id AND m.role <> 'CHIL' WHERE $cond
            UNION SELECT m.person_id FROM family_citations c
                  JOIN family_members m ON m.family_id = c.family_id AND m.role <> 'CHIL' WHERE $cond
        ");
        $stmt->execute([...$one, ...$one, ...$one, ...$one, ...$one]);
        return array_intersect_key(array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true), $this->all());
    }

    private function ruleFamily(array $r, int $depth): array
    {
        // $this mitgeben: so greift der Schutz gegen Zirkelbezüge über beide Arten hinweg (Person → Familie → Person)
        $ff = new FamilyFilter($this->db, $this->treeId, $this->userId, $this);
        return array_intersect_key($ff->personsOf($ff->evaluateSaved($r['search'], $depth), $r['role']), $this->all());
    }

    /**
     * Bedingung der Quellen-Regel auf eine Quellenangabe c: eine Quelle oder alle Quellen, deren Titel bzw. Kurztitel den Text
     * enthält; dazu optional ein Teil der Seitenangabe. Gibt [SQL, Parameter] zurück (auch für FamilyFilter).
     */
    public static function sourceCondition(array $r, int $treeId): array
    {
        $like = fn(string $v) => '%' . addcslashes($v, '%_\\') . '%';
        if ($r['source'] !== null) { $sql = 'c.source_id = ?'; $args = [$r['source']]; }
        else {
            $sql  = 'c.source_id IN (SELECT id FROM sources WHERE tree_id = ? AND (title LIKE ? OR abbreviation LIKE ?))';
            $args = [$treeId, $like($r['title']), $like($r['title'])];
        }
        if ($r['page'] !== '') { $sql .= ' AND c.page LIKE ?'; $args[] = $like($r['page']); }
        return [$sql, $args];
    }

    /** Quellen-Regel prüfen (gemeinsam mit FamilyFilter) */
    public static function normalizeSource(array $r): array
    {
        $text   = fn(string $k, int $max) => mb_substr(trim((string) ($r[$k] ?? '')), 0, $max);
        $source = (int) ($r['source'] ?? 0) ?: null;
        $title  = $source ? '' : $text('title', 200);
        if (!$source && $title === '') throw new HttpError(422, 'Bitte eine Quelle wählen');
        return ['rule' => 'source', 'source' => $source, 'title' => $title,
                'source_label' => $source ? $text('source_label', 300) : '', 'page' => $text('page', 120)];
    }

    /** Vorfahren bzw. Nachkommen über bis zu $gens Generationen (null = alle) */
    private function walk(int $start, string $dir, ?int $gens, bool $self): array
    {
        $g    = $this->graph()[$dir];
        $seen = [$start => true];
        $out  = $self && isset($this->all()[$start]) ? [$start => true] : [];
        for ($level = 0, $front = [$start]; $front && ($gens === null || $level < $gens); $level++) {
            $next = [];
            foreach ($front as $p) {
                foreach ($g[$p] ?? [] as $q) {
                    if (isset($seen[$q])) continue;
                    $seen[$q] = true; $out[$q] = true; $next[] = $q;
                }
            }
            $front = $next;
        }
        return array_intersect_key($out, $this->all());
    }

    /** Blutsverwandte: alle Vorfahren und deren Nachkommen (sie selbst eingeschlossen) */
    private function relatives(int $start, bool $withPartners = false): array
    {
        $ancestors = $this->walk($start, 'parents', null, true) + [$start => true];
        $out = $ancestors;
        $g = $this->graph()['children'];
        for ($queue = array_keys($ancestors); $queue; ) {
            $p = array_pop($queue);
            foreach ($g[$p] ?? [] as $c) if (!isset($out[$c])) { $out[$c] = true; $queue[] = $c; }
        }
        if ($withPartners) {
            // Partner aller Familien, in denen ein Blutsverwandter Partner ist (Ehepartner, auch frühere)
            foreach ($this->graph()['partners'] as $list) {
                foreach ($list as $p) if (isset($out[$p])) { foreach ($list as $q) $out[$q] ??= true; break; }
            }
        }
        return array_intersect_key($out, $this->all());
    }

    // ── Daten ─────────────────────────────────────────────────

    private function column(string $sql, array $args): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** alle Personen des Baums */
    public function all(): array
    {
        return $this->all ??= $this->column('SELECT id FROM persons WHERE tree_id = ?', [$this->treeId]);
    }

    /** Eltern und Kinder je Person, Mitglieder je Familie (einmal für den ganzen Baum) */
    private function graph(): array
    {
        if ($this->graph !== null) return $this->graph;
        $stmt = $this->db->prepare('SELECT fm.family_id, fm.person_id, fm.role FROM family_members fm
                                    JOIN families f ON f.id = fm.family_id WHERE f.tree_id = ?');
        $stmt->execute([$this->treeId]);
        $partners = $kids = $member = [];
        while ($m = $stmt->fetch(PDO::FETCH_NUM)) {
            [$f, $p] = [(int) $m[0], (int) $m[1]];
            $member[$f][] = $p;
            if ($m[2] === 'CHIL') $kids[$f][] = $p; else $partners[$f][] = $p;
        }
        $parents = $children = [];
        foreach ($kids as $f => $list) {
            foreach ($list as $c) {
                foreach ($partners[$f] ?? [] as $par) { $parents[$c][] = $par; $children[$par][] = $c; }
                $parents[$c] ??= [];
            }
        }
        return $this->graph = ['parents' => $parents, 'children' => $children, 'member' => $member, 'partners' => $partners];
    }

    private function savedDefinition(int $id): array
    {
        return self::savedDefinitionOf($this->db, $this->treeId, $this->userId, $id, 'person');
    }

    /** Regelwerk einer gespeicherten Suche dieser Art, sichtbar für den Benutzer (eigene oder für alle freigegebene) */
    public static function savedDefinitionOf(PDO $db, int $treeId, int $userId, int $id, string $kind): array
    {
        $stmt = $db->prepare('SELECT definition FROM saved_searches WHERE id = ? AND tree_id = ? AND kind = ? AND (user_id = ? OR shared = 1)');
        $stmt->execute([$id, $treeId, $kind, $userId]);
        $json = $stmt->fetchColumn();
        if ($json === false) throw new HttpError(404, 'Gespeicherte Suche nicht gefunden');
        return json_decode($json, true) ?: [];
    }

    /**
     * Gespeicherte Suche als Filter, gleich welcher Art: { kind, persons, families } (je [id => true]).
     * Personensuche: ihre Treffer und deren Familien (als Partner oder Kind);
     * Familiensuche: ihre Treffer und deren Partner und Kinder.
     */
    public function resolve(int $id): array
    {
        $stmt = $this->db->prepare('SELECT kind FROM saved_searches WHERE id = ? AND tree_id = ? AND (user_id = ? OR shared = 1)');
        $stmt->execute([$id, $this->treeId, $this->userId]);
        $kind = $stmt->fetchColumn();
        if ($kind === false) throw new HttpError(404, 'Gespeicherte Suche nicht gefunden');
        if ($kind === 'family') {
            $ff = new FamilyFilter($this->db, $this->treeId, $this->userId, $this);
            $families = $ff->evaluateSaved($id);
            return ['kind' => 'family', 'persons' => $ff->personsOf($families), 'families' => $families];
        }
        $persons = $this->evaluateSaved($id);
        return ['kind' => 'person', 'persons' => $persons, 'families' => array_fill_keys($this->familiesOf($persons), true)];
    }

    /** Wie resolve(), aber für ein (ungespeichertes) Regelwerk der Art 'person' oder 'family' */
    public function resolveDefinition(string $kind, mixed $def): array
    {
        if ($kind === 'family') {
            $ff = new FamilyFilter($this->db, $this->treeId, $this->userId, $this);
            $families = $ff->evaluate(FamilyFilter::normalize($def));
            return ['kind' => 'family', 'persons' => $ff->personsOf($families), 'families' => $families];
        }
        $persons = $this->evaluate(self::normalize($def));
        return ['kind' => 'person', 'persons' => $persons, 'families' => array_fill_keys($this->familiesOf($persons), true)];
    }

    // ── Prüfen ────────────────────────────────────────────────

    /** Regelwerk prüfen und vereinheitlichen; HttpError 422 bei Unbekanntem */
    public static function normalize(mixed $raw, int $depth = 0): array
    {
        if (!is_array($raw)) throw new HttpError(422, 'Keine Suche angegeben');
        if ($depth > self::MAX_DEPTH) throw new HttpError(422, 'Zu tief verschachtelt');
        $match = in_array($raw['match'] ?? '', ['all', 'any', 'none'], true) ? $raw['match'] : 'all';
        $rules = [];
        foreach (array_slice((array) ($raw['rules'] ?? []), 0, self::MAX_RULES) as $r) {
            if (!is_array($r)) continue;
            $text   = fn(string $k, int $max = 120) => mb_substr(trim((string) ($r[$k] ?? '')), 0, $max);
            $year   = fn(string $k) => is_numeric($r[$k] ?? null) && (int) $r[$k] >= 1 && (int) $r[$k] <= 9999 ? (int) $r[$k] : null;
            $person = fn() => (int) ($r['person'] ?? 0) ?: throw new HttpError(422, 'Bitte eine Person wählen');
            $gens   = fn() => is_numeric($r['generations'] ?? null) && (int) $r['generations'] >= 1 ? min(50, (int) $r['generations']) : null;
            $rules[] = match ($r['rule'] ?? '') {
                'group'   => ['rule' => 'group', ...self::normalize($r, $depth + 1)],
                'name'    => ['rule' => 'name', 'given' => $text('given'), 'surname' => $text('surname')],
                'sex'     => in_array($r['value'] ?? '', ['M', 'F', 'X', 'U'], true) ? ['rule' => 'sex', 'value' => $r['value']]
                             : throw new HttpError(422, 'Unbekanntes Geschlecht'),
                'parents' => ['rule' => 'parents', 'has' => (bool) ($r['has'] ?? true)],
                'event'   => [
                    'rule' => 'event', 'has' => (bool) ($r['has'] ?? true),
                    'type' => preg_match('/^[A-Z_]{1,10}$/', (string) ($r['type'] ?? '')) ? $r['type'] : '',
                    'from' => $year('from'), 'to' => $year('to'),
                    'place' => (int) ($r['place'] ?? 0) ?: null, 'place_label' => $text('place_label', 500),
                    'value' => $text('value'),
                    'cited' => in_array($r['cited'] ?? null, ['yes', 'no'], true) ? $r['cited'] : null,
                ],
                'ancestors', 'descendants' => ['rule' => $r['rule'], 'person' => $person(), 'person_label' => $text('person_label', 200),
                                               'generations' => $gens(), 'self' => (bool) ($r['self'] ?? false)],
                'relatives' => ['rule' => 'relatives', 'person' => $person(), 'person_label' => $text('person_label', 200),
                                'partners' => (bool) ($r['partners'] ?? false)],
                'saved'   => ['rule' => 'saved', 'id' => (int) ($r['id'] ?? 0) ?: throw new HttpError(422, 'Bitte eine gespeicherte Suche wählen')],
                'source'  => self::normalizeSource($r),
                'family'  => ['rule' => 'family', 'search' => (int) ($r['search'] ?? 0) ?: throw new HttpError(422, 'Bitte eine Familiensuche wählen'),
                              'role' => in_array($r['role'] ?? '', ['partner', 'child'], true) ? $r['role'] : 'any'],
                default   => throw new HttpError(422, 'Unbekannte Regel: ' . ($r['rule'] ?? '')),
            };
        }
        return ['match' => $match, 'rules' => $rules];
    }
}
