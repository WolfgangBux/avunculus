<?php

declare(strict_types=1);

// 1.9.0 – GEDCOM-L-Ortsdatensätze (_LOC) vollständig: Sprache, Gültigkeit und Quellen des Namens, Gültigkeit und
// Quellen der Ortsart, Konfession (RELI), weitere Zugehörigkeiten mit Art und Zeitraum (_LOC.TYPE POLI/RELI/GEOG/CULT),
// frühere Ortsarten, Postleitzahlen, Einwohnerzahlen und andere Kennzahlen (_DMGD), amtliche Kennungen (_AIDN),
// Abkürzungen von Namen (NAME.ABBR), Ereignisse am Ort (EVEN) und Quellenangaben zum Ort.
// Orte gelten für alle Stammbäume; Quellenangaben gehören zu einem (tree_id), wie bei place_name_citations.
return function (PDO $db): void {
    $db->exec("ALTER TABLE places
        ADD COLUMN IF NOT EXISTS name_language VARCHAR(40)  NULL COMMENT 'Sprache des Namens (NAME.LANG, BCP 47, z. B. de)' AFTER name,
        ADD COLUMN IF NOT EXISTS name_date     VARCHAR(100) NULL COMMENT 'Gültigkeit des Namens (NAME.DATE)' AFTER name_language,
        ADD COLUMN IF NOT EXISTS type_date     VARCHAR(100) NULL COMMENT 'Gültigkeit der Ortsart (TYPE.DATE)' AFTER place_type,
        ADD COLUMN IF NOT EXISTS religion      VARCHAR(120) NULL COMMENT 'Konfession (RELI), z. B. katholisch' AFTER type_date");

    $db->exec("CREATE TABLE IF NOT EXISTS place_jurisdictions (
        id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        place_id    INT UNSIGNED NOT NULL,
        parent_id   INT UNSIGNED NOT NULL COMMENT 'übergeordneter Ort',
        kind        VARCHAR(4)   NOT NULL DEFAULT 'POLI' COMMENT 'POLI politisch, RELI kirchlich, GEOG geographisch, CULT kulturell',
        date_period VARCHAR(100) NULL     COMMENT 'Zeitraum als GEDCOM-Datum, z. B. FROM 1818 TO 1920',
        sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
        FOREIGN KEY (place_id)  REFERENCES places(id) ON DELETE CASCADE,
        FOREIGN KEY (parent_id) REFERENCES places(id) ON DELETE CASCADE,
        INDEX idx_place (place_id),
        INDEX idx_parent (parent_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS place_facts (
        id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        place_id      INT UNSIGNED NOT NULL,
        place_name_id INT UNSIGNED NULL COMMENT 'nur ABBR: Abkürzung dieses anderen Namens (NULL = des Hauptnamens)',
        fact          VARCHAR(4)   NOT NULL COMMENT 'TYPE frühere/weitere Ortsart, POST Postleitzahl, DMGD Kennzahl, AIDN amtliche Kennung, ABBR Abkürzung, EVEN Ereignis',
        value         VARCHAR(250) NULL,
        kind          VARCHAR(120) NULL COMMENT 'TYPE der Angabe, z. B. Einwohner, Fläche, ISO 3166-1, Gemeindeschlüssel',
        date_period   VARCHAR(100) NULL,
        notes         TEXT         NULL,
        sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
        FOREIGN KEY (place_id)      REFERENCES places(id)      ON DELETE CASCADE,
        FOREIGN KEY (place_name_id) REFERENCES place_names(id) ON DELETE CASCADE,
        INDEX idx_place (place_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS place_citations (
        id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        place_id        INT UNSIGNED NOT NULL,
        tree_id         INT UNSIGNED NOT NULL COMMENT 'Stammbaum, zu dem die Quelle gehört',
        part            VARCHAR(5)   NOT NULL DEFAULT 'PLACE' COMMENT 'PLACE Ort, NAME Hauptname, TYPE Ortsart, FACT Angabe, JURIS Zugehörigkeit',
        fact_id         INT UNSIGNED NULL,
        jurisdiction_id INT UNSIGNED NULL,
        source_id       INT UNSIGNED NULL,
        page            VARCHAR(250) NULL,
        transcription   TEXT         NULL,
        entry_date      VARCHAR(100) NULL COMMENT 'DATA.DATE – Datum des Eintrags in der Quelle',
        cited_event     VARCHAR(120) NULL COMMENT 'EVEN – Ereignis, für das die Quelle angelegt wurde',
        cited_role      VARCHAR(120) NULL COMMENT 'EVEN.ROLE',
        notes           TEXT         NULL COMMENT 'NOTE zur Quellenangabe',
        url             VARCHAR(500) NULL,
        quality         TINYINT UNSIGNED NULL COMMENT 'GEDCOM QUAY 0–3',
        sort_order      TINYINT UNSIGNED NOT NULL DEFAULT 0,
        FOREIGN KEY (place_id)        REFERENCES places(id)              ON DELETE CASCADE,
        FOREIGN KEY (tree_id)         REFERENCES trees(id)               ON DELETE CASCADE,
        FOREIGN KEY (fact_id)         REFERENCES place_facts(id)         ON DELETE CASCADE,
        FOREIGN KEY (jurisdiction_id) REFERENCES place_jurisdictions(id) ON DELETE CASCADE,
        FOREIGN KEY (source_id)       REFERENCES sources(id)             ON DELETE SET NULL,
        INDEX idx_place_tree (place_id, tree_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
