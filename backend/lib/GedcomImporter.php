<?php

declare(strict_types=1);

require_once __DIR__ . '/DuplicateMatcher.php';
require_once __DIR__ . '/GedcomTags.php';
require_once __DIR__ . '/MediaStore.php';
require_once __DIR__ . '/MediaLinks.php';

/**
 * Liest eine GEDCOM-Datei (5.5 / 5.5.1 / 7.0) und legt ihren Inhalt in einem Stammbaum an.
 *
 * Übernommen werden: Personen (INDI) mit Namen, Geschlecht, Notizen und Ereignissen,
 * Quellen (SOUR) samt Quellenangaben an Ereignissen, Familien (FAM) mit Partnern, Kindern
 * und Familienereignissen (Heirat, Scheidung …), Medien (OBJE) – aber nur, wenn die Datei im
 * hochgeladenen ZIP-Archiv liegt. Alles Übrige wird gezählt und im Ergebnis als „nicht übernommen“ gemeldet.
 *
 * Import in einen bestehenden Baum (merge):
 *   1. analyze() sucht mögliche Dubletten und liefert sie zur Prüfung.
 *   2. import() mit $mapping (xref → vorhandene Personen-ID) ergänzt bei zugeordneten
 *      Personen nur Fehlendes (Namen, Ereignisse, leere Datums-/Ortsfelder, Quellenangaben,
 *      Notizen). Vorhandene Werte werden nie überschrieben; Widersprüche werden gemeldet.
 *      Familien zwischen zugeordneten Partnern und Quellen mit gleichem Titel werden
 *      wiederverwendet.
 *
 * Erwartet, dass der Aufrufer eine Transaktion geöffnet hat.
 */
final class GedcomImporter
{
    /** GEDCOM-Tag → Ereignis-/Merkmalstyp in Avunculus (alle Personen-Typen 1:1, siehe GedcomTags) */
    private static function eventMap(): array
    {
        static $map = null;
        return $map ??= array_combine(GedcomTags::personTypes(), GedcomTags::personTypes());
    }

    /** NAME.TYPE → Namensart; anderes wird OTHER mit dem Text (parseName) */
    private const NAME_TYPE_MAP = [
        'BIRTH' => 'BIRTH', 'MAIDEN' => 'MAIDEN', 'MARRIED' => 'MARRIED', 'AKA' => 'AKA',
        'IMMIGRANT' => 'IMMIGRANT', 'PROFESSIONAL' => 'PROFESSIONAL', 'FORMAL' => 'FORMAL', 'RELIGIOUS' => 'RELIGIOUS',
    ];

    /** Familienereignisse, die übernommen werden (siehe FamilyController::EVENT_TYPES) */
    private const FAMILY_EVENTS = GedcomTags::FAMILY_EVENTS;

    /** Ereignisse, die es nur einmal gibt: abweichende Daten sind ein Widerspruch, kein zweites Ereignis */
    private const UNIQUE_PERSON_EVENTS = ['BIRT', 'DEAT', 'BURI', 'CREM', 'BAPM'];
    private const UNIQUE_FAMILY_EVENTS = ['MARR', 'DIV', 'ANUL'];

    /**
     * Was der Import an welcher Stelle auswertet – Kontext → [Tag → Kontext seiner Unter-Tags].
     * '' = wird übernommen, hat aber keine ausgewerteten Unter-Tags (vorhandene werden gemeldet);
     * '-' = bewusst übergangen samt Unterbaum: Änderungszeitpunkte (CHAN, _UPD), interne Satznummern (RIN)
     * und was sich aus anderen Angaben ergibt (Dateiformat FORM, GOV-Typnummer, Verwandte aus „Mein Stammbaum“,
     * die per FAMC/FAMS ohnehin in den Familien stehen).
     * Alles, was hier nicht steht, wird mit Fundstelle in „skipped“ gemeldet (countUnused) – die Liste muss
     * daher zu dem passen, was die Import-Funktionen tatsächlich speichern.
     * Ereignisse (EVENT/FEVENT) und INDI/FAM ergänzt contexts() um die Ereignistypen.
     */
    private const CONTEXTS = [
        'INDI'    => ['NAME' => 'NAME', '_AKA' => 'NAME', '_MARNM' => 'NAME', '_MARNM_SURN' => 'NAME', '_FORMERNAME' => '',
                      'ALIA' => 'ALIA',
                      'SEX' => '', 'RESN' => '', 'NOTE' => 'NOTE', 'SOUR' => 'CIT', 'OBJE' => 'OBJE', 'ASSO' => 'ASSO',
                      '_ASSO' => 'ASSO', 'FAMC' => 'FAMC', 'FAMS' => 'FAMS', '_TODO' => 'TODO',
                      'CHAN' => '-', '_UPD' => '-', 'RIN' => '-', 'FATH' => '-', 'MOTH' => '-', 'BROT' => '-', 'SIST' => '-',
                      'SUBM' => '-', 'ANCI' => '-', 'DESI' => '-'],
        'FAM'     => ['HUSB' => '', 'WIFE' => '', 'CHIL' => 'CHIL', 'NOTE' => 'NOTE', 'SOUR' => 'CIT', 'OBJE' => 'OBJE', 'RESN' => '',
                      'REFN' => 'IDENT', 'UID' => '', '_UID' => '', 'EXID' => 'IDENT', '_TODO' => 'TODO',
                      'CHAN' => '-', '_UPD' => '-', 'RIN' => '-', 'SUBM' => '-'],
        // Aufgabe nach dem Entscheidungsvorschlag der Gedcom-L (siehe Tasks); PRTY schreiben Legacy und Verwandte
        'TODO'    => ['DESC' => '', '_CAT' => '', '_PRTY' => '', 'PRTY' => '', 'TYPE' => '', 'DATE' => '', 'NOTE' => 'NOTE',
                      'DATA' => '', 'STAT' => '', '_CDATE' => '', '_RDATE' => '', 'REPO' => '', '_UID' => '', 'CHAN' => '-'],
        // Kennungen von Familien, Quellen, Archiven und Medien (siehe identifiers())
        'IDENT'   => ['TYPE' => ''],
        'NAME'    => ['GIVN' => '', 'SURN' => '', 'NPFX' => '', 'NSFX' => '', 'SPFX' => '', 'NICK' => '', '_RUFNAME' => '',
                      'TYPE' => 'NAMETYPE', '_MARNM' => 'NAME', '_MARNM_SURN' => 'NAME', '_AKA' => 'NAME', '_FORMERNAME' => '',
                      'NOTE' => 'NOTE', 'SOUR' => 'CIT', 'ROMN' => 'NAMEVAR', 'FONE' => 'NAMEVAR', 'TRAN' => 'NAMEVAR'],
        // Umschrift eines Namens (5.5.1 ROMN/FONE mit Verfahren TYPE, 7.0 TRAN mit Sprache LANG), siehe insertName
        'NAMEVAR' => ['GIVN' => '', 'SURN' => '', 'NPFX' => '', 'NSFX' => '', 'SPFX' => '', 'NICK' => '', 'TYPE' => '', 'LANG' => ''],
        'NAMETYPE'=> ['PHRASE' => ''],
        'ALIA'    => ['NOTE' => 'NOTE'],
        'EVENT'   => ['TYPE' => '', 'DATE' => 'DATE', 'PLAC' => 'PLAC', 'AGE' => '', 'CAUS' => '', 'AGNC' => '', 'RELI' => '',
                      'RESN' => '', 'ADDR' => 'ADDR', 'PHON' => '', 'EMAIL' => '', 'FAX' => '', 'WWW' => '',
                      'NOTE' => 'NOTE', 'SOUR' => 'CIT', 'OBJE' => 'OBJE', 'ASSO' => 'ASSO', '_ASSO' => 'ASSO',
                      '_WITN' => 'NAMEDP', '_WITNESS' => 'NAMEDP', '_GODP' => 'NAMEDP', '_GODPARENT' => 'NAMEDP',
                      'FAMC' => 'EVFAMC', 'CHAN' => '-', '_UPD' => '-', 'RIN' => '-'],
        // Familie, in die eine Person geboren bzw. adoptiert wurde (BIRT/CHR/ADOP.FAMC) → person_events.famc_id,
        // wer adoptiert hat → adopted_by (noteFamc); bei ADOP wird die Kindschaft außerdem „adoptiert“ (applyPedigree)
        'EVFAMC'  => ['ADOP' => ''],
        'FEVENT'  => ['HUSB' => 'PARTNER', 'WIFE' => 'PARTNER'],   // zusätzlich zu EVENT
        'PARTNER' => ['AGE' => ''],
        'NAMEDP'  => ['NOTE' => 'NOTE'],
        // LDS-Verordnung (BAPL, CONL, ENDL, INIL, SLGC, SLGS): Tempel, Status mit Datum, bei SLGC die Familie (FAMC)
        'LDS'     => ['DATE' => 'DATE', 'TEMP' => '', 'PLAC' => 'PLAC', 'STAT' => 'LDSSTAT', 'NOTE' => 'NOTE', 'SOUR' => 'CIT', 'FAMC' => ''],
        'LDSSTAT' => ['DATE' => ''],
        'DATE'    => ['TIME' => '', 'PHRASE' => ''],
        'PLAC'    => ['MAP' => 'MAP', '_GOV' => '', '_LOC' => '', 'NOTE' => 'NOTE', 'FORM' => '',
                      'ROMN' => 'PLACVAR', 'FONE' => 'PLACVAR', 'TRAN' => 'PLACVAR'],
        'PLACVAR' => ['TYPE' => '', 'LANG' => ''],   // Umschrift bzw. Übersetzung der Ortsangabe (placeVariants)
        'MAP'     => ['LATI' => '', 'LONG' => ''],
        'CIT'     => ['PAGE' => '', 'DATA' => 'CITDATA', 'TEXT' => '', 'WWW' => '', '_LINK' => '', 'OBJE' => 'OBJE', 'QUAY' => '',
                      'EVEN' => 'CITEVEN', 'NOTE' => 'NOTE'],
        'CITDATA' => ['TEXT' => '', 'DATE' => ''],
        'CITEVEN' => ['ROLE' => 'ROLE', 'PHRASE' => ''],   // zitiertes Ereignis und Rolle darin (citedEvent)
        'OBJE'    => ['FILE' => 'FILE', 'TITL' => '', 'DATE' => '', '_DATE' => '', 'NOTE' => 'NOTE', '_PRIM' => '',
                      'CROP' => 'CROP', 'FORM' => 'FILEFORM', 'SOUR' => 'CIT',
                      'REFN' => 'IDENT', 'UID' => '', '_UID' => '', 'EXID' => 'IDENT', 'CHAN' => '-', 'RIN' => '-'],
        'OBJELINK'=> ['_PRIM' => '', 'CROP' => 'CROP'],   // Verweis „OBJE @O1@“
        'FILE'    => ['TITL' => '', 'FORM' => 'FILEFORM'],
        // Format der Datei (ergibt sich aus der Datei) und Art des Mediums (5.5.1 TYPE, 7.0 MEDI) → media.media_type
        'FILEFORM'=> ['TYPE' => '', 'MEDI' => ''],
        'CROP'    => ['TOP' => '', 'LEFT' => '', 'HEIGHT' => '', 'WIDTH' => ''],
        'NOTE'    => ['CHAN' => '-', 'RIN' => '-'],
        'ASSO'    => ['ROLE' => 'ROLE', 'RELA' => '', 'NOTE' => 'NOTE', 'PHRASE' => ''],
        'ROLE'    => ['PHRASE' => ''],
        'FAMC'    => ['PEDI' => '', '_FREL' => '', '_MREL' => '', 'NOTE' => 'NOTE'],
        'FAMS'    => ['NOTE' => 'NOTE'],
        'CHIL'    => ['_FREL' => '', '_MREL' => ''],
        'SOUR'    => ['TITL' => '', 'ABBR' => '', 'AUTH' => '', 'PUBL' => '', 'TEXT' => '', 'REPO' => 'SREPO', 'DATA' => 'SDATA',
                      'NOTE' => 'NOTE', 'OBJE' => 'OBJE', 'REFN' => 'IDENT', 'UID' => '', '_UID' => '', 'EXID' => 'IDENT',
                      'CHAN' => '-', '_UPD' => '-', 'RIN' => '-'],
        'SREPO'   => ['CALN' => 'CALN', 'MEDI' => '', 'NOTE' => 'NOTE'],
        // erfasste Angaben einer Quelle: Ereignisarten mit Zeitraum und Gebiet, zuständige Stelle, Notiz
        'SDATA'   => ['EVEN' => 'SDATAEVEN', 'AGNC' => '', 'NOTE' => 'NOTE'],
        'SDATAEVEN' => ['DATE' => '', 'PLAC' => ''],
        'CALN'    => ['MEDI' => ''],
        'REPO'    => ['NAME' => '', 'ADDR' => 'ADDR', 'PHON' => '', 'EMAIL' => '', 'WWW' => '', 'FAX' => '', 'NOTE' => 'NOTE',
                      'REFN' => 'IDENT', 'UID' => '', '_UID' => '', 'EXID' => 'IDENT', 'CHAN' => '-', '_UPD' => '-', 'RIN' => '-'],
        'ADDR'    => ['ADR1' => '', 'ADR2' => '', 'ADR3' => '', 'CITY' => '', 'STAE' => '', 'POST' => '', 'CTRY' => '',
                      'PHON' => '', 'EMAIL' => '', 'WWW' => '', 'FAX' => ''],
        // GEDCOM-L-Ortsdatensatz (siehe importPlaces/applyLoc). Übergangen: Änderungsdatum, eindeutige Kennung,
        // FOKO-Postleitzahl (_FPOST, von GEDCOM-L abgekündigt), GOV-Nummer der Ortsart (_GOVTYPE, steckt in der Art)
        '_LOC'    => ['NAME' => 'LOCNAME', 'TYPE' => 'LOCTYPE', '_POST' => 'LOCFACT', '_GOV' => '', 'MAP' => 'MAP', 'RELI' => '',
                      'EVEN' => 'LOCEVEN', '_LOC' => 'LOCLINK', '_DMGD' => 'LOCFACT', '_AIDN' => 'LOCFACT', 'NOTE' => 'NOTE',
                      'SOUR' => 'LOCCIT', 'EXID' => 'EXID', 'CHAN' => '-', '_UPD' => '-', '_UID' => '-', 'UID' => '-', '_FPOST' => '-'],
        'LOCNAME' => ['DATE' => '', 'LANG' => '', 'ABBR' => 'LOCABBR', 'SOUR' => 'LOCCIT'],
        'LOCABBR' => ['TYPE' => ''],
        'LOCTYPE' => ['_GOVTYPE' => '-', 'DATE' => '', 'SOUR' => 'LOCCIT'],
        'LOCFACT' => ['DATE' => '', 'TYPE' => '', 'SOUR' => 'LOCCIT'],
        'LOCLINK' => ['TYPE' => '', 'DATE' => '', 'SOUR' => 'LOCCIT'],
        'LOCEVEN' => ['TYPE' => '', 'DATE' => '', 'NOTE' => 'NOTE', 'SOUR' => 'LOCCIT'],
        // Quellenangaben an Ortsdaten: wie CIT, aber ohne Medien
        'LOCCIT'  => ['PAGE' => '', 'DATA' => 'CITDATA', 'TEXT' => '', 'WWW' => '', '_LINK' => '', 'QUAY' => '',
                      'EVEN' => 'CITEVEN', 'NOTE' => 'NOTE'],
        'EXID'    => ['TYPE' => ''],
        // Kopf: was die Datei beschreibt (Programm, Datum, Dateiname, Zeichensatz, Version, Erweiterungs-Schema),
        // wird bewusst übergangen; Notiz, Urheberrechtsvermerk und Sprache kommen an den Stammbaum. Der Einsender selbst
        // (SUBM-Datensatz) wird als ganzer Datensatz gemeldet.
        'HEAD'    => ['SOUR' => '-', 'DEST' => '-', 'DATE' => '-', 'SUBM' => '-', 'SUBN' => '-', 'FILE' => '-',
                      'GEDC' => '-', 'CHAR' => '-', 'SCHMA' => '-', 'PLAC' => 'HEADPLAC', 'NOTE' => '', 'COPR' => '', 'LANG' => ''],
        'HEADPLAC'=> ['FORM' => ''],
    ];

    private ?PDOStatement $nameCitations = null;   // INSERT für Quellenangaben zu Namen (insertName)
    private ?string $headNote = null;              // HEAD.NOTE → trees.description
    private ?string $headCopr = null;              // HEAD.COPR → trees.copyright
    private ?string $headLang = null;              // HEAD.LANG → trees.language (als BCP-47-Code)
    private array $newMedia  = [];   // neu angelegte Medien: id → OBJE-Knoten (Quellenangaben, Kennungen: importMediaDetails)
    private array $notes     = [];   // NOTE-xref  → Text
    private array $repos     = [];   // REPO-xref  → Datensatz (Knoten)
    private array $repoIds   = [];   // REPO-xref  → repositories.id (beim ersten Bedarf angelegt)
    private array $repoNames = [];   // normalisierter Name → repositories.id (Wiederverwendung)
    private array $sources   = [];   // SOUR-xref  → id
    private array $persons   = [];   // INDI-xref  → id
    private array $skipped   = [];   // Tag → Anzahl
    private array $skippedIn = [];   // Tag → [Fundstelle (z. B. INDI.BIRT, _LOC) → Anzahl]

    // Datensätze der Datei als Rohtext, je Datensatz eine Zeichenkette. Zerlegt wird erst bei Bedarf
    // (record()), sonst bräuchte ein Baum mit 50.000 Personen weit über 1 GB Speicher.
    private array $recTexts  = [];   // Index → Text des Datensatzes („0 @I1@ INDI …“ samt Unterzeilen)
    private array $recTags   = [];   // Index → Tag der Ebene 0 (INDI, FAM, SOUR …)
    private array $parsed    = [];   // Index → true, sobald unlesbare Zeilen darin gezählt sind
    private array $warnings  = [];
    private array $conflicts = [];
    private array $stats     = [
        'persons' => 0, 'names' => 0, 'events' => 0, 'citations' => 0,
        'families' => 0, 'sources' => 0, 'invalid_dates' => 0, 'family_events' => 0,
        // nur beim Import in einen bestehenden Baum
        'repositories' => 0,
        'persons_merged' => 0, 'families_merged' => 0, 'sources_reused' => 0,
        'names_added' => 0, 'events_added' => 0, 'events_completed' => 0, 'conflicts' => 0,
        'media' => 0, 'media_reused' => 0, 'media_without_file' => 0, 'associations' => 0, 'tasks' => 0,
    ];

    private bool  $merge        = false;
    private array $mapping      = [];   // xref → vorhandene Personen-ID
    private array $mergedIds    = [];   // vorhandene Personen-ID → true
    private array $sourceTitles = [];   // normalisierter Titel → Quellen-ID
    private array $displayNames = [];   // INDI-xref → „Nachname, Vorname“ (für Meldungen)
    private array $famIds       = [];   // FAM-xref  → Familien-ID (für FAMC/PEDI)
    private array $pendingFamc = [];   // [person_events.id, FAM-xref, ADOP] aus BIRT/CHR/ADOP/SLGC.FAMC (applyFamc)
    private array $placeInfo    = [];   // Ortsangabe → [lat, lon, gov, _LOC-xref] aus PLAC.MAP/_GOV/_LOC
    private array $locs         = [];   // _LOC-xref → Datensatz (GEDCOM-L-Ortsdatensatz)
    private array $locNodes     = [];   // _LOC-xref → [places.id => true] (ein Datensatz kann zu mehreren Ortsangaben gehören)
    private string $headPlaceForm = '';   // HEAD.PLAC.FORM: Arten der Ebenen einer Ortsangabe („Ort, Kreis, Land“)
    private array $placeForms   = [];   // Ortsangabe → PLAC.FORM bzw. HEAD.PLAC.FORM (nur wenn eine angegeben ist)
    private ?PlaceIndex $placeIndex = null;   // Ortsangabe → places.id (fehlende Orte werden angelegt)
    private array $childPedigree = [];  // „FAM-xref|INDI-xref“ → Abstammungsart aus FAM.CHIL._FREL/_MREL
    private array $pendingAssos = [];   // [Tabelle, Besitzer-ID, INDI-xref, ROLE/RELA, PHRASE, Notiz] – nach allen Personen auflösen

    private int   $treeId       = 0;
    private ?ZipArchive $zip    = null;   // hochgeladenes ZIP-Archiv (Quelle der Mediendateien)
    private ?array $zipIndex    = null;   // Pfadende (klein) → Eintragsname
    private ?string $mediaDir   = null;   // Ordner auf dem Webspace mit Mediendateien (Import aus data/import)
    private ?array $dirIndex    = null;   // Pfadende (klein) → Pfad der Datei in $mediaDir
    private array $objes        = [];   // OBJE-xref → Datensatz (Knoten)
    private array $mediaIds     = [];   // OBJE-xref bzw. Inline-Schlüssel → media.id | false
    private array $mediaMime    = [];   // media.id → MIME-Typ
    private array $missingPaths = [];   // FILE-Pfade der Medien, deren Datei nicht gefunden wurde
    private bool  $v7           = false;   // GEDCOM 7 (FILE ist eine URI)
    private ?MediaLinks $links  = null;
    /** @var WeakMap<PDOStatement, string> Einfüge-Anweisung für Quellenangaben → Art ihrer Medien (MediaLinks::KINDS) */
    private WeakMap $citationKinds;
    /** @var array<string, PDOStatement> vorbereitete Anweisungen nach SQL-Text (stmt()) */
    private array $stmts = [];
    /** @var array<string, array{rows: list<array>, bytes: int}> gesammelte Zeilen je INSERT-Anweisung (addRow) */
    private array $batches = [];
    private const BATCH_ROWS  = 500;         // Zeilen je mehrzeiligem INSERT
    private const BATCH_BYTES = 1 << 20;     // … und höchstens so viele Bytes – max_allowed_packet ist beim Hoster oft klein

    public function __construct(private readonly PDO $db)
    {
        $this->citationKinds = new WeakMap();
    }

    /** Neue Personen-ID zu einer Kennung aus der Datei (@I12@) – nach import() */
    public function importedPersonId(string $xref): ?int
    {
        return $this->persons[$xref] ?? null;
    }

    // ── Öffentliche Schnittstelle ─────────────────────────

    /**
     * Sucht mögliche Dubletten zwischen Datei und Baum, ohne etwas zu schreiben.
     * @return array{header: array, persons_in_file: int, existing_persons: int, candidates: list<array>}
     */
    public function analyze(string $raw, int $treeId): array
    {
        $header = $this->load($raw);

        $fileProfiles     = $this->fileProfiles();
        $existingProfiles = $this->existingProfiles($treeId);
        $matches          = (new DuplicateMatcher())->match($fileProfiles, $existingProfiles);

        // Vorauswahl: sichere Treffer, beste zuerst; jede vorhandene Person höchstens einmal
        $pairs = [];
        foreach ($matches as $xref => $cands) {
            foreach ($cands as $c) if ($c['sure']) $pairs[] = [$c['score'], $xref, $c['key']];
        }
        usort($pairs, fn($a, $b) => $b[0] <=> $a[0]);
        $preselect = $usedExisting = [];
        foreach ($pairs as [, $xref, $key]) {
            if (isset($preselect[$xref]) || isset($usedExisting[$key])) continue;
            $preselect[$xref]   = $key;
            $usedExisting[$key] = true;
        }

        $candidates = [];
        foreach ($matches as $xref => $cands) {
            $candidates[] = [
                'xref'       => $xref,
                'file'       => $fileProfiles[$xref]['display'],
                'best'       => $cands[0]['score'],
                'preselect'  => $preselect[$xref] ?? null,
                'candidates' => array_map(fn($c) => [
                    'id'    => $c['key'],
                    'score' => $c['score'],
                    'sure'  => $c['sure'],
                    ...$existingProfiles[$c['key']]['display'],
                ], $cands),
            ];
        }
        usort($candidates, fn($a, $b) => $b['best'] <=> $a['best']);

        return [
            'header'           => $header,
            'persons_in_file'  => count($fileProfiles),
            'existing_persons' => count($existingProfiles),
            'candidates'       => $candidates,
        ];
    }

    /**
     * Importiert die Datei in den Baum.
     * @param array $mapping xref → vorhandene Personen-ID (nur bei $merge)
     * @param bool  $merge   true = Import in einen bestehenden Baum (Quellen wiederverwenden, Familien zusammenführen)
     * @return array{stats: array, skipped: array, warnings: array, conflicts: array, header: array}
     */
    /**
     * @param ?string $zipPath  hochgeladenes ZIP-Archiv mit den Mediendateien
     * @param ?string $mediaDir Ordner, in dem Mediendateien außerdem gesucht werden (samt Unterordnern) –
     *                          beim Import einer Datei aus data/import dieser Ordner
     */
    public function import(string $raw, int $treeId, array $mapping = [], bool $merge = false, ?string $zipPath = null,
                           ?string $mediaDir = null): array
    {
        $header = $this->load($raw);
        unset($raw);   // nur die Kopie in diesem Aufruf; die Datensätze stehen in $recTexts

        $this->treeId = $treeId;
        $this->links  = new MediaLinks($this->db, $treeId);
        if ($zipPath !== null) {
            $zip = new ZipArchive();
            if ($zip->open($zipPath) === true) $this->zip = $zip;
        }
        if ($mediaDir !== null && is_dir($mediaDir)) $this->mediaDir = $mediaDir;

        $this->merge   = $merge;
        $this->mapping = $mapping;
        $this->placeIndex = new PlaceIndex($this->db);
        if ($merge) {
            $stmt = $this->stmt('SELECT id, title FROM sources WHERE tree_id = ?');
            $stmt->execute([$treeId]);
            foreach ($stmt->fetchAll() as $s) {
                $this->sourceTitles[DuplicateMatcher::normalize($s['title'])] ??= (int) $s['id'];
            }
        }

        if ($merge) {
            $stmt = $this->stmt('SELECT id, name FROM repositories WHERE tree_id = ?');
            $stmt->execute([$treeId]);
            foreach ($stmt->fetchAll() as $rp) $this->repoNames[DuplicateMatcher::normalize($rp['name'])] ??= (int) $rp['id'];
        }
        foreach ($this->records('SOUR') as $r) $this->importSource($r, $treeId);
        // Archive ohne Quelle trotzdem übernehmen
        foreach ($this->repos as $xref => $node) $this->repositoryFor($xref, $treeId);
        foreach ($this->records('INDI') as $r) $this->importPerson($r, $treeId);
        $this->insertAssociations();
        foreach ($this->records('FAM') as $r)  $this->importFamily($r, $treeId);
        $this->insertAssociations();   // Beteiligte an Familienereignissen (Trauzeugen …)
        $this->flushRows();            // applyPedigree ändert family_members
        foreach ($this->records('INDI') as $r) $this->applyPedigree($r);
        $this->applyFamc();
        $this->importPlaces($treeId);
        // Medien, auf die nichts verweist, trotzdem in die Mediathek übernehmen
        foreach (array_keys($this->objes) as $xref) $this->mediaFor(['tag' => 'OBJE', 'xref' => null, 'value' => $xref, 'children' => []]);
        $this->importMediaDetails();
        $this->flushRows();
        PersonQuery::refreshSortNames($this->db, [], $treeId);   // Sortiernamen der neuen und ergänzten Personen
        // Notiz im Kopf → Beschreibung des Stammbaums, wenn er noch keine hat
        if ($this->headNote !== null) {
            $this->stmt("UPDATE trees SET description = ? WHERE id = ? AND (description IS NULL OR description = '')")
                     ->execute([self::cut($this->headNote, 65000), $treeId]);
        }
        // Urheberrechtsvermerk und Sprache, wenn der Stammbaum noch keine hat
        $this->stmt("UPDATE trees SET copyright = COALESCE(NULLIF(copyright, ''), ?), language = COALESCE(NULLIF(language, ''), ?) WHERE id = ?")
                 ->execute([$this->headCopr, self::cut($this->headLang, 40), $treeId]);
        $this->zip?->close();

        $this->countUnused();
        if ($this->missingPaths) {
            $n    = count($this->missingPaths);
            $some = implode(', ', array_map(fn($p) => "„{$p}“", array_slice($this->missingPaths, 0, 5))) . ($n > 5 ? ' …' : '');
            $this->warnings[] = "{$n} Mediendateien wurden nicht gefunden ({$some}). Die Medien sind trotzdem übernommen – mit Titel, "
                . 'Notizen, Quellenangaben und Verknüpfungen. Die Dateien lassen sich in der Mediathek nachreichen: einzeln am Medium oder gesammelt '
                . 'aus dem Ordner data/import. ' . match (true) {
                    $this->mediaDir !== null => 'Sie lagen ' . ($this->zip ? 'weder im ZIP-Archiv noch im Ordner data/import.' : 'nicht im Ordner data/import.'),
                    $zipPath !== null        => 'Sie fehlen im ZIP-Archiv.',
                    default                  => 'Dateien werden beim Import mitgenommen, wenn sie mit der GEDCOM-Datei in einem ZIP-Archiv '
                                                . 'oder im Ordner data/import liegen.',
                };
        }

        if ($this->stats['invalid_dates'] > 0) {
            $this->warnings[] = "{$this->stats['invalid_dates']} Datumsangaben entsprechen nicht dem GEDCOM-Format "
                              . 'und wurden unverändert übernommen. Beim nächsten Bearbeiten der Person müssen sie korrigiert werden.';
        }
        $this->stats['conflicts'] = count($this->conflicts);

        arsort($this->skipped);
        return [
            'stats'     => $this->stats,
            'skipped'   => $this->skipped,
            'skipped_in'=> $this->skippedPlaces(),
            'warnings'  => $this->warnings,
            'conflicts' => array_slice($this->conflicts, 0, 500),
            'header'    => $header,
        ];
    }

    // ── Einlesen ──────────────────────────────────────────

    /**
     * Datei in Datensätze teilen (Rohtext, siehe $recTexts) und Kopfdaten, Notizen, Archive usw. einlesen.
     * @return array Kopfdaten
     */
    private function load(string $raw): array
    {
        [$text, $charset] = $this->decode($raw);
        unset($raw);
        // an jeder Zeile der Ebene 0 teilen – die Zeilenumbrüche bleiben im Text, parse() kommt damit zurecht
        $this->recTexts = preg_split('/(?:\r\n|\r|\n)(?=[ \t]*0[ \t])/', $text);
        unset($text);
        $this->recTags = $this->parsed = [];
        foreach ($this->recTexts as $i => $chunk) {
            $this->recTags[$i] = preg_match('/^\s*0\s+(?:@[^@\s]+@\s+)?([A-Za-z0-9_]+)/', $chunk, $m) ? strtoupper($m[1]) : '';
            if ($this->recTags[$i] === 'SNOTE') $this->recTags[$i] = 'NOTE';   // GEDCOM 7: gemeinsame Notiz
        }

        $first = array_key_first(array_filter($this->recTags, fn($t) => $t !== ''));
        $head  = $first !== null ? $this->record($first) : null;
        if (!$head || $head['tag'] !== 'HEAD') {
            throw new InvalidArgumentException('Die Datei ist keine GEDCOM-Datei (Kopfzeile „0 HEAD“ fehlt).');
        }

        $this->v7 = str_starts_with($this->value($this->child($this->child($head, 'GEDC'), 'VERS')), '7');
        $header = [
            'version' => $this->value($this->child($this->child($head, 'GEDC'), 'VERS')),
            'source'  => $this->value($this->child($this->child($head, 'SOUR'), 'NAME'))
                         ?: $this->value($this->child($head, 'SOUR')),
            'charset' => $charset,
        ];
        $this->headPlaceForm = $this->value($this->child($this->child($head, 'PLAC'), 'FORM'));

        foreach ($this->records('NOTE', 'REPO', '_LOC', 'OBJE') as $r) {
            if (!$r['xref']) continue;
            if ($r['tag'] === 'NOTE') $this->notes[$r['xref']] = $this->fullText($r);
            if ($r['tag'] === 'REPO') $this->repos[$r['xref']] = $r;
            if ($r['tag'] === '_LOC') $this->locs[$r['xref']]  = $r;
            if ($r['tag'] === 'OBJE') $this->objes[$r['xref']] = $r;
        }
        $this->headNote = $this->notesOf($head);
        $this->headCopr = self::cut($this->fullText($this->child($head, 'COPR') ?? ['value' => '']) ?: null, 500);
        $this->headLang = GedcomTags::languageCode($this->value($this->child($head, 'LANG')));

        return $header;
    }

    /** Datensatz Nr. $i als Knotenbaum (INDI/FAM vereinheitlicht); null bei einem leeren Abschnitt */
    private function record(int $i): ?array
    {
        $r = $this->parse($this->recTexts[$i], !isset($this->parsed[$i]))[0] ?? null;
        $this->parsed[$i] = true;
        return match ($r['tag'] ?? null) {
            null    => null,
            'INDI'  => $this->normalizeIndi($r),
            'FAM'   => $this->normalizeFam($r),
            default => $r,
        };
    }

    /** Datensätze mit diesen Tags (ohne Angabe: alle) nacheinander als Knotenbaum */
    private function records(string ...$tags): Generator
    {
        foreach ($this->recTags as $i => $tag) {
            if ($tags && !in_array($tag, $tags, true)) continue;
            if ($r = $this->record($i)) yield $r;
        }
    }

    /** @return array{0: string, 1: string} UTF-8-Text und erkannter Zeichensatz */
    private function decode(string $raw): array
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) return [substr($raw, 3), 'UTF-8'];
        if (str_starts_with($raw, "\xFF\xFE"))     return [mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE'), 'UTF-16'];
        if (str_starts_with($raw, "\xFE\xFF"))     return [mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE'), 'UTF-16'];
        // UTF-16 ohne Byte-Order-Mark (z. B. „1 CHAR UNICODE“ aus älteren Windows-Programmen): „0 HEAD“ verrät die Reihenfolge
        if (preg_match('/^\d\x00[ \t]\x00/', $raw)) return [mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE'), 'UTF-16'];
        if (preg_match('/^\x00\d\x00[ \t]/', $raw)) return [mb_convert_encoding($raw, 'UTF-8', 'UTF-16BE'), 'UTF-16'];

        $declared = preg_match('/^1\s+CHAR\s+(\S+)/m', substr($raw, 0, 4000), $m) ? strtoupper($m[1]) : 'UTF-8';

        if (mb_check_encoding($raw, 'UTF-8')) return [$raw, $declared];

        // Manche Programme (z. B. MyHeritage) teilen bei CONC ein Mehrbyte-Zeichen auf zwei Zeilen auf –
        // CONC-Zeilen vorab zusammenfügen (genau wie beim Einlesen), dann ist das Zeichen wieder ganz
        $joined = preg_replace('/\r?\n[ \t]*\d+[ \t]+CONC(?: |(?=\r?\n|$))/', '', $raw);
        if (mb_check_encoding($joined, 'UTF-8')) return [$joined, $declared];
        if (in_array($declared, ['UTF-8', 'UTF8', 'UNICODE'], true)
            && preg_match_all('/[\xC3\xC2][\x80-\xBF]/', $joined) > 10) {   // erkennbar UTF-8 mit einzelnen kaputten Bytes
            $this->warnings[] = 'Die Datei enthält einzelne ungültige UTF-8-Zeichen; sie wurden durch „?“ ersetzt.';
            return [mb_scrub($joined, 'UTF-8'), $declared];
        }

        if ($declared === 'ANSEL') {
            $this->warnings[] = 'Die Datei verwendet den Zeichensatz ANSEL. Sonderzeichen wurden näherungsweise umgewandelt '
                              . 'und sollten stichprobenartig geprüft werden.';
        }
        return [mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'), $declared];
    }

    /**
     * Zerlegt Text in verschachtelte Knoten [tag, xref, value, children].
     * $countSkips: unlesbare Zeilen melden (nur beim ersten Zerlegen eines Datensatzes, sonst doppelt gezählt)
     */
    private function parse(string $text, bool $countSkips = true): array
    {
        $nodes = [];   // flache Liste; 'kids' enthält Indizes
        $roots = [];
        $stack = [];   // $stack[$level] = Index des letzten Knotens auf dieser Ebene

        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            if (trim($line) === '') continue;
            if (!preg_match('/^\s*(\d+)\s+(?:(@[^@\s]+@)\s+)?([A-Za-z0-9_]+)(?: (.*))?$/', $line, $m)) {
                // Zeile ohne Ebenennummer: echter Zeilenumbruch im Text (z. B. MyHeritage) → Fortsetzung des vorigen Werts
                if ($nodes && !preg_match('/^\s*\d+(\s|$)/', $line)) {
                    $nodes[array_key_last($nodes)]['value'] .= "\n" . trim($line);
                } elseif ($countSkips) {
                    $this->skip('(unlesbare Zeile)');
                }
                continue;
            }
            $level = min((int) $m[1], count($stack));   // Ebenensprünge abfangen
            $xref  = $m[2] !== '' ? $m[2] : null;
            $tag   = strtoupper($m[3]);
            if ($tag === 'SNOTE') $tag = 'NOTE';   // GEDCOM 7: gemeinsame Notiz (Datensatz bzw. Verweis darauf) wie NOTE @N1@
            $value = $m[4] ?? '';
            if (str_starts_with($value, '@@')) $value = substr($value, 1);   // maskiertes „@“

            // Fortsetzungszeilen an den Wert des übergeordneten Knotens anhängen
            if ($tag === 'CONC' || $tag === 'CONT') {
                if ($level > 0) {
                    $nodes[$stack[$level - 1]]['value'] .= ($tag === 'CONT' ? "\n" : '') . $value;
                }
                continue;
            }

            $idx     = count($nodes);
            $nodes[] = ['tag' => $tag, 'xref' => $xref, 'value' => $value, 'kids' => []];
            if ($level === 0) $roots[] = $idx;
            else              $nodes[$stack[$level - 1]]['kids'][] = $idx;

            $stack         = array_slice($stack, 0, $level);
            $stack[$level] = $idx;
        }

        $build = function (int $i) use (&$build, &$nodes): array {
            $n = $nodes[$i];
            return ['tag' => $n['tag'], 'xref' => $n['xref'], 'value' => $n['value'],
                    'children' => array_map($build, $n['kids'])];
        };
        return array_map($build, $roots);
    }

    private function child(?array $node, string $tag): ?array
    {
        foreach ($node['children'] ?? [] as $c) if ($c['tag'] === $tag) return $c;
        return null;
    }

    private function children(?array $node, string $tag): array
    {
        return array_values(array_filter($node['children'] ?? [], fn($c) => $c['tag'] === $tag));
    }

    private function value(?array $node): string
    {
        return trim($node['value'] ?? '');
    }

    /** Text eines NOTE-Knotens, Verweise (@N1@) aufgelöst */
    private function noteText(array $node): string
    {
        $v = $this->value($node);
        if (preg_match('/^@[^@]+@$/', $v)) return $this->notes[$v] ?? '';
        return $v;
    }

    private function fullText(array $node): string
    {
        return trim($node['value'] ?? '');
    }

    /**
     * Beteiligte als Name oder Verweis (Ahnenblatt, GEDCOM-L: „2 _WITN Otto Mustermann, Franz-Xaver Gabler“,
     * „2 _GODP @I12@“): werden zu Beteiligten am Ereignis – mit Verweis die Person, sonst nur der Name, so wie er
     * dasteht (das Komma trennt mal Namen, mal eine Beschreibung: „Max Mustermann, Musiker“). Siehe collectAssociations.
     */
    private const NAMED_PERSON_TAGS = ['_WITN', '_WITNESS', '_GODP', '_GODPARENT'];

    /** Notiz eines Ereignisses */
    private function eventNotes(array $event): ?string
    {
        return $this->notesOf($event);
    }

    private function notesOf(array $node): ?string
    {
        $parts = array_filter(array_map(fn($n) => $this->noteText($n), $this->children($node, 'NOTE')));
        return $parts ? implode("\n\n", $parts) : null;
    }

    /** CONTEXTS samt Ereignissen: INDI/FAM → ihre Ereignistypen, FEVENT erbt von EVENT */
    private static function contexts(): array
    {
        static $ctx = null;
        if ($ctx !== null) return $ctx;
        $ctx = self::CONTEXTS;
        // LDS-Verordnungen haben einen eigenen Aufbau (Tempel, Status, bei SLGC die Familie)
        foreach (GedcomTags::LDS_PERSON as $t) $ctx['INDI'][$t] = 'LDS';
        $ctx['FAM']['SLGS'] = 'LDS';
        foreach (GedcomTags::personTypes() as $t) $ctx['INDI'][$t] ??= 'EVENT';
        foreach (self::FAMILY_EVENTS as $t)        $ctx['FAM'][$t]  ??= 'FEVENT';
        $ctx['FEVENT'] += $ctx['EVENT'];
        return $ctx;
    }

    /**
     * Zählt alle Tags der Datei, die nicht übernommen werden – auf jeder Ebene, mit Fundstelle
     * (z. B. INDI.BIRT.SOUR). Was wo ausgewertet wird, beschreibt CONTEXTS; unter einem nicht übernommenen
     * Tag wird nicht weiter gezählt.
     */
    private function countUnused(): void
    {
        $ctx  = self::contexts();
        $walk = function (array $node, string $context, string $path) use (&$walk, $ctx): void {
            foreach ($node['children'] as $c) {
                $sub = $ctx[$context][$c['tag']] ?? null;
                if ($sub === 'OBJE' && preg_match('/^@[^@]+@$/', $this->value($c))) $sub = 'OBJELINK';
                // Medium an der Quellenangabe eines Mediums: nicht vorgesehen
                if ($context === 'CIT' && $c['tag'] === 'OBJE' && str_starts_with($path, 'OBJE.')) $sub = null;
                // Maidenhead-Locator (Gitterfeld) ergibt sich aus den Koordinaten – nur ohne sie geht etwas verloren
                if ($context === '_LOC' && $c['tag'] === '_MAIDENHEAD' && $this->child($node, 'MAP')) $sub = '-';
                if ($sub === null) { $this->skip($c['tag'], $path); continue; }
                if ($sub === '-') continue;
                $next = "$path.{$c['tag']}";
                if ($sub === '') {
                    foreach ($c['children'] as $k) $this->skip($k['tag'], $next);
                } else {
                    $walk($c, $sub, $next);
                }
            }
        };
        foreach ($this->records() as $r) {
            $tag = $r['tag'];
            if ($tag === 'TRLR') continue;
            if (isset($ctx[$tag])) $walk($r, $tag, $tag);
            else                   $this->skip($tag, '');
        }
    }

    // ── Medien (OBJE) ─────────────────────────────────────

    /**
     * OBJE-Verweise direkt an einem Knoten verknüpfen; die an seinen Quellenangaben (z. B. Scan des
     * Kirchenbucheintrags an der Taufe) übernimmt importCitation(). Ohne _PRIM wird bei Personen das
     * erste Bild zum Hauptbild.
     */
    private function linkMedia(string $kind, int $ownerId, array $node): void
    {
        $items = $this->mediaItems($kind, $node);
        if (!$items) return;
        if ($kind === 'person' && !array_filter(array_column($items, 'is_primary'))) {
            foreach ($items as &$m) {
                if (str_starts_with($this->mediaMime[$m['id']] ?? '', 'image/')) { $m['is_primary'] = true; break; }
            }
            unset($m);
        }
        $this->links->append($kind, $ownerId, $items);
    }

    /** Medien der OBJE-Verweise direkt unter einem Knoten (fehlende Dateien werden übergangen) */
    private function mediaItems(string $kind, array $node): array
    {
        $items = [];
        foreach ($this->children($node, 'OBJE') as $o) {
            $id = $this->mediaFor($o);
            if ($id === null) continue;
            $rec  = preg_match('/^@[^@]+@$/', $this->value($o)) ? ($this->objes[$this->value($o)] ?? $o) : $o;
            $prim = strtoupper($this->value($this->child($o, '_PRIM')) ?: $this->value($this->child($rec, '_PRIM')));
            $item = ['id' => $id, 'is_primary' => $prim === 'Y' || $prim === 'YES'];
            // GEDCOM 7 CROP: bei Personen der Ausschnitt der Person, bei Quellenangaben der zitierte Bereich
            if (($kind === 'person' || $kind === 'citation') && ($crop = $this->cropOf($o, $id))) $item['crop'] = $crop;
            $items[] = $item;
        }
        return $items;
    }

    /**
     * GEDCOM 7: Ausschnitt (CROP) an der Medienverknüpfung – TOP/LEFT/HEIGHT/WIDTH in Pixeln des Bilds,
     * fehlende Angaben reichen bis zum Rand. Umgerechnet in Anteile wie in person_media; null ohne CROP
     * oder wenn die Bildgröße unbekannt ist.
     */
    private function cropOf(array $o, int $mediaId): ?array
    {
        $c = $this->child($o, 'CROP');
        if (!$c) return null;
        $stmt = $this->stmt('SELECT file_name, mime_type, width, height FROM media WHERE id = ?');
        $stmt->execute([$mediaId]);
        $m = $stmt->fetch();
        if (!$m || !$m['width'] || !$m['height']) {
            $this->skip('CROP', 'OBJE');   // Ausschnitt in Pixeln lässt sich ohne Bildgröße (Datei fehlt) nicht umrechnen
            return null;
        }
        [$w, $h] = MediaStore::orientedSize(MediaStore::path($this->treeId, $m['file_name']), $m['mime_type'], (int) $m['width'], (int) $m['height']);
        $num  = fn(string $tag) => is_numeric($v = $this->value($this->child($c, $tag))) ? (float) $v : null;
        $left = $num('LEFT') ?? 0.0;
        $top  = $num('TOP') ?? 0.0;
        return MediaLinks::normalizeCrop([
            'left' => $left / $w, 'top' => $top / $h,
            'width' => ($num('WIDTH') ?? $w - $left) / $w, 'height' => ($num('HEIGHT') ?? $h - $top) / $h,
        ]);
    }

    /** Medium zu einem OBJE-Verweis (@O1@) oder eingebetteten OBJE; null nur bei einem Verweis ins Leere */
    private function mediaFor(array $o): ?int
    {
        $ref = $this->value($o);
        if (preg_match('/^@[^@]+@$/', $ref)) {
            $key = $ref;
            $rec = $this->objes[$ref] ?? null;
        } else {
            $key = 'inline:' . md5(serialize($o['children']));
            $rec = $o;
        }
        if (!array_key_exists($key, $this->mediaIds)) {
            $this->mediaIds[$key] = $rec ? $this->createMedia($rec) : false;
            if ($this->mediaIds[$key] === false) $this->skip('OBJE');
        }
        return $this->mediaIds[$key] ?: null;
    }

    /**
     * Medium anlegen. Jedes FILE des OBJE ist eine Datei des Mediums: die erste, deren Datei gefunden wird
     * (sonst die erste überhaupt), wird die Hauptdatei, die übrigen kommen in media_files. Dateien werden aus
     * dem ZIP-Archiv oder dem Ordner auf dem Webspace übernommen; gleiche Hauptdatei im Baum → vorhandenes Medium,
     * ein Medium ohne Datei mit diesem Pfad bekommt sie. Fehlt eine Datei, bleibt ihr FILE in file_ref.
     */
    private function createMedia(array $rec): int
    {
        $files = [];
        foreach ($this->children($rec, 'FILE') as $file) {
            $raw = trim($this->value($file));
            $files[] = ['node' => $file, 'path' => $this->localPath($raw), 'src' => MediaStore::isUrl($raw) ? null : $this->findFile($raw)];
        }
        $mainIdx = 0;
        foreach ($files as $i => $f) if ($f['src']) { $mainIdx = $i; break; }
        $main   = $files[$mainIdx] ?? ['node' => null, 'path' => '', 'src' => null];
        $extras = array_values(array_filter($files, fn($k) => $k !== $mainIdx, ARRAY_FILTER_USE_KEY));
        $cleanup = function () use ($files): void { foreach ($files as $f) if ($f['src']['tmp'] ?? false) @unlink($f['src']['source']); };

        if ($src = $main['src']) {
            $stmt = $this->stmt('SELECT id, mime_type FROM media WHERE tree_id = ? AND checksum = ? LIMIT 1');
            $stmt->execute([$this->treeId, sha1_file($src['source'])]);
            if ($found = $stmt->fetch()) {
                $cleanup();
                $this->stats['media_reused']++;
                $this->mediaMime[(int) $found['id']] = $found['mime_type'];
                return (int) $found['id'];
            }
            // Medium ohne Datei mit diesem Pfad (früherer Import): bekommt jetzt die Datei, ebenso seine weiteren Dateien
            if ($missing = $this->missingMedia($main['path'])) {
                $stored = MediaStore::attach($this->db, $this->treeId, $missing, $src['source'], $src['name'], $src['tmp']);
                $this->attachExtras($missing, $extras);
                $cleanup();
                $this->stats['media_reused']++;
                $this->mediaMime[$missing] = $stored['mime_type'];
                return $missing;
            }
            $stored = MediaStore::store($this->treeId, $src['source'], $src['name'], $src['tmp']);
            $id = $this->insertMedia($rec, $main['node'], [...$stored, 'original_name' => $src['name'], 'file_ref' => null]);
            $this->mediaMime[$id] = $stored['mime_type'];
        } else {
            // keine Datei gefunden (oder FILE ist eine URL): Medium ohne Datei, FILE in file_ref – als Pfad, wie ihn
            // 5.5.1 schreibt (GEDCOM 7 kodiert ihn als URI, der Export dorthin wieder)
            $path  = $main['path'];
            $name  = self::fileBase($path);
            $title = $this->fullText(($main['node'] ? $this->child($main['node'], 'TITL') : null) ?? $this->child($rec, 'TITL') ?? []);
            if ($path !== '' && ($missing = $this->missingMedia($path) ?? $this->sameMedia($name, $title))) {
                $this->attachExtras($missing, $extras);
                $cleanup();
                $this->stats['media_reused']++;
                return $missing;
            }
            // kein Eintrag in mediaMime: ein Medium ohne Datei wird nicht von selbst Hauptbild
            $id = $this->insertMedia($rec, $main['node'], $this->missingFile($main['node'], $rec, $path));
            $this->stats['media_without_file']++;
            if ($path !== '' && !MediaStore::isUrl($path)) $this->missingPaths[] = $path;
        }

        // weitere FILE → media_files
        $ins = $this->stmt('INSERT INTO media_files (media_id, title, file_name, original_name, file_ref, mime_type, media_type,
                                                            file_size, width, height, checksum, sort_order)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($extras as $i => $f) {
            if ($src = $f['src']) {
                $stored = MediaStore::store($this->treeId, $src['source'], $src['name'], $src['tmp']);
                $row = [...$stored, 'original_name' => $src['name'], 'file_ref' => null];
            } else {
                $row = $this->missingFile($f['node'], null, $f['path']);
                if ($f['path'] !== '' && !MediaStore::isUrl($f['path'])) $this->missingPaths[] = $f['path'];
            }
            $ins->execute([$id, self::cut($this->fullText($this->child($f['node'], 'TITL') ?? []), 300), $row['file_name'],
                           self::cut($row['original_name'], 255), self::cut($row['file_ref'], 1000), $row['mime_type'],
                           $this->fileKind($f['node'], null), $row['file_size'], $row['width'], $row['height'], $row['checksum'], min($i, 255)]);
        }
        return $id;
    }

    /**
     * Datei zu einem FILE-Pfad im ZIP-Archiv (als temporäre Kopie) oder im Ordner auf dem Webspace;
     * null, wenn es keine gibt. ['source' => Pfad, 'name' => Dateiname, 'tmp' => temporär (verschieben statt kopieren)]
     */
    private function findFile(string $path): ?array
    {
        if ($this->zip && ($entry = MediaStore::lookupPath($this->zipIndex(), $path)) !== null) {
            $tmp = tempnam(sys_get_temp_dir(), 'avunculus-obje-');
            $in  = $this->zip->getStream($entry);
            $out = fopen($tmp, 'wb');
            if (!$in || !$out) { @unlink($tmp); return null; }
            stream_copy_to_stream($in, $out);
            fclose($in); fclose($out);
            return ['source' => $tmp, 'name' => basename(str_replace('\\', '/', $entry)), 'tmp' => true];
        }
        if ($this->mediaDir !== null && ($source = MediaStore::lookupPath($this->dirIndex(), $path)) !== null) {
            return ['source' => $source, 'name' => basename($source), 'tmp' => false];   // bleibt liegen: wird kopiert
        }
        return null;
    }

    /** Spalten einer Datei, die fehlt: file_ref = FILE, MIME-Typ aus FORM bzw. der Endung */
    private function missingFile(?array $file, ?array $rec, string $path): array
    {
        $form = ($file ? $this->child($file, 'FORM') : null) ?? ($rec ? $this->child($rec, 'FORM') : null);
        return ['file_name' => null, 'original_name' => self::fileBase($path), 'file_ref' => $path !== '' ? $path : null,
                'mime_type' => MediaStore::mimeByName($path, $this->value($form)),
                'file_size' => 0, 'width' => null, 'height' => null, 'checksum' => null];
    }

    /** Dateiname eines FILE-Pfads; null bei URLs und leerem Pfad */
    private static function fileBase(string $path): ?string
    {
        return $path !== '' && !MediaStore::isUrl($path) ? basename(str_replace('\\', '/', $path)) : null;
    }

    /** Art einer Datei: 5.5.1 FILE.FORM.TYPE, 7.0 FILE.FORM.MEDI, 5.5 OBJE.FORM.TYPE */
    private function fileKind(?array $file, ?array $rec): ?string
    {
        $form = ($file ? $this->child($file, 'FORM') : null) ?? ($rec ? $this->child($rec, 'FORM') : null);
        $kind = strtoupper($this->value($this->child($form, 'MEDI')) ?: $this->value($this->child($form, 'TYPE')));
        return in_array($kind, GedcomTags::MEDIA_TYPES, true) ? $kind : null;
    }

    /** Weitere Dateien eines vorhandenen Mediums ohne Datei nachtragen (gleicher Pfad) */
    private function attachExtras(int $mediaId, array $extras): void
    {
        $stmt = $this->stmt('SELECT id FROM media_files WHERE media_id = ? AND file_name IS NULL AND file_ref = ? ORDER BY id LIMIT 1');
        foreach ($extras as $f) {
            if (!$f['src'] || $f['path'] === '') continue;
            $stmt->execute([$mediaId, $f['path']]);
            if (($fid = $stmt->fetchColumn()) === false) continue;
            MediaStore::attach($this->db, $this->treeId, (int) $fid, $f['src']['source'], $f['src']['name'], $f['src']['tmp'], 'media_files');
        }
    }

    /** FILE als Pfad: file:-URI und (GEDCOM 7) Prozent-Kodierung auflösen; URLs bleiben, wie sie sind */
    private function localPath(string $ref): string
    {
        if ($ref === '' || MediaStore::isUrl($ref)) return $ref;
        if (preg_match('#^file:(//)?#i', $ref)) {
            $ref = rawurldecode(preg_replace('#^file:(//)?#i', '', $ref));
            return preg_match('#^/[A-Za-z]:/#', $ref) ? substr($ref, 1) : $ref;   // file:///C:/… → C:/…
        }
        return $this->v7 && preg_match('/%[0-9A-Fa-f]{2}/', $ref) ? rawurldecode($ref) : $ref;
    }

    /**
     * Medium mit Datei, das dasselbe zu sein scheint (gleicher Dateiname und Titel) – beim Import in einen
     * bestehenden Stammbaum, wenn die Datei diesmal fehlt
     */
    private function sameMedia(?string $name, ?string $title): ?int
    {
        if ($name === null || $name === '') return null;
        $stmt = $this->stmt('SELECT id FROM media WHERE tree_id = ? AND file_name IS NOT NULL AND original_name = ?
                                    AND COALESCE(title, \'\') = ? ORDER BY id LIMIT 1');
        $stmt->execute([$this->treeId, $name, (string) self::cut($title, 300)]);
        return ($id = $stmt->fetchColumn()) !== false ? (int) $id : null;
    }

    /** Medium ohne Datei in diesem Baum, dessen FILE dieser Pfad war */
    private function missingMedia(string $path): ?int
    {
        if ($path === '' || mb_strlen($path) > 1000) return null;
        $stmt = $this->stmt('SELECT id FROM media WHERE tree_id = ? AND file_name IS NULL AND file_ref = ? ORDER BY id LIMIT 1');
        $stmt->execute([$this->treeId, $path]);
        return ($id = $stmt->fetchColumn()) !== false ? (int) $id : null;
    }

    /** Neues Medium mit Titel, Art, Datum und Notizen aus dem OBJE; $file: das FILE, zu dem die Datei gehört */
    private function insertMedia(array $rec, ?array $file, array $f): int
    {
        $title = $this->fullText(($file ? $this->child($file, 'TITL') : null) ?? $this->child($rec, 'TITL') ?? []);
        $date  = $this->value($this->child($rec, 'DATE')) ?: $this->value($this->child($rec, '_DATE'));
        $this->stmt('
            INSERT INTO media (tree_id, title, file_name, original_name, file_ref, mime_type, media_type, file_size, width, height, checksum, media_date, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $this->treeId, self::cut($title, 300), $f['file_name'], self::cut($f['original_name'], 255), self::cut($f['file_ref'], 1000),
            $f['mime_type'], $this->fileKind($file, $rec),
            $f['file_size'], $f['width'], $f['height'], $f['checksum'],
            self::cut($date !== '' ? GedcomDate::normalize($date) : null, 100), self::cut($this->notesOf($rec), 65000),
        ]);
        $id = (int) $this->db->lastInsertId();
        $this->newMedia[$id] = $rec;
        $this->stats['media']++;
        return $id;
    }

    /** Quellenangaben und Kennungen der neu angelegten Medien – erst jetzt, wenn alle Quellen bekannt sind */
    private function importMediaDetails(): void
    {
        $stmt = $this->newMedia ? $this->citationInsert('media_citations', 'media_id') : null;
        foreach ($this->newMedia as $id => $rec) {
            $i = 0;
            foreach ($this->children($rec, 'SOUR') as $s) $this->importCitation($s, $id, $i, $stmt) && $i++;
            $this->saveIdentifiers('media', $id, $rec);
        }
        $this->newMedia = [];
    }

    /** REFN (mit TYPE), UID/_UID und EXID (mit TYPE) eines Datensatzes als Kennungen speichern */
    private function saveIdentifiers(string $owner, int $ownerId, array $rec): void
    {
        $rows = [];
        foreach ($rec['children'] as $c) {
            $tag = $c['tag'] === '_UID' ? 'UID' : $c['tag'];
            if (!in_array($tag, Identifiers::KINDS, true) || trim($c['value']) === '') continue;
            $type = $this->value($this->child($c, 'TYPE'));
            // 5.5.1 kennt kein EXID: der Export schreibt es als REFN mit der URI als Art
            if ($tag === 'REFN' && preg_match('#^https?://\S+$#i', $type)) $tag = 'EXID';
            $rows[] = ['kind' => $tag, 'value' => $c['value'], 'type' => $type];
        }
        if ($rows) (new Identifiers($this->db))->add($owner, $ownerId, $rows);
    }

    /** Pfadende (klein) → Eintragsname im ZIP-Archiv, für jeden Eintrag alle Enden („a/b/c.jpg“, „b/c.jpg“, „c.jpg“) */
    private function zipIndex(): array
    {
        if ($this->zipIndex === null) {
            $this->zipIndex = [];
            for ($i = 0; $i < $this->zip->numFiles; $i++) {
                $name = (string) $this->zip->getNameIndex($i);
                if (str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/') || str_contains($name, '/._')) continue;
                MediaStore::addTails($this->zipIndex, str_replace('\\', '/', $name), $name);
            }
        }
        return $this->zipIndex;
    }

    /** Pfadende (klein) → Pfad, für alle Dateien im Medienordner samt Unterordnern (MediaStore::indexDir) */
    private function dirIndex(): array
    {
        return $this->dirIndex ??= MediaStore::indexDir($this->mediaDir);
    }

    /** Nicht übernommenen Tag zählen; $path: wo er steht (z. B. INDI.BIRT), leer für ganze Datensätze */
    private function skip(string $tag, string $path = ''): void
    {
        $this->skipped[$tag] = ($this->skipped[$tag] ?? 0) + 1;
        if ($path !== '') $this->skippedIn[$tag][$path] = ($this->skippedIn[$tag][$path] ?? 0) + 1;
    }

    /** Fundstellen je übersprungenem Tag, die häufigsten zuerst (höchstens 5) */
    private function skippedPlaces(): array
    {
        $out = [];
        foreach ($this->skippedIn as $tag => $paths) {
            arsort($paths);
            $out[$tag] = array_slice($paths, 0, 5, true);
        }
        return $out;
    }

    private static function cut(?string $s, int $max): ?string
    {
        if ($s === null) return null;
        $s = trim($s);
        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    private function firstPlace(array $event): ?string
    {
        $plac  = $this->child($event, 'PLAC');
        $place = self::cut(strtok($this->value($plac), "\n") ?: null, 200);
        if ($place !== null && !isset($this->placeInfo[$place])) {
            $map = $this->child($plac, 'MAP');
            $info = [
                'lat' => self::coordinate($this->value($this->child($map, 'LATI')), 'N', 'S'),
                'lon' => self::coordinate($this->value($this->child($map, 'LONG')), 'E', 'W'),
                'gov' => self::cut($this->value($this->child($plac, '_GOV')), 60),
                'loc' => $this->value($this->child($plac, '_LOC')) ?: null,
                'note' => $this->notesOf($plac ?? []),
                'vars' => $this->placeVariants($plac),
            ];
            if (array_filter($info)) $this->placeInfo[$place] = $info;
        }
        if ($place !== null && !isset($this->placeForms[$place])) {
            $form = $this->value($this->child($plac, 'FORM')) ?: $this->headPlaceForm;
            if ($form !== '') $this->placeForms[$place] = $form;
        }
        return $place;
    }

    /**
     * Umschriften und Übersetzungen einer Ortsangabe → [[variant, name, method, language], …]:
     * 5.5.1 ROMN/FONE mit Verfahren (TYPE); 7.0 TRAN mit Sprache (LANG) – „und-Latn[-x-Verfahren]“ ist eine
     * Umschrift, „und-x-phonetic[-Verfahren]“ eine Lautschrift (so schreibt sie der Export), sonst eine Übersetzung
     */
    private function placeVariants(?array $plac): array
    {
        $out = [];
        foreach ($plac['children'] ?? [] as $v) {
            if (!in_array($v['tag'], ['ROMN', 'FONE', 'TRAN'], true) || ($name = self::cut($v['value'], 200)) === null) continue;
            if ($v['tag'] !== 'TRAN') { $out[] = [$v['tag'], $name, self::cut($this->value($this->child($v, 'TYPE')), 120), null]; continue; }
            $lang = $this->value($this->child($v, 'LANG'));
            if (preg_match('/^und-(Latn(?:-x-(.+))?|x-phonetic(?:-(.+))?)$/', $lang, $m)) {
                $out[] = [str_starts_with($m[1], 'Latn') ? 'ROMN' : 'FONE', $name, self::cut(($m[2] ?? '') ?: ($m[3] ?? ''), 120), null];
            } else {
                $out[] = ['TRAN', $name, null, self::cut($lang, 40)];
            }
        }
        return $out;
    }

    /** Ort zur Ortsangabe (fehlende Orte werden angelegt) */
    private function placeRef(?string $place): ?int
    {
        return $place !== null ? $this->placeIndex->resolve($place) : null;
    }

    /** „N48.7283“ / „W3.5“ / „-3.5“ → Gradzahl; null bei ungültigen Angaben */
    private static function coordinate(string $v, string $pos, string $neg): ?float
    {
        if (!preg_match('/^([NSEW])?\s*(-?\d+(?:[.,]\d+)?)$/i', trim($v), $m)) return null;
        $deg = (float) str_replace(',', '.', $m[2]);
        if (strtoupper($m[1]) === $neg) $deg = -$deg;
        return abs($deg) <= ($pos === 'N' ? 90 : 180) ? $deg : null;
    }

    // ── Orte ──────────────────────────────────────────────

    /**
     * Koordinaten, GOV-Kennungen und – aus GEDCOM-L-Ortsdatensätzen (_LOC) – Typ, weitere Namen
     * und Angaben der übergeordneten Orte übernehmen. Vorhandene Angaben bleiben unverändert.
     */
    private function importPlaces(int $treeId): void
    {
        $this->importPlaceInfo();
        $this->applyPlaceForms();   // danach: die Art aus einem _LOC-Datensatz ist genauer
    }

    private function importPlaceInfo(): void
    {
        if (!$this->placeInfo && !$this->locs) return;
        $index = $this->placeIndex;
        $fill  = $this->stmt('UPDATE places SET latitude = COALESCE(latitude, ?), longitude = COALESCE(longitude, ?),
                                     gov_id = COALESCE(gov_id, ?), place_type = COALESCE(place_type, ?) WHERE id = ?');
        $matched = [];   // places.id → [_LOC-xref, Nr. des passenden Namens]

        foreach ($this->placeInfo as $place => $info) {
            $id = $index->resolve((string) $place);
            if ($id === null) continue;
            $hasMap = $info['lat'] !== null && $info['lon'] !== null;
            $fill->execute([$hasMap ? $info['lat'] : null, $hasMap ? $info['lon'] : null, $info['gov'], null, $id]);
            if ($info['note'] !== null) {
                $this->stmt("UPDATE places SET notes = ? WHERE id = ? AND (notes IS NULL OR notes = '')")
                         ->execute([self::cut($info['note'], 65000), $id]);
            }
            if ($info['vars']) $this->addPlaceVariants($id, $info['vars']);
            if ($info['loc']) $this->matchLocChain($info['loc'], $index->path($id), $matched);
        }
        // Datensätze ohne Ortsangabe (übergeordnete Orte, frühere Zugehörigkeiten): als Orte anlegen – unter dem
        // zuletzt genannten übergeordneten Ort
        foreach (array_keys($this->locs) as $xref) $this->locPlace((string) $xref, $matched);
        foreach ($matched as $placeId => [$xref, $nameNo]) $this->applyLoc($this->locs[$xref], (int) $placeId, $fill, $nameNo);
    }

    /**
     * Die _LOC-Kette einer Ortsangabe nach oben gehen und die Datensätze den Ebenen der Ortsangabe über den Namen
     * zuordnen. Ebenen, die in der Ortsangabe fehlen (z. B. Regierungsbezirk) oder die keinen Datensatz haben, werden
     * übersprungen. Von mehreren übergeordneten Orten gilt der, dessen Name in der Ortsangabe steht, sonst der
     * zuletzt genannte (aktuelle).
     */
    private function matchLocChain(string $loc, array $path, array &$matched): void
    {
        $i    = count($path) - 1;
        $seen = [];
        for ($x = $loc; $x !== null && $i >= 0 && isset($this->locs[$x]) && !isset($seen[$x]); ) {
            $seen[$x] = true;
            for ($j = $i; $j >= 0 && $this->locNameNo($x, $path[$j]['name']) === null; $j--);
            if ($j >= 0) {
                $node = (int) $path[$j]['id'];
                $matched[$node] ??= [$x, $this->locNameNo($x, $path[$j]['name'])];
                $this->locNodes[$x][$node] = true;
                $i = $j - 1;
            }
            $links = array_map(fn($l) => $this->value($l), $this->children($this->locs[$x], '_LOC'));
            $next  = null;
            for ($j = $i; $j >= 0 && $next === null; $j--) {
                foreach ($links as $l) {
                    if (isset($this->locs[$l]) && $this->locNameNo($l, $path[$j]['name']) !== null) { $next = $l; break; }
                }
            }
            $x = $next ?? ($links ? end($links) : null);
        }
    }

    /** Nummer des Namens (NAME) eines _LOC-Datensatzes, der $name lautet, sonst null */
    private function locNameNo(string $xref, string $name): ?int
    {
        foreach ($this->children($this->locs[$xref], 'NAME') as $k => $n) {
            if (mb_strtolower($this->value($n)) === mb_strtolower($name)) return $k;
        }
        return null;
    }

    /** Ort eines _LOC-Datensatzes – zugeordnet oder (unter dem zuletzt genannten übergeordneten Ort) angelegt */
    private function locPlace(string $xref, array &$matched, array $stack = []): ?int
    {
        if (isset($this->locNodes[$xref])) return (int) array_key_first($this->locNodes[$xref]);
        if (!isset($this->locs[$xref]) || isset($stack[$xref])) return null;
        $stack[$xref] = true;
        $rec   = $this->locs[$xref];
        $name  = $this->value($this->child($rec, 'NAME'));
        if ($name === '') return null;
        $links  = $this->children($rec, '_LOC');
        $parent = $links ? $this->locPlace($this->value(end($links)), $matched, $stack) : null;
        $id     = $this->placeIndex->child($parent, $name);
        if ($id === null) return null;
        $this->locNodes[$xref][$id] = true;
        $matched[$id] ??= [$xref, 0];
        return $id;
    }

    /** Ort eines übergeordneten _LOC-Datensatzes: bevorzugt der, der in der Ortshierarchie über $placeId steht */
    private function locTarget(string $xref, int $placeId): ?int
    {
        $nodes = array_keys($this->locNodes[$xref] ?? []);
        if (!$nodes) return null;
        $above = array_column($this->placeIndex->path($placeId), 'id');
        foreach ($nodes as $n) if (in_array($n, $above, true) && $n !== $placeId) return (int) $n;
        return (int) $nodes[0];
    }

    /**
     * Ortsarten aus PLAC.FORM bzw. HEAD.PLAC.FORM („Ort, Kreis, Land“): jede Ebene der Ortsangabe bekommt
     * die Art an derselben Stelle – nur wenn die Zahl der Teile übereinstimmt (leere Teile zählen mit,
     * „, Kreis, Land“), und nur für Orte ohne Art.
     */
    private function applyPlaceForms(): void
    {
        $fill = $this->stmt("UPDATE places SET place_type = ? WHERE id = ? AND (place_type IS NULL OR place_type = '')");
        $done = [];
        foreach ($this->placeForms as $place => $form) {
            $types = array_map('trim', explode(',', $form));
            $parts = array_map('trim', explode(',', (string) $place));
            if (count($types) !== count($parts)) continue;
            $pairs = [];   // vom Größten zum Kleinsten, wie path()
            foreach (array_reverse(array_keys($parts)) as $k) if ($parts[$k] !== '') $pairs[] = $types[$k];
            $id = $this->placeIndex->resolve((string) $place, false);
            if ($id === null) continue;
            $path = $this->placeIndex->path($id);
            if (count($path) !== count($pairs)) continue;
            foreach ($path as $k => $node) {
                if ($pairs[$k] === '' || isset($done[$node['id']])) continue;
                $done[$node['id']] = true;
                $fill->execute([self::cut($pairs[$k], 60), $node['id']]);
            }
        }
    }

    /** Umschriften einer Ortsangabe an den Ort hängen, soweit er sie noch nicht hat */
    private function addPlaceVariants(int $placeId, array $vars): void
    {
        // gleiche Schreibweise nur einmal (5.5.1 schreibt eine Übersetzung als Umschrift – Orte gelten für alle Bäume)
        $stmt = $this->stmt('SELECT LOWER(name), MAX(sort_order) FROM place_names WHERE place_id = ? GROUP BY LOWER(name)');
        $stmt->execute([$placeId]);
        $known = [];
        $order = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$n, $o]) { $known[$n] = true; $order = max($order, (int) $o + 1); }
        $ins = $this->stmt('INSERT INTO place_names (place_id, name, language, variant, method, sort_order) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($vars as [$variant, $name, $method, $lang]) {
            $key = mb_strtolower($name);
            if (isset($known[$key])) continue;
            $known[$key] = true;
            $ins->execute([$placeId, $name, $lang, $variant, $method, min($order++, 255)]);
        }
    }

    /**
     * Angaben eines GEDCOM-L-Ortsdatensatzes an einen Ort übernehmen; vorhandene Angaben bleiben, Listen werden
     * ergänzt (gleiche Einträge nur einmal). $matched: Nummer des Namens, unter dem der Ort in der Ortsangabe steht.
     */
    private function applyLoc(array $rec, int $placeId, PDOStatement $fill, int $matched): void
    {
        $map  = $this->child($rec, 'MAP');
        $lat  = self::coordinate($this->value($this->child($map, 'LATI')), 'N', 'S');
        $lon  = self::coordinate($this->value($this->child($map, 'LONG')), 'E', 'W');
        // Ortsart: die ohne Zeitraum bzw. die bis heute gültige, sonst die letzte; weitere werden eigene Angaben
        $types = $this->children($rec, 'TYPE');
        $main  = null;
        foreach ($types as $k => $t) {
            $d = strtoupper($this->value($this->child($t, 'DATE')));
            if ($d === '' || (str_starts_with($d, 'FROM') && !str_contains($d, ' TO ')) || str_starts_with($d, 'AFT')) { $main = $k; break; }
        }
        if ($main === null && $types) $main = array_key_last($types);
        $type = $main !== null ? self::locType($this->value($types[$main])) : null;
        // GEDCOM 7: externe Kennungen – GOV und Wikidata haben eigene Felder; 5.5.1: Wikidata als _AIDN
        $gov = $this->value($this->child($rec, '_GOV'));
        $wd  = null;
        foreach ($this->children($rec, 'EXID') as $x) {
            $uri = mb_strtolower($this->value($this->child($x, 'TYPE')));
            $id  = $this->value($x);
            if (str_contains($uri, 'gov.genealogy.net')) $gov = $gov ?: $id;
            elseif (str_contains($uri, 'wikidata.org') && preg_match('/^Q\d+$/i', $id)) $wd ??= strtoupper($id);
        }
        $fill->execute([$lat !== null && $lon !== null ? $lat : null, $lat !== null && $lon !== null ? $lon : null,
                        self::cut($gov, 60), self::cut($type, 60), $placeId]);
        $notes = $this->notesOf($rec);
        $name  = $this->children($rec, 'NAME')[$matched] ?? null;
        $this->stmt("UPDATE places SET notes = COALESCE(NULLIF(notes, ''), ?), religion = COALESCE(religion, ?),
                                              name_language = COALESCE(name_language, ?), name_date = COALESCE(name_date, ?) WHERE id = ?")
                 ->execute([self::cut($notes, 65000), self::cut($this->value($this->child($rec, 'RELI')), 120),
                            self::cut(GedcomTags::languageCode($this->value($this->child($name, 'LANG'))), 40),
                            self::cut($this->value($this->child($name, 'DATE')), 100), $placeId]);
        $this->placeCitations($rec, $placeId, 'PLACE');

        // Hauptname: Abkürzungen und Quellenangaben
        if ($name !== null) {
            foreach ($this->children($name, 'ABBR') as $a) {
                $this->addPlaceFact($placeId, null, 'ABBR', $this->value($a), $this->value($this->child($a, 'TYPE')), null, null, null);
            }
            $this->placeCitations($name, $placeId, 'NAME');
        }

        // Ortsarten: die eigene (samt Zeitraum und Quellen), wenn sie die des Orts ist – sonst eine weitere
        $stmt = $this->stmt('SELECT place_type FROM places WHERE id = ?');
        $stmt->execute([$placeId]);
        $own = mb_strtolower(trim((string) $stmt->fetchColumn()));
        foreach ($types as $k => $t) {
            $value = self::locType($this->value($t));
            $date  = $this->value($this->child($t, 'DATE'));
            if ($k === $main && $value !== null && mb_strtolower($value) === $own) {
                $this->stmt("UPDATE places SET type_date = COALESCE(type_date, ?) WHERE id = ?")->execute([self::cut($date, 100), $placeId]);
                $this->placeCitations($t, $placeId, 'TYPE');
            } elseif ($value !== null) {
                $this->addPlaceFact($placeId, null, 'TYPE', $value, null, $date, null, $t);
            }
        }

        // weitere Namen samt Abkürzungen und Quellenangaben
        $stmt = $this->stmt('SELECT LOWER(name), id FROM place_names WHERE place_id = ? ORDER BY sort_order, id');
        $stmt->execute([$placeId]);
        $known = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$lower, $nid]) $known[$lower] ??= (int) $nid;
        $ins   = $this->stmt('INSERT INTO place_names (place_id, name, language, date_period, sort_order) VALUES (?, ?, ?, ?, ?)');
        $order = count($known);
        foreach ($this->children($rec, 'NAME') as $k => $n) {
            $other = self::cut($this->value($n), 200);
            if ($k === $matched || $other === null) continue;
            $nameId = $known[mb_strtolower($other)] ?? null;
            if ($nameId === null) {
                $ins->execute([$placeId, $other, self::cut(GedcomTags::languageCode($this->value($this->child($n, 'LANG'))), 40),
                               self::cut($this->value($this->child($n, 'DATE')), 100), min($order++, 255)]);
                $nameId = $known[mb_strtolower($other)] = (int) $this->db->lastInsertId();
            }
            foreach ($this->children($n, 'ABBR') as $a) {
                $this->addPlaceFact($placeId, $nameId, 'ABBR', $this->value($a), $this->value($this->child($a, 'TYPE')), null, null, null);
            }
            $this->placeCitations($n, $nameId, 'OTHER');
        }

        // Postleitzahlen, Kennzahlen, amtliche Kennungen, Ereignisse
        foreach (['_POST' => 'POST', '_DMGD' => 'DMGD', '_AIDN' => 'AIDN', 'EVEN' => 'EVEN'] as $tag => $fact) {
            foreach ($this->children($rec, $tag) as $f) {
                $kind = $this->value($this->child($f, 'TYPE'));
                if ($tag === '_AIDN' && stripos($kind, 'wikidata') !== false && preg_match('/^Q\d+$/i', $this->value($f))) {
                    $wd ??= strtoupper($this->value($f));
                    continue;
                }
                $this->addPlaceFact($placeId, null, $fact, $this->value($f), $kind, $this->value($this->child($f, 'DATE')),
                                    $tag === 'EVEN' ? $this->notesOf($f) : null, $f);
            }
        }
        if ($wd !== null) $this->stmt('UPDATE places SET wikidata_id = COALESCE(wikidata_id, ?) WHERE id = ?')->execute([$wd, $placeId]);

        // übergeordnete Orte: der Oberort der Ortsliste ohne weitere Angaben ergibt sich aus der Hierarchie; kirchliche
        // Zugehörigkeit nach Jahren ist eine Pfarrei; alles andere wird eine Zugehörigkeit mit Art, Zeitraum und Quellen
        $stmt = $this->stmt('SELECT parent_id FROM places WHERE id = ?');
        $stmt->execute([$placeId]);
        $structural = (int) $stmt->fetchColumn();
        foreach ($this->children($rec, '_LOC') as $l) {
            $target = $this->locTarget($this->value($l), $placeId);
            if ($target === null || $target === $placeId) continue;
            $kind = strtoupper($this->value($this->child($l, 'TYPE')));
            if (!in_array($kind, ['POLI', 'RELI', 'GEOG', 'CULT'], true)) $kind = 'POLI';
            $date = $this->value($this->child($l, 'DATE'));
            $hasSources = (bool) $this->children($l, 'SOUR');
            if ($kind === 'POLI' && $date === '' && !$hasSources && $target === $structural) continue;
            if ($kind === 'RELI' && !$hasSources && ($years = self::locYears($date)) !== null) {
                $this->addParish($placeId, $target, ...$years);
                continue;
            }
            $stmt = $this->stmt('SELECT id FROM place_jurisdictions WHERE place_id = ? AND parent_id = ? AND kind = ? AND date_period <=> ?');
            $stmt->execute([$placeId, $target, $kind, self::cut($date, 100)]);
            $jid = (int) $stmt->fetchColumn();
            if (!$jid) {
                $cnt = $this->stmt('SELECT COUNT(*) FROM place_jurisdictions WHERE place_id = ?');
                $cnt->execute([$placeId]);
                $this->stmt('INSERT INTO place_jurisdictions (place_id, parent_id, kind, date_period, sort_order) VALUES (?, ?, ?, ?, ?)')
                         ->execute([$placeId, $target, $kind, self::cut($date, 100), min((int) $cnt->fetchColumn(), 255)]);
                $jid = (int) $this->db->lastInsertId();
            }
            $this->placeCitations($l, $placeId, 'JURIS', null, $jid);
        }
    }

    /** Ortsart ohne vorangestellte GOV-Typnummer („39 Ort“ → „Ort“) */
    private static function locType(string $v): ?string
    {
        return self::cut(preg_replace('/^\d+\s+/', '', $v), 60);
    }

    /** Zeitraum aus ganzen Jahren („FROM 1800 TO 1850“, „FROM 1800“, „TO 1850“, leer) → [von, bis], sonst null */
    private static function locYears(string $date): ?array
    {
        $d = strtoupper(trim($date));
        if ($d === '') return [null, null];
        if (!preg_match('/^(?:FROM (\d{1,4}))?\s*(?:TO (\d{1,4}))?$/', $d, $m)) return null;
        return [($m[1] ?? '') !== '' ? (int) $m[1] : null, ($m[2] ?? '') !== '' ? (int) $m[2] : null];
    }

    /** Pfarrei-Zuordnung ergänzen, falls neu */
    private function addParish(int $placeId, int $parishId, ?int $from, ?int $to): void
    {
        $stmt = $this->stmt('SELECT COUNT(*) FROM place_parishes WHERE place_id = ? AND parish_id = ? AND year_from <=> ? AND year_to <=> ?');
        $stmt->execute([$placeId, $parishId, $from, $to]);
        if ((int) $stmt->fetchColumn()) return;
        $cnt = $this->stmt('SELECT COUNT(*) FROM place_parishes WHERE place_id = ?');
        $cnt->execute([$placeId]);
        $this->stmt('INSERT INTO place_parishes (place_id, parish_id, year_from, year_to, sort_order) VALUES (?, ?, ?, ?, ?)')
                 ->execute([$placeId, $parishId, $from, $to, min((int) $cnt->fetchColumn(), 255)]);
    }

    /** Weitere Angabe zum Ort (place_facts) ergänzen, falls neu, samt Quellenangaben ($node.SOUR) */
    private function addPlaceFact(int $placeId, ?int $nameId, string $fact, string $value, string $kind, ?string $date,
                                  ?string $notes, ?array $node): void
    {
        if ($kind === '–') $kind = '';   // Platzhalter des Exports für eine fehlende, aber vorgeschriebene Art
        $row = [self::cut($value, 250), self::cut($kind, 120), self::cut($date, 100)];
        if ($row[0] === null && $row[1] === null && $notes === null) return;
        $stmt = $this->stmt('SELECT id FROM place_facts WHERE place_id = ? AND place_name_id <=> ? AND fact = ?
                                    AND value <=> ? AND kind <=> ? AND date_period <=> ?');
        $stmt->execute([$placeId, $nameId, $fact, ...$row]);
        $id = (int) $stmt->fetchColumn();
        if (!$id) {
            $cnt = $this->stmt('SELECT COUNT(*) FROM place_facts WHERE place_id = ?');
            $cnt->execute([$placeId]);
            $this->stmt('INSERT INTO place_facts (place_id, place_name_id, fact, value, kind, date_period, notes, sort_order)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                     ->execute([$placeId, $nameId, $fact, ...$row, self::cut($notes, 65000), min((int) $cnt->fetchColumn(), 255)]);
            $id = (int) $this->db->lastInsertId();
        }
        if ($node !== null) $this->placeCitations($node, $placeId, 'FACT', $id);
    }

    /**
     * Quellenangaben ($node.SOUR) zu Ortsdaten dieses Stammbaums ergänzen (gleiche Quelle + Seite nur einmal).
     * $part: PLACE, NAME, TYPE, FACT ($factId), JURIS ($jurisdictionId) → place_citations; OTHER → place_name_citations
     * eines anderen Namens ($ownerId ist dann dessen ID).
     */
    private function placeCitations(array $node, int $ownerId, string $part, ?int $factId = null, ?int $jurisdictionId = null): void
    {
        if (!$this->children($node, 'SOUR')) return;
        $tree = (int) $this->treeId;
        if ($part === 'OTHER') {
            [$table, $ownerCol, $fixed] = ['place_name_citations', 'place_name_id', ['tree_id' => $tree]];
        } else {
            [$table, $ownerCol, $fixed] = ['place_citations', 'place_id',
                ['tree_id' => $tree, 'part' => $part, 'fact_id' => $factId, 'jurisdiction_id' => $jurisdictionId]];
        }
        // feste Werte kommen aus dem Code (Zahlen bzw. Kürzel) und stehen direkt in der Anweisung
        $sql   = fn($v) => $v === null ? 'NULL' : (is_int($v) ? (string) $v : $this->db->quote($v));
        $where = implode(' AND ', array_map(fn($c, $v) => "$c <=> " . $sql($v), array_keys($fixed), $fixed));
        $q = $this->stmt("SELECT source_id, page, MAX(sort_order) AS so FROM $table WHERE $ownerCol = ? AND $where GROUP BY source_id, page");
        $q->execute([$ownerId]);
        $seen  = [];
        $order = 0;
        foreach ($q->fetchAll() as $c) {
            $seen[($c['source_id'] ?? '') . '|' . DuplicateMatcher::normalize($c['page'])] = true;
            $order = max($order, (int) $c['so'] + 1);
        }
        $stmt = $this->stmt("INSERT INTO $table (" . implode(', ', array_keys($fixed)) . ", $ownerCol, source_id, page, transcription, url,
                                                         entry_date, cited_event, cited_role, notes, quality, sort_order)
                                    VALUES (" . implode(', ', array_map($sql, $fixed)) . ', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($this->children($node, 'SOUR') as $s) {
            $this->importCitation($s, $ownerId, $order, $stmt, $seen) && $order++;
        }
    }

    // ── Profile für die Dublettenprüfung ──────────────────

    /** Namensvarianten [given, surname] normalisiert – mit und ohne Namenszusatz (von, van …) */
    private static function nameKeys(?string $given, ?string $prefix, ?string $surname): array
    {
        return DuplicateMatcher::nameKeys($given, $prefix, $surname);
    }

    private static function displayName(?string $given, ?string $prefix, ?string $surname): string
    {
        $sur = trim(($prefix ?? '') . ' ' . ($surname ?? ''));
        return implode(', ', array_filter([$sur, trim((string) $given)])) ?: '–';
    }

    /** Profile aller Personen der Datei (Schlüssel = xref) */
    private function fileProfiles(): array
    {
        $parents = $spouses = [];
        foreach ($this->records('FAM') as $r) {
            $h = $this->value($this->child($r, 'HUSB')) ?: null;
            $w = $this->value($this->child($r, 'WIFE')) ?: null;
            foreach ($this->children($r, 'CHIL') as $c) $parents[$this->value($c)] ??= [$h, $w];
            if ($h && $w) { $spouses[$h][] = $w; $spouses[$w][] = $h; }
        }

        $profiles = [];
        foreach ($this->records('INDI') as $r) {
            if (!$r['xref']) continue;

            $names = [];
            $display = null;
            foreach ($this->nameNodes($r) as $n) {
                $p = $this->parseName($n);
                array_push($names, ...self::nameKeys($p['givn'], $p['spfx'], $p['surn']));
                $display ??= self::displayName($p['givn'], $p['spfx'], $p['surn']);
            }

            $birth = $this->child($r, 'BIRT') ?? $this->child($r, 'CHR') ?? $this->child($r, 'BAPM');
            $death = $this->child($r, 'DEAT') ?? $this->child($r, 'BURI');
            $bDate = $birth ? $this->value($this->child($birth, 'DATE')) : '';
            $dDate = $death ? $this->value($this->child($death, 'DATE')) : '';
            $bPlace = $birth ? (string) $this->firstPlace($birth) : '';
            $sex   = strtoupper(substr($this->value($this->child($r, 'SEX')), 0, 1));

            $profiles[$r['xref']] = [
                'key'         => $r['xref'],
                'sex'         => in_array($sex, ['M', 'F', 'X'], true) ? $sex : 'U',
                'names'       => $names,
                'birth'       => $bDate !== '' ? GedcomDate::extractYear($bDate) : null,
                'death'       => $dDate !== '' ? GedcomDate::extractYear($dDate) : null,
                'birth_place' => DuplicateMatcher::placeKey($bPlace),
                'display'     => [
                    'name'        => $display ?? '–',
                    'sex'         => in_array($sex, ['M', 'F', 'X'], true) ? $sex : 'U',
                    'birth'       => $bDate !== '' ? GedcomDate::normalize($bDate) : null,
                    'death'       => $dDate !== '' ? GedcomDate::normalize($dDate) : null,
                    'birth_place' => $bPlace ?: null,
                ],
            ];
        }

        return $this->addRelations($profiles, $parents, $spouses);
    }

    /** Profile aller vorhandenen Personen des Baums (Schlüssel = Personen-ID) */
    private function existingProfiles(int $treeId): array
    {
        $q = function (string $sql) use ($treeId): array {
            $stmt = $this->stmt($sql);
            $stmt->execute([$treeId]);
            return $stmt->fetchAll();
        };

        $profiles = [];
        foreach ($q('SELECT id, sex FROM persons WHERE tree_id = ?') as $p) {
            $profiles[(int) $p['id']] = [
                'key' => (int) $p['id'], 'sex' => $p['sex'], 'names' => [],
                'birth' => null, 'death' => null, 'birth_place' => '',
                'display' => ['name' => '–', 'sex' => $p['sex'], 'birth' => null, 'death' => null, 'birth_place' => null],
            ];
        }

        foreach ($q('
            SELECT n.person_id, n.given_name, n.surname_prefix, n.surname
            FROM person_names n JOIN persons p ON p.id = n.person_id
            WHERE p.tree_id = ? ORDER BY n.person_id, n.sort_order, n.id
        ') as $n) {
            $id = (int) $n['person_id'];
            array_push($profiles[$id]['names'], ...self::nameKeys($n['given_name'], $n['surname_prefix'], $n['surname']));
            if ($profiles[$id]['display']['name'] === '–') {
                $profiles[$id]['display']['name'] = self::displayName($n['given_name'], $n['surname_prefix'], $n['surname']);
            }
        }

        // erstes Geburts-/Taufereignis bzw. Sterbe-/Begräbnisereignis
        $rank = ['BIRT' => 0, 'BAPM' => 1, 'DEAT' => 0, 'BURI' => 1];
        $best = [];
        foreach ($q('
            SELECT e.person_id, e.event_type, e.event_date, pl.full_name AS event_place
            FROM person_events e JOIN persons p ON p.id = e.person_id LEFT JOIN places pl ON pl.id = e.place_id
            WHERE p.tree_id = ? AND e.event_type IN (\'BIRT\', \'BAPM\', \'DEAT\', \'BURI\')
            ORDER BY e.person_id, e.sort_order, e.id
        ') as $e) {
            $id   = (int) $e['person_id'];
            $kind = in_array($e['event_type'], ['BIRT', 'BAPM'], true) ? 'birth' : 'death';
            if (isset($best[$id][$kind]) && $best[$id][$kind] <= $rank[$e['event_type']]) continue;
            $best[$id][$kind] = $rank[$e['event_type']];
            $profiles[$id][$kind]            = $e['event_date'] ? GedcomDate::extractYear($e['event_date']) : null;
            $profiles[$id]['display'][$kind] = $e['event_date'];
            if ($kind === 'birth') {
                $profiles[$id]['birth_place']            = DuplicateMatcher::placeKey($e['event_place']);
                $profiles[$id]['display']['birth_place'] = $e['event_place'];
            }
        }

        $fams = [];
        foreach ($q('
            SELECT fm.family_id, fm.person_id, fm.role
            FROM family_members fm JOIN families f ON f.id = fm.family_id
            WHERE f.tree_id = ?
        ') as $m) {
            $fams[(int) $m['family_id']][$m['role']][] = (int) $m['person_id'];
        }
        $parents = $spouses = [];
        foreach ($fams as $f) {
            $h = $f['HUSB'][0] ?? null;
            $w = $f['WIFE'][0] ?? null;
            foreach ($f['CHIL'] ?? [] as $c) $parents[$c] ??= [$h, $w];
            if ($h && $w) { $spouses[$h][] = $w; $spouses[$w][] = $h; }
        }

        return $this->addRelations($profiles, $parents, $spouses);
    }

    /** Ergänzt Profile um die Namen von Eltern und Partnern */
    private function addRelations(array $profiles, array $parents, array $spouses): array
    {
        $namesOf   = fn($k) => $k !== null && isset($profiles[$k]) ? $profiles[$k]['names'] : [];
        $displayOf = fn($k) => $k !== null && isset($profiles[$k]) ? $profiles[$k]['display']['name'] : null;

        foreach ($profiles as $k => &$p) {
            [$father, $mother] = $parents[$k] ?? [null, null];
            $p['father']  = $namesOf($father);
            $p['mother']  = $namesOf($mother);
            $p['spouses'] = array_map($namesOf, $spouses[$k] ?? []);
            $p['display']['parents'] = implode(' & ', array_filter([$displayOf($father), $displayOf($mother)])) ?: null;
            $p['display']['spouses'] = implode('; ', array_filter(array_map($displayOf, $spouses[$k] ?? []))) ?: null;
        }
        return $profiles;
    }

    // ── Datensätze ────────────────────────────────────────

    /**
     * Archiv zu einem REPO-Verweis (@R1@) bzw. Freitext-Namen: legt es beim ersten Bedarf an,
     * beim Import in einen bestehenden Baum werden gleichnamige Archive wiederverwendet.
     */
    private function repositoryFor(string $ref, int $treeId): ?int
    {
        if ($ref === '@VOID@') return null;   // GEDCOM 7: Archiv unbekannt, nur Signatur
        $isPtr = (bool) preg_match('/^@[^@]+@$/', $ref);
        if ($isPtr && isset($this->repoIds[$ref])) return $this->repoIds[$ref];

        $node = $isPtr ? ($this->repos[$ref] ?? null) : null;
        $name = $node ? $this->value($this->child($node, 'NAME')) : trim($ref);
        if ($name === '') $name = $isPtr ? '(Archiv ohne Namen)' : '';
        if ($name === '') return null;

        $key = DuplicateMatcher::normalize($name);
        // Freitext und Wiederverwendung im bestehenden Baum über den Namen
        if ((!$isPtr || $this->merge) && isset($this->repoNames[$key])) {
            return $isPtr ? $this->repoIds[$ref] = $this->repoNames[$key] : $this->repoNames[$key];
        }

        $a = $this->address($node);
        $this->stmt('
            INSERT INTO repositories (tree_id, name, address, postal_code, city, state, country, phone, email, fax, website, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $treeId, self::cut($name, 300),
            $a['address'], self::cut($a['postal_code'], 20), $a['city'], $a['state'], $a['country'],
            self::cut($a['phone'], 60), self::cut($a['email'], 200), $a['fax'], $a['website'],
            self::cut($node ? $this->notesOf($node) : null, 65000),
        ]);
        $id = (int) $this->db->lastInsertId();
        if ($node) $this->saveIdentifiers('repository', $id, $node);
        $this->repoNames[$key] ??= $id;
        if ($isPtr) $this->repoIds[$ref] = $id;
        $this->stats['repositories']++;
        return $id;
    }

    private function importSource(array $r, int $treeId): void
    {
        // Archive (REPO) mit Signaturen (CALN) und Medium (MEDI): je Signatur ein Eintrag, die Notiz am ersten des Archivs.
        // Der erste Eintrag kommt in sources, die übrigen in source_repositories.
        $repos = [];
        foreach ($this->children($r, 'REPO') as $repo) {
            $repoId = $this->repositoryFor($this->value($repo), $treeId);
            $notes  = $this->notesOf($repo);
            $calns  = $this->children($repo, 'CALN') ?: [null];
            foreach ($calns as $caln) {
                $media   = strtoupper($this->value($this->child($caln, 'MEDI')) ?: ($caln ? '' : $this->value($this->child($repo, 'MEDI'))));
                $repos[] = [$repoId, self::cut($caln ? ($this->value($caln) ?: null) : null, 250),
                            in_array($media, GedcomTags::MEDIA_TYPES, true) ? $media : null, self::cut($notes, 65000)];
                $notes   = null;
            }
        }
        [$repositoryId, $callNumber, $mediaType, $repoNotes] = $repos[0] ?? [null, null, null, null];
        $data = $this->child($r, 'DATA');

        $title = $this->fullText($this->child($r, 'TITL') ?? [])
              ?: $this->value($this->child($r, 'ABBR'))
              ?: GedcomTags::UNTITLED_SOURCE;

        // Import in bestehenden Baum: Quelle mit gleichem Titel wiederverwenden
        $titleKey = DuplicateMatcher::normalize($title);
        if ($this->merge && isset($this->sourceTitles[$titleKey])) {
            if ($r['xref']) $this->sources[$r['xref']] = $this->sourceTitles[$titleKey];
            $this->stats['sources_reused']++;
            $this->linkMedia('source', $this->sourceTitles[$titleKey], $r);
            $this->saveIdentifiers('source', $this->sourceTitles[$titleKey], $r);
            return;
        }

        $this->stmt('
            INSERT INTO sources (tree_id, title, abbreviation, author, publication, repository_id, call_number, media_type,
                                 repository_notes, data_agency, data_notes, source_text, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([
            $treeId,
            self::cut($title, 500),
            self::cut($this->value($this->child($r, 'ABBR')), 100),
            self::cut($this->fullText($this->child($r, 'AUTH') ?? []), 300),
            self::cut($this->fullText($this->child($r, 'PUBL') ?? []), 65000),
            $repositoryId,
            $callNumber,
            $mediaType,
            $repoNotes,
            self::cut($this->value($this->child($data, 'AGNC')) ?: null, 250),
            self::cut($this->notesOf($data ?? []), 65000),
            self::cut($this->fullText($this->child($r, 'TEXT') ?? []), 65000),
            self::cut($this->notesOf($r), 65000),
        ]);

        $id = (int) $this->db->lastInsertId();
        foreach (array_slice($repos, 1) as $i => $row) {
            $this->stmt('INSERT INTO source_repositories (source_id, repository_id, call_number, media_type, notes, sort_order)
                                VALUES (?, ?, ?, ?, ?, ?)')->execute([$id, ...$row, min($i, 255)]);
        }
        foreach ($this->children($data, 'EVEN') as $i => $ev) {
            $this->stmt('INSERT INTO source_data_events (source_id, events, date_period, place, sort_order) VALUES (?, ?, ?, ?, ?)')
                ->execute([$id, self::cut($this->value($ev) ?: null, 250), self::cut($this->value($this->child($ev, 'DATE')) ?: null, 100),
                           self::cut($this->value($this->child($ev, 'PLAC')) ?: null, 500), min($i, 255)]);
        }
        $this->saveIdentifiers('source', $id, $r);
        if ($r['xref']) $this->sources[$r['xref']] = $id;
        $this->sourceTitles[$titleKey] ??= $id;
        $this->linkMedia('source', $id, $r);
        $this->stats['sources']++;
    }

    private function importPerson(array $r, int $treeId): void
    {
        if ($r['xref']) {
            $first = $this->child($r, 'NAME');
            $p     = $first ? $this->parseName($first) : null;
            $this->displayNames[$r['xref']] = $p ? self::displayName($p['givn'], $p['spfx'], $p['surn']) : '–';
        }

        if ($r['xref'] && isset($this->mapping[$r['xref']])) {
            $this->mergePerson($r, (int) $this->mapping[$r['xref']]);
            return;
        }

        $sex = strtoupper(substr($this->value($this->child($r, 'SEX')), 0, 1));
        if (!in_array($sex, ['M', 'F', 'X', 'U'], true)) $sex = 'U';

        $this->stmt('INSERT INTO persons (tree_id, sex, restriction, notes) VALUES (?, ?, ?, ?)')
            ->execute([$treeId, $sex, GedcomTags::restriction($this->value($this->child($r, 'RESN'))),
                       self::cut($this->notesOf($r), 65000)]);
        $personId = (int) $this->db->lastInsertId();
        if ($r['xref']) $this->persons[$r['xref']] = $personId;
        $this->stats['persons']++;

        // Namen
        $names = $this->nameNodes($r);
        if (!$names) $names = [['tag' => 'NAME', 'xref' => null, 'value' => '', 'children' => []]];
        foreach ($names as $i => $n) {
            $this->insertName($personId, $this->parseName($n), $i, $n);
            $this->stats['names']++;
        }
        $this->collectAssociations($r, $personId, 'person_associations');
        $this->linkMedia('person', $personId, $r);
        $this->importTasks('person', $personId, $r);

        // Quellenangaben direkt an der Person (INDI.SOUR)
        $personCit = $this->citationInsert('person_citations', 'person_id');
        foreach ($this->children($r, 'SOUR') as $j => $src) $this->importCitation($src, $personId, $j, $personCit);

        // Ereignisse
        $evtStmt = $this->personEventInsert();
        $citStmt = $this->citationInsert('event_citations');
        $order = 0;
        foreach ($r['children'] as $c) {
            if (isset(self::eventMap()[$c['tag']])) {
                $date = self::cut($this->eventDate($c), 100);
                $evtStmt->execute([$personId, self::eventMap()[$c['tag']], $date, ...array_values(GedcomDate::columns($date)),
                                   $this->placeRef($this->firstPlace($c)), ...$this->eventDetails($c), min($order++, 255)]);
                $eventId = (int) $this->db->lastInsertId();
                $this->noteFamc($c, $eventId);
                $this->stats['events']++;
                foreach ($this->children($c, 'SOUR') as $j => $s) $this->importCitation($s, $eventId, $j, $citStmt);
                $this->collectAssociations($c, $eventId, 'event_associations');
                $this->linkMedia('event', $eventId, $c);
            }
        }
    }

    /** Vorhandene Person: nur Fehlendes ergänzen, nichts überschreiben */
    private function mergePerson(array $r, int $personId): void
    {
        $this->persons[$r['xref']]   = $personId;
        $this->mergedIds[$personId]  = true;
        $this->stats['persons_merged']++;

        $stmt = $this->stmt('SELECT sex, restriction, notes FROM persons WHERE id = ?');
        $stmt->execute([$personId]);
        $cur = $stmt->fetch();

        // Geschlecht nur setzen, wenn bisher unbekannt
        $sex = strtoupper(substr($this->value($this->child($r, 'SEX')), 0, 1));
        if ($cur['sex'] === 'U' && in_array($sex, ['M', 'F', 'X'], true)) {
            $this->stmt('UPDATE persons SET sex = ? WHERE id = ?')->execute([$sex, $personId]);
        }

        // Datenschutz-Kennzeichen nur setzen, wenn bisher keines
        $resn = GedcomTags::restriction($this->value($this->child($r, 'RESN')));
        if ($resn && !$cur['restriction']) {
            $this->stmt('UPDATE persons SET restriction = ? WHERE id = ?')->execute([$resn, $personId]);
        }

        // Notizen anhängen, wenn sie noch nicht enthalten sind
        $fileNotes = $this->notesOf($r);
        if ($fileNotes !== null) {
            $curNotes = (string) $cur['notes'];
            if ($curNotes === '' || !str_contains($curNotes, $fileNotes)) {
                $this->stmt('UPDATE persons SET notes = ? WHERE id = ?')
                    ->execute([self::cut($curNotes === '' ? $fileNotes : $curNotes . "\n\n" . $fileNotes, 65000), $personId]);
            }
        }

        // Fehlende Namensvarianten ergänzen
        $stmt = $this->stmt('SELECT given_name, surname_prefix, surname, sort_order FROM person_names WHERE person_id = ?');
        $stmt->execute([$personId]);
        $known = [];
        $order = 0;
        foreach ($stmt->fetchAll() as $n) {
            $known[self::nameKeys($n['given_name'], $n['surname_prefix'], $n['surname'])[0][0] . '|'
                 . self::nameKeys($n['given_name'], $n['surname_prefix'], $n['surname'])[0][1]] = true;
            $order = max($order, (int) $n['sort_order'] + 1);
        }
        foreach ($this->nameNodes($r) as $n) {
            $p = $this->parseName($n);
            [$g, $s] = self::nameKeys($p['givn'], $p['spfx'], $p['surn'])[0];
            if (isset($known["$g|$s"]) || ($g === '' && $s === '')) continue;
            $this->insertName($personId, $p, $order++, $n);
            $known["$g|$s"] = true;
            $this->stats['names_added']++;
        }

        $this->mergeCitations($r, $personId, 'person_citations',
                              $this->citationInsert('person_citations', 'person_id'), 'person_id');
        $this->collectAssociations($r, $personId, 'person_associations');
        $this->linkMedia('person', $personId, $r);
        $this->importTasks('person', $personId, $r);

        $this->mergeEvents($r, $personId, 'person_events', 'person_id', 'event_citations',
                           self::eventMap(), self::UNIQUE_PERSON_EVENTS, $this->displayNames[$r['xref']] ?? '–');
    }

    private function importFamily(array $r, int $treeId): void
    {
        foreach ($this->children($r, 'CHIL') as $ch) {
            if ($p = $this->relPedigree($ch)) $this->childPedigree[($r['xref'] ?? '') . '|' . $this->value($ch)] = $p;
        }
        $members = [];
        foreach (['HUSB', 'WIFE', 'CHIL'] as $role) {
            foreach ($this->children($r, $role) as $m) {
                $pid = $this->persons[$this->value($m)] ?? null;
                if ($pid) $members[] = [$pid, $role];
            }
        }
        if (!$members) return;

        // Import in bestehenden Baum: Familie zwischen denselben (zugeordneten) Partnern wiederverwenden
        if ($this->merge) {
            $partners = array_values(array_unique(array_map(fn($m) => $m[0],
                array_filter($members, fn($m) => $m[1] !== 'CHIL'))));
            if ($partners && count(array_filter($partners, fn($id) => isset($this->mergedIds[$id]))) === count($partners)) {
                $familyId = $this->findFamily($treeId, $partners);
                if ($familyId) {
                    if ($r['xref']) $this->famIds[$r['xref']] = $familyId;
                    $this->mergeFamily($r, $familyId, $members);
                    $this->saveIdentifiers('family', $familyId, $r);
                    return;
                }
            }
        }

        $this->stmt('INSERT INTO families (tree_id, notes, restriction) VALUES (?, ?, ?)')
            ->execute([$treeId, self::cut($this->notesOf($r), 65000), GedcomTags::restriction($this->value($this->child($r, 'RESN')))]);
        $familyId = (int) $this->db->lastInsertId();
        if ($r['xref']) $this->famIds[$r['xref']] = $familyId;
        $this->insertMembers($familyId, $members);
        $this->saveIdentifiers('family', $familyId, $r);
        $this->importTasks('family', $familyId, $r);
        $this->stats['families']++;

        // Quellenangaben direkt an der Familie (FAM.SOUR)
        $famCit = $this->citationInsert('family_citations', 'family_id');
        foreach ($this->children($r, 'SOUR') as $j => $src) $this->importCitation($src, $familyId, $j, $famCit);
        $this->linkMedia('family', $familyId, $r);

        $evtStmt = $this->familyEventInsert();
        $citStmt = $this->citationInsert('family_event_citations');
        $order = 0;
        foreach ($r['children'] as $c) {
            if (in_array($c['tag'], self::FAMILY_EVENTS, true)) {
                $date = self::cut($this->eventDate($c), 100);
                $evtStmt->execute([$familyId, $c['tag'], $date, ...array_values(GedcomDate::columns($date)),
                                   $this->placeRef($this->firstPlace($c)), ...$this->familyEventDetails($c), min($order++, 255)]);
                $eventId = (int) $this->db->lastInsertId();
                $this->stats['family_events']++;
                foreach ($this->children($c, 'SOUR') as $j => $src) $this->importCitation($src, $eventId, $j, $citStmt);
                $this->linkMedia('family_event', $eventId, $c);
                $this->collectAssociations($c, $eventId, 'family_event_associations');
            }
        }
    }

    /** Familie mit genau diesen Partnern (als HUSB/WIFE) im Baum suchen */
    private function findFamily(int $treeId, array $partnerIds): ?int
    {
        $in   = implode(',', array_fill(0, count($partnerIds), '?'));
        $stmt = $this->stmt("
            SELECT fm.family_id
            FROM family_members fm JOIN families f ON f.id = fm.family_id
            WHERE f.tree_id = ? AND fm.role <> 'CHIL' AND fm.person_id IN ($in)
            GROUP BY fm.family_id
            HAVING COUNT(DISTINCT fm.person_id) = ?
            ORDER BY fm.family_id
            LIMIT 1
        ");
        $stmt->execute([$treeId, ...$partnerIds, count($partnerIds)]);
        $id = $stmt->fetchColumn();
        return $id ? (int) $id : null;
    }

    private function mergeFamily(array $r, int $familyId, array $members): void
    {
        $this->stats['families_merged']++;
        $this->insertMembers($familyId, $members);

        $fileNotes = $this->notesOf($r);
        if ($fileNotes !== null) {
            $this->stmt('UPDATE families SET notes = ? WHERE id = ? AND (notes IS NULL OR notes = \'\')')
                ->execute([self::cut($fileNotes, 65000), $familyId]);
        }
        $resn = GedcomTags::restriction($this->value($this->child($r, 'RESN')));
        if ($resn !== null) $this->stmt('UPDATE families SET restriction = ? WHERE id = ? AND restriction IS NULL')->execute([$resn, $familyId]);

        $this->mergeCitations($r, $familyId, 'family_citations',
                              $this->citationInsert('family_citations', 'family_id'), 'family_id');
        $this->linkMedia('family', $familyId, $r);
        $this->importTasks('family', $familyId, $r);

        $label = implode(' & ', array_filter(array_map(
            fn($tag) => $this->displayNames[$this->value($this->child($r, $tag))] ?? null, ['HUSB', 'WIFE'])));
        $this->mergeEvents($r, $familyId, 'family_events', 'family_id', 'family_event_citations',
                           array_combine(self::FAMILY_EVENTS, self::FAMILY_EVENTS), self::UNIQUE_FAMILY_EVENTS,
                           $label ?: 'Familie');
    }

    /**
     * Ereignisse eines Datensatzes mit den vorhandenen Ereignissen abgleichen:
     * gleiches Ereignis → leere Felder und fehlende Quellenangaben ergänzen,
     * einmalige Ereignisse mit anderem Datum → Widerspruch melden, sonst neu anlegen.
     */
    private function mergeEvents(array $r, int $ownerId, string $table, string $ownerCol, string $citTable,
                                 array $typeMap, array $unique, string $label): void
    {
        // Wert und Details (Merkmale wie Beruf, Todesursache, Alter …) – je nach Tabelle andere Spalten
        $isPerson    = $table === 'person_events';
        $mediaKind   = $isPerson ? 'event' : 'family_event';
        $assoTable   = $isPerson ? 'event_associations' : 'family_event_associations';
        $withDetails = true;
        $fields      = $isPerson
            ? ['event_date', 'place_id', 'event_value', 'event_descriptor', 'age', 'cause', 'agency', 'religion', 'event_time', 'notes', ...self::EVENT_EXTRA_COLS]
            : ['event_date', 'place_id', 'event_value', 'event_descriptor', 'husb_age', 'wife_age', 'cause', 'agency', 'religion', 'event_time', 'notes', ...self::EVENT_EXTRA_COLS];

        $stmt = $this->stmt('SELECT id, event_type, sort_order, ' . implode(', ', $fields)
                                 . " FROM $table WHERE $ownerCol = ? ORDER BY sort_order, id");
        $stmt->execute([$ownerId]);
        $existing = $stmt->fetchAll();
        $order    = $existing ? max(array_column($existing, 'sort_order')) + 1 : 0;

        $evtStmt = $isPerson ? $this->personEventInsert() : $this->familyEventInsert();
        $citStmt = $this->citationInsert($citTable);
        $update  = $this->stmt("UPDATE $table SET " . implode(', ', array_map(fn($f) => "$f = ?", $fields))
                                    . ', date_sort = ?, year_from = ?, year_to = ? WHERE id = ?');

        foreach ($r['children'] as $c) {
            if (!isset($typeMap[$c['tag']])) continue;
            $type    = $typeMap[$c['tag']];
            $date    = self::cut($this->eventDate($c), 100);
            $placeText = $this->firstPlace($c);
            $place   = $this->placeRef($placeText);
            $details = $isPerson ? $this->eventDetails($c) : $this->familyEventDetails($c);
            $file    = array_combine($fields, [$date, $place, ...$details]);

            // gleiche Art; bei Merkmalen muss auch der Wert passen (Beruf „Bauer“ ≠ „Müller“)
            $same = array_values(array_filter($existing, fn($e) => $e['event_type'] === $type
                && (!$withDetails || $e['event_value'] === null || $file['event_value'] === null
                    || DuplicateMatcher::normalize($e['event_value']) === DuplicateMatcher::normalize($file['event_value']))));

            $match = null;
            foreach ($same as $i => $e) {
                if (($e['event_date'] ?? null) !== null && $date !== null
                    && GedcomDate::normalize($e['event_date']) === $date) { $match = $i; break; }
            }
            if ($match === null && $date === null && $same) $match = 0;
            if ($match === null && $date !== null) {
                foreach ($same as $i => $e) if ($e['event_date'] === null) { $match = $i; break; }
            }

            if ($match !== null) {
                // nur leere Felder ergänzen
                $e      = $same[$match];
                $merged = [];
                foreach ($fields as $f) $merged[$f] = $e[$f] ?? $file[$f];
                if (array_diff_assoc(array_map('strval', $merged), array_map('strval', array_intersect_key($e, $merged)))) {
                    $update->execute([...array_values($merged), ...array_values(GedcomDate::columns($merged['event_date'])), $e['id']]);
                    $this->stats['events_completed']++;
                    foreach ($existing as &$x) if ($x['id'] === $e['id']) $x = [...$x, ...$merged];
                    unset($x);
                }
                if ($isPerson) $this->noteFamc($c, (int) $e['id']);
                $this->mergeCitations($c, (int) $e['id'], $citTable, $citStmt);
                $this->linkMedia($mediaKind, (int) $e['id'], $c);
                $this->collectAssociations($c, (int) $e['id'], $assoTable);
                continue;
            }

            if ($same && in_array($type, $unique, true)) {
                $this->conflicts[] = [
                    'name'     => $label,
                    'type'     => $type,
                    'scope'    => $table === 'family_events' ? 'family' : 'person',
                    'existing' => trim(($same[0]['event_date'] ?? '') . ' '
                                  . ($same[0]['place_id'] ? $this->placeIndex->fullName((int) $same[0]['place_id']) : '')),
                    'file'     => trim(($date ?? '') . ' ' . ($placeText ?? '')),
                ];
                continue;
            }

            $evtStmt->execute([$ownerId, $type, $date, ...array_values(GedcomDate::columns($date)), $place, ...$details, min($order++, 255)]);
            $eventId    = (int) $this->db->lastInsertId();
            $existing[] = ['id' => $eventId, 'event_type' => $type, 'sort_order' => $order, ...$file];
            $this->stats['events_added']++;
            if ($isPerson) $this->noteFamc($c, $eventId);
            foreach ($this->children($c, 'SOUR') as $j => $s) $this->importCitation($s, $eventId, $j, $citStmt);
            $this->linkMedia($mediaKind, $eventId, $c);
            $this->collectAssociations($c, $eventId, $assoTable);
        }
    }

    /** Quellenangaben ergänzen, die am vorhandenen Ereignis noch fehlen (gleiche Quelle + Seite) */
    private function mergeCitations(array $event, int $eventId, string $citTable, PDOStatement $stmt, string $ownerCol = 'event_id'): void
    {
        $sources = $this->children($event, 'SOUR');
        if (!$sources) return;

        $q = $this->stmt("SELECT source_id, page, MAX(sort_order) AS so FROM $citTable WHERE $ownerCol = ? GROUP BY source_id, page");
        $q->execute([$eventId]);
        $seen  = [];
        $order = 0;
        foreach ($q->fetchAll() as $c) {
            $seen[($c['source_id'] ?? '') . '|' . DuplicateMatcher::normalize($c['page'])] = true;
            $order = max($order, (int) $c['so'] + 1);
        }
        foreach ($sources as $s) {
            $this->importCitation($s, $eventId, $order, $stmt, $seen) && $order++;
        }
    }

    /** @return bool true, wenn eine Quellenangabe angelegt wurde */
    private function importCitation(array $s, int $eventId, int $order, PDOStatement $stmt, ?array &$seen = null): bool
    {
        $v        = $this->value($s);
        $isPtr    = (bool) preg_match('/^@[^@]+@$/', $v);
        $sourceId = $isPtr ? ($this->sources[$v] ?? null) : null;
        $text     = $this->fullText($this->child($this->child($s, 'DATA'), 'TEXT') ?? []);
        $own      = $this->fullText($this->child($s, 'TEXT') ?? []);   // 5.5.1: TEXT direkt an der Quellenangabe
        if ($own !== '') $text = trim($text . ($text !== '' ? "\n" : '') . $own);
        if (!$isPtr && $v !== '') $text = trim($v . ($text !== '' ? "\n" . $text : ''));   // Quelle als Freitext
        $page = $this->value($this->child($s, 'PAGE'));
        $url  = $this->value($this->child($s, 'WWW')) ?: $this->value($this->child($s, '_LINK'));
        $media = isset($this->citationKinds[$stmt]) ? $this->mediaItems('citation', $s) : [];   // SOUR.OBJE: Scan des zitierten Eintrags

        if (!$sourceId && $page === '' && $text === '' && $url === '' && !$media && !$this->child($s, 'NOTE')) return false;

        if ($seen !== null) {
            $key = ($sourceId ?? '') . '|' . DuplicateMatcher::normalize($page);
            if (isset($seen[$key])) return false;
            $seen[$key] = true;
        }

        $quay = $this->value($this->child($s, 'QUAY'));   // Verlässlichkeit 0–3
        [$event, $role] = $this->citedEvent($this->child($s, 'EVEN'));
        $values = [$eventId, $sourceId, self::cut($page, 250), self::cut($text, 65000), self::cut($url, 500),
                   ...array_values(GedcomTags::citationDetails([
                       'entry_date'  => $this->value($this->child($this->child($s, 'DATA'), 'DATE')),
                       'cited_event' => $event, 'cited_role' => $role, 'notes' => $this->notesOf($s),
                   ])),
                   preg_match('/^[0-3]$/', $quay) ? (int) $quay : null, min($order, 255)];
        if ($media) {
            // die Medien brauchen die ID der Quellenangabe: einzeln schreiben, die gesammelten davor zuerst
            $this->flushRows($stmt->queryString);
            $stmt->execute($values);
            $this->links->insert($this->citationKinds[$stmt], (int) $this->db->lastInsertId(), $media);
        } else {
            $this->addRow($stmt->queryString, $values);
        }
        $this->stats['citations']++;
        return true;
    }

    /**
     * Zitiertes Ereignis und Rolle der Person darin (SOUR.EVEN, EVEN.ROLE) → [Ereignis, Rolle], je als Kürzel oder Freitext.
     * 5.5.1: „EVEN BIRT, CHR“ / „ROLE CHIL“ oder „ROLE (Pate)“; 7.0: „EVEN EVEN / PHRASE …“, „ROLE OTHER / PHRASE …“.
     * Ein PHRASE neben einem bestimmten Kürzel bleibt unberücksichtigt.
     */
    private function citedEvent(?array $even): array
    {
        if ($even === null) return [null, null];
        $event  = $this->value($even);
        $phrase = $this->value($this->child($even, 'PHRASE'));
        if ($phrase !== '' && ($event === '' || strtoupper($event) === 'EVEN')) $event = $phrase;
        $role   = $this->child($even, 'ROLE');
        $value  = $this->value($role);
        $phrase = $this->value($this->child($role, 'PHRASE'));
        if (preg_match('/^\((.*)\)$/s', $value, $m)) $value = trim($m[1]);              // 5.5.1-Freitext „(Pate)“
        if (in_array(strtoupper($value), GedcomTags::ASSO_ROLES, true)) $value = strtoupper($value);
        if ($phrase !== '' && ($value === '' || $value === 'OTHER')) $value = $phrase;
        return [$event !== '' ? $event : null, $value !== '' ? $value : null];
    }

    /**
     * Verknüpfte Personen sammeln – am Ereignis (Taufpate, Trauzeuge) oder direkt an der Person.
     * GEDCOM 7: „ASSO @I1@ / ROLE GODP / PHRASE …“, 5.5.1: „ASSO @I1@ / RELA Taufpate“ (unter Ereignissen als _ASSO).
     */
    private function collectAssociations(array $node, int $ownerId, string $table): void
    {
        foreach ([...$this->children($node, 'ASSO'), ...$this->children($node, '_ASSO')] as $a) {
            $ref = $this->value($a);
            if (!preg_match('/^@[^@]+@$/', $ref)) continue;
            $role = $this->child($a, 'ROLE');
            $this->pendingAssos[] = [
                $table, $ownerId, $ref,
                $role ? $this->value($role) : $this->value($this->child($a, 'RELA')),
                $role ? $this->value($this->child($role, 'PHRASE')) : '',
                $this->notesOf($a),
            ];
        }
        // „ALIA @I12@“: anderer Datensatz, vermutlich dieselbe Person → verknüpfte Person „alias“
        foreach ($this->children($node, 'ALIA') as $a) {
            $ref = $this->value($a);
            if (preg_match('/^@[^@]+@$/', $ref)) $this->pendingAssos[] = [$table, $ownerId, $ref, 'alias', '', $this->notesOf($a)];
        }
        // „_WITN @I12@“ / „_GODP Max Mustermann“: verknüpfte Person bzw. Beteiligte nur mit Namen, mit passender Rolle
        foreach (self::NAMED_PERSON_TAGS as $tag) {
            foreach ($this->children($node, $tag) as $n) {
                $ref  = $this->fullText($n);
                $role = str_contains($tag, 'GOD') ? 'GODP' : 'WITN';
                if (preg_match('/^@[^@]+@$/', $ref)) $this->pendingAssos[] = [$table, $ownerId, $ref, $role, '', $this->notesOf($n)];
                elseif ($ref !== '' && $table !== 'person_associations') $this->pendingAssos[] = [$table, $ownerId, null, $role, '', $this->notesOf($n), $ref];
            }
        }
        // GEDCOM 7: „ASSO @VOID@ / PHRASE Otto Mustermann“ – Beteiligte ohne Datensatz (so schreibt der Export Namen)
        if ($table !== 'person_associations') {
            foreach ($this->children($node, 'ASSO') as $a) {
                if ($this->value($a) !== '@VOID@' || ($name = $this->value($this->child($a, 'PHRASE'))) === '') continue;
                $role = $this->child($a, 'ROLE');
                $this->pendingAssos[] = [$table, $ownerId, null, $this->value($role), $this->value($this->child($role, 'PHRASE')),
                                         $this->notesOf($a), $name];
            }
        }
    }

    /** RELA-Freitexte (nur Buchstaben, groß) → ROLE */
    private const ASSO_ALIASES = [
        'GODPARENT' => 'GODP', 'GODFATHER' => 'GODP', 'GODMOTHER' => 'GODP', 'PATE' => 'GODP', 'PATIN' => 'GODP',
        'TAUFPATE' => 'GODP', 'TAUFPATIN' => 'GODP', 'FIRMPATE' => 'GODP', 'FIRMPATIN' => 'GODP', 'SPONSOR' => 'GODP',
        'WITNESS' => 'WITN', 'ZEUGE' => 'WITN', 'ZEUGIN' => 'WITN', 'TRAUZEUGE' => 'WITN', 'TRAUZEUGIN' => 'WITN',
        'WITNESSOFMARRIAGE' => 'WITN', 'MARRIAGEWITNESS' => 'WITN', 'BEISTAND' => 'WITN',
        'PRIEST' => 'CLERGY', 'PFARRER' => 'CLERGY', 'GEISTLICHER' => 'CLERGY', 'PASTOR' => 'CLERGY',
        'OFFICIANT' => 'OFFICIATOR', 'STANDESBEAMTER' => 'OFFICIATOR',
        'NEIGHBOR' => 'NGHBR', 'NEIGHBOUR' => 'NGHBR', 'NACHBAR' => 'NGHBR', 'NACHBARIN' => 'NGHBR',
        'FREUND' => 'FRIEND', 'FREUNDIN' => 'FRIEND',
    ];

    /** RELA/ROLE → [ROLE, PHRASE]; Unbekanntes wird OTHER mit dem Text als PHRASE */
    private static function assoRole(string $rela, string $phrase): array
    {
        $rela = trim($rela);
        if ($rela === '') return [null, $phrase];
        $key = strtr(mb_strtoupper(preg_replace('/[^\p{L}]+/u', '', $rela)), ['Ä' => 'AE', 'Ö' => 'OE', 'Ü' => 'UE']);
        if (in_array($key, GedcomTags::ASSO_ROLES, true)) return [$key, $phrase];
        if (isset(self::ASSO_ALIASES[$key]))        return [self::ASSO_ALIASES[$key], $phrase];
        return ['OTHER', $phrase !== '' ? $phrase : $rela];
    }

    private function insertAssociations(): void
    {
        if (!$this->pendingAssos) return;
        $sql = [
            'event_associations'        => 'INSERT INTO event_associations (event_id, person_id, role, role_phrase, sort_order, notes, name) VALUES (?, ?, ?, ?, ?, ?, ?)',
            'family_event_associations' => 'INSERT INTO family_event_associations (event_id, person_id, role, role_phrase, sort_order, notes, name) VALUES (?, ?, ?, ?, ?, ?, ?)',
            'person_associations'       => 'INSERT INTO person_associations (person_id, associate_id, role, role_phrase, sort_order, notes) VALUES (?, ?, ?, ?, ?, ?)',
        ];
        // Spalten [Besitzer, verknüpfte Person] – fest im Code
        $cols = [
            'event_associations'        => ['event_id', 'person_id'],
            'family_event_associations' => ['event_id', 'person_id'],
            'person_associations'       => ['person_id', 'associate_id'],
        ];
        $order = [];
        foreach ($this->pendingAssos as $pending) {
            [$table, $ownerId, $ref, $rela, $phrase, $notes] = $pending;
            $name     = $ref === null ? self::cut($pending[6] ?? null, 250) : null;   // Beteiligte nur mit Namen
            $personId = $ref !== null ? ($this->persons[$ref] ?? null) : null;
            if (!$personId && $name === null) continue;
            if ($table === 'person_associations' && $personId === $ownerId) continue;
            [$ownerCol, $personCol] = $cols[$table];
            $okey = "$table:$ownerId";
            // Beim Import in einen bestehenden Baum: dieselbe Person (denselben Namen) nicht zweimal verknüpfen, hinten anfügen
            if ($this->merge) {
                $chk = $this->stmt($personId ? "SELECT 1 FROM $table WHERE $ownerCol = ? AND $personCol = ?"
                                                    : "SELECT 1 FROM $table WHERE $ownerCol = ? AND $personCol IS NULL AND name = ?");
                $chk->execute([$ownerId, $personId ?: $name]);
                if ($chk->fetch()) continue;
                if (!isset($order[$okey])) {
                    $max = $this->stmt("SELECT COALESCE(MAX(sort_order), -1) FROM $table WHERE $ownerCol = ?");
                    $max->execute([$ownerId]);
                    $order[$okey] = (int) $max->fetchColumn();
                }
            }
            [$role, $phrase] = self::assoRole((string) $rela, (string) $phrase);
            $n = $order[$okey] = ($order[$okey] ?? -1) + 1;
            $params = [$ownerId, $personId, $role, self::cut($phrase, 200), min($n, 255), self::cut($notes, 65000)];
            if ($table !== 'person_associations') $params[] = $name;
            $this->addRow($sql[$table], $params);
            $this->stats['associations']++;
        }
        $this->pendingAssos = [];
    }

    // ── Aufgaben (_TODO) ──────────────────────────────────

    /**
     * Aufgaben einer Person bzw. Familie (siehe Tasks). Beim Import in einen bestehenden Baum entfallen solche,
     * die es dort mit gleicher Beschreibung schon gibt.
     */
    private function importTasks(string $owner, int $ownerId, array $r): void
    {
        $rows = array_map(fn($n) => $this->taskRow($n), $this->children($r, '_TODO'));
        if (!$rows) return;
        $tasks = new Tasks($this->db, $this->treeId);
        if ($this->merge) { $this->stats['tasks'] += $tasks->add($owner, $ownerId, $rows); return; }
        $col  = Tasks::OWNERS[$owner];
        $cols = ['description', 'category', 'priority', 'task_type', 'status', 'created_date', 'completed_date', 'reminder_date',
                 'details', 'solution', 'repository_id', 'uid'];
        $sql  = "INSERT INTO tasks (tree_id, $col, " . implode(', ', $cols) . ', sort_order) VALUES ('
              . implode(', ', array_fill(0, count($cols) + 3, '?')) . ')';
        foreach ($tasks->clean($rows) as $i => $t) {
            $this->addRow($sql, [$this->treeId, $ownerId, ...array_map(fn($c) => $t[$c], $cols), min($i, 255)]);
            $this->stats['tasks']++;
        }
    }

    /** Ein _TODO-Knoten → Aufgabe (Eingabe für Tasks::clean) */
    private function taskRow(array $n): array
    {
        $own   = $this->fullText($n);   // Wert direkt an _TODO: gilt als Beschreibung (E2)
        $desc  = $this->fullText($this->child($n, 'DESC') ?? []);
        if ($desc === '') [$desc, $own] = [$own, ''];
        $extra = [];
        // Beschreibung ist einzeilig – lange oder mehrzeilige zusätzlich vollständig in die Details
        if (str_contains($desc, "\n") || mb_strlen($desc) > 500) $extra[] = $desc;
        if ($own !== '' && $own !== $desc) $extra[] = $own;
        if (($notes = $this->notesOf($n)) !== null) $extra[] = $notes;
        if ($desc === '') $desc = ($extra ? strtok($extra[0], "\n") : '') ?: '(Aufgabe ohne Beschreibung)';

        // Daten, die kein Tagesdatum sind, gingen sonst verloren
        $dates = [];
        foreach (['DATE' => 'Angelegt', '_CDATE' => 'Erledigt', '_RDATE' => 'Erinnerung'] as $tag => $label) {
            $raw = $this->value($this->child($n, $tag));
            $dates[$tag] = Tasks::sqlDate($raw);
            if ($raw !== '' && $dates[$tag] === null) $extra[] = "$label: $raw";
        }

        $stat = $this->child($n, 'STAT');
        $prty = $this->child($n, '_PRTY') ?? $this->child($n, 'PRTY');
        $repo = $this->value($this->child($n, 'REPO'));
        return [
            'description'    => $desc,
            'category'       => $this->value($this->child($n, '_CAT')),
            'priority'       => $prty ? Tasks::priorityFromGedcom($this->value($prty)) : null,
            'task_type'      => ($type = $this->value($this->child($n, 'TYPE'))) !== '' ? Tasks::typeFromGedcom($type) : null,
            'status'         => $stat ? Tasks::statusFromGedcom($this->value($stat)) : ($dates['_CDATE'] ? 'completed' : 'open'),
            'created_date'   => $dates['DATE'],
            'completed_date' => $dates['_CDATE'],
            'reminder_date'  => $dates['_RDATE'],
            'details'        => $extra ? implode("\n\n", $extra) : null,
            'solution'       => $this->fullText($this->child($n, 'DATA') ?? []),
            'repository_id'  => $repo !== '' ? $this->repositoryFor($repo, $this->treeId) : null,
            'uid'            => $this->value($this->child($n, '_UID')),
        ];
    }

    // ── Kleine Helfer zum Schreiben ───────────────────────

    /**
     * Vorbereitete Anweisung zu diesem SQL-Text, je Import nur einmal vorbereitet. Ohne Wiederverwendung kostet
     * jede Zeile ein eigenes PREPARE beim Datenbankserver – bei 57.000 Personen über 400.000 Rundreisen, ein
     * Viertel der Importzeit. closeCursor(): Reste einer vorigen Abfrage (fetch() nur der ersten Zeile) verwerfen.
     */
    private function stmt(string $sql): PDOStatement
    {
        $stmt = $this->stmts[$sql] ??= $this->db->prepare($sql);
        $stmt->closeCursor();
        return $stmt;
    }

    /**
     * Zeile für eine Tabelle, deren neue IDs niemand braucht (Quellenangaben, Familienmitglieder, Verknüpfungen):
     * bei einem frischen Import gesammelt und mit vielen Zeilen je INSERT geschrieben – eine Rundreise zum
     * Datenbankserver je Zeile kostet ein Vielfaches des Schreibens selbst. Beim Zusammenführen sofort,
     * weil dort zwischendurch gelesen wird, was schon da ist. Wer die Tabelle liest oder ändert, ruft vorher flushRows().
     * @param string $sql einzeiliges INSERT … VALUES (?, …)
     */
    private function addRow(string $sql, array $values): void
    {
        if ($this->merge) {
            $this->stmt($sql)->execute($values);
            return;
        }
        $b = &$this->batches[$sql];
        $b ??= ['rows' => [], 'bytes' => 0];
        $b['rows'][] = $values;
        foreach ($values as $v) $b['bytes'] += is_string($v) ? strlen($v) + 9 : 9;
        if (count($b['rows']) >= self::BATCH_ROWS || $b['bytes'] >= self::BATCH_BYTES) $this->flushRows($sql);
    }

    /** Gesammelte Zeilen schreiben – die zu diesem INSERT oder (ohne Angabe) alle */
    private function flushRows(?string $sql = null): void
    {
        foreach ($sql !== null ? [$sql] : array_keys($this->batches) as $key) {
            $rows = $this->batches[$key]['rows'] ?? [];
            if (!$rows) continue;
            $this->batches[$key] = ['rows' => [], 'bytes' => 0];
            $pos   = strripos($key, 'VALUES');
            $tuple = trim(substr($key, $pos + 6));
            $multi = substr($key, 0, $pos) . 'VALUES ' . implode(', ', array_fill(0, count($rows), $tuple));
            // volle Blöcke wiederverwenden; Reste haben jedes Mal eine andere Länge und blieben sonst als
            // vorbereitete Anweisungen auf dem Server liegen (max_prepared_stmt_count)
            $stmt = count($rows) === self::BATCH_ROWS ? $this->stmt($multi) : $this->db->prepare($multi);
            $stmt->execute(array_merge(...$rows));
        }
    }

    /** Name mit Notiz, Quellenangaben und Umschriften (ROMN, FONE, TRAN) anlegen; $n: der Namensknoten */
    private function insertName(int $personId, array $p, int $order, array $n): void
    {
        $this->stmt('
            INSERT INTO person_names
                (person_id, name_type, name_type_phrase, name_prefix, given_name, call_name, nickname, surname_prefix, surname, name_suffix,
                 notes, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ')->execute([$personId, $p['type'], $p['type_phrase'], $p['npfx'], $p['givn'], $p['call'], $p['nick'], $p['spfx'], $p['surn'], $p['nsfx'],
                     self::cut($this->notesOf($n), 65000), min($order, 255)]);
        $nameId = (int) $this->db->lastInsertId();

        $this->nameCitations ??= $this->citationInsert('person_name_citations', 'name_id');
        $i = 0;
        foreach ($this->children($n, 'SOUR') as $s) $this->importCitation($s, $nameId, $i, $this->nameCitations) && $i++;

        $vars = [...$this->children($n, 'ROMN'), ...$this->children($n, 'FONE'), ...$this->children($n, 'TRAN')];
        foreach ($vars as $j => $v) {
            $vp = $this->parseName($v);
            if (!array_filter([$vp['npfx'], $vp['givn'], $vp['nick'], $vp['spfx'], $vp['surn'], $vp['nsfx']])) continue;
            $kind   = $v['tag'];
            $method = $this->value($this->child($v, $kind === 'TRAN' ? 'LANG' : 'TYPE'));
            // so schreibt der 7.0-Export ROMN und FONE (siehe GedcomExporter::nameVariant)
            if ($kind === 'TRAN' && preg_match('/^und-(Latn(?:-x-(.+))?|x-phonetic(?:-(.+))?)$/', $method, $m)) {
                [$kind, $method] = [str_starts_with($m[1], 'Latn') ? 'ROMN' : 'FONE', ($m[2] ?? '') ?: ($m[3] ?? '')];
            }
            $this->addRow('INSERT INTO person_name_variants
                               (name_id, kind, method, name_prefix, given_name, nickname, surname_prefix, surname, name_suffix, sort_order)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                          [$nameId, $kind, self::cut($method !== '' ? $method : null, 120),
                           $vp['npfx'], $vp['givn'], $vp['nick'], $vp['spfx'], $vp['surn'], $vp['nsfx'], min($j, 255)]);
        }
    }

    private function insertMembers(int $familyId, array $members): void
    {
        foreach ($members as [$pid, $role]) {
            $this->addRow('INSERT IGNORE INTO family_members (family_id, person_id, role) VALUES (?, ?, ?)', [$familyId, $pid, $role]);
        }
    }

    private function personEventInsert(): PDOStatement
    {
        return $this->stmt('
            INSERT INTO person_events (person_id, event_type, event_date, date_sort, year_from, year_to, place_id,
                                       event_value, event_descriptor, age, cause, agency, religion, event_time, notes,
                                       address, postal_code, city, state, country, phone, email, fax, website, restriction,
                                       temple, ordinance_status, status_date, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
    }

    /**
     * Anschrift und Kontakt eines Knotens (Ereignis, Archiv) nach GedcomTags::ADDRESS_FIELDS. ADDR enthält die ganze
     * Anschrift; ADR1–3 nur, wenn ADDR selbst leer ist (sonst wiederholen sie dessen Zeilen). PHON, EMAIL, FAX, WWW stehen
     * neben ADDR, bei manchen Programmen darunter; mehrere je Zeile.
     */
    private function address(?array $node): array
    {
        $addr  = $this->child($node, 'ADDR');
        $text  = $addr ? trim(str_replace("\r", '', (string) ($addr['value'] ?? ''))) : '';
        if ($text === '' && $addr) {
            $text = implode("\n", array_filter(array_map(fn($t) => $this->value($this->child($addr, $t)), ['ADR1', 'ADR2', 'ADR3'])));
        }
        $multi = fn(string $tag) => implode("\n", array_filter(array_map(fn($n) => $this->value($n),
                                         [...$this->children($node, $tag), ...$this->children($addr, $tag)])));
        return GedcomTags::addressInput([
            'address' => $text,
            'postal_code' => $this->value($this->child($addr, 'POST')), 'city' => $this->value($this->child($addr, 'CITY')),
            'state' => $this->value($this->child($addr, 'STAE')), 'country' => $this->value($this->child($addr, 'CTRY')),
            'phone' => $multi('PHON'), 'email' => $multi('EMAIL'), 'fax' => $multi('FAX'), 'website' => $multi('WWW'),
        ]);
    }

    /** Anschrift, Kontakt, Datenschutz und LDS-Angaben eines Ereignisses – die letzten Spalten von person_events/family_events */
    private function eventExtras(array $c): array
    {
        $stat = $this->child($c, 'STAT');
        return [...array_values($this->address($c)), GedcomTags::restriction($this->value($this->child($c, 'RESN'))),
                ...array_values(GedcomTags::ldsInput([
                    'temple' => $this->value($this->child($c, 'TEMP')), 'ordinance_status' => $this->value($stat),
                    'status_date' => $this->value($this->child($stat, 'DATE')),
                ], $c['tag']))];
    }

    /** Spaltennamen zu eventExtras() */
    private const EVENT_EXTRA_COLS = ['address', 'postal_code', 'city', 'state', 'country', 'phone', 'email', 'fax', 'website', 'restriction',
                                      'temple', 'ordinance_status', 'status_date'];

    /**
     * Familie eines Ereignisses (FAMC bei Geburt, Taufe, Adoption, Siegelung an die Eltern) und bei der Adoption,
     * wer adoptiert hat (ADOP.FAMC.ADOP): die Familie ist erst nach dem Import der Familien bekannt
     */
    private function noteFamc(array $c, int $eventId): void
    {
        if (!in_array($c['tag'], GedcomTags::FAMC_EVENTS, true)) return;
        $famc = $this->child($c, 'FAMC');
        if (($xref = $this->value($famc)) === '') return;
        $by = strtoupper($this->value($this->child($famc, 'ADOP')));
        $this->pendingFamc[] = [$eventId, $xref, $c['tag'] === 'ADOP' && in_array($by, GedcomTags::ADOPTERS, true) ? $by : null];
    }

    private function applyFamc(): void
    {
        $stmt = $this->stmt('UPDATE person_events SET famc_id = COALESCE(famc_id, ?), adopted_by = COALESCE(adopted_by, ?) WHERE id = ?');
        foreach ($this->pendingFamc as [$eventId, $famc, $by]) {
            if (isset($this->famIds[$famc])) $stmt->execute([$this->famIds[$famc], $by, $eventId]);
        }
        $this->pendingFamc = [];
    }

    /** Wert und Details eines Ereignisses/Merkmals: [value, descriptor (TYPE), age, cause, agency, religion, time, notes] */
    private function eventDetails(array $c): array
    {
        $value = $this->fullText($c);
        if ($value === '' || strtoupper($value) === 'Y') $value = null;   // „1 BIRT Y“ = Ereignis fand statt
        return [
            self::cut($value, 65000),
            self::cut($this->eventType($c, $value), 120),
            self::cut($this->value($this->child($c, 'AGE')), 30),
            self::cut($this->value($this->child($c, 'CAUS')), 250),
            self::cut($this->value($this->child($c, 'AGNC')), 250),
            self::cut($this->value($this->child($c, 'RELI')), 120),
            self::cut($this->value($this->child($this->child($c, 'DATE'), 'TIME')), 20),
            self::cut($this->eventNotes($c), 65000),
            ...$this->eventExtras($c),
        ];
    }

    /** Abstammungsart (FAMC/PEDI) an der Kind-Mitgliedschaft setzen – vorhandene Angaben bleiben */
    private function applyPedigree(array $r): void
    {
        $personId = $this->persons[$r['xref'] ?? ''] ?? null;
        if (!$personId) return;
        foreach ($this->children($r, 'FAMC') as $famc) {
            $familyId = $this->famIds[$this->value($famc)] ?? null;
            $pedigree = GedcomTags::pedigree($this->value($this->child($famc, 'PEDI')))
                     ?? $this->relPedigree($famc) ?? $this->childPedigree[$this->value($famc) . '|' . $r['xref']] ?? null;
            if (!$familyId || !$pedigree) continue;
            $this->stmt("UPDATE family_members SET pedigree = ?
                                WHERE family_id = ? AND person_id = ? AND role = 'CHIL' AND pedigree IS NULL")
                ->execute([$pedigree, $familyId, $personId]);
        }
        // Notiz zur Zugehörigkeit (FAMC.NOTE als Kind, FAMS.NOTE als Partner) – vorhandene bleibt
        foreach (['FAMC' => "role = 'CHIL'", 'FAMS' => "role <> 'CHIL'"] as $tag => $role) {
            foreach ($this->children($r, $tag) as $link) {
                $familyId = $this->famIds[$this->value($link)] ?? null;
                $note     = $this->notesOf($link);
                if (!$familyId || $note === null) continue;
                $this->stmt("UPDATE family_members SET notes = ? WHERE family_id = ? AND person_id = ? AND $role
                                    AND (notes IS NULL OR notes = '')")
                    ->execute([self::cut($note, 65000), $familyId, $personId]);
            }
        }
        // Adoptionsereignis mit der Familie, die adoptiert hat (ADOP.FAMC) – nach PEDI, das Vorrang hat
        foreach ($this->children($r, 'ADOP') as $adop) {
            $familyId = $this->famIds[$this->value($this->child($adop, 'FAMC'))] ?? null;
            if (!$familyId) continue;
            $this->stmt("UPDATE family_members SET pedigree = 'ADOPTED'
                                WHERE family_id = ? AND person_id = ? AND role = 'CHIL' AND pedigree IS NULL")
                ->execute([$familyId, $personId]);
        }
    }

    private function citationInsert(string $table, string $ownerCol = 'event_id'): PDOStatement
    {
        $stmt = $this->stmt("INSERT INTO $table ($ownerCol, source_id, page, transcription, url,
                                                        entry_date, cited_event, cited_role, notes, quality, sort_order)
                                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if (isset(MediaLinks::CITATION_KINDS[$table])) $this->citationKinds[$stmt] = MediaLinks::CITATION_KINDS[$table];   // für die Medien der Quellenangabe
        return $stmt;
    }

    private function familyEventInsert(): PDOStatement
    {
        return $this->stmt('
            INSERT INTO family_events (family_id, event_type, event_date, date_sort, year_from, year_to, place_id, event_value, event_descriptor,
                                       husb_age, wife_age, cause, agency, religion, event_time, notes,
                                       address, postal_code, city, state, country, phone, email, fax, website, restriction,
                                       temple, ordinance_status, status_date, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
    }

    /** Details eines Familienereignisses: [value, descriptor (TYPE), husb_age, wife_age, cause, agency, religion, time, notes] */
    private function familyEventDetails(array $c): array
    {
        $value = $this->fullText($c);
        if ($value === '' || strtoupper($value) === 'Y') $value = null;
        return [
            self::cut($value, 65000),
            self::cut($this->eventType($c, $value), 120),
            self::cut($this->value($this->child($this->child($c, 'HUSB'), 'AGE')), 30),
            self::cut($this->value($this->child($this->child($c, 'WIFE'), 'AGE')), 30),
            self::cut($this->value($this->child($c, 'CAUS')), 250),
            self::cut($this->value($this->child($c, 'AGNC')), 250),
            self::cut($this->value($this->child($c, 'RELI')), 120),
            self::cut($this->value($this->child($this->child($c, 'DATE'), 'TIME')), 20),
            self::cut($this->eventNotes($c), 65000),
            ...$this->eventExtras($c),
        ];
    }

    /** Art (TYPE) eines Ereignisses – entfällt, wenn sie nur den Wert wiederholt (GEDCOM 7 verlangt TYPE bei EVEN, FACT, IDNO) */
    private function eventType(array $c, ?string $value): string
    {
        $type = $this->value($this->child($c, 'TYPE'));
        return $value !== null && $type === trim(strtok($value, "\n")) ? '' : $type;
    }

    /** Datum eines Ereignisknotens, normalisiert; ungültige Angaben werden gezählt */
    private function eventDate(array $event): ?string
    {
        $date = $this->value($this->child($event, 'DATE'));
        // GEDCOM 7: Wortlaut zum Datum (PHRASE) – wie in 5.5.1 als „INT … (…)“ bzw. Freitext in Klammern
        $phrase = $this->value($this->child($this->child($event, 'DATE'), 'PHRASE'));
        if ($phrase !== '') {
            $date = match (true) {
                $date === ''                                                   => "($phrase)",
                (bool) preg_match('/^(ABT|EST|CAL|BEF|AFT|BET|FROM|TO)\b/i', $date) => "$date ($phrase)",
                default                                                        => "INT $date ($phrase)",
            };
        }
        if ($date === '') return null;
        $date = GedcomDate::repair($date);   // „20 6 1879“ → „20 JUN 1879“
        if (!GedcomDate::isValid($date)) $this->stats['invalid_dates']++;
        return $date;
    }

    /** Militärdienst als Erweiterung (FTM, Legacy, RootsMagic …) – wird „1 EVEN / 2 TYPE Militärdienst“ */
    private const MILITARY_TAGS = ['_MILI', '_MILT', '_MILITARY', '_MILITARY_SERVICE'];

    /**
     * INDI vereinheitlichen: Militärdienst-Erweiterungen → Sonstiges Ereignis mit Art „Militärdienst“,
     * _INTE (Bestattung/interment) → Begräbnis, EXID/_FSFTID/REFN/AFN/RFN/UID → Kennnummer (IDNO)
     */
    private function normalizeIndi(array $r): array
    {
        foreach ($r['children'] as &$c) {
            if ($c['tag'] === '_INTE') { $c['tag'] = 'BURI'; continue; }
            if ($c['tag'] === '_INIL') { $c['tag'] = 'INIL'; continue; }   // Initiatory (LDS) in 5.5.1, siehe GedcomExporter::ordinance
            // GEDCOM 7: externe Kennung (z. B. FamilySearch, Wikidata) → Kennnummer mit der URI als Art;
            // der 7.0-Export schreibt sie wieder als EXID
            if ($c['tag'] === 'EXID') { $c['tag'] = 'IDNO'; continue; }
            // FamilySearch-Kennung → wie EXID mit der Art aus der GEDCOM-Registry
            if ($c['tag'] === '_FSFTID') {
                $c = ['tag' => 'IDNO', 'xref' => null, 'value' => $c['value'],
                      'children' => [['tag' => 'TYPE', 'xref' => null, 'value' => GedcomTags::EXID_FAMILYSEARCH, 'children' => []],
                                     ...$c['children']]];
                continue;
            }
            // eigene Referenznummer → Kennnummer „Referenznummer (Art)“; der Export schreibt wieder REFN
            if ($c['tag'] === 'REFN') {
                $type = $this->value($this->child($c, 'TYPE'));
                $c = ['tag' => 'IDNO', 'xref' => null, 'value' => $c['value'],
                      'children' => [['tag' => 'TYPE', 'xref' => null, 'value' => GedcomTags::refnDescriptor($type), 'children' => []],
                                     ...array_filter($c['children'], fn($k) => $k['tag'] !== 'TYPE')]];
                continue;
            }
            // Ancestral File Number, Record File Number und eindeutige Kennung → Kennnummer mit dem Tag als Art
            if (in_array($c['tag'], ['AFN', 'RFN', 'UID', '_UID'], true)) {
                $c = ['tag' => 'IDNO', 'xref' => null, 'value' => $c['value'],
                      'children' => [['tag' => 'TYPE', 'xref' => null, 'value' => ltrim($c['tag'], '_'), 'children' => []], ...$c['children']]];
                continue;
            }
            if (!in_array($c['tag'], self::MILITARY_TAGS, true)) continue;
            $c['tag'] = 'EVEN';
            if (!$this->child($c, 'TYPE')) {
                array_unshift($c['children'], ['tag' => 'TYPE', 'xref' => null, 'value' => 'Militärdienst', 'children' => []]);
            }
        }
        unset($c);
        return $r;
    }

    /** Familienstatus als Erweiterung → Sonstiges Familienereignis mit dieser Art */
    private const FAMILY_STATUS_TAGS = ['_NMR' => 'nicht verheiratet', '_COML' => 'Lebensgemeinschaft ohne Trauschein'];

    /**
     * FAM vereinheitlichen: _NMR/_COML → Sonstiges Familienereignis; FACT → Sonstiges Familienereignis
     * mit Wert und Art (eine bloße alte Kennung „FACT … / TYPE _UID“ wird verworfen)
     */
    private function normalizeFam(array $r): array
    {
        $out = [];
        foreach ($r['children'] as $c) {
            if (isset(self::FAMILY_STATUS_TAGS[$c['tag']])) {
                $flag = strtoupper(trim($this->value($c)));
                if (in_array($flag, ['N', 'NO', 'NEIN', '0'], true)) continue;
                $c = ['tag' => 'EVEN', 'xref' => null, 'value' => '',
                      'children' => [['tag' => 'TYPE', 'xref' => null, 'value' => self::FAMILY_STATUS_TAGS[$c['tag']], 'children' => []],
                                     ...$c['children']]];
            } elseif ($c['tag'] === 'FACT') {
                if (strtoupper($this->value($this->child($c, 'TYPE'))) === '_UID') continue;
                $c['tag'] = 'EVEN';
            }
            $out[] = $c;
        }
        return [...$r, 'children' => $out];
    }

    /** Abstammungsart aus _FREL/_MREL (Family Tree Maker u. a.): Beziehung zu Vater bzw. Mutter */
    private function relPedigree(array $node): ?string
    {
        $map = ['NATURAL' => 'BIRTH', 'BIRTH' => 'BIRTH', 'BIOLOGICAL' => 'BIRTH', 'LEIBLICH' => 'BIRTH',
                'ADOPTED' => 'ADOPTED', 'ADOPTIERT' => 'ADOPTED', 'FOSTER' => 'FOSTER', 'PFLEGE' => 'FOSTER',
                'SEALED' => 'SEALED', 'STEP' => 'OTHER', 'GUARDIAN' => 'OTHER', 'PRIVATE' => null, 'UNKNOWN' => null];
        $rels = array_filter(array_map(fn($t) => $map[strtoupper(trim($this->value($this->child($node, $t))))] ?? null,
                                       ['_FREL', '_MREL']));
        if (!$rels) return null;
        foreach ($rels as $p) if ($p !== 'BIRTH') return $p;   // eine Seite adoptiert → Kind ist adoptiert
        return 'BIRTH';
    }

    /** Zusätzliche Namen aus verbreiteten Erweiterungen: Tag → Namensart */
    private const EXTRA_NAME_TAGS = ['_AKA' => 'AKA', '_MARNM' => 'MARRIED', '_MARNM_SURN' => 'MARRIED', 'ALIA' => 'AKA',
                                     '_FORMERNAME' => 'AKA'];

    /**
     * Alle Namen einer Person: NAME-Einträge, dazu „auch bekannt als“ (_AKA) und Ehename (_MARNM) –
     * jeweils direkt an der Person (1 _AKA) oder unter einem Namen (2 _MARNM).
     * Ein Ehename ohne /…/ ist meist nur der Nachname; der Vorname kommt dann vom zugehörigen Namen.
     */
    private function nameNodes(array $r): array
    {
        $names = [];
        $extra = [];   // [Knoten, zugehöriger NAME-Knoten oder null]
        foreach ($r['children'] as $c) {
            if ($c['tag'] === 'NAME') {
                $names[] = $c;
                foreach ($c['children'] as $x) {
                    if (isset(self::EXTRA_NAME_TAGS[$x['tag']]) && $x['tag'] !== '_FORMERNAME') $extra[] = [$x, $c];
                }
            } elseif (isset(self::EXTRA_NAME_TAGS[$c['tag']])) {
                $extra[] = [$c, null];
            }
        }
        // _FORMERNAME (MyHeritage): frühere Nachnamen, durch Komma getrennt → je ein weiterer Name
        foreach ($names as $nm) {
            foreach ($this->children($nm, '_FORMERNAME') as $f) {
                foreach (preg_split('/\s*[,;]\s*/', trim($this->value($f))) as $sn) {
                    if ($sn !== '') $extra[] = [['tag' => '_FORMERNAME', 'xref' => null, 'value' => $sn, 'children' => []], $nm];
                }
            }
        }
        foreach ($extra as [$x, $parent]) {
            $v = trim($this->value($x));
            if ($v === '' || preg_match('/^@[^@]+@$/', $v)) continue;   // ALIA @I12@ ist ein Verweis, kein Name
            if ((str_starts_with($x['tag'], '_MARNM') || $x['tag'] === '_FORMERNAME') && !str_contains($v, '/')) {
                $base  = $parent ?? ($names[0] ?? null);
                $given = $base ? ($this->parseName($base)['givn'] ?? '') : '';
                $x     = [...$x, 'value' => trim("$given /$v/")];
            }
            $names[] = $x;
        }
        return $names;
    }

    /**
     * Namensart aus NAME.TYPE → [Art, Freitext]: bekannte Arten (5.5.1 klein, 7.0 groß), 7.0 „OTHER“ mit PHRASE,
     * sonst OTHER mit dem Text aus der Datei („adopted“, „pseudonym“)
     */
    private function nameType(array $n): array
    {
        if (isset(self::EXTRA_NAME_TAGS[$n['tag']])) return [self::EXTRA_NAME_TAGS[$n['tag']], null];
        $node   = $this->child($n, 'TYPE');
        $raw    = $this->value($node);
        $phrase = self::cut($this->value($this->child($node, 'PHRASE')) ?: null, 120);
        $key    = strtoupper($raw);
        if ($raw === '') return ['BIRTH', null];
        if ($key === 'OTHER') {
            // so schreibt der 7.0-Export FORMAL und RELIGIOUS
            if (isset(self::NAME_TYPE_MAP[strtoupper((string) $phrase)])) return [self::NAME_TYPE_MAP[strtoupper($phrase)], null];
            return $phrase !== null ? ['OTHER', $phrase] : ['BIRTH', null];
        }
        if (isset(self::NAME_TYPE_MAP[$key])) return [self::NAME_TYPE_MAP[$key], $phrase];
        return ['OTHER', self::cut($raw, 120)];
    }

    /** „Johann Georg /von Berg/ Jr.“ + Unterfelder → Namensbestandteile */
    private function parseName(array $n): array
    {
        $v = $this->value($n);
        $givn = $surn = $nsfx = null;
        if (preg_match('#^(.*?)/(.*?)/(.*)$#', $v, $m)) {
            $givn = trim($m[1]); $surn = trim($m[2]); $nsfx = trim($m[3]);
        } else {
            $givn = $v;
        }

        $sub  = fn(string $tag) => ($x = $this->value($this->child($n, $tag))) !== '' ? $x : null;
        [$type, $phrase] = $this->nameType($n);
        // GIVN trennt Vornamen mit Komma („Max, Manfred“) – gespeichert wie in der NAME-Zeile, mit Leerzeichen
        $givnSub = $sub('GIVN') !== null ? trim(preg_replace('/\s*,\s*/', ' ', $sub('GIVN'))) : null;

        return [
            'type' => $type,
            'type_phrase' => $phrase,
            'npfx' => self::cut($sub('NPFX'), 30),
            'givn' => self::cut(($givnSub ?: null) ?? $givn, 100),
            'call' => self::cut($sub('_RUFNAME'), 100),
            'nick' => self::cut($sub('NICK'), 100),
            'spfx' => self::cut($sub('SPFX'), 30),
            'surn' => self::cut($sub('SURN') ?? $surn, 100),
            'nsfx' => self::cut($sub('NSFX') ?? $nsfx, 30),
        ];
    }
}
