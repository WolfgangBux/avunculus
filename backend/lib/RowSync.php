<?php

declare(strict_types=1);

/**
 * Abgleich der Kindzeilen eines Besitzers (z. B. Namen einer Person, Quellenangaben eines Ereignisses):
 * Zeilen mit bekannter ID werden aktualisiert – die ID bleibt, damit Verweise und eine spätere
 * Änderungshistorie stabil sind –, neue angelegt, nicht mehr enthaltene mit deleteRest() gelöscht.
 *
 * Eine ID aus der Anfrage wird nur übernommen, wenn die Zeile zu diesem Besitzer gehört und in
 * diesem Abgleich noch nicht verwendet wurde; sonst wird eine neue Zeile angelegt.
 *
 *   $sync = new RowSync($db, 'person_names', 'person_id', $personId);
 *   foreach ($names as $n) $sync->save($n['id'] ?? null, [...Spalten...]);
 *   $sync->deleteRest();
 *
 * Der Besitzer kann auch aus mehreren Spalten bestehen (siehe Konstruktor).
 *
 * Tabellen- und Spaltennamen kommen immer aus dem Code, nie aus der Anfrage.
 */
final class RowSync
{
    /** @var array<int,true> */
    private array $existing;
    /** @var array<int,true> */
    private array $kept = [];
    private ?PDOStatement $insert = null;
    private ?PDOStatement $update = null;
    /** Bedingung für die Zeilen des Besitzers (benannte Parameter :_s…) */
    private string $where;
    /** @var array<string,mixed> */
    private array $whereParams = [];
    /** Besitzer-Spalten, die neue Zeilen erhalten (ohne Wertelisten) */
    private string $ownerSet = '';
    /** @var array<string,mixed> */
    private array $ownerParams = [];

    /**
     * $owner: Besitzer-Spalte mit $ownerId – oder mehrere Spalten → Wert (null erlaubt) bzw. Liste erlaubter Werte;
     * eine Spalte mit Liste erhält neue Zeilen nicht, die Zeile bringt sie selbst mit (z. B. part der Quellenangaben eines Orts).
     */
    public function __construct(
        private readonly PDO $db,
        private readonly string $table,
        string|array $owner,
        ?int $ownerId = null,
    ) {
        $scope = is_string($owner) ? [$owner => $ownerId] : $owner;
        $conds = [];
        $sets  = [];
        $i     = 0;
        foreach ($scope as $col => $value) {
            if (is_array($value)) {
                $names = [];
                foreach (array_values($value) as $v) { $names[] = ":_s$i"; $this->whereParams["_s$i"] = $v; $i++; }
                $conds[] = "$col IN (" . implode(', ', $names) . ')';
                continue;
            }
            $sets[] = "$col = :_s$i";
            $this->ownerParams["_s$i"] = $value;
            if ($value === null) {
                $conds[] = "$col IS NULL";
            } else {
                $conds[] = "$col = :_s$i";
                $this->whereParams["_s$i"] = $value;
            }
            $i++;
        }
        $this->where    = implode(' AND ', $conds);
        $this->ownerSet = implode(', ', $sets);
        $stmt = $db->prepare("SELECT id FROM $table WHERE $this->where");
        $stmt->execute($this->whereParams);
        $this->existing = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** Zeile speichern (Spalten ohne id und Besitzer); liefert ihre ID */
    public function save(mixed $id, array $row): int
    {
        $id = is_numeric($id) ? (int) $id : 0;
        if (isset($this->existing[$id]) && !isset($this->kept[$id])) {
            $this->update ??= $this->db->prepare("UPDATE $this->table SET " . self::assignments($row)
                                                . " WHERE id = :_id AND $this->where");
            $this->update->execute([...$row, ...$this->whereParams, '_id' => $id]);
        } else {
            $this->insert ??= $this->db->prepare("INSERT INTO $this->table SET $this->ownerSet, " . self::assignments($row));
            $this->insert->execute([...$row, ...$this->ownerParams]);
            $id = (int) $this->db->lastInsertId();
        }
        $this->kept[$id] = true;
        return $id;
    }

    /** Alle Zeilen des Besitzers löschen, die in diesem Abgleich nicht gespeichert wurden */
    public function deleteRest(): void
    {
        $gone = array_keys(array_diff_key($this->existing, $this->kept));
        if (!$gone) return;
        $in = implode(',', array_map(fn($k) => ":_g$k", array_keys($gone)));
        $this->db->prepare("DELETE FROM $this->table WHERE $this->where AND id IN ($in)")
            ->execute([...$this->whereParams, ...array_combine(array_map(fn($k) => "_g$k", array_keys($gone)), $gone)]);
    }

    private static function assignments(array $row): string
    {
        return implode(', ', array_map(fn($col) => "$col = :$col", array_keys($row)));
    }
}
