<?php

declare(strict_types=1);

// 1.9.0 – Mehrere Dateien je Medium: GEDCOM erlaubt mehrere FILE in einem OBJE (z. B. Vorder- und Rückseite
// eines Fotos, mehrere Seiten eines Dokuments). Die erste bleibt in media, jede weitere steht hier – mit eigener
// Datei bzw. eigenem Pfad (file_ref, wenn die Datei fehlt), Titel und Art.
return function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS media_files (
        id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        media_id      INT UNSIGNED NOT NULL,
        title         VARCHAR(300)  NULL COMMENT 'FILE.TITL',
        file_name     VARCHAR(100)  NULL COMMENT 'Dateiname im Medienordner des Baums; NULL = Datei fehlt (siehe file_ref)',
        original_name VARCHAR(255)  NULL COMMENT 'ursprünglicher Dateiname (Upload bzw. FILE)',
        file_ref      VARCHAR(1000) NULL COMMENT 'FILE aus GEDCOM (Pfad oder URL), solange die Datei fehlt',
        mime_type     VARCHAR(100)  NOT NULL DEFAULT 'application/octet-stream',
        media_type    VARCHAR(30)   NULL COMMENT 'FILE.FORM.TYPE / MEDI',
        file_size     BIGINT UNSIGNED NOT NULL DEFAULT 0,
        width         INT UNSIGNED  NULL,
        height        INT UNSIGNED  NULL,
        checksum      CHAR(40)      NULL COMMENT 'SHA-1 des Inhalts; NULL ohne Datei',
        sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
        FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE,
        INDEX idx_media (media_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
