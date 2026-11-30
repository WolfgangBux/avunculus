<?php

declare(strict_types=1);

// 1.5.0 – Pfarreien: Ein Ort ist (ggf. zeitweise) in eine Pfarrei eingepfarrt – getrennt von der politischen
// Ortshierarchie (parent_id). Die Pfarrei ist selbst ein Ort (meist Typ „Pfarrei“). Quellen wie Kirchenbücher
// nennen ihre Pfarrei. Siehe backend/lib/Parishes.php.
return function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS place_parishes (
        id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        place_id   INT UNSIGNED      NOT NULL COMMENT 'eingepfarrter Ort (gilt auch für seine Unterorte ohne eigene Angabe)',
        parish_id  INT UNSIGNED      NOT NULL COMMENT 'Pfarrei (ein Ort)',
        year_from  SMALLINT          NULL     COMMENT 'ab Jahr (einschließlich), NULL = seit jeher',
        year_to    SMALLINT          NULL     COMMENT 'bis Jahr (einschließlich), NULL = bis heute',
        sort_order TINYINT UNSIGNED  NOT NULL DEFAULT 0,
        FOREIGN KEY (place_id)  REFERENCES places(id) ON DELETE CASCADE,
        FOREIGN KEY (parish_id) REFERENCES places(id) ON DELETE CASCADE,
        INDEX idx_place (place_id),
        INDEX idx_parish (parish_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("ALTER TABLE sources
        ADD COLUMN IF NOT EXISTS parish_id INT UNSIGNED NULL COMMENT 'Pfarrei (Ort), z. B. bei Kirchenbüchern' AFTER repository_id");
    $db->exec("ALTER TABLE sources
        ADD CONSTRAINT fk_sources_parish FOREIGN KEY IF NOT EXISTS (parish_id) REFERENCES places(id) ON DELETE SET NULL");
};
