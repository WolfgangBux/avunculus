<?php

declare(strict_types=1);

// 1.7.0 – Notizblock in der Seitenleiste: Notizen je Benutzer und Stammbaum, einzeln für alle Bearbeiter freizugeben
// (backend/api/NotepadController.php).
return function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS user_notes (
        id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tree_id    INT UNSIGNED NOT NULL,
        user_id    INT UNSIGNED NULL     COMMENT 'wer sie angelegt hat (NULL: Benutzer gelöscht)',
        title      VARCHAR(200) NOT NULL DEFAULT '',
        body       MEDIUMTEXT   NOT NULL COMMENT 'formatierter Text als bereinigtes HTML (backend/lib/NoteHtml.php)',
        shared     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = für alle Bearbeiter des Baums sichtbar',
        created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
        INDEX idx_tree_user (tree_id, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
