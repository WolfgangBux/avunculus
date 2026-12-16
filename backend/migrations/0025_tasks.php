<?php

declare(strict_types=1);

// 1.10.0 – Aufgaben (Forschungsaufgaben, Briefverkehr …) an Personen und Familien, GEDCOM _TODO nach dem
// Entscheidungsvorschlag der Gedcom-L (kompatibel zu Legacy, RootsMagic, Brother's Keeper). Siehe backend/lib/Tasks.php.
return function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS tasks (
        id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tree_id        INT UNSIGNED NOT NULL,
        person_id      INT UNSIGNED NULL     COMMENT 'Aufgabe an einer Person (INDI._TODO) …',
        family_id      INT UNSIGNED NULL     COMMENT '… oder an einer Familie (FAM._TODO)',
        description    VARCHAR(500) NOT NULL COMMENT 'DESC – Beschreibung (einzeilig)',
        category       VARCHAR(120) NULL     COMMENT '_CAT – Kategorie',
        priority       TINYINT UNSIGNED NULL COMMENT '_PRTY – 0 hoch … 5 mittel … 8 niedrig',
        task_type      TINYINT UNSIGNED NULL COMMENT 'TYPE – 0 Forschung, 1 Briefverkehr, 2 Sonstiges',
        status         VARCHAR(10)  NOT NULL DEFAULT 'open' COMMENT 'STAT – open, completed, auto (vom Programm erzeugt)',
        created_date   DATE         NULL     COMMENT 'DATE – angelegt',
        completed_date DATE         NULL     COMMENT '_CDATE – erledigt',
        reminder_date  DATE         NULL     COMMENT '_RDATE – Erinnerung',
        details        TEXT         NULL     COMMENT 'NOTE – Aufgabe ausführlich',
        solution       TEXT         NULL     COMMENT 'DATA – Ergebnis, Lösung',
        repository_id  INT UNSIGNED NULL     COMMENT 'REPO – Archiv, an das sich die Aufgabe richtet',
        uid            VARCHAR(100) NULL     COMMENT '_UID',
        sort_order     TINYINT UNSIGNED NOT NULL DEFAULT 0,
        FOREIGN KEY (tree_id)       REFERENCES trees(id)        ON DELETE CASCADE,
        FOREIGN KEY (person_id)     REFERENCES persons(id)      ON DELETE CASCADE,
        FOREIGN KEY (family_id)     REFERENCES families(id)     ON DELETE CASCADE,
        FOREIGN KEY (repository_id) REFERENCES repositories(id) ON DELETE SET NULL,
        INDEX idx_tree (tree_id, status),
        INDEX idx_person (person_id),
        INDEX idx_family (family_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
