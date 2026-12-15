<?php

declare(strict_types=1);

// 1.9.0 – Medien, Kennungen und Ortsumschriften vollständig wie GEDCOM:
// Medienart (FILE.FORM.TYPE bzw. 7.0 MEDI), Quellenangaben an Medien (OBJE.SOUR), Kennungen an Familien,
// Quellen, Archiven und Medien (REFN mit TYPE, UID/_UID, 7.0 EXID mit TYPE) und Umschriften von Ortsnamen
// (PLAC.ROMN/FONE mit TYPE, 7.0 PLAC.TRAN mit LANG).
return function (PDO $db): void {
    $db->exec("ALTER TABLE media
        ADD COLUMN IF NOT EXISTS media_type VARCHAR(30) NULL COMMENT 'FILE.FORM.TYPE / MEDI – Art des Mediums (PHOTO, BOOK …)' AFTER mime_type");

    $db->exec("ALTER TABLE place_names
        ADD COLUMN IF NOT EXISTS variant VARCHAR(4)   NULL COMMENT 'ROMN = Umschrift in lateinische Schrift, FONE = Lautschrift; NULL = anderer Name' AFTER language,
        ADD COLUMN IF NOT EXISTS method  VARCHAR(120) NULL COMMENT 'Verfahren der Umschrift (TYPE), z. B. pinyin' AFTER variant");

    $db->exec("CREATE TABLE IF NOT EXISTS media_citations (
        id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        media_id      INT UNSIGNED NOT NULL,
        source_id     INT UNSIGNED NULL COMMENT 'FK → sources',
        page          VARCHAR(250) NULL COMMENT 'GEDCOM PAGE',
        transcription TEXT         NULL COMMENT 'GEDCOM DATA.TEXT',
        entry_date    VARCHAR(100) NULL COMMENT 'DATA.DATE – Datum des Eintrags in der Quelle',
        cited_event   VARCHAR(120) NULL COMMENT 'EVEN – Ereignis, für das die Quelle angelegt wurde',
        cited_role    VARCHAR(120) NULL COMMENT 'EVEN.ROLE',
        notes         TEXT         NULL COMMENT 'NOTE zur Quellenangabe',
        url           VARCHAR(500) NULL,
        quality       TINYINT UNSIGNED NULL COMMENT 'QUAY – Verlässlichkeit 0–3',
        sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
        FOREIGN KEY (media_id)  REFERENCES media(id)   ON DELETE CASCADE,
        FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE SET NULL,
        INDEX idx_media (media_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $owners = [['family_identifiers', 'family_id', 'families'], ['source_identifiers', 'source_id', 'sources'],
               ['repository_identifiers', 'repository_id', 'repositories'], ['media_identifiers', 'media_id', 'media']];
    foreach ($owners as [$table, $col, $parent]) {
        $db->exec("CREATE TABLE IF NOT EXISTS $table (
            id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            $col       INT UNSIGNED NOT NULL,
            kind       VARCHAR(10)  NOT NULL COMMENT 'REFN, UID oder EXID',
            value      VARCHAR(250) NOT NULL,
            type       VARCHAR(250) NULL     COMMENT 'REFN.TYPE bzw. EXID.TYPE (URI)',
            sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
            FOREIGN KEY ($col) REFERENCES $parent(id) ON DELETE CASCADE,
            INDEX idx_owner ($col)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
};
