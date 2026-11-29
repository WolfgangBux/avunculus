<?php

declare(strict_types=1);

// 1.4.0 – Dublettensuche: Paare, die ein Bearbeiter als „keine Dublette“ markiert hat (backend/lib/DuplicateFinder.php).
return function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS duplicate_ignores (
        tree_id    INT UNSIGNED NOT NULL,
        kind       VARCHAR(20)  NOT NULL COMMENT 'persons, families, sources, repositories, places',
        id_a       INT UNSIGNED NOT NULL COMMENT 'kleinere ID des Paars',
        id_b       INT UNSIGNED NOT NULL,
        created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (tree_id, kind, id_a, id_b),
        FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
