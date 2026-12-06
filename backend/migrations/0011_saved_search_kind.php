<?php

declare(strict_types=1);

// 1.7.0 – Erweiterte Suche: gespeicherte Suchen nach Personen oder nach Familien (backend/lib/FamilyFilter.php).
return function (PDO $db): void {
    $db->exec("ALTER TABLE saved_searches
        ADD COLUMN IF NOT EXISTS kind VARCHAR(10) NOT NULL DEFAULT 'person' COMMENT 'person, family' AFTER name");
};
