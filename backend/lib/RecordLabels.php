<?php

declare(strict_types=1);

/**
 * Bezeichnungen von Datensätzen eines Stammbaums für Listen (Lesezeichen, Aufgaben): Person „Nachname, Vorname“
 * mit Lebensdaten, Familie „Partner + Partnerin“, Ort mit Oberorten, Quelle, Archiv, Medium.
 *
 *   (new RecordLabels($db, $treeId))->labels('person', [12, 13]);   // [12 => ['label' => …, 'detail' => …, 'sex' => …], …]
 *
 * Fehlende Datensätze fehlen im Ergebnis.
 */
final class RecordLabels
{
    public const TYPES = ['person', 'family', 'source', 'repository', 'place', 'media'];

    public function __construct(private readonly PDO $db, private readonly int $treeId) {}

    /** @return array<int, array{label: string, detail: ?string, sex: ?string}> */
    public function labels(string $type, array $ids): array
    {
        if (!$ids || !in_array($type, self::TYPES, true)) return [];
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        switch ($type) {
            case 'person':
                foreach ((new PersonQuery($this->db, $this->treeId))->slim($ids) as $p) {
                    $out[$p['id']] = ['label' => self::personName($p), 'detail' => self::lifeSpan($p), 'sex' => $p['sex']];
                }
                break;
            case 'family':
                $stmt = $this->db->prepare("SELECT f.id, fm.person_id FROM families f
                                            LEFT JOIN family_members fm ON fm.family_id = f.id AND fm.role IN ('HUSB', 'WIFE')
                                            WHERE f.tree_id = ? AND f.id IN ($in) ORDER BY f.id, fm.role");
                $stmt->execute([$this->treeId, ...$ids]);
                $partners = [];
                foreach ($stmt->fetchAll() as $r) {
                    $partners[(int) $r['id']] ??= [];
                    if ($r['person_id'] !== null) $partners[(int) $r['id']][] = (int) $r['person_id'];
                }
                $people = [];
                foreach ((new PersonQuery($this->db, $this->treeId))->slim(array_merge([], ...array_values($partners))) as $p) $people[$p['id']] = $p;
                foreach ($partners as $fid => $pids) {
                    $names = array_map(fn($pid) => isset($people[$pid]) ? self::personName($people[$pid]) : '–', $pids);
                    $out[$fid] = ['label' => implode(' + ', $names) ?: '#' . $fid, 'detail' => null, 'sex' => null];
                }
                break;
            case 'place':
                $stmt = $this->db->prepare("SELECT id, name, full_name FROM places WHERE id IN ($in)");
                $stmt->execute($ids);
                foreach ($stmt->fetchAll() as $r) {
                    $rest = trim(mb_substr((string) $r['full_name'], mb_strlen((string) $r['name'])), ', ');
                    $out[(int) $r['id']] = ['label' => $r['name'], 'detail' => $rest !== '' ? $rest : null, 'sex' => null];
                }
                break;
            default:
                [$table, $label, $detail] = match ($type) {
                    'source'     => ['sources', 'title', 'abbreviation'],
                    'repository' => ['repositories', 'name', 'NULL'],
                    'media'      => ['media', "COALESCE(NULLIF(title, ''), original_name, file_name)", 'NULL'],
                };
                $stmt = $this->db->prepare("SELECT id, $label AS label, $detail AS detail FROM $table WHERE tree_id = ? AND id IN ($in)");
                $stmt->execute([$this->treeId, ...$ids]);
                foreach ($stmt->fetchAll() as $r) $out[(int) $r['id']] = ['label' => (string) $r['label'], 'detail' => $r['detail'], 'sex' => null];
        }
        return $out;
    }

    /** „Nachname, Vorname“ wie in der Personenliste */
    private static function personName(array $p): string
    {
        $surname = trim(($p['surname_prefix'] ?? '') . ' ' . ($p['surname'] ?? ''));
        if ($surname === '' && !empty($p['alt_surname'])) return trim(($p['given_name'] ?: '–') . ' (' . $p['alt_surname'] . ')');
        return implode(', ', array_filter([$surname, $p['given_name'] ?? ''], fn($v) => $v !== '')) ?: '–';
    }

    private static function lifeSpan(array $p): ?string
    {
        $b = GedcomDate::extractYear((string) ($p['birth_date'] ?? ''));
        $d = GedcomDate::extractYear((string) ($p['death_date'] ?? ''));
        return match (true) { $b && $d => "$b – $d", (bool) $b => "* $b", (bool) $d => "† $d", default => null };
    }
}
