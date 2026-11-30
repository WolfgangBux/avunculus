<?php

declare(strict_types=1);

/**
 * Pfarreien: Ein Ort ist – ggf. nur für einen Zeitraum – in eine Pfarrei eingepfarrt (Tabelle place_parishes).
 * Das ist unabhängig von der politischen Ortshierarchie (places.parent_id); die Pfarrei ist selbst ein Ort.
 * Hat ein Ort keine eigene Angabe, gilt die des nächsten Oberorts, der eine hat (der Weiler gehört zur Pfarrei
 * seines Dorfs) – oder der nächste Oberort, der selbst eine Pfarrei ist (Ortstyp, TYPE_REGEXP): Orte, die in der
 * Ortsliste unter einer Pfarrei stehen („Ed, Pfarrei Mehring, Bistum Passau“), gehören zu ihr.
 * Eine Pfarrei kann ihrerseits einer übergeordneten Einheit angehören (Dekanat, Bistum, Landeskirche …) – gleiche
 * Tabelle; Zyklen werden beim Speichern verhindert.
 * Quellen (Kirchenbücher) nennen ihre Pfarrei in sources.parish_id.
 * Orte gelten für alle Stammbäume, die Zuordnungen also auch.
 */
final class Parishes
{
    /**
     * Ortstypen religiöser Verwaltungseinheiten. MariaDB-REGEXP, ohne Groß-/Kleinschreibung (Kollation).
     * LOCAL: Pfarrei-Ebene („Pfarrei“, „katholische Pfarrei“, „Expositur“, „Kultusgemeinde“ …) – nicht aber
     * „Pfarrdorf“ oder „Kirchdorf“ (Dörfer). UPPER: darüber (Dekanat, Bistum, Landeskirche …).
     * Gleiche Listen in frontend/src/api/places.js (isParishType, isUpperUnitType).
     */
    public const LOCAL_REGEXP = 'pfarrei|pfarrgemeinde|pfarrverband|pfarrkuratie|kuratie|expositur|kirchspiel|kirchengemeinde|kultusgemeinde|synagogengemeinde|parish|parafia|farnost|plébánia';
    public const UPPER_REGEXP = 'bistum|diözese|diozese|dekanat|landeskirche|kirchenkreis|kirchenprovinz|superintendentur|rabbinat|diocese|deanery|eparchie';
    public const TYPE_REGEXP  = self::LOCAL_REGEXP . '|' . self::UPPER_REGEXP;

    public function __construct(private readonly PDO $db) {}

    /** Eigene Zuordnungen eines Orts: [{id, parish_id, parish_name, year_from, year_to}] */
    public function forPlace(int $placeId): array
    {
        return $this->rows('pp.place_id = ?', [$placeId], 'pp.parish_id', 'parish');
    }

    /**
     * Geerbte Zuordnung: der nächste Oberort, der selbst eine Einheit ist, bzw. die Angabe des nächsten Oberorts mit
     * eigener Angabe – ['via' => {id, name}, 'parishes' => […], 'hierarchy' => bool] oder null.
     * Ist der Ort selbst eine Einheit (Pfarrei), zählen nur Oberorte, die Einheiten sind: Die Pfarrei des Dorfs, unter
     * dem eine Pfarrei in der Ortsliste steht, ist nicht ihr Bistum.
     */
    public function inherited(int $placeId, PlaceIndex $index): ?array
    {
        $path = $index->path($placeId);   // vom Größten bis zu diesem
        if (count($path) < 2) return null;
        $ids  = array_map(fn($p) => (int) $p['id'], array_slice($path, 0, -1));
        $stmt = $this->db->prepare('SELECT id, full_name, COALESCE(place_type, \'\') REGEXP ? AS is_parish FROM places WHERE id IN ('
                                 . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([self::TYPE_REGEXP, ...$ids]);
        $info = array_column($stmt->fetchAll(), null, 'id');
        $selfUnit = $this->isUnit($placeId);
        for ($i = count($path) - 2; $i >= 0; $i--) {
            $id  = (int) $path[$i]['id'];
            $via = ['id' => $id, 'name' => $path[$i]['name']];
            if ((int) ($info[$id]['is_parish'] ?? 0)) {
                return ['via' => $via, 'hierarchy' => true, 'parishes' => [
                    ['id' => 0, 'parish_id' => $id, 'parish_name' => $info[$id]['full_name'], 'year_from' => null, 'year_to' => null]]];
            }
            if ($selfUnit) continue;
            $rows = array_values(array_filter($this->forPlace($id), fn($r) => $r['parish_id'] !== $placeId));
            if ($rows) return ['via' => $via, 'parishes' => $rows, 'hierarchy' => false];
        }
        return null;
    }

    /** Ist der Ort selbst eine Einheit (Ortstyp oder als solche eingetragen)? */
    public function isUnit(int $placeId): bool
    {
        $stmt = $this->db->prepare('SELECT COALESCE(place_type, \'\') REGEXP ? OR EXISTS (SELECT 1 FROM place_parishes WHERE parish_id = ?)
                                    FROM places WHERE id = ?');
        $stmt->execute([self::TYPE_REGEXP, $placeId, $placeId]);
        return (bool) $stmt->fetchColumn();
    }

    /** Orte, die in diese Pfarrei eingepfarrt sind: [{id, place_id, place_name, year_from, year_to}] */
    public function members(int $parishId): array
    {
        $rows = $this->rows('pp.parish_id = ?', [$parishId], 'pp.place_id', 'place');
        usort($rows, fn($a, $b) => strcoll($a['place_name'], $b['place_name']) ?: ($a['year_from'] ?? 0) <=> ($b['year_from'] ?? 0));
        return $rows;
    }

    /** Wie oft ein Ort als Pfarrei vorkommt (Zuordnungen und Quellen aller Stammbäume) – solche Orte sind „benutzt“ */
    public function references(int $placeId): int
    {
        $stmt = $this->db->prepare('SELECT (SELECT COUNT(*) FROM place_parishes WHERE parish_id = ?)
                                         + (SELECT COUNT(*) FROM sources WHERE parish_id = ?)');
        $stmt->execute([$placeId, $placeId]);
        return (int) $stmt->fetchColumn();
    }

    /** IDs aller Orte, die irgendwo als Pfarrei vorkommen */
    public function usedAsParish(): array
    {
        return array_map('intval', $this->db->query('SELECT parish_id FROM place_parishes
                                                     UNION SELECT parish_id FROM sources WHERE parish_id IS NOT NULL')
                                            ->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Zuordnungen eines Orts ersetzen. $rows: [{parish_id, year_from?, year_to?}]; ungültige Zeilen (keine Pfarrei,
     * der Ort selbst, unbekannter Ort, Zyklus – die Einheit gehört schon zu diesem Ort) entfallen, vertauschte Jahre
     * werden getauscht.
     */
    public function save(int $placeId, array $rows): void
    {
        $clean = [];
        foreach ($rows as $r) {
            $r = (array) $r;
            $parish = (int) ($r['parish_id'] ?? 0);
            if ($parish <= 0 || $parish === $placeId) continue;
            [$from, $to] = [self::year($r['year_from'] ?? null), self::year($r['year_to'] ?? null)];
            if ($from !== null && $to !== null && $from > $to) [$from, $to] = [$to, $from];
            $clean[] = [$parish, $from, $to];
        }
        if ($clean) {
            $ids  = array_values(array_unique(array_column($clean, 0)));
            $stmt = $this->db->prepare('SELECT id FROM places WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute($ids);
            $known = array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
            $clean = array_values(array_filter($clean, fn($c) => isset($known[$c[0]]) && !$this->reaches($c[0], $placeId)));
        }
        $this->db->prepare('DELETE FROM place_parishes WHERE place_id = ?')->execute([$placeId]);
        $ins = $this->db->prepare('INSERT INTO place_parishes (place_id, parish_id, year_from, year_to, sort_order) VALUES (?, ?, ?, ?, ?)');
        foreach ($clean as $i => [$parish, $from, $to]) $ins->execute([$placeId, $parish, $from, $to, min($i, 255)]);
    }

    /** Beim Zusammenführen von Orten: Zuordnungen und Quellen von $src auf $dst umhängen */
    public function merge(int $src, int $dst): void
    {
        $this->db->prepare('UPDATE sources SET parish_id = ? WHERE parish_id = ?')->execute([$dst, $src]);
        // Zuordnungen des alten Orts nur übernehmen, wenn das Ziel keine eigenen hat
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM place_parishes WHERE place_id = ?');
        $stmt->execute([$dst]);
        if ((int) $stmt->fetchColumn()) {
            $this->db->prepare('DELETE FROM place_parishes WHERE place_id = ?')->execute([$src]);
        } else {
            $this->db->prepare('UPDATE place_parishes SET place_id = ? WHERE place_id = ?')->execute([$dst, $src]);
        }
        $this->db->prepare('UPDATE place_parishes SET parish_id = ? WHERE parish_id = ?')->execute([$dst, $src]);
        // in sich selbst eingepfarrt bzw. doppelt: entfernen
        $this->db->prepare('DELETE FROM place_parishes WHERE place_id = parish_id')->execute();
        $this->db->exec('DELETE a FROM place_parishes a JOIN place_parishes b
                         ON b.place_id = a.place_id AND b.parish_id = a.parish_id AND b.id < a.id
                            AND b.year_from <=> a.year_from AND b.year_to <=> a.year_to');
    }

    /** Führt die Kette der Zuordnungen von $from aus (aufwärts) zu $to? */
    private function reaches(int $from, int $to): bool
    {
        $stmt = $this->db->prepare('SELECT DISTINCT parish_id FROM place_parishes WHERE place_id = ?');
        [$todo, $seen] = [[$from], [$from => true]];
        while ($todo) {
            $stmt->execute([array_pop($todo)]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $next) {
                $next = (int) $next;
                if ($next === $to) return true;
                if (!isset($seen[$next])) { $seen[$next] = true; $todo[] = $next; }
            }
        }
        return false;
    }

    /** Jahr als Zahl (1–2999) oder null */
    private static function year(mixed $v): ?int
    {
        $v = trim((string) ($v ?? ''));
        return preg_match('/^\d{1,4}$/', $v) && (int) $v >= 1 && (int) $v <= 2999 ? (int) $v : null;
    }

    private function rows(string $where, array $params, string $otherCol, string $as): array
    {
        $stmt = $this->db->prepare("
            SELECT pp.id, $otherCol AS other_id, p.full_name, pp.year_from, pp.year_to
            FROM place_parishes pp JOIN places p ON p.id = $otherCol
            WHERE $where ORDER BY pp.sort_order, pp.year_from IS NOT NULL, pp.year_from, pp.id");
        $stmt->execute($params);
        return array_map(fn($r) => [
            'id'          => (int) $r['id'],
            "{$as}_id"    => (int) $r['other_id'],
            "{$as}_name"  => $r['full_name'],
            'year_from'   => $r['year_from'] !== null ? (int) $r['year_from'] : null,
            'year_to'     => $r['year_to'] !== null ? (int) $r['year_to'] : null,
        ], $stmt->fetchAll());
    }
}
