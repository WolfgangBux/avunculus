<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/GedcomDate.php';
require_once __DIR__ . '/../lib/PersonQuery.php';

// 1.9.0 – Sortier- und Filterspalten, damit SQL sortieren, seitenweise laden und filtern kann, statt alles in PHP zu tun:
//   person_events/family_events: date_sort, year_from, year_to aus dem GEDCOM-Datum (GedcomDate::columns)
//   persons: sort_surname, sort_given aus dem ersten Namen (PersonQuery::refreshSortNames), dazu sort_nosurname
//            (ohne Nachnamen ans Ende) als berechnete Spalte – Index (tree_id, sort_nosurname, sort_surname, sort_given)
// Außerdem entfallen Indizes, die ein anderer Index schon abdeckt.
return function (PDO $db): void {
    $index = function (string $table, string $name) use ($db): bool {
        $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?');
        $stmt->execute([$table, $name]);
        return (int) $stmt->fetchColumn() > 0;
    };

    foreach (['person_events', 'family_events'] as $table) {
        $db->exec("ALTER TABLE $table
            ADD COLUMN IF NOT EXISTS date_sort INT      NULL COMMENT 'Sortierschlüssel des Datums (GedcomDate::sortKey), NULL = ohne Jahr' AFTER event_date,
            ADD COLUMN IF NOT EXISTS year_from SMALLINT NULL COMMENT 'frühestes mögliche Jahr (0 = offen), NULL = nicht auswertbar' AFTER date_sort,
            ADD COLUMN IF NOT EXISTS year_to   SMALLINT NULL COMMENT 'spätestes mögliche Jahr (9999 = offen)' AFTER year_from");

        // Bestand nachrechnen (in einer Transaktion: sonst schreibt MariaDB jede Zeile einzeln auf die Platte)
        $rows = $db->query("SELECT id, event_date FROM $table WHERE event_date IS NOT NULL AND date_sort IS NULL AND year_from IS NULL")
                   ->fetchAll(PDO::FETCH_KEY_PAIR);
        $update = $db->prepare("UPDATE $table SET date_sort = ?, year_from = ?, year_to = ? WHERE id = ?");
        foreach (array_chunk($rows, 5000, true) as $chunk) {
            $db->beginTransaction();
            foreach ($chunk as $id => $date) {
                $c = GedcomDate::columns($date);
                if ($c['date_sort'] !== null || $c['year_from'] !== null) $update->execute([...array_values($c), $id]);
            }
            $db->commit();
        }
    }

    $db->exec("ALTER TABLE persons
        ADD COLUMN IF NOT EXISTS sort_surname VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'Nachname des ersten Namens (für die Sortierung)' AFTER is_private,
        ADD COLUMN IF NOT EXISTS sort_given   VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'Vorname des ersten Namens' AFTER sort_surname,
        ADD COLUMN IF NOT EXISTS sort_nosurname TINYINT(1) AS (sort_surname = '') PERSISTENT COMMENT 'ohne Nachnamen: ans Ende' AFTER sort_given");
    if (!$index('persons', 'idx_tree_sort')) {
        $db->exec('ALTER TABLE persons ADD INDEX idx_tree_sort (tree_id, sort_nosurname, sort_surname, sort_given)');
    }
    PersonQuery::refreshSortNames($db);

    // abgedeckt durch idx_tree_private (tree_id, is_private), uq_person_family_role (person_id, …), idx_checksum (tree_id, …)
    foreach ([['persons', 'idx_tree'], ['family_members', 'idx_person'], ['media', 'idx_tree']] as [$table, $name]) {
        if ($index($table, $name)) $db->exec("ALTER TABLE $table DROP INDEX $name");
    }
};
