<?php

declare(strict_types=1);

// 1.7.0 – Erweiterte Suche: gespeicherte Suchen je Stammbaum (backend/api/AdvancedSearchController.php).
return function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS saved_searches (
        id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tree_id    INT UNSIGNED NOT NULL,
        user_id    INT UNSIGNED NULL     COMMENT 'wer sie angelegt hat (NULL: Benutzer gelöscht)',
        name       VARCHAR(120) NOT NULL,
        definition TEXT         NOT NULL COMMENT 'Regeln als JSON: { match, rules: [...] }',
        shared     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = für alle Bearbeiter des Baums',
        created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
        INDEX idx_tree (tree_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
