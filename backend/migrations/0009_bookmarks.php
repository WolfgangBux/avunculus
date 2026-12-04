<?php

declare(strict_types=1);

// 1.7.0 – Lesezeichen: Datensätze, die sich ein Benutzer in einem Stammbaum merkt (backend/api/BookmarkController.php).
return function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS bookmarks (
        user_id     INT UNSIGNED NOT NULL,
        tree_id     INT UNSIGNED NOT NULL,
        entity_type VARCHAR(20)  NOT NULL COMMENT 'person, family, source, repository, place, media',
        entity_id   INT UNSIGNED NOT NULL,
        created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, tree_id, entity_type, entity_id),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
