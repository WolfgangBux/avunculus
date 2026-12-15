<?php

declare(strict_types=1);

// 1.9.0 – Namen vollständig wie GEDCOM: Notiz (NAME.NOTE), Quellenangaben (NAME.SOUR, mit Medien) und
// Umschriften des Namens (5.5.1 ROMN/FONE, 7.0 TRAN).
return function (PDO $db): void {
    $db->exec("ALTER TABLE person_names ADD COLUMN IF NOT EXISTS notes TEXT NULL COMMENT 'NOTE zum Namen' AFTER name_suffix");

    $db->exec("CREATE TABLE IF NOT EXISTS person_name_citations (
        id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name_id       INT UNSIGNED NOT NULL,
        source_id     INT UNSIGNED NULL COMMENT 'FK → sources',
        page          VARCHAR(250) NULL COMMENT 'GEDCOM PAGE',
        transcription TEXT         NULL COMMENT 'GEDCOM DATA.TEXT',
        entry_date    VARCHAR(100) NULL COMMENT 'DATA.DATE – Datum des Eintrags in der Quelle',
        cited_event   VARCHAR(120) NULL COMMENT 'EVEN – Ereignis, für das die Quelle angelegt wurde',
        cited_role    VARCHAR(120) NULL COMMENT 'EVEN.ROLE – Rolle der Person darin (Kürzel oder Freitext)',
        notes         TEXT         NULL COMMENT 'NOTE zur Quellenangabe',
        url           VARCHAR(500) NULL,
        quality       TINYINT UNSIGNED NULL COMMENT 'QUAY – Verlässlichkeit 0–3',
        sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
        FOREIGN KEY (name_id)   REFERENCES person_names(id) ON DELETE CASCADE,
        FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE SET NULL,
        INDEX idx_name (name_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS person_name_citation_media (
        id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        citation_id INT UNSIGNED NOT NULL COMMENT '→ person_name_citations',
        media_id    INT UNSIGNED NOT NULL,
        sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
        crop_left   DECIMAL(7,6) NULL COMMENT 'Bereich der Transkription: linker Rand als Anteil der Bildbreite (0–1)',
        crop_top    DECIMAL(7,6) NULL COMMENT 'oberer Rand als Anteil der Bildhöhe',
        crop_width  DECIMAL(7,6) NULL COMMENT 'Breite als Anteil der Bildbreite',
        crop_height DECIMAL(7,6) NULL COMMENT 'Höhe als Anteil der Bildhöhe',
        FOREIGN KEY (citation_id) REFERENCES person_name_citations(id) ON DELETE CASCADE,
        FOREIGN KEY (media_id)    REFERENCES media(id) ON DELETE CASCADE,
        INDEX idx_citation (citation_id),
        INDEX idx_media (media_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS person_name_variants (
        id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name_id        INT UNSIGNED NOT NULL,
        kind           VARCHAR(10)  NOT NULL DEFAULT 'ROMN' COMMENT 'ROMN (lateinische Umschrift), FONE (Lautschrift), TRAN (GEDCOM 7: Umschrift/Übersetzung)',
        method         VARCHAR(120) NULL COMMENT 'ROMN/FONE.TYPE – Verfahren (z. B. pinyin); bei TRAN die Sprache (LANG)',
        name_prefix    VARCHAR(30)  NULL COMMENT 'NPFX',
        given_name     VARCHAR(100) NULL COMMENT 'GIVN',
        nickname       VARCHAR(100) NULL COMMENT 'NICK',
        surname_prefix VARCHAR(30)  NULL COMMENT 'SPFX',
        surname        VARCHAR(100) NULL COMMENT 'SURN',
        name_suffix    VARCHAR(30)  NULL COMMENT 'NSFX',
        sort_order     TINYINT UNSIGNED NOT NULL DEFAULT 0,
        FOREIGN KEY (name_id) REFERENCES person_names(id) ON DELETE CASCADE,
        INDEX idx_name (name_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
