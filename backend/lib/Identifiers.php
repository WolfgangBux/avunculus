<?php

declare(strict_types=1);

/**
 * Kennungen von Familien, Quellen, Archiven und Medien: eigene Referenznummer (REFN mit TYPE), eindeutige
 * Kennung (UID, in 5.5.1 _UID) und externe Kennung (GEDCOM 7 EXID mit TYPE als URI). Personen haben dafür
 * Kennnummern (IDNO-Ereignisse).
 *
 *   $ids = new Identifiers($db);
 *   $ids->fetch('source', [12, 13]);           // [12 => [['id' => …, 'kind' => 'REFN', 'value' => …, 'type' => …]], …]
 *   $ids->save('source', 12, $rows);           // abgleichen (IDs bleiben)
 *   $ids->move('source', 13, 12);              // beim Zusammenführen
 */
final class Identifiers
{
    /** Besitzer → [Tabelle, Spalte] (Namen kommen nur aus dem Code) */
    public const TABLES = [
        'family'     => ['family_identifiers', 'family_id'],
        'source'     => ['source_identifiers', 'source_id'],
        'repository' => ['repository_identifiers', 'repository_id'],
        'media'      => ['media_identifiers', 'media_id'],
    ];

    public const KINDS = ['REFN', 'UID', 'EXID'];

    public function __construct(private readonly PDO $db) {}

    /** @return array<int, list<array{id:int, kind:string, value:string, type:?string}>> */
    public function fetch(string $owner, array $ids): array
    {
        [$table, $col] = self::TABLES[$owner];
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) return [];
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $stmt = $this->db->prepare("SELECT id, $col AS owner, kind, value, type FROM $table
                                        WHERE $col IN (" . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY sort_order, id');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['owner']][] = ['id' => (int) $r['id'], 'kind' => $r['kind'], 'value' => $r['value'], 'type' => $r['type']];
            }
        }
        return $out;
    }

    /** Eingabe → gültige Zeilen (leere entfallen, unbekannte Art wird REFN) */
    public static function clean(mixed $rows): array
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            if (!is_array($r)) continue;
            $value = is_scalar($r['value'] ?? null) ? mb_substr(trim((string) $r['value']), 0, 250) : '';
            if ($value === '') continue;
            $type = is_scalar($r['type'] ?? null) ? mb_substr(trim((string) $r['type']), 0, 250) : '';
            $kind = in_array($r['kind'] ?? '', self::KINDS, true) ? $r['kind'] : 'REFN';
            $out[] = ['id' => $r['id'] ?? null, 'kind' => $kind, 'value' => $value, 'type' => $kind === 'UID' || $type === '' ? null : $type];
        }
        return $out;
    }

    public function save(string $owner, int $ownerId, mixed $rows): void
    {
        [$table, $col] = self::TABLES[$owner];
        $sync = new RowSync($this->db, $table, $col, $ownerId);
        foreach (self::clean($rows) as $i => $r) {
            $sync->save($r['id'], ['kind' => $r['kind'], 'value' => $r['value'], 'type' => $r['type'], 'sort_order' => min($i, 255)]);
        }
        $sync->deleteRest();
    }

    /** Kennungen ergänzen (Import); schon vorhandene entfallen */
    public function add(string $owner, int $ownerId, array $rows): void
    {
        [$table, $col] = self::TABLES[$owner];
        $have = [];
        $order = 0;
        foreach ($this->fetch($owner, [$ownerId])[$ownerId] ?? [] as $r) { $have[self::label($r)] = true; $order++; }
        $ins = $this->db->prepare("INSERT INTO $table ($col, kind, value, type, sort_order) VALUES (?, ?, ?, ?, ?)");
        foreach (self::clean($rows) as $r) {
            if (isset($have[self::label($r)])) continue;
            $have[self::label($r)] = true;
            $ins->execute([$ownerId, $r['kind'], $r['value'], $r['type'], min($order++, 255)]);
        }
    }

    /** Kennungen von $from hinter die von $to hängen; schon vorhandene entfallen */
    public function move(string $owner, int $from, int $to): void
    {
        [$table, $col] = self::TABLES[$owner];
        $rows = $this->fetch($owner, [$from, $to]);
        $have = array_flip(array_map([self::class, 'label'], $rows[$to] ?? []));
        $del  = $this->db->prepare("DELETE FROM $table WHERE id = ?");
        foreach ($rows[$from] ?? [] as $r) if (isset($have[self::label($r)])) $del->execute([$r['id']]);
        $this->db->prepare("UPDATE $table SET $col = ?, sort_order = LEAST(255, sort_order + 100) WHERE $col = ?")->execute([$to, $from]);
    }

    /** Text für Verlauf und Vergleich, z. B. „REFN 4711 (Kartei)“ */
    public static function label(array $r): string
    {
        return trim("{$r['kind']} {$r['value']}" . (($r['type'] ?? '') !== '' ? " ({$r['type']})" : ''));
    }
}
