<?php

declare(strict_types=1);

/** Gemeinsame GEDCOM-Kennungen für API und Import */
final class GedcomTags
{
    /** Titel einer Quelle ohne TITL und ABBR (Pflichtfeld); der Export schreibt dafür kein TITL */
    public const UNTITLED_SOURCE = '(ohne Titel)';

    /** Ereignisse einer Person (INDI events) */
    public const PERSON_EVENTS = [
        'BIRT', 'CHR', 'BAPM', 'CHRA', 'FCOM', 'CONF', 'BARM', 'BASM', 'BLES', 'ADOP',
        'GRAD', 'ORDN', 'CENS', 'RESI', 'EMIG', 'IMMI', 'NATU', 'RETI',
        'DEAT', 'BURI', 'CREM', 'PROB', 'WILL', 'EVEN',
    ];

    /** Merkmale einer Person (INDI attributes) – haben zusätzlich einen Wert */
    public const PERSON_ATTRIBUTES = [
        'OCCU', 'EDUC', 'RELI', 'TITL', 'NATI', 'DSCR', 'PROP', 'IDNO', 'SSN', 'CAST', 'NCHI', 'NMR', 'FACT',
    ];

    /** LDS-Verordnungen einer Person: Taufe, Konfirmation, Endowment, Initiatory, Siegelung an die Eltern */
    public const LDS_PERSON = ['BAPL', 'CONL', 'ENDL', 'INIL', 'SLGC'];

    /** LDS-Verordnungen: alle (SLGS = Siegelung der Ehepartner, ein Familienereignis) */
    public const LDS_ORDINANCES = [...self::LDS_PERSON, 'SLGS'];

    /** Status einer LDS-Verordnung (GEDCOM 7 ord-STAT; 5.5.1 schreibt PRE-1970 und DNS/CAN) */
    public const LDS_STATUSES = ['BIC', 'CANCELED', 'CHILD', 'COMPLETED', 'DNS', 'DNS_CAN', 'EXCLUDED', 'INFANT', 'PRE_1970',
                                 'STILLBORN', 'SUBMITTED', 'UNCLEARED'];

    /** Ereignisse einer Familie (FAM events); NCHI ist ein Merkmal mit Wert (Anzahl der Kinder), SLGS eine LDS-Verordnung */
    public const FAMILY_EVENTS = ['MARR', 'MARB', 'MARC', 'MARL', 'MARS', 'ENGA', 'DIV', 'DIVF', 'ANUL', 'CENS', 'RESI', 'NCHI', 'EVEN', 'SLGS'];

    /** Rollen verknüpfter Personen (GEDCOM 7 ASSO.ROLE) */
    public const ASSO_ROLES = ['CHIL', 'CLERGY', 'FATH', 'FRIEND', 'GODP', 'HUSB', 'MOTH', 'MULTIPLE',
                               'NGHBR', 'OFFICIATOR', 'PARENT', 'SPOU', 'WIFE', 'WITN', 'OTHER'];

    /** Datenschutz-Kennzeichen (RESN) */
    public const RESTRICTIONS = ['CONFIDENTIAL', 'LOCKED', 'PRIVACY'];

    /** Medium einer Quelle im Archiv (REPO.CALN.MEDI) */
    public const MEDIA_TYPES = ['AUDIO', 'BOOK', 'CARD', 'ELECTRONIC', 'FICHE', 'FILM', 'MAGAZINE', 'MANUSCRIPT',
                                'MAP', 'NEWSPAPER', 'PHOTO', 'TOMBSTONE', 'VIDEO', 'OTHER'];

    /** EXID-Art für FamilySearch-Personenkennungen (GEDCOM-Registry); so wird auch _FSFTID übernommen */
    public const EXID_FAMILYSEARCH = 'https://gedcom.io/exid-type/FamilySearch-PersonId';

    /** Art einer Kennnummer (IDNO), die aus REFN stammt: „Referenznummer“ bzw. „Referenznummer (Art)“ */
    public static function refnDescriptor(string $type): string
    {
        $type = trim($type);
        return $type === '' ? 'Referenznummer' : "Referenznummer ($type)";
    }

    /** Umkehrung von refnDescriptor(): die REFN-Art ('' ohne Art), null wenn die Kennnummer keine REFN ist */
    public static function refnType(?string $descriptor): ?string
    {
        return preg_match('/^Referenznummer(?: \((.*)\))?$/s', (string) $descriptor, $m) ? ($m[1] ?? '') : null;
    }

    /**
     * Angaben einer Quellenangabe neben Quelle, Seite, Abschrift, Link und Qualität, mit Höchstlänge:
     * Datum des Eintrags (DATA.DATE), zitiertes Ereignis (EVEN), Rolle darin (EVEN.ROLE), Notiz (NOTE)
     */
    public const CITATION_DETAILS = ['entry_date' => 100, 'cited_event' => 120, 'cited_role' => 120, 'notes' => 65000];

    /** Die Angaben aus CITATION_DETAILS aus einer Eingabe: getrimmt und gekürzt, leer → null */
    public static function citationDetails(array $c): array
    {
        $out = [];
        foreach (self::CITATION_DETAILS as $k => $max) {
            $v = is_scalar($c[$k] ?? null) ? trim((string) $c[$k]) : '';
            $out[$k] = $v !== '' ? mb_substr($v, 0, $max) : null;
        }
        return $out;
    }

    /** Die Angaben aus CITATION_DETAILS aus einer Tabellenzeile (für Antworten der API) */
    public static function citationDetailsOf(array $row, string $prefix = ''): array
    {
        $out = [];
        foreach (array_keys(self::CITATION_DETAILS) as $k) $out[$k] = $row[$prefix . $k] ?? null;
        return $out;
    }

    /**
     * Anschrift und Kontakt (GEDCOM ADDRESS_STRUCTURE) mit Höchstlänge – an Ereignissen; mehrere Telefonnummern usw.
     * stehen je in einer Zeile
     */
    public const ADDRESS_FIELDS = ['address' => 65000, 'postal_code' => 20, 'city' => 120, 'state' => 120, 'country' => 120,
                                   'phone' => 250, 'email' => 250, 'fax' => 250, 'website' => 500];

    /** Die Angaben aus ADDRESS_FIELDS aus einer Eingabe: getrimmt und gekürzt, leer → null */
    public static function addressInput(array $data): array
    {
        $out = [];
        foreach (self::ADDRESS_FIELDS as $k => $max) {
            $v = is_scalar($data[$k] ?? null) ? trim(str_replace("\r", '', (string) $data[$k])) : '';
            $out[$k] = $v !== '' ? mb_substr($v, 0, $max) : null;
        }
        return $out;
    }

    /** Namensarten (NAME.TYPE); OTHER mit Freitext in name_type_phrase (5.5.1 „TYPE adopted“, 7.0 OTHER + PHRASE) */
    public const NAME_TYPES = ['BIRTH', 'MAIDEN', 'MARRIED', 'AKA', 'IMMIGRANT', 'PROFESSIONAL', 'FORMAL', 'RELIGIOUS', 'OTHER'];

    /** Ereignisse mit Verweis auf eine Familie (FAMC): Eltern bei Geburt und Taufe, Adoptiveltern, Siegelung */
    public const FAMC_EVENTS = ['BIRT', 'CHR', 'ADOP', 'SLGC'];

    /** Wer adoptiert hat (ADOP.FAMC.ADOP) */
    public const ADOPTERS = ['HUSB', 'WIFE', 'BOTH'];

    /** Sprachen: GEDCOM 5.5.1 schreibt den englischen Namen (LANG German), 7.0 einen BCP-47-Code (LANG de) */
    public const LANGUAGES = [
        'Afrikaans' => 'af', 'Albanian' => 'sq', 'Arabic' => 'ar', 'Armenian' => 'hy', 'Belorusian' => 'be', 'Bulgarian' => 'bg',
        'Catalan' => 'ca', 'Czech' => 'cs', 'Danish' => 'da', 'Dutch' => 'nl', 'English' => 'en', 'Esperanto' => 'eo',
        'Estonian' => 'et', 'Faroese' => 'fo', 'Finnish' => 'fi', 'French' => 'fr', 'Georgian' => 'ka', 'German' => 'de',
        'Greek' => 'el', 'Hebrew' => 'he', 'Hindi' => 'hi', 'Hungarian' => 'hu', 'Icelandic' => 'is', 'Indonesian' => 'id',
        'Italian' => 'it', 'Japanese' => 'ja', 'Korean' => 'ko', 'Latvian' => 'lv', 'Lithuanian' => 'lt', 'Macedonian' => 'mk',
        'Norwegian' => 'no', 'Persian' => 'fa', 'Polish' => 'pl', 'Portuguese' => 'pt', 'Romanian' => 'ro', 'Russian' => 'ru',
        'Serbo_Croa' => 'sh', 'Slovak' => 'sk', 'Slovene' => 'sl', 'Spanish' => 'es', 'Swedish' => 'sv', 'Tagalog' => 'tl',
        'Thai' => 'th', 'Turkish' => 'tr', 'Ukrainian' => 'uk', 'Vietnamese' => 'vi', 'Wendic' => 'wen', 'Yiddish' => 'yi',
        'Latin' => 'la',
    ];

    /** „German“ (5.5.1) bzw. „de“ (7.0) → „de“; Unbekanntes bleibt, wie es ist */
    public static function languageCode(?string $raw): ?string
    {
        $v = trim((string) $raw);
        if ($v === '') return null;
        foreach (self::LANGUAGES as $name => $code) if (strcasecmp($name, $v) === 0) return $code;
        return mb_substr($v, 0, 40);
    }

    /** „de“ / „de-AT“ → „German“ für 5.5.1; null, wenn 5.5.1 die Sprache nicht kennt */
    public static function languageName(?string $code): ?string
    {
        $v = strtolower(strtok(trim((string) $code), '-_') ?: '');
        if ($v === '') return null;
        $name = array_search($v, self::LANGUAGES, true);
        if ($name !== false) return $name;
        // schon ein Name (z. B. aus einer Datei mit einer 5.5.1 unbekannten Sprache)
        return preg_match('/^[A-Za-z_]{4,}$/', trim((string) $code)) ? trim((string) $code) : null;
    }

    /** Abstammungsart eines Kindes in einer Familie (PEDI) */
    public const PEDIGREES = ['BIRTH', 'ADOPTED', 'FOSTER', 'SEALED', 'OTHER'];

    public static function personTypes(): array
    {
        return [...self::PERSON_EVENTS, ...self::PERSON_ATTRIBUTES, ...self::LDS_PERSON];
    }

    /** Angaben einer LDS-Verordnung (Spalte → Höchstlänge) */
    public const LDS_FIELDS = ['temple' => 20, 'ordinance_status' => 30, 'status_date' => 100];

    /** „pre-1970“, „DNS/CAN“ → PRE_1970, DNS_CAN; Unbekanntes bleibt (groß geschrieben) erhalten */
    public static function ldsStatus(?string $raw): ?string
    {
        $v = strtoupper(trim((string) $raw));
        if ($v === '') return null;
        $norm = str_replace(['-', '/', ' '], '_', $v);
        return in_array($norm, self::LDS_STATUSES, true) ? $norm : mb_substr($v, 0, 30);
    }

    /** Tempel, Status und Statusdatum aus einer Eingabe; nur bei LDS-Verordnungen, sonst alle null */
    public static function ldsInput(array $data, string $type): array
    {
        $out = array_fill_keys(array_keys(self::LDS_FIELDS), null);
        if (!in_array($type, self::LDS_ORDINANCES, true)) return $out;
        $str = fn(string $k) => is_scalar($data[$k] ?? null) && ($v = trim((string) $data[$k])) !== '' ? mb_substr($v, 0, self::LDS_FIELDS[$k]) : null;
        $out['temple']           = ($t = $str('temple')) !== null ? strtoupper($t) : null;
        $out['ordinance_status'] = self::ldsStatus($str('ordinance_status'));
        $out['status_date']      = ($d = $str('status_date')) !== null ? mb_substr(GedcomDate::repair($d), 0, 100) : null;
        return $out;
    }

    /** „confidential, Locked“ → „CONFIDENTIAL, LOCKED“; Unbekanntes wird verworfen */
    public static function restriction(?string $raw): ?string
    {
        $parts = array_intersect(
            array_map(fn($p) => strtoupper(trim($p)), explode(',', (string) $raw)),
            self::RESTRICTIONS
        );
        return $parts ? implode(', ', array_unique($parts)) : null;
    }

    public static function pedigree(?string $raw): ?string
    {
        $p = strtoupper(trim((string) $raw));
        return in_array($p, self::PEDIGREES, true) ? $p : null;
    }
}
