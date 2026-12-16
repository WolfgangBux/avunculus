<?php

declare(strict_types=1);

/**
 * Bausteine fürs Zusammenführen doppelt erfasster Personen und Familien (PersonController::merge,
 * FamilyController::merge). Erwartet $this->db; alle Tabellen- und Spaltennamen kommen aus dem Code, nie aus Anfragen.
 */
trait MergeHelpers
{
    /** Zwei Texte verbinden; gleiche oder leere entfallen */
    protected static function joinText(?string $a, ?string $b): ?string
    {
        $a = trim((string) $a); $b = trim((string) $b);
        if ($b === '' || $a === $b) return $a !== '' ? $a : null;
        return $a === '' ? $b : "$a\n\n$b";
    }

    /**
     * Ereignisse von einem Besitzer zum anderen. Ereignisse aus $single mit gleichem oder fehlendem Datum und ohne
     * widersprechenden Ort werden eins, andere nur bei völliger Gleichheit (Datum, Wert, Ort); sonst angehängt.
     * Beim Zusammenlegen: leere Felder ergänzen, Notizen anhängen, Quellenangaben, Medien und Verknüpfungen umhängen.
     *
     * @param array{events: string, owner: string, citations: string, citationMedia: string, media: string, associations: string} $t
     */
    protected function mergeEventRows(array $t, int $from, int $to, array $single, array $fillFields): void
    {
        $load = function (int $owner) use ($t): array {
            $s = $this->db->prepare("SELECT * FROM {$t['events']} WHERE {$t['owner']} = ? ORDER BY sort_order, id");
            $s->execute([$owner]);
            return $s->fetchAll();
        };
        $norm  = fn($v) => mb_strtoupper(preg_replace('/\s+/', ' ', trim((string) $v)));
        $mine  = $load($to);
        $order = count($mine);
        foreach ($load($from) as $e) {
            $match = null;
            foreach ($mine as $m) {
                if ($m['event_type'] !== $e['event_type']) continue;
                $dateOk = $norm($m['event_date']) === $norm($e['event_date']);
                if (in_array($e['event_type'], $single, true)) {
                    if (($dateOk || $norm($m['event_date']) === '' || $norm($e['event_date']) === '')
                        && (!$m['place_id'] || !$e['place_id'] || (int) $m['place_id'] === (int) $e['place_id'])) { $match = $m; break; }
                } elseif ($dateOk && $norm($m['event_value']) === $norm($e['event_value']) && (int) $m['place_id'] === (int) $e['place_id']) {
                    $match = $m; break;
                }
            }
            if (!$match) {
                $this->db->prepare("UPDATE {$t['events']} SET {$t['owner']} = ?, sort_order = ? WHERE id = ?")->execute([$to, min($order++, 255), $e['id']]);
                $mine[] = [...$e, $t['owner'] => $to];
                continue;
            }
            $fill = [];
            foreach ($fillFields as $f) {
                if (($match[$f] ?? null) === null || $match[$f] === '') $fill[$f] = $e[$f];
            }
            $fill['notes'] = self::joinText($match['notes'], $e['notes']);
            if (array_key_exists('event_date', $fill)) $fill += GedcomDate::columns($fill['event_date']);   // Sortier-/Jahresspalten dazu
            $this->db->prepare("UPDATE {$t['events']} SET " . implode(', ', array_map(fn($f) => "$f = ?", array_keys($fill))) . ' WHERE id = ?')
                     ->execute([...array_values($fill), $match['id']]);
            $this->moveCitations($t['citations'], 'event_id', (int) $e['id'], (int) $match['id'], $t['citationMedia']);
            $this->moveMediaLinks($t['media'], 'event_id', (int) $e['id'], (int) $match['id']);
            $this->db->prepare("
                DELETE a FROM {$t['associations']} a JOIN {$t['associations']} b ON b.event_id = ? AND b.person_id = a.person_id AND b.role <=> a.role
                WHERE a.event_id = ?
            ")->execute([$match['id'], $e['id']]);
            $this->db->prepare("UPDATE {$t['associations']} SET event_id = ? WHERE event_id = ?")->execute([$match['id'], $e['id']]);
            $this->db->prepare("DELETE FROM {$t['events']} WHERE id = ?")->execute([$e['id']]);
        }
    }

    /**
     * Quellenangaben von einem Besitzer zum anderen; eine gleiche (Quelle, Seite, Link, Abschrift) ohne eigene Medien
     * entfällt, sonst angehängt
     */
    protected function moveCitations(string $table, string $col, int $from, int $to, string $mediaTable): void
    {
        $load = $this->db->prepare("SELECT * FROM $table WHERE $col = ? ORDER BY sort_order, id");
        $load->execute([$to]);
        $sig   = fn(array $r) => implode('|', array_map(fn($f) => trim((string) ($r[$f] ?? '')), ['source_id', 'page', 'url', 'transcription', 'entry_date', 'cited_event', 'cited_role', 'notes']));
        $have  = array_flip(array_map($sig, $load->fetchAll()));
        $order = count($have);
        $load->execute([$from]);
        $media = $this->db->prepare("SELECT COUNT(*) FROM $mediaTable WHERE citation_id = ?");
        foreach ($load->fetchAll() as $r) {
            $media->execute([$r['id']]);
            if (isset($have[$sig($r)]) && !(int) $media->fetchColumn()) {
                $this->db->prepare("DELETE FROM $table WHERE id = ?")->execute([$r['id']]);
                continue;
            }
            $have[$sig($r)] = true;
            $this->db->prepare("UPDATE $table SET $col = ?, sort_order = ? WHERE id = ?")->execute([$to, min($order++, 255), $r['id']]);
        }
    }

    /** Medienverknüpfungen umhängen; schon verknüpfte entfallen; mit $primary bleibt das Hauptbild das des Ziels */
    protected function moveMediaLinks(string $table, string $col, int $from, int $to, bool $primary = false): void
    {
        $have = $this->db->prepare("SELECT media_id FROM $table WHERE $col = ?");
        $have->execute([$to]);
        $ids   = array_flip(array_map('intval', $have->fetchAll(PDO::FETCH_COLUMN)));
        $order = count($ids);
        if ($primary && $ids) $this->db->prepare("UPDATE $table SET is_primary = 0 WHERE $col = ?")->execute([$from]);
        $rows = $this->db->prepare("SELECT id, media_id FROM $table WHERE $col = ? ORDER BY sort_order, id");
        $rows->execute([$from]);
        foreach ($rows->fetchAll() as $r) {
            if (isset($ids[(int) $r['media_id']])) { $this->db->prepare("DELETE FROM $table WHERE id = ?")->execute([$r['id']]); continue; }
            $ids[(int) $r['media_id']] = true;
            $this->db->prepare("UPDATE $table SET $col = ?, sort_order = ? WHERE id = ?")->execute([$to, min($order++, 255), $r['id']]);
        }
    }
}
