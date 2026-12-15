<?php

declare(strict_types=1);

// 1.9.0 – Medien ohne Datei: Fehlt beim GEDCOM-Import die Datei zu einem OBJE, wird das Medium trotzdem
// mit allen Angaben und Verknüpfungen angelegt. file_name und checksum bleiben dann leer, file_ref hält den
// Pfad bzw. die URL aus FILE fest (Export und spätere Zuordnung der Datei).
return function (PDO $db): void {
    $db->exec("ALTER TABLE media
        MODIFY file_name VARCHAR(100) NULL COMMENT 'Dateiname im Medienordner des Baums; NULL = Datei fehlt (siehe file_ref)',
        MODIFY checksum  CHAR(40)     NULL COMMENT 'SHA-1 des Inhalts (gleiche Datei nur einmal je Baum); NULL ohne Datei',
        ADD COLUMN IF NOT EXISTS file_ref VARCHAR(1000) NULL COMMENT 'FILE aus GEDCOM (Pfad oder URL), solange die Datei fehlt' AFTER original_name");
};
