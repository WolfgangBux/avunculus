<?php

declare(strict_types=1);

// 1.9.0 – Ereignisse und Familien vollständig wie GEDCOM: Anschrift und Kontakt am Ereignis (ADDR, PHON, EMAIL, FAX, WWW),
// Datenschutz an Ereignissen und Familien (RESN), Notiz zur Zugehörigkeit zu einer Familie (FAMC/FAMS.NOTE);
// Archive bekommen Bundesland (ADDR.STAE) und Fax als eigene Felder.
return function (PDO $db): void {
    foreach (['person_events', 'family_events'] as $table) {
        $db->exec("
            ALTER TABLE $table
                ADD COLUMN IF NOT EXISTS address     TEXT         NULL COMMENT 'ADDR – Anschrift (Zeilen)' AFTER notes,
                ADD COLUMN IF NOT EXISTS postal_code VARCHAR(20)  NULL COMMENT 'ADDR.POST' AFTER address,
                ADD COLUMN IF NOT EXISTS city        VARCHAR(120) NULL COMMENT 'ADDR.CITY' AFTER postal_code,
                ADD COLUMN IF NOT EXISTS state       VARCHAR(120) NULL COMMENT 'ADDR.STAE – Bundesland, Kanton …' AFTER city,
                ADD COLUMN IF NOT EXISTS country     VARCHAR(120) NULL COMMENT 'ADDR.CTRY' AFTER state,
                ADD COLUMN IF NOT EXISTS phone       VARCHAR(250) NULL COMMENT 'PHON (mehrere je Zeile)' AFTER country,
                ADD COLUMN IF NOT EXISTS email       VARCHAR(250) NULL COMMENT 'EMAIL (mehrere je Zeile)' AFTER phone,
                ADD COLUMN IF NOT EXISTS fax         VARCHAR(250) NULL COMMENT 'FAX (mehrere je Zeile)' AFTER email,
                ADD COLUMN IF NOT EXISTS website     VARCHAR(500) NULL COMMENT 'WWW (mehrere je Zeile)' AFTER fax,
                ADD COLUMN IF NOT EXISTS restriction VARCHAR(40)  NULL COMMENT 'RESN: CONFIDENTIAL, LOCKED, PRIVACY' AFTER website
        ");
    }
    $db->exec("ALTER TABLE families ADD COLUMN IF NOT EXISTS restriction VARCHAR(40) NULL COMMENT 'RESN: CONFIDENTIAL, LOCKED, PRIVACY' AFTER notes");
    $db->exec("ALTER TABLE family_members ADD COLUMN IF NOT EXISTS notes TEXT NULL COMMENT 'FAMC.NOTE bzw. FAMS.NOTE' AFTER pedigree");
    $db->exec("ALTER TABLE repositories
        ADD COLUMN IF NOT EXISTS state VARCHAR(120) NULL COMMENT 'ADDR.STAE – Bundesland, Kanton …' AFTER city,
        ADD COLUMN IF NOT EXISTS fax   VARCHAR(250) NULL COMMENT 'FAX' AFTER email");
};
