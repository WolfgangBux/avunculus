<?php

declare(strict_types=1);

// 1.9.0 – weitere GEDCOM-Angaben in eigenen Feldern statt in Notizen:
// - Stammbaum: Urheberrechtsvermerk (HEAD.COPR) und Sprache der Angaben (HEAD.LANG)
// - Namen: Art als Freitext (5.5.1 „TYPE adopted“, 7.0 TYPE.PHRASE) und Rufname (_RUFNAME, GEDCOM-L)
// - Ereignisse: die Familie, zu der sie gehören (FAMC bei Geburt, Taufe, Adoption, Siegelung) – bisher nur
//   bei der Siegelung als sealing_family_id – und bei der Adoption, wer adoptiert hat (ADOP.FAMC.ADOP)
// - Beteiligte an Ereignissen auch nur mit Namen, ohne Person im Stammbaum (_WITN, _GODP; 7.0 ASSO @VOID@)
//   (ihre Notiz: 0022)
return function (PDO $db): void {
    $db->exec("ALTER TABLE trees
        ADD COLUMN IF NOT EXISTS copyright VARCHAR(500) NULL COMMENT 'HEAD.COPR – Urheberrechtsvermerk' AFTER description,
        ADD COLUMN IF NOT EXISTS language  VARCHAR(40)  NULL COMMENT 'HEAD.LANG – Sprache der Angaben (BCP 47, z. B. de)' AFTER copyright");

    $db->exec("ALTER TABLE person_names
        ADD COLUMN IF NOT EXISTS name_type_phrase VARCHAR(120) NULL COMMENT 'Art als Freitext (bei OTHER) bzw. Zusatz (7.0 TYPE.PHRASE)' AFTER name_type,
        ADD COLUMN IF NOT EXISTS call_name VARCHAR(100) NULL COMMENT '_RUFNAME (GEDCOM-L) – Rufname' AFTER given_name");

    $old = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
                       WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_events' AND COLUMN_NAME = 'sealing_family_id'")->fetchColumn();
    if ((int) $old) {
        $db->exec("ALTER TABLE person_events CHANGE sealing_family_id famc_id INT UNSIGNED NULL
                   COMMENT 'FAMC – Familie des Ereignisses: Eltern (Geburt, Taufe), Adoptiveltern (ADOP), Siegelung (SLGC)'");
    }
    $db->exec("ALTER TABLE person_events
        ADD COLUMN IF NOT EXISTS famc_id INT UNSIGNED NULL
            COMMENT 'FAMC – Familie des Ereignisses: Eltern (Geburt, Taufe), Adoptiveltern (ADOP), Siegelung (SLGC)' AFTER status_date,
        ADD COLUMN IF NOT EXISTS adopted_by VARCHAR(4) NULL COMMENT 'ADOP.FAMC.ADOP – HUSB, WIFE, BOTH' AFTER famc_id");
    $fk = $db->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_events' AND COLUMN_NAME = 'famc_id'
                        AND REFERENCED_TABLE_NAME = 'families'")->fetchColumn();
    if (!(int) $fk) {
        $db->exec("ALTER TABLE person_events ADD CONSTRAINT fk_events_famc FOREIGN KEY (famc_id) REFERENCES families(id) ON DELETE SET NULL");
    }

    foreach (['event_associations', 'family_event_associations'] as $table) {
        $db->exec("ALTER TABLE $table
            MODIFY person_id INT UNSIGNED NULL COMMENT 'NULL: nur der Name ist bekannt (name)',
            ADD COLUMN IF NOT EXISTS name VARCHAR(250) NULL COMMENT 'Beteiligte ohne Person im Stammbaum (_WITN, _GODP; 7.0 ASSO @VOID@ + PHRASE)' AFTER person_id");
    }
};
