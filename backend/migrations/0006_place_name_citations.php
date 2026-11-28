<?php

declare(strict_types=1);

// 1.4.0 – Quellenangaben zu anderen Namen eines Orts (Schreibweise „Waltkirchen“ belegt in …).
// Orte gelten für alle Stammbäume, Quellen gehören zu einem – jede Quellenangabe hält deshalb ihren Stammbaum fest.
return function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS place_name_citations (
        id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        place_name_id INT UNSIGNED NOT NULL,
        tree_id       INT UNSIGNED NOT NULL COMMENT 'Stammbaum, zu dem die Quelle gehört',
        source_id     INT UNSIGNED NULL,
        page          VARCHAR(250) NULL,
        transcription TEXT         NULL,
        url           VARCHAR(500) NULL,
        quality       TINYINT UNSIGNED NULL COMMENT 'GEDCOM QUAY 0–3',
        sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
        FOREIGN KEY (place_name_id) REFERENCES place_names(id) ON DELETE CASCADE,
        FOREIGN KEY (tree_id)       REFERENCES trees(id)       ON DELETE CASCADE,
        FOREIGN KEY (source_id)     REFERENCES sources(id)     ON DELETE SET NULL,
        INDEX idx_name_tree (place_name_id, tree_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
