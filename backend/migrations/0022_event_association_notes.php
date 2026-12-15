<?php

declare(strict_types=1);

// 1.9.0 – Notiz an Beteiligten eines Ereignisses (ASSO.NOTE unter Ereignissen, _WITN/_GODP.NOTE): ging beim Import
// bisher verloren; jetzt wie bei den Beziehungen zwischen Personen gespeichert, angezeigt und exportiert.
return function (PDO $db): void {
    foreach (['event_associations', 'family_event_associations'] as $table) {
        $db->exec("ALTER TABLE $table ADD COLUMN IF NOT EXISTS notes TEXT NULL COMMENT 'ASSO.NOTE' AFTER role_phrase");
    }
};
