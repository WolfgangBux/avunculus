<?php

declare(strict_types=1);

// 1.9.0 – LDS-Verordnungen wie GEDCOM: BAPL, CONL, ENDL, INIL, SLGC an Personen und SLGS an Familien sind
// Ereignisse mit Tempel (TEMP), Status (STAT) und dessen Datum (STAT.DATE); SLGC verweist auf die Familie
// der Eltern, an die das Kind gesiegelt wurde (FAMC).
return function (PDO $db): void {
    foreach (['person_events', 'family_events'] as $table) {
        $db->exec("ALTER TABLE $table
            ADD COLUMN IF NOT EXISTS temple           VARCHAR(20)  NULL COMMENT 'TEMP – Tempelkürzel (LDS)' AFTER restriction,
            ADD COLUMN IF NOT EXISTS ordinance_status VARCHAR(30)  NULL COMMENT 'STAT – Status der Verordnung (LDS)' AFTER temple,
            ADD COLUMN IF NOT EXISTS status_date      VARCHAR(100) NULL COMMENT 'STAT.DATE – seit wann der Status gilt' AFTER ordinance_status");
    }
    $db->exec("ALTER TABLE person_events
        ADD COLUMN IF NOT EXISTS sealing_family_id INT UNSIGNED NULL COMMENT 'SLGC.FAMC – Familie, an die das Kind gesiegelt wurde' AFTER status_date");
    $db->exec("ALTER TABLE person_events
        ADD CONSTRAINT fk_events_sealing FOREIGN KEY IF NOT EXISTS (sealing_family_id) REFERENCES families(id) ON DELETE SET NULL");
};
