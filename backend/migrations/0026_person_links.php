<?php

declare(strict_types=1);

// 1.10.0 – Links einer Person (z. B. ihr Eintrag im eigenen Stammbaum bei MyHeritage oder Ancestry). Stehen im Abschnitt
// „Kennungen und Online-Profile“, werden aber nie exportiert: Für Empfänger einer GEDCOM-Datei sind sie wertlos, und
// GEDCOM kennt an Personen keine Weblinks. Nur für Angemeldete sichtbar.
return function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS person_links (
        id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        person_id  INT UNSIGNED  NOT NULL,
        label      VARCHAR(120)  NULL     COMMENT 'Bezeichnung, z. B. MyHeritage',
        url        VARCHAR(1000) NOT NULL COMMENT 'http(s)-Adresse',
        sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
        FOREIGN KEY (person_id) REFERENCES persons(id) ON DELETE CASCADE,
        INDEX idx_person (person_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
