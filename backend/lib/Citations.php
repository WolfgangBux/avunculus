<?php

declare(strict_types=1);

/**
 * Quellenangaben (GEDCOM SOURCE_CITATION) lesen und speichern, für alle Tabellen *_citations. Sie haben dieselben
 * Spalten (source_id, page, transcription, url, GedcomTags::CITATION_DETAILS, quality, sort_order) und unterscheiden
 * sich nur im Besitzer. place_citations und place_name_citations gehören zusätzlich zu einem Stammbaum: Orte gelten
 * für alle Stammbäume, Quellen gehören zu einem.
 *
 * Eine Quellenangabe in API-Antworten: { id, source_id, page, transcription, url, entry_date, cited_event, cited_role,
 * notes, quality, source_title, source_abbreviation, media } – bei place_citations dazu part.
 *
 * Tabellen- und Spaltennamen kommen immer aus dem Code, nie aus der Anfrage.
 */
final class Citations
{
    /** Tabellen, deren Quellenangaben je Stammbaum gelten */
    private const PER_TREE = ['place_citations', 'place_name_citations'];

    public function __construct(private readonly PDO $db, private readonly int $treeId) {}

    /** Verlässlichkeit einer Quellenangabe (GEDCOM QUAY 0–3), sonst null */
    public static function quality(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v >= 0 && (int) $v <= 3 ? (int) $v : null;
    }

    /**
     * Quellenangaben je Besitzer: Wert von $ownerCol → Liste in Reihenfolge, mit Titel der Quelle und Medien.
     * $where: weitere Bedingungen, Spalte → Wert oder Liste erlaubter Werte.
     */
    public function read(string $table, string $ownerCol, array $ownerIds, array $where = []): array
    {
        $ownerIds = array_values(array_unique(array_filter(array_map('intval', $ownerIds))));
        if (!$ownerIds) return [];
        if (in_array($table, self::PER_TREE, true)) $where['tree_id'] = $this->treeId;
        $sql    = "c.$ownerCol IN (" . implode(',', array_fill(0, count($ownerIds), '?')) . ')';
        $params = $ownerIds;
        foreach ($where as $col => $values) {
            $values = array_values((array) $values);
            $sql   .= " AND c.$col IN (" . implode(',', array_fill(0, count($values), '?')) . ')';
            $params = [...$params, ...$values];
        }
        $stmt = $this->db->prepare("
            SELECT c.*, c.$ownerCol AS owner_key, s.title AS source_title, s.abbreviation AS source_abbreviation
            FROM $table c LEFT JOIN sources s ON s.id = c.source_id
            WHERE $sql
            ORDER BY c.$ownerCol, c.sort_order, c.id
        ");
        $stmt->execute($params);
        $rows  = $stmt->fetchAll();
        $kind  = MediaLinks::CITATION_KINDS[$table] ?? null;
        $media = $kind ? (new MediaLinks($this->db, $this->treeId))->fetch($kind, array_column($rows, 'id')) : [];
        $out   = [];
        foreach ($rows as $c) {
            $out[(int) $c['owner_key']][] = [
                'id'                  => (int) $c['id'],
                'source_id'           => $c['source_id'] !== null ? (int) $c['source_id'] : null,
                'page'                => $c['page'],
                'transcription'       => $c['transcription'],
                'url'                 => $c['url'],
                ...GedcomTags::citationDetailsOf($c),
                'quality'             => $c['quality'] !== null ? (int) $c['quality'] : null,
                'source_title'        => $c['source_title'],
                'source_abbreviation' => $c['source_abbreviation'],
                'media'               => $media[(int) $c['id']] ?? [],
            ] + (isset($c['part']) ? ['part' => $c['part']] : []);
        }
        return $out;
    }

    /**
     * Quellenangaben eines Besitzers abgleichen (siehe RowSync): bekannte IDs bleiben, neue werden angelegt, fehlende
     * gelöscht. $owner: Spalten, die die Angaben festlegen, z. B. ['person_id' => 5]. $parts (nur place_citations): die
     * Angaben tragen ihren Teil selbst, einen von diesen (sonst den ersten). Nur Quellen dieses Stammbaums ($valid, sonst
     * hier ermittelt); leere Angaben entfallen. Medien (SOUR.OBJE) werden mitgespeichert, wo die Tabelle welche hat.
     */
    public function write(string $table, array $owner, array $citations, array $parts = [], ?array $valid = null): void
    {
        if (in_array($table, self::PER_TREE, true)) $owner['tree_id'] = $this->treeId;
        if ($parts) $owner['part'] = $parts;
        $sync  = new RowSync($this->db, $table, $owner);
        $links = isset(MediaLinks::CITATION_KINDS[$table]) ? new MediaLinks($this->db, $this->treeId) : null;
        $valid ??= $this->validSources($citations);
        $order = 0;
        foreach ($citations as $c) {
            if (!is_array($c) && !is_object($c)) continue;
            $c   = (array) $c;
            $row = self::row($c, $valid);
            if (!array_filter($row) && !($links && !empty($c['media']))) continue;
            $row += ['quality' => self::quality($c['quality'] ?? null), 'sort_order' => min($order++, 255)];
            if ($parts) $row['part'] = in_array($c['part'] ?? null, $parts, true) ? $c['part'] : $parts[0];
            $cid = $sync->save($c['id'] ?? null, $row);
            $links?->saveForCitation($table, $cid, $c);
        }
        $sync->deleteRest();
    }

    /** Spalten einer Quellenangabe aus der Eingabe (ohne quality und sort_order): getrimmt, gekürzt, leer → null */
    public static function row(array $c, array $valid): array
    {
        $str      = fn(string $k, int $max) => is_scalar($c[$k] ?? null) && ($v = trim((string) $c[$k])) !== '' ? mb_substr($v, 0, $max) : null;
        $sourceId = is_numeric($c['source_id'] ?? null) ? (int) $c['source_id'] : 0;
        return [
            'source_id'     => isset($valid[$sourceId]) ? $sourceId : null,
            'page'          => $str('page', 250),
            'transcription' => $str('transcription', 65000),
            'url'           => $str('url', 500),
            ...GedcomTags::citationDetails($c),
        ];
    }

    /** Quellen dieses Stammbaums unter denen der Angaben (Listen von Angaben werden zusammengefasst): ID → true */
    public function validSources(array ...$lists): array
    {
        $ids = [];
        foreach ($lists as $list) {
            foreach ($list as $c) {
                $c = is_object($c) ? (array) $c : $c;
                if (is_array($c) && is_numeric($c['source_id'] ?? null) && (int) $c['source_id'] > 0) $ids[(int) $c['source_id']] = true;
            }
        }
        if (!$ids) return [];
        $ids  = array_keys($ids);
        $stmt = $this->db->prepare('SELECT id FROM sources WHERE tree_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$this->treeId, ...$ids]);
        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }
}
