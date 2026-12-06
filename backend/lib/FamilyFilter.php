<?php

declare(strict_types=1);

/**
 * Familienfilter (erweiterte Suche, Art „Familien“): ein Regelwerk auswerten, als Menge von Familien-IDs.
 * Aufbau wie bei PersonFilter, nur mit Regeln für Familien:
 *   { match: 'all' | 'any' | 'none', rules: [ … ] }
 *     { rule: 'group',    match, rules }
 *     { rule: 'event',    has: bool, type?, from?, to?, place?, cited? }   – Familienereignis (Heirat, Verlobung, Scheidung …)
 *     { rule: 'children', min?, max? }                     – Zahl der Kinder
 *     { rule: 'partners', value: 'two' | 'one' | 'none' }   – erfasste Partner
 *     { rule: 'partner',  search, both? }                  – ein (bzw. beide) Partner aus einer gespeicherten Personensuche
 *     { rule: 'source',   source, page? }                  – Quellenangabe an der Familie oder einem Familienereignis
 *     { rule: 'saved',    id }                             – Treffer einer anderen gespeicherten Familiensuche
 */
final class FamilyFilter
{
    private const MAX_DEPTH = 6;
    public const EVENT_TYPES = ['MARR', 'MARB', 'MARC', 'MARL', 'ENGA', 'DIV', 'DIVF', 'ANUL', 'CENS', 'RESI', 'EVEN'];

    private ?array $all = null;
    private ?array $members = null;
    private array $savedStack = [];

    public function __construct(private readonly PDO $db, private readonly int $treeId, private readonly int $userId,
                                private readonly ?PersonFilter $persons = null) {}

    /** Familien-IDs, auf die das (geprüfte) Regelwerk zutrifft: [id => true] */
    public function evaluate(array $def, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) throw new HttpError(422, 'Zu tief verschachtelt');
        if (!$def['rules']) return $def['match'] === 'none' ? $this->all() : [];
        $result = null;
        foreach ($def['rules'] as $rule) {
            $set = $this->rule($rule, $depth);
            if ($result === null) $result = $set;
            elseif ($def['match'] === 'all') $result = array_intersect_key($result, $set);
            else $result += $set;
        }
        return $def['match'] === 'none' ? array_diff_key($this->all(), $result) : $result;
    }

    public function evaluateSaved(int $id, int $depth = 0): array
    {
        if (in_array($id, $this->savedStack, true)) throw new HttpError(422, 'Eine gespeicherte Suche verweist auf sich selbst');
        $def = PersonFilter::savedDefinitionOf($this->db, $this->treeId, $this->userId, $id, 'family');
        $this->savedStack[] = $id;
        try { return $this->evaluate(self::normalize($def), $depth + 1); }
        finally { array_pop($this->savedStack); }
    }

    /** Partner und Kinder dieser Familien (für einen Teilexport bzw. Personenlisten) */
    public function personsOf(array $familyIds): array
    {
        $out = [];
        foreach ($familyIds as $fid => $_) foreach ($this->members()[$fid] ?? [] as [$p]) $out[$p] = true;
        return $out;
    }

    private function rule(array $r, int $depth): array
    {
        return match ($r['rule']) {
            'group'    => $this->evaluate($r, $depth + 1),
            'event'    => $this->ruleEvent($r),
            'children' => $this->ruleChildren($r),
            'partners' => $this->rulePartners($r),
            'partner'  => $this->rulePartner($r, $depth),
            'source'   => $this->ruleSource($r),
            'saved'    => $this->evaluateSaved($r['id'], $depth),
        };
    }

    private function ruleEvent(array $r): array
    {
        $where = ['f.tree_id = ?']; $args = [$this->treeId];
        if ($r['type'] !== '') { $where[] = 'e.event_type = ?'; $args[] = $r['type']; }
        if ($r['place'] !== null) {
            $places  = (new PlaceIndex($this->db))->subtree($r['place']);
            $where[] = 'e.place_id IN (' . implode(',', array_fill(0, count($places), '?')) . ')';
            array_push($args, ...$places);
        }
        if ($r['cited'] !== null) {
            $where[] = ($r['cited'] === 'yes' ? '' : 'NOT ') . 'EXISTS (SELECT 1 FROM family_event_citations c WHERE c.event_id = e.id)';
        }
        $stmt = $this->db->prepare('SELECT e.family_id, e.event_date FROM family_events e JOIN families f ON f.id = e.family_id WHERE '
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
            $found[(int) $row['family_id']] = true;
        }
        return $r['has'] ? $found : array_diff_key($this->all(), $found);
    }

    private function ruleChildren(array $r): array
    {
        $out = [];
        foreach ($this->all() as $fid => $_) {
            $n = count(array_filter($this->members()[$fid] ?? [], fn($m) => $m[1] === 'CHIL'));
            if (($r['min'] === null || $n >= $r['min']) && ($r['max'] === null || $n <= $r['max'])) $out[$fid] = true;
        }
        return $out;
    }

    private function rulePartners(array $r): array
    {
        $want = ['none' => 0, 'one' => 1, 'two' => 2][$r['value']];
        $out = [];
        foreach ($this->all() as $fid => $_) {
            $n = count(array_filter($this->members()[$fid] ?? [], fn($m) => $m[1] !== 'CHIL'));
            if (min($n, 2) === $want) $out[$fid] = true;
        }
        return $out;
    }

    private function rulePartner(array $r, int $depth): array
    {
        $people = ($this->persons ?? new PersonFilter($this->db, $this->treeId, $this->userId))->evaluateSaved($r['search'], $depth);
        $out = [];
        foreach ($this->all() as $fid => $_) {
            $partners = array_column(array_filter($this->members()[$fid] ?? [], fn($m) => $m[1] !== 'CHIL'), 0);
            $hits = count(array_filter($partners, fn($p) => isset($people[$p])));
            if ($r['both'] ? ($hits > 0 && $hits === count($partners)) : $hits > 0) $out[$fid] = true;
        }
        return $out;
    }

    private function ruleSource(array $r): array
    {
        $page = $r['page'] !== '' ? ' AND c.page LIKE ?' : '';
        $one  = [$r['source'], ...($page ? ['%' . addcslashes($r['page'], '%_\\') . '%'] : [])];
        $stmt = $this->db->prepare("
            SELECT e.family_id FROM family_event_citations c JOIN family_events e ON e.id = c.event_id WHERE c.source_id = ?$page
            UNION SELECT c.family_id FROM family_citations c WHERE c.source_id = ?$page
        ");
        $stmt->execute([...$one, ...$one]);
        return array_intersect_key(array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true), $this->all());
    }

    /** alle Familien des Baums */
    public function all(): array
    {
        if ($this->all === null) {
            $stmt = $this->db->prepare('SELECT id FROM families WHERE tree_id = ?');
            $stmt->execute([$this->treeId]);
            $this->all = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
        }
        return $this->all;
    }

    /** Mitglieder je Familie: [familie => [[person, rolle], …]] */
    private function members(): array
    {
        if ($this->members === null) {
            $stmt = $this->db->prepare('SELECT fm.family_id, fm.person_id, fm.role FROM family_members fm
                                        JOIN families f ON f.id = fm.family_id WHERE f.tree_id = ?');
            $stmt->execute([$this->treeId]);
            $this->members = [];
            while ($m = $stmt->fetch(PDO::FETCH_NUM)) $this->members[(int) $m[0]][] = [(int) $m[1], $m[2]];
        }
        return $this->members;
    }

    /** Regelwerk prüfen und vereinheitlichen; HttpError 422 bei Unbekanntem */
    public static function normalize(mixed $raw, int $depth = 0): array
    {
        if (!is_array($raw)) throw new HttpError(422, 'Keine Suche angegeben');
        if ($depth > self::MAX_DEPTH) throw new HttpError(422, 'Zu tief verschachtelt');
        $match = in_array($raw['match'] ?? '', ['all', 'any', 'none'], true) ? $raw['match'] : 'all';
        $rules = [];
        foreach (array_slice((array) ($raw['rules'] ?? []), 0, PersonFilter::MAX_RULES) as $r) {
            if (!is_array($r)) continue;
            $text = fn(string $k, int $max = 120) => mb_substr(trim((string) ($r[$k] ?? '')), 0, $max);
            $year = fn(string $k) => is_numeric($r[$k] ?? null) && (int) $r[$k] >= 1 && (int) $r[$k] <= 9999 ? (int) $r[$k] : null;
            $count = fn(string $k) => is_numeric($r[$k] ?? null) && (int) $r[$k] >= 0 ? min(99, (int) $r[$k]) : null;
            $rules[] = match ($r['rule'] ?? '') {
                'group'    => ['rule' => 'group', ...self::normalize($r, $depth + 1)],
                'event'    => [
                    'rule' => 'event', 'has' => (bool) ($r['has'] ?? true),
                    'type' => in_array($r['type'] ?? '', self::EVENT_TYPES, true) ? $r['type'] : '',
                    'from' => $year('from'), 'to' => $year('to'),
                    'place' => (int) ($r['place'] ?? 0) ?: null, 'place_label' => $text('place_label', 500),
                    'cited' => in_array($r['cited'] ?? null, ['yes', 'no'], true) ? $r['cited'] : null,
                ],
                'children' => ['rule' => 'children', 'min' => $count('min'), 'max' => $count('max')],
                'partners' => in_array($r['value'] ?? '', ['two', 'one', 'none'], true) ? ['rule' => 'partners', 'value' => $r['value']]
                              : throw new HttpError(422, 'Unbekannte Angabe zu den Partnern'),
                'partner'  => ['rule' => 'partner', 'search' => (int) ($r['search'] ?? 0) ?: throw new HttpError(422, 'Bitte eine Personensuche wählen'),
                               'both' => (bool) ($r['both'] ?? false)],
                'source'   => ['rule' => 'source', 'source' => (int) ($r['source'] ?? 0) ?: throw new HttpError(422, 'Bitte eine Quelle wählen'),
                               'source_label' => $text('source_label', 300), 'page' => $text('page')],
                'saved'    => ['rule' => 'saved', 'id' => (int) ($r['id'] ?? 0) ?: throw new HttpError(422, 'Bitte eine gespeicherte Suche wählen')],
                default    => throw new HttpError(422, 'Unbekannte Regel: ' . ($r['rule'] ?? '')),
            };
        }
        return ['match' => $match, 'rules' => $rules];
    }
}
