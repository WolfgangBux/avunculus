<?php

declare(strict_types=1);

/**
 * Findet mögliche Dubletten zwischen Personen einer GEDCOM-Datei und eines Stammbaums.
 *
 * Beide Seiten werden als „Profile“ beschrieben:
 *   [ key, sex, names: [[given, surname]], birth, death (Jahre), birth_place,
 *     father: [[given, surname]], mother: […], spouses: [[[given, surname]], …] ]
 * Namen und Orte sind bereits mit normalize() vereinheitlicht.
 *
 * Bewertung (Punkte):
 *   Nachname gleich (Pflicht) 20 · Vorname gleich 30 / erster Vorname gleich 20
 *   Geburtsjahr gleich 30 / ±1 20 / ±2–5 5 / sonst −40
 *   Sterbejahr  gleich 15 / ±1 10 / ±2–5 0 / sonst −30
 *   Geburtsort gleich 10 · Vater 15 · Mutter 15 · Partner 15 · Geschlecht gleich 5
 *   Widersprüchliches Geschlecht oder verschiedene Vornamen schließen einen Treffer aus.
 */
final class DuplicateMatcher
{
    public const MIN_SCORE  = 50;   // ab hier: möglicher Treffer
    public const SURE_SCORE = 85;   // ab hier: sicherer Treffer (vorausgewählt)

    /**
     * $strict: Vergleich innerhalb eines Baums (DuplicateFinder). Dort sind gleichnamige Geschwister und Cousins
     * häufig, deshalb zusätzlich:
     *   - verschiedene weitere Vornamen schließen aus („Johann Georg“ ↔ „Johann Thomas“), gleiche in anderer
     *     Reihenfolge 25 Punkte
     *   - genaue Tagesdaten (Profilfelder birth_day/death_day, Jahre als Kommazahl) statt Jahren:
     *     Geburt gleich 40 / ≤ 31 Tage 20 / ≤ 270 Tage 0 / sonst −60; Tod gleich 20 / ≤ 31 Tage 10 / ≤ 270 Tage 0 / sonst −40
     *     (weiter als 270 Tage auseinander können es gleichnamige Geschwister sein – das erste früh gestorben)
     *   - gleicher Name allein genügt nicht: Daten, Ort oder Verwandte müssen mindestens 15 Punkte beitragen
     */
    public function __construct(private readonly bool $strict = false) {}

    private static ?object $translit = null;   // Transliterator (Erweiterung intl), falls vorhanden

    /** Ersatz ohne intl: Buchstaben mit Akzenten aus Latin-1 und Latin Extended-A (Kleinbuchstaben genügen) */
    private const ASCII = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a', 'æ' => 'ae',
        'ç' => 'c', 'ć' => 'c', 'ĉ' => 'c', 'ċ' => 'c', 'č' => 'c', 'ď' => 'd', 'đ' => 'd', 'ð' => 'd',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ĕ' => 'e', 'ė' => 'e', 'ę' => 'e', 'ě' => 'e',
        'ĝ' => 'g', 'ğ' => 'g', 'ġ' => 'g', 'ģ' => 'g', 'ĥ' => 'h', 'ħ' => 'h',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ĩ' => 'i', 'ī' => 'i', 'ĭ' => 'i', 'į' => 'i', 'ı' => 'i', 'ĳ' => 'ij',
        'ĵ' => 'j', 'ķ' => 'k', 'ĺ' => 'l', 'ļ' => 'l', 'ľ' => 'l', 'ŀ' => 'l', 'ł' => 'l',
        'ñ' => 'n', 'ń' => 'n', 'ņ' => 'n', 'ň' => 'n', 'ŉ' => 'n', 'ŋ' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o', 'ō' => 'o', 'ŏ' => 'o', 'ő' => 'o', 'œ' => 'oe',
        'ŕ' => 'r', 'ŗ' => 'r', 'ř' => 'r', 'ś' => 's', 'ŝ' => 's', 'ş' => 's', 'š' => 's', 'ſ' => 's',
        'ţ' => 't', 'ť' => 't', 'ŧ' => 't', 'þ' => 'th',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ũ' => 'u', 'ū' => 'u', 'ŭ' => 'u', 'ů' => 'u', 'ű' => 'u', 'ų' => 'u',
        'ŵ' => 'w', 'ý' => 'y', 'ÿ' => 'y', 'ŷ' => 'y', 'ź' => 'z', 'ż' => 'z', 'ž' => 'z',
    ];

    /** Kleinbuchstaben, Umlaute ausgeschrieben, Akzente und Satzzeichen entfernt */
    public static function normalize(?string $s): string
    {
        if ($s === null || $s === '') return '';
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        if (class_exists(Transliterator::class)) {
            self::$translit ??= Transliterator::create('Any-Latin; Latin-ASCII');
            $s = self::$translit->transliterate($s);
        } else {
            $s = strtr($s, self::ASCII);   // ohne intl: die in europäischen Namen üblichen Akzente
        }
        $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }

    /** Namensvarianten [given, surname] normalisiert – mit und ohne Namenszusatz (von, van …) */
    public static function nameKeys(?string $given, ?string $prefix, ?string $surname): array
    {
        $g    = self::normalize($given);
        $full = self::normalize(trim(($prefix ?? '') . ' ' . ($surname ?? '')));
        $bare = self::normalize($surname);
        $keys = [[$g, $full]];
        if ($bare !== $full) $keys[] = [$g, $bare];
        return $keys;
    }

    /** Erster Teil einer Ortsangabe („Passau, Bayern“ → „passau“) */
    public static function placeKey(?string $place): string
    {
        return self::normalize(explode(',', (string) $place)[0]);
    }

    /**
     * @param array $fileProfiles     Profile der Datei (key = GEDCOM-xref)
     * @param array $existingProfiles Profile des Baums  (key = Personen-ID)
     * @return array<string, list<array{key: int, score: int, sure: bool}>> Kandidaten je xref, beste zuerst
     */
    public function match(array $fileProfiles, array $existingProfiles): array
    {
        // Index über alle Nachnamen (inkl. Geburts- und Ehenamen) der vorhandenen Personen
        $index = [];
        foreach ($existingProfiles as $e) {
            foreach ($e['names'] as [, $surname]) {
                if ($surname !== '') $index[$surname][$e['key']] = true;
            }
        }

        $result = [];
        foreach ($fileProfiles as $f) {
            $candidateKeys = [];
            foreach ($f['names'] as [, $surname]) {
                foreach (array_keys($index[$surname] ?? []) as $k) $candidateKeys[$k] = true;
            }

            $scored = [];
            foreach (array_keys($candidateKeys) as $k) {
                $score = $this->score($f, $existingProfiles[$k]);
                if ($score >= self::MIN_SCORE) {
                    $scored[] = ['key' => $k, 'score' => $score, 'sure' => $score >= self::SURE_SCORE];
                }
            }
            if ($scored) {
                usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
                $result[$f['key']] = array_slice($scored, 0, 3);
            }
        }
        return $result;
    }

    /** Punkte für ein Paar von Profilen (0 = sicher keine Dublette) – auch für die Dublettensuche im Baum */
    public function score(array $f, array $e): int
    {
        // Geschlecht: Widerspruch schließt aus
        if (in_array($f['sex'], ['M', 'F'], true) && in_array($e['sex'], ['M', 'F'], true) && $f['sex'] !== $e['sex']) {
            return 0;
        }

        // Bester Namensvergleich über alle Namensvarianten beider Seiten
        $nameScore = -1;
        foreach ($f['names'] as [$fg, $fs]) {
            foreach ($e['names'] as [$eg, $es]) {
                if ($fs === '' || $fs !== $es) continue;
                $nameScore = max($nameScore, 20 + $this->givenScore($fg, $eg));
            }
        }
        if ($nameScore < 20) return 0;              // kein gemeinsamer Nachname
        if ($nameScore === 20 && $this->bothGiven($f, $e)) return 0;   // Vornamen verschieden

        $score = 0;   // Punkte aus Daten, Ort und Verwandten
        $score += $this->dateScore($f, $e, 'birth', [30, 20, 5, -40], [40, 20, 0, -60]);
        $score += $this->dateScore($f, $e, 'death', [15, 10, 0, -30], [20, 10, 0, -40]);
        if ($f['birth_place'] !== '' && $f['birth_place'] === $e['birth_place']) $score += 10;

        if ($this->sameAnyPerson($f['father'], $e['father'])) $score += 15;
        if ($this->sameAnyPerson($f['mother'], $e['mother'])) $score += 15;
        foreach ($f['spouses'] as $fsp) {
            foreach ($e['spouses'] as $esp) {
                if ($this->sameAnyPerson($fsp, $esp)) { $score += 15; break 2; }
            }
        }
        if ($this->strict && $score < 15) return 0;
        return $nameScore + $score + ($f['sex'] !== 'U' && $f['sex'] === $e['sex'] ? 5 : 0);
    }

    /**
     * Geburt bzw. Tod: Jahre vergleichen – im strengen Modus genaue Tagesdaten, wenn beide eines haben.
     * @param int[] $years [gleich, ±1, ±2–5, weiter]  @param int[] $days [gleich, ≤ 31 Tage, ≤ 270 Tage, weiter]
     */
    private function dateScore(array $f, array $e, string $kind, array $years, array $days): int
    {
        $a = $f[$kind . '_day'] ?? null;
        $b = $e[$kind . '_day'] ?? null;
        if (!$this->strict || $a === null || $b === null) return $this->yearScore($f[$kind], $e[$kind], $years);
        $d = (int) round(abs($a - $b) * 365);
        return $d === 0 ? $days[0] : ($d <= 31 ? $days[1] : ($d <= 270 ? $days[2] : $days[3]));
    }

    private function givenScore(string $a, string $b): int
    {
        if ($a === '' || $b === '') return 0;
        if ($a === $b) return 30;
        $ta = explode(' ', $a);
        $tb = explode(' ', $b);
        if ($this->strict) {
            $sa = array_unique($ta);
            $sb = array_unique($tb);
            if (!array_diff($sa, $sb) && !array_diff($sb, $sa)) return 25;            // andere Reihenfolge
            $short = count($sa) <= count($sb) ? $sa : $sb;
            $long  = count($sa) <= count($sb) ? $sb : $sa;
            if (array_diff($short, $long)) return 0;                                  // verschiedene Vornamen
            return $ta[0] === $tb[0] ? 20 : 15;                                       // ein Name fehlt
        }
        if ($ta[0] === $tb[0]) return 20;
        // Rufname an anderer Stelle („Johann Georg“ ↔ „Georg“)
        if (array_intersect($ta, $tb) && (count($ta) === 1 || count($tb) === 1)) return 15;
        return 0;
    }

    private function bothGiven(array $f, array $e): bool
    {
        $has = fn(array $p) => (bool) array_filter($p['names'], fn($n) => $n[0] !== '');
        return $has($f) && $has($e);
    }

    /** @param int[] $points [gleich, ±1, ±2–5, weiter] */
    private function yearScore(?int $a, ?int $b, array $points): int
    {
        if (!$a || !$b) return 0;
        $d = abs($a - $b);
        return $d === 0 ? $points[0] : ($d === 1 ? $points[1] : ($d <= 5 ? $points[2] : $points[3]));
    }

    /** Gleiche Person anhand des Namens (Nachname gleich, erster Vorname gleich) */
    private function sameAnyPerson(array $namesA, array $namesB): bool
    {
        foreach ($namesA as [$ga, $sa]) {
            foreach ($namesB as [$gb, $sb]) {
                if ($sa !== '' && $sa === $sb && $ga !== '' && explode(' ', $ga)[0] === explode(' ', $gb)[0]) return true;
            }
        }
        return false;
    }
}
