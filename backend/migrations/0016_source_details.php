<?php

declare(strict_types=1);

// 1.9.0 – Quellen vollständig wie GEDCOM: weitere Archive und Signaturen (mehrere REPO, mehrere CALN je Archiv),
// Notiz zum Archiv (REPO.NOTE) und die erfassten Angaben der Quelle (DATA: EVEN mit DATE und PLAC, AGNC, NOTE).
// Das erste Archiv mit der ersten Signatur bleibt in sources (repository_id, call_number, media_type).
return function (PDO $db): void {
    $db->exec("ALTER TABLE sources
        ADD COLUMN IF NOT EXISTS repository_notes TEXT         NULL COMMENT 'REPO.NOTE zum ersten Archiv' AFTER media_type,
        ADD COLUMN IF NOT EXISTS data_agency      VARCHAR(250) NULL COMMENT 'DATA.AGNC – zuständige Stelle' AFTER repository_notes,
        ADD COLUMN IF NOT EXISTS data_notes       TEXT         NULL COMMENT 'DATA.NOTE' AFTER data_agency");

    $db->exec("CREATE TABLE IF NOT EXISTS source_repositories (
        id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        source_id     INT UNSIGNED NOT NULL,
        repository_id INT UNSIGNED NULL     COMMENT 'REPO → repositories',
        call_number   VARCHAR(250) NULL     COMMENT 'REPO.CALN – Signatur',
        media_type    VARCHAR(30)  NULL     COMMENT 'REPO.CALN.MEDI – Medium',
        notes         TEXT         NULL     COMMENT 'REPO.NOTE',
        sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
        FOREIGN KEY (source_id)     REFERENCES sources(id)      ON DELETE CASCADE,
        FOREIGN KEY (repository_id) REFERENCES repositories(id) ON DELETE SET NULL,
        INDEX idx_source (source_id),
        INDEX idx_repository (repository_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS source_data_events (
        id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        source_id   INT UNSIGNED NOT NULL,
        events      VARCHAR(250) NULL COMMENT 'DATA.EVEN – erfasste Ereignisarten, z. B. BIRT, CHR',
        date_period VARCHAR(100) NULL COMMENT 'DATA.EVEN.DATE – Zeitraum, z. B. FROM 1820 TO 1870',
        place       VARCHAR(500) NULL COMMENT 'DATA.EVEN.PLAC – Gebiet (Text)',
        sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
        FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE CASCADE,
        INDEX idx_source (source_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
