<?php

declare(strict_types=1);

// 1.9.0 – Quellenangaben vollständig wie GEDCOM: Notiz (NOTE), Datum des Eintrags (DATA.DATE),
// zitiertes Ereignis (EVEN) und Rolle der Person darin (EVEN.ROLE).
return function (PDO $db): void {
    foreach (['person_citations', 'family_citations', 'event_citations', 'family_event_citations', 'place_name_citations'] as $table) {
        $db->exec("
            ALTER TABLE $table
                ADD COLUMN IF NOT EXISTS entry_date  VARCHAR(100) NULL COMMENT 'DATA.DATE – Datum des Eintrags in der Quelle' AFTER transcription,
                ADD COLUMN IF NOT EXISTS cited_event VARCHAR(120) NULL COMMENT 'EVEN – Ereignis, für das die Quelle angelegt wurde' AFTER entry_date,
                ADD COLUMN IF NOT EXISTS cited_role  VARCHAR(120) NULL COMMENT 'EVEN.ROLE – Rolle der Person darin (Kürzel oder Freitext)' AFTER cited_event,
                ADD COLUMN IF NOT EXISTS notes       TEXT         NULL COMMENT 'NOTE zur Quellenangabe' AFTER cited_role
        ");
    }
};
