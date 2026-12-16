<?php

declare(strict_types=1);

/**
 * Aufgaben aller Personen und Familien des Stammbaums (Reiter „Aufgaben“ am rechten Rand). Bearbeitet werden sie
 * an der Person bzw. Familie (PersonController, FamilyController über Tasks).
 *
 * GET /tasks?done=1   → { items, total }  – ohne done nur offene (open, auto), mit done=1 nur erledigte
 *
 * items: [{ …Aufgabe (Tasks::row), owner: { type, id, label, detail, sex } }] – offene nach Erinnerung (fällige zuerst),
 * Priorität und Beschreibung, erledigte nach Abschlussdatum (neueste zuerst). Höchstens LIMIT Einträge.
 */
final class TaskController extends TreeScopedController
{
    private const LIMIT = 500;

    public function index(): void
    {
        $done  = !empty($_GET['done']);
        $where = $done ? "status = 'completed'" : "status <> 'completed'";
        $order = $done
            ? 'completed_date IS NULL, completed_date DESC, t.id DESC'
            : 'reminder_date IS NULL, reminder_date, priority IS NULL, priority, description';

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM tasks WHERE tree_id = ? AND $where");
        $stmt->execute([$this->treeId]);
        $total = (int) $stmt->fetchColumn();

        $stmt = $this->db->prepare("SELECT t.*, r.name AS repository_name FROM tasks t
                                    LEFT JOIN repositories r ON r.id = t.repository_id
                                    WHERE t.tree_id = ? AND $where ORDER BY $order LIMIT " . self::LIMIT);
        $stmt->execute([$this->treeId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $labels = new RecordLabels($this->db, $this->treeId);
        $people = $labels->labels('person', array_values(array_unique(array_filter(array_map(fn($r) => (int) $r['person_id'], $rows)))));
        $fams   = $labels->labels('family', array_values(array_unique(array_filter(array_map(fn($r) => (int) $r['family_id'], $rows)))));

        $items = [];
        foreach ($rows as $r) {
            [$type, $id, $known] = $r['person_id'] !== null
                ? ['person', (int) $r['person_id'], $people]
                : ['family', (int) $r['family_id'], $fams];
            $items[] = [...Tasks::row($r), 'owner' => ['type' => $type, 'id' => $id,
                        ...($known[$id] ?? ['label' => '#' . $id, 'detail' => null, 'sex' => null])]];
        }
        $this->json(['items' => $items, 'total' => $total]);
    }
}
