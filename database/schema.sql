-- Avunculus – vollständiges Datenbankschema für eine Neuinstallation.
--
-- Legt alle Tabellen in der gerade gewählten Datenbank an, z. B.
--   mariadb -u <benutzer> -p <datenbank> < database/schema.sql
-- oder beim Webhosting per phpMyAdmin: Datenbank wählen → Importieren → diese Datei.
--
-- Bewusst ohne CREATE DATABASE/USE (beim Hoster ist der Name vorgegeben) und ohne DROP TABLE:
-- Auf einer bestehenden Datenbank bricht das Skript mit „Table already exists“ ab, statt Daten zu löschen.
-- Jede Tabelle legt utf8mb4 selbst fest, unabhängig vom Standard-Zeichensatz der Datenbank.
SET NAMES utf8mb4;


-- Einstellungen der Installation. schema_version = Nummer der letzten Migration (backend/migrations/),
-- eine neue Installation ist auf dem neuesten Stand. Bei jeder neuen Migration hier mit hochzählen.
CREATE TABLE settings (
    name  VARCHAR(64) NOT NULL PRIMARY KEY,
    value TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO settings (name, value) VALUES ('schema_version', '26');

-- Benutzer; ohne Anmeldung ist man Besucher (sieht nur öffentliche Bäume, Lebende anonymisiert)
CREATE TABLE users (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(60)  NOT NULL,
    display_name  VARCHAR(120) NULL,
    password_hash VARCHAR(255) NOT NULL,
    role          ENUM('admin','editor') NOT NULL DEFAULT 'editor' COMMENT 'admin: alles; editor: Daten bearbeiten',
    last_login    TIMESTAMP    NULL,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fehlgeschlagene Anmeldungen (LoginThrottle: Sperre nach zu vielen Fehlversuchen, Einträge > 1 Tag werden gelöscht)
CREATE TABLE login_failures (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username   VARCHAR(60) NOT NULL,
    ip         VARCHAR(45) NOT NULL,
    created_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ip (ip, created_at),
    INDEX idx_username (username, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ein Stammbaum (Projekt); alle Personen, Familien und Quellen gehören zu genau einem Baum
CREATE TABLE trees (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(200) NOT NULL,
    description TEXT         NULL,
    copyright   VARCHAR(500) NULL COMMENT 'HEAD.COPR – Urheberrechtsvermerk',
    language    VARCHAR(40)  NULL COMMENT 'HEAD.LANG – Sprache der Angaben (BCP 47, z. B. de)',
    is_public     TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'für Besucher sichtbar (nur lesend)',
    privacy_stale TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'persons.is_private muss neu berechnet werden',
    start_person_id INT UNSIGNED NULL COMMENT 'Startperson der Stammbaum-Ansicht (ohne Fremdschlüssel: persons verweist auf trees)',
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE persons (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tree_id    INT UNSIGNED NOT NULL,
    sex        ENUM('M','F','X','U') NOT NULL DEFAULT 'U',
    restriction VARCHAR(40) NULL COMMENT 'RESN: CONFIDENTIAL, LOCKED, PRIVACY (kommagetrennt)',
    notes      TEXT NULL,
    is_private TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'für Besucher anonymisiert (lebend vermutet / RESN), siehe Privacy.php',
    sort_surname VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'Nachname des ersten Namens (für die Sortierung)',
    sort_given   VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'Vorname des ersten Namens',
    sort_nosurname TINYINT(1) AS (sort_surname = '') PERSISTENT COMMENT 'ohne Nachnamen: ans Ende',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE,
    INDEX idx_tree_private (tree_id, is_private),
    INDEX idx_tree_sort (tree_id, sort_nosurname, sort_surname, sort_given)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Multiple names per person (GEDCOM NAME structure, GEDCOM 7.0)
CREATE TABLE person_names (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    person_id      INT UNSIGNED NOT NULL,
    name_type      VARCHAR(20)  NOT NULL DEFAULT 'BIRTH' COMMENT 'GEDCOM NAME TYPE',
    name_type_phrase VARCHAR(120) NULL   COMMENT 'Art als Freitext (bei OTHER) bzw. Zusatz (7.0 TYPE.PHRASE)',
    name_prefix    VARCHAR(30)  NULL     COMMENT 'NPFX',
    given_name     VARCHAR(100) NULL     COMMENT 'GIVN',
    call_name      VARCHAR(100) NULL     COMMENT '_RUFNAME (GEDCOM-L) – Rufname',
    nickname       VARCHAR(100) NULL     COMMENT 'NICK',
    surname_prefix VARCHAR(30)  NULL     COMMENT 'SPFX',
    surname        VARCHAR(100) NULL     COMMENT 'SURN',
    name_suffix    VARCHAR(30)  NULL     COMMENT 'NSFX',
    notes          TEXT         NULL     COMMENT 'NOTE zum Namen',
    sort_order     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (person_id) REFERENCES persons(id) ON DELETE CASCADE,
    INDEX idx_person_id (person_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Umschriften eines Namens (5.5.1 ROMN/FONE, 7.0 TRAN)
CREATE TABLE person_name_variants (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name_id        INT UNSIGNED NOT NULL,
    kind           VARCHAR(10)  NOT NULL DEFAULT 'ROMN' COMMENT 'ROMN (lateinische Umschrift), FONE (Lautschrift), TRAN (GEDCOM 7: Umschrift/Übersetzung)',
    method         VARCHAR(120) NULL COMMENT 'ROMN/FONE.TYPE – Verfahren (z. B. pinyin); bei TRAN die Sprache (LANG)',
    name_prefix    VARCHAR(30)  NULL COMMENT 'NPFX',
    given_name     VARCHAR(100) NULL COMMENT 'GIVN',
    nickname       VARCHAR(100) NULL COMMENT 'NICK',
    surname_prefix VARCHAR(30)  NULL COMMENT 'SPFX',
    surname        VARCHAR(100) NULL COMMENT 'SURN',
    name_suffix    VARCHAR(30)  NULL COMMENT 'NSFX',
    sort_order     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (name_id) REFERENCES person_names(id) ON DELETE CASCADE,
    INDEX idx_name (name_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GEDCOM REPOSITORY (REPO) record: Archiv / Aufbewahrungsort
CREATE TABLE repositories (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tree_id     INT UNSIGNED NOT NULL,
    name        VARCHAR(300) NOT NULL COMMENT 'NAME',
    address     TEXT         NULL     COMMENT 'ADDR (Straße usw.)',
    postal_code VARCHAR(20)  NULL     COMMENT 'ADDR.POST',
    city        VARCHAR(120) NULL     COMMENT 'ADDR.CITY',
    state       VARCHAR(120) NULL     COMMENT 'ADDR.STAE – Bundesland, Kanton …',
    country     VARCHAR(120) NULL     COMMENT 'ADDR.CTRY',
    phone       VARCHAR(60)  NULL     COMMENT 'PHON',
    email       VARCHAR(200) NULL     COMMENT 'EMAIL',
    fax         VARCHAR(250) NULL     COMMENT 'FAX',
    website     VARCHAR(500) NULL     COMMENT 'WWW',
    notes       TEXT         NULL     COMMENT 'NOTE',
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE,
    INDEX idx_tree (tree_id),
    INDEX idx_name (name(100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GEDCOM SOURCE (SOUR) record
CREATE TABLE sources (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tree_id      INT UNSIGNED NOT NULL,
    title        VARCHAR(500) NOT NULL            COMMENT 'TITL',
    abbreviation VARCHAR(100) NULL                COMMENT 'ABBR',
    author       VARCHAR(300) NULL                COMMENT 'AUTH',
    publication  TEXT         NULL                COMMENT 'PUBL',
    repository_id INT UNSIGNED NULL               COMMENT 'REPO → repositories',
    parish_id    INT UNSIGNED NULL                COMMENT 'Pfarrei (Ort), z. B. bei Kirchenbüchern',
    call_number  VARCHAR(250) NULL                COMMENT 'REPO.CALN – Signatur',
    media_type   VARCHAR(30)  NULL                COMMENT 'REPO.CALN.MEDI – Medium',
    repository_notes TEXT     NULL                COMMENT 'REPO.NOTE zum ersten Archiv',
    data_agency  VARCHAR(250) NULL                COMMENT 'DATA.AGNC – zuständige Stelle',
    data_notes   TEXT         NULL                COMMENT 'DATA.NOTE',
    source_text  TEXT         NULL                COMMENT 'TEXT',
    notes        TEXT         NULL                COMMENT 'NOTE',
    created_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE,
    FOREIGN KEY (repository_id) REFERENCES repositories(id) ON DELETE SET NULL,
    INDEX idx_tree (tree_id),
    INDEX idx_title (title(100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Weitere Archive und Signaturen einer Quelle (das erste steht in sources)
CREATE TABLE source_repositories (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_id     INT UNSIGNED NOT NULL,
    repository_id INT UNSIGNED NULL     COMMENT 'REPO → repositories',
    call_number   VARCHAR(250) NULL     COMMENT 'REPO.CALN – Signatur',
    media_type    VARCHAR(30)  NULL     COMMENT 'REPO.CALN.MEDI – Medium',
    notes         TEXT         NULL     COMMENT 'REPO.NOTE',
    sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (source_id)     REFERENCES sources(id)      ON DELETE CASCADE,
    FOREIGN KEY (repository_id) REFERENCES repositories(id) ON DELETE SET NULL,
    INDEX idx_source (source_id),
    INDEX idx_repository (repository_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Erfasste Angaben einer Quelle (GEDCOM SOUR.DATA.EVEN)
CREATE TABLE source_data_events (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_id   INT UNSIGNED NOT NULL,
    events      VARCHAR(250) NULL COMMENT 'DATA.EVEN – erfasste Ereignisarten, z. B. BIRT, CHR',
    date_period VARCHAR(100) NULL COMMENT 'DATA.EVEN.DATE – Zeitraum, z. B. FROM 1820 TO 1870',
    place       VARCHAR(500) NULL COMMENT 'DATA.EVEN.PLAC – Gebiet (Text)',
    sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE CASCADE,
    INDEX idx_source (source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Orte: hierarchisch (Oberort → Unterorte), gemeinsam für alle Stammbäume;
-- Ereignisse verweisen per place_id (siehe backend/lib/PlaceIndex.php)
CREATE TABLE places (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    parent_id   INT UNSIGNED  NULL,
    name        VARCHAR(200)  NOT NULL COMMENT 'Name auf dieser Ebene',
    name_language VARCHAR(40) NULL     COMMENT 'Sprache des Namens (NAME.LANG, BCP 47, z. B. de)',
    name_date   VARCHAR(100)  NULL     COMMENT 'Gültigkeit des Namens (NAME.DATE)',
    full_name   VARCHAR(1000) NOT NULL DEFAULT '' COMMENT 'ganze Ortsangabe, vom Kleinsten zum Größten',
    place_type  VARCHAR(60)   NULL     COMMENT 'z. B. Ort, Gemeinde, Landkreis, Land',
    type_date   VARCHAR(100)  NULL     COMMENT 'Gültigkeit der Ortsart (TYPE.DATE)',
    religion    VARCHAR(120)  NULL     COMMENT 'Konfession (RELI), z. B. katholisch',
    latitude    DECIMAL(9,6)  NULL     COMMENT 'MAP.LATI, Grad (Nord positiv)',
    longitude   DECIMAL(9,6)  NULL     COMMENT 'MAP.LONG, Grad (Ost positiv)',
    gov_id      VARCHAR(60)   NULL     COMMENT 'Kennung im GOV (gov.genealogy.net)',
    wikidata_id VARCHAR(20)   NULL     COMMENT 'Wikidata-Objekt, z. B. Q505961',
    notes       TEXT          NULL,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (parent_id) REFERENCES places(id) ON DELETE CASCADE,
    INDEX idx_name (name(50)),
    INDEX idx_full_name (full_name(100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE place_names (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    place_id    INT UNSIGNED NOT NULL,
    name        VARCHAR(200) NOT NULL,
    language    VARCHAR(40)  NULL COMMENT 'Sprache, z. B. de, pl, cs, la',
    variant     VARCHAR(4)   NULL COMMENT 'ROMN = Umschrift in lateinische Schrift, FONE = Lautschrift; NULL = anderer Name',
    method      VARCHAR(120) NULL COMMENT 'Verfahren der Umschrift (TYPE), z. B. pinyin',
    date_period VARCHAR(100) NULL COMMENT 'Gültigkeit als GEDCOM-Datum, z. B. BEF 1945, FROM 1772 TO 1920',
    sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE CASCADE,
    INDEX idx_place (place_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pfarreien: ein Ort ist (ggf. zeitweise) in eine Pfarrei eingepfarrt – getrennt von der politischen
-- Hierarchie (parent_id), die Pfarrei ist selbst ein Ort. Siehe backend/lib/Parishes.php.
CREATE TABLE place_parishes (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Weitere Zugehörigkeiten eines Orts (GEDCOM-L _LOC._LOC): übergeordnete Orte mit Art und Zeitraum, neben dem
-- Oberort der Ortsliste (parent_id). Kirchliche Zugehörigkeit nach Jahren steht in place_parishes.
CREATE TABLE place_jurisdictions (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    place_id    INT UNSIGNED NOT NULL,
    parent_id   INT UNSIGNED NOT NULL COMMENT 'übergeordneter Ort',
    kind        VARCHAR(4)   NOT NULL DEFAULT 'POLI' COMMENT 'POLI politisch, RELI kirchlich, GEOG geographisch, CULT kulturell',
    date_period VARCHAR(100) NULL     COMMENT 'Zeitraum als GEDCOM-Datum, z. B. FROM 1818 TO 1920',
    sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (place_id)  REFERENCES places(id) ON DELETE CASCADE,
    FOREIGN KEY (parent_id) REFERENCES places(id) ON DELETE CASCADE,
    INDEX idx_place (place_id),
    INDEX idx_parent (parent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Weitere Angaben zu einem Ort (GEDCOM-L _LOC): frühere/weitere Ortsarten, Postleitzahlen, Kennzahlen,
-- amtliche Kennungen, Abkürzungen von Namen, Ereignisse
CREATE TABLE place_facts (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    place_id      INT UNSIGNED NOT NULL,
    place_name_id INT UNSIGNED NULL COMMENT 'nur ABBR: Abkürzung dieses anderen Namens (NULL = des Hauptnamens)',
    fact          VARCHAR(4)   NOT NULL COMMENT 'TYPE frühere/weitere Ortsart, POST Postleitzahl, DMGD Kennzahl, AIDN amtliche Kennung, ABBR Abkürzung, EVEN Ereignis',
    value         VARCHAR(250) NULL,
    kind          VARCHAR(120) NULL COMMENT 'TYPE der Angabe, z. B. Einwohner, Fläche, ISO 3166-1, Gemeindeschlüssel',
    date_period   VARCHAR(100) NULL,
    notes         TEXT         NULL,
    sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (place_id)      REFERENCES places(id)      ON DELETE CASCADE,
    FOREIGN KEY (place_name_id) REFERENCES place_names(id) ON DELETE CASCADE,
    INDEX idx_place (place_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Quellen werden vor den Orten angelegt
ALTER TABLE sources ADD CONSTRAINT fk_sources_parish FOREIGN KEY (parish_id) REFERENCES places(id) ON DELETE SET NULL;

-- Individual events (GEDCOM INDI events: BIRT, DEAT, BURI, BAPM, ...)
CREATE TABLE person_events (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    person_id   INT UNSIGNED NOT NULL,
    event_type  VARCHAR(10)  NOT NULL DEFAULT 'EVEN' COMMENT 'GEDCOM tag: BIRT, DEAT, BURI …',
    event_date  VARCHAR(100) NULL                    COMMENT 'GEDCOM date string',
    date_sort   INT          NULL COMMENT 'Sortierschlüssel des Datums (GedcomDate::sortKey), NULL = ohne Jahr',
    year_from   SMALLINT     NULL COMMENT 'frühestes mögliche Jahr (0 = offen), NULL = nicht auswertbar',
    year_to     SMALLINT     NULL COMMENT 'spätestes mögliche Jahr (9999 = offen)',
    place_id    INT UNSIGNED NULL                    COMMENT 'PLAC → places',
    event_value      TEXT         NULL COMMENT 'Wert bei Merkmalen (OCCU: Bäcker) bzw. Beschreibung bei EVEN',
    event_descriptor VARCHAR(120) NULL COMMENT 'TYPE – genauere Art (z. B. bei EVEN, FACT, IDNO)',
    age              VARCHAR(30)  NULL COMMENT 'AGE – Alter zum Zeitpunkt',
    cause            VARCHAR(250) NULL COMMENT 'CAUS – Ursache (z. B. Todesursache)',
    agency           VARCHAR(250) NULL COMMENT 'AGNC – zuständige Stelle (Pfarramt, Standesamt …)',
    religion         VARCHAR(120) NULL COMMENT 'RELI – Konfession, unter der das Ereignis stattfand',
    event_time       VARCHAR(20)  NULL COMMENT 'DATE.TIME – Uhrzeit (hh:mm[:ss])',
    notes            TEXT         NULL COMMENT 'NOTE zum Ereignis',
    address          TEXT         NULL COMMENT 'ADDR – Anschrift (Zeilen)',
    postal_code      VARCHAR(20)  NULL COMMENT 'ADDR.POST',
    city             VARCHAR(120) NULL COMMENT 'ADDR.CITY',
    state            VARCHAR(120) NULL COMMENT 'ADDR.STAE – Bundesland, Kanton …',
    country          VARCHAR(120) NULL COMMENT 'ADDR.CTRY',
    phone            VARCHAR(250) NULL COMMENT 'PHON (mehrere je Zeile)',
    email            VARCHAR(250) NULL COMMENT 'EMAIL (mehrere je Zeile)',
    fax              VARCHAR(250) NULL COMMENT 'FAX (mehrere je Zeile)',
    website          VARCHAR(500) NULL COMMENT 'WWW (mehrere je Zeile)',
    restriction      VARCHAR(40)  NULL COMMENT 'RESN: CONFIDENTIAL, LOCKED, PRIVACY',
    temple           VARCHAR(20)  NULL COMMENT 'TEMP – Tempelkürzel (LDS)',
    ordinance_status VARCHAR(30)  NULL COMMENT 'STAT – Status der Verordnung (LDS)',
    status_date      VARCHAR(100) NULL COMMENT 'STAT.DATE – seit wann der Status gilt',
    famc_id     INT UNSIGNED NULL COMMENT 'FAMC – Familie des Ereignisses: Eltern (Geburt, Taufe), Adoptiveltern (ADOP), Siegelung (SLGC)',
    adopted_by  VARCHAR(4)   NULL COMMENT 'ADOP.FAMC.ADOP – HUSB, WIFE, BOTH',
    sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (person_id) REFERENCES persons(id) ON DELETE CASCADE,
    FOREIGN KEY (place_id)  REFERENCES places(id)  ON DELETE SET NULL,
    INDEX idx_person_event (person_id, event_type),
    INDEX idx_person_sort  (person_id, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Associated persons on individual events (GEDCOM 7.0 ASSO / ROLE)
CREATE TABLE event_associations (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_id    INT UNSIGNED NOT NULL,
    person_id   INT UNSIGNED NULL     COMMENT 'NULL: nur der Name ist bekannt (name)',
    name        VARCHAR(250) NULL     COMMENT 'Beteiligte ohne Person im Stammbaum (_WITN, _GODP; 7.0 ASSO @VOID@ + PHRASE)',
    role        VARCHAR(20)  NULL     COMMENT 'GEDCOM 7.0 ROLE enumeration',
    role_phrase VARCHAR(200) NULL     COMMENT 'GEDCOM 7.0 PHRASE (free text for OTHER)',
    notes       TEXT         NULL     COMMENT 'ASSO.NOTE',
    sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (event_id)  REFERENCES person_events(id) ON DELETE CASCADE,
    FOREIGN KEY (person_id) REFERENCES persons(id)       ON DELETE CASCADE,
    INDEX idx_event  (event_id),
    INDEX idx_person (person_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- GEDCOM FAM record: family unit (parents + children)
CREATE TABLE families (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tree_id    INT UNSIGNED NOT NULL,
    notes      TEXT NULL,
    restriction VARCHAR(40) NULL COMMENT 'RESN: CONFIDENTIAL, LOCKED, PRIVACY',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE,
    INDEX idx_tree (tree_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- person_events steht vor families: die Familie eines Ereignisses (FAMC) daher erst hier
ALTER TABLE person_events ADD CONSTRAINT fk_events_famc FOREIGN KEY (famc_id) REFERENCES families(id) ON DELETE SET NULL;

-- Family membership: HUSB, WIFE, CHIL (GEDCOM FAM member roles)
CREATE TABLE family_members (
    id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    family_id INT UNSIGNED NOT NULL,
    person_id INT UNSIGNED NOT NULL,
    role      VARCHAR(10)  NOT NULL COMMENT 'GEDCOM: HUSB, WIFE, CHIL',
    pedigree  VARCHAR(10)  NULL     COMMENT 'PEDI bei Kindern: BIRTH, ADOPTED, FOSTER, SEALED, OTHER',
    notes     TEXT         NULL     COMMENT 'FAMC.NOTE bzw. FAMS.NOTE',
    FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
    FOREIGN KEY (person_id) REFERENCES persons(id)  ON DELETE CASCADE,
    UNIQUE KEY uq_person_family_role (person_id, family_id, role),
    INDEX idx_family (family_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Source citations on individual events
CREATE TABLE event_citations (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_id      INT UNSIGNED NOT NULL,
    source_id     INT UNSIGNED NULL COMMENT 'FK → sources',
    page          VARCHAR(250) NULL COMMENT 'GEDCOM PAGE',
    transcription TEXT         NULL COMMENT 'GEDCOM DATA.TEXT',
    entry_date    VARCHAR(100) NULL COMMENT 'DATA.DATE – Datum des Eintrags in der Quelle',
    cited_event   VARCHAR(120) NULL COMMENT 'EVEN – Ereignis, für das die Quelle angelegt wurde',
    cited_role    VARCHAR(120) NULL COMMENT 'EVEN.ROLE – Rolle der Person darin (Kürzel oder Freitext)',
    notes         TEXT         NULL COMMENT 'NOTE zur Quellenangabe',
    url           VARCHAR(500) NULL,
    quality       TINYINT UNSIGNED NULL COMMENT 'QUAY – Verlässlichkeit 0–3',
    sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (event_id)  REFERENCES person_events(id) ON DELETE CASCADE,
    FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE SET NULL,
    INDEX idx_event (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Familienereignisse (GEDCOM FAM events: MARR, DIV, ENGA …)
CREATE TABLE family_events (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    family_id   INT UNSIGNED NOT NULL,
    event_type  VARCHAR(10)  NOT NULL DEFAULT 'EVEN' COMMENT 'GEDCOM tag: MARR, DIV, ENGA …',
    event_date  VARCHAR(100) NULL                    COMMENT 'GEDCOM date string',
    date_sort   INT          NULL COMMENT 'Sortierschlüssel des Datums (GedcomDate::sortKey), NULL = ohne Jahr',
    year_from   SMALLINT     NULL COMMENT 'frühestes mögliche Jahr (0 = offen), NULL = nicht auswertbar',
    year_to     SMALLINT     NULL COMMENT 'spätestes mögliche Jahr (9999 = offen)',
    place_id    INT UNSIGNED NULL                    COMMENT 'PLAC → places',
    event_value      TEXT         NULL COMMENT 'Beschreibung bei EVEN',
    event_descriptor VARCHAR(120) NULL COMMENT 'TYPE – genauere Art',
    husb_age         VARCHAR(30)  NULL COMMENT 'HUSB.AGE – Alter des Mannes',
    wife_age         VARCHAR(30)  NULL COMMENT 'WIFE.AGE – Alter der Frau',
    cause            VARCHAR(250) NULL COMMENT 'CAUS – Ursache',
    agency           VARCHAR(250) NULL COMMENT 'AGNC – zuständige Stelle',
    religion         VARCHAR(120) NULL COMMENT 'RELI – Konfession, unter der das Ereignis stattfand',
    event_time       VARCHAR(20)  NULL COMMENT 'DATE.TIME – Uhrzeit (hh:mm[:ss])',
    notes            TEXT         NULL COMMENT 'NOTE zum Ereignis',
    address          TEXT         NULL COMMENT 'ADDR – Anschrift (Zeilen)',
    postal_code      VARCHAR(20)  NULL COMMENT 'ADDR.POST',
    city             VARCHAR(120) NULL COMMENT 'ADDR.CITY',
    state            VARCHAR(120) NULL COMMENT 'ADDR.STAE – Bundesland, Kanton …',
    country          VARCHAR(120) NULL COMMENT 'ADDR.CTRY',
    phone            VARCHAR(250) NULL COMMENT 'PHON (mehrere je Zeile)',
    email            VARCHAR(250) NULL COMMENT 'EMAIL (mehrere je Zeile)',
    fax              VARCHAR(250) NULL COMMENT 'FAX (mehrere je Zeile)',
    website          VARCHAR(500) NULL COMMENT 'WWW (mehrere je Zeile)',
    restriction      VARCHAR(40)  NULL COMMENT 'RESN: CONFIDENTIAL, LOCKED, PRIVACY',
    temple           VARCHAR(20)  NULL COMMENT 'TEMP – Tempelkürzel (LDS)',
    ordinance_status VARCHAR(30)  NULL COMMENT 'STAT – Status der Verordnung (LDS)',
    status_date      VARCHAR(100) NULL COMMENT 'STAT.DATE – seit wann der Status gilt',
    sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
    FOREIGN KEY (place_id)  REFERENCES places(id)   ON DELETE SET NULL,
    INDEX idx_family_event (family_id, event_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE family_event_citations (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_id      INT UNSIGNED NOT NULL,
    source_id     INT UNSIGNED NULL COMMENT 'FK → sources',
    page          VARCHAR(250) NULL COMMENT 'GEDCOM PAGE',
    transcription TEXT         NULL COMMENT 'GEDCOM DATA.TEXT',
    entry_date    VARCHAR(100) NULL COMMENT 'DATA.DATE – Datum des Eintrags in der Quelle',
    cited_event   VARCHAR(120) NULL COMMENT 'EVEN – Ereignis, für das die Quelle angelegt wurde',
    cited_role    VARCHAR(120) NULL COMMENT 'EVEN.ROLE – Rolle der Person darin (Kürzel oder Freitext)',
    notes         TEXT         NULL COMMENT 'NOTE zur Quellenangabe',
    url           VARCHAR(500) NULL,
    quality       TINYINT UNSIGNED NULL COMMENT 'QUAY – Verlässlichkeit 0–3',
    sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (event_id)  REFERENCES family_events(id) ON DELETE CASCADE,
    FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE SET NULL,
    INDEX idx_event (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Quellenangaben direkt an einer Familie (GEDCOM FAM.SOUR)
CREATE TABLE family_citations (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    family_id     INT UNSIGNED NOT NULL,
    source_id     INT UNSIGNED NULL COMMENT 'FK → sources',
    page          VARCHAR(250) NULL COMMENT 'GEDCOM PAGE',
    transcription TEXT         NULL COMMENT 'GEDCOM DATA.TEXT',
    entry_date    VARCHAR(100) NULL COMMENT 'DATA.DATE – Datum des Eintrags in der Quelle',
    cited_event   VARCHAR(120) NULL COMMENT 'EVEN – Ereignis, für das die Quelle angelegt wurde',
    cited_role    VARCHAR(120) NULL COMMENT 'EVEN.ROLE – Rolle der Person darin (Kürzel oder Freitext)',
    notes         TEXT         NULL COMMENT 'NOTE zur Quellenangabe',
    url           VARCHAR(500) NULL,
    quality       TINYINT UNSIGNED NULL COMMENT 'QUAY – Verlässlichkeit 0–3',
    sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
    FOREIGN KEY (source_id) REFERENCES sources(id)  ON DELETE SET NULL,
    INDEX idx_family (family_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Quellenangaben direkt an einer Person (GEDCOM INDI.SOUR)
CREATE TABLE person_citations (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    person_id     INT UNSIGNED NOT NULL,
    source_id     INT UNSIGNED NULL COMMENT 'FK → sources',
    page          VARCHAR(250) NULL COMMENT 'GEDCOM PAGE',
    transcription TEXT         NULL COMMENT 'GEDCOM DATA.TEXT',
    entry_date    VARCHAR(100) NULL COMMENT 'DATA.DATE – Datum des Eintrags in der Quelle',
    cited_event   VARCHAR(120) NULL COMMENT 'EVEN – Ereignis, für das die Quelle angelegt wurde',
    cited_role    VARCHAR(120) NULL COMMENT 'EVEN.ROLE – Rolle der Person darin (Kürzel oder Freitext)',
    notes         TEXT         NULL COMMENT 'NOTE zur Quellenangabe',
    url           VARCHAR(500) NULL,
    quality       TINYINT UNSIGNED NULL COMMENT 'QUAY – Verlässlichkeit 0–3',
    sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (person_id) REFERENCES persons(id) ON DELETE CASCADE,
    FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE SET NULL,
    INDEX idx_person (person_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Quellenangaben zu anderen Namen eines Orts. Orte gelten für alle Stammbäume, Quellen gehören zu einem:
-- jede Angabe hält ihren Stammbaum fest und ist nur dort zu sehen.
CREATE TABLE place_name_citations (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    place_name_id INT UNSIGNED NOT NULL,
    tree_id       INT UNSIGNED NOT NULL COMMENT 'Stammbaum, zu dem die Quelle gehört',
    source_id     INT UNSIGNED NULL,
    page          VARCHAR(250) NULL,
    transcription TEXT         NULL,
    entry_date    VARCHAR(100) NULL COMMENT 'DATA.DATE – Datum des Eintrags in der Quelle',
    cited_event   VARCHAR(120) NULL COMMENT 'EVEN – Ereignis, für das die Quelle angelegt wurde',
    cited_role    VARCHAR(120) NULL COMMENT 'EVEN.ROLE – Rolle der Person darin (Kürzel oder Freitext)',
    notes         TEXT         NULL COMMENT 'NOTE zur Quellenangabe',
    url           VARCHAR(500) NULL,
    quality       TINYINT UNSIGNED NULL COMMENT 'GEDCOM QUAY 0–3',
    sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (place_name_id) REFERENCES place_names(id) ON DELETE CASCADE,
    FOREIGN KEY (tree_id)       REFERENCES trees(id)       ON DELETE CASCADE,
    FOREIGN KEY (source_id)     REFERENCES sources(id)     ON DELETE SET NULL,
    INDEX idx_name_tree (place_name_id, tree_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Quellenangaben zu einem Ort, seinem Hauptnamen, seiner Art, einer Angabe (place_facts) oder einer
-- Zugehörigkeit (place_jurisdictions) – je Stammbaum wie place_name_citations
CREATE TABLE place_citations (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    place_id        INT UNSIGNED NOT NULL,
    tree_id         INT UNSIGNED NOT NULL COMMENT 'Stammbaum, zu dem die Quelle gehört',
    part            VARCHAR(5)   NOT NULL DEFAULT 'PLACE' COMMENT 'PLACE Ort, NAME Hauptname, TYPE Ortsart, FACT Angabe, JURIS Zugehörigkeit',
    fact_id         INT UNSIGNED NULL,
    jurisdiction_id INT UNSIGNED NULL,
    source_id       INT UNSIGNED NULL,
    page            VARCHAR(250) NULL,
    transcription   TEXT         NULL,
    entry_date      VARCHAR(100) NULL COMMENT 'DATA.DATE – Datum des Eintrags in der Quelle',
    cited_event     VARCHAR(120) NULL COMMENT 'EVEN – Ereignis, für das die Quelle angelegt wurde',
    cited_role      VARCHAR(120) NULL COMMENT 'EVEN.ROLE',
    notes           TEXT         NULL COMMENT 'NOTE zur Quellenangabe',
    url             VARCHAR(500) NULL,
    quality         TINYINT UNSIGNED NULL COMMENT 'GEDCOM QUAY 0–3',
    sort_order      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (place_id)        REFERENCES places(id)              ON DELETE CASCADE,
    FOREIGN KEY (tree_id)         REFERENCES trees(id)               ON DELETE CASCADE,
    FOREIGN KEY (fact_id)         REFERENCES place_facts(id)         ON DELETE CASCADE,
    FOREIGN KEY (jurisdiction_id) REFERENCES place_jurisdictions(id) ON DELETE CASCADE,
    FOREIGN KEY (source_id)       REFERENCES sources(id)             ON DELETE SET NULL,
    INDEX idx_place_tree (place_id, tree_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Quellenangaben zu einem Namen (GEDCOM NAME.SOUR)
CREATE TABLE person_name_citations (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name_id       INT UNSIGNED NOT NULL,
    source_id     INT UNSIGNED NULL COMMENT 'FK → sources',
    page          VARCHAR(250) NULL COMMENT 'GEDCOM PAGE',
    transcription TEXT         NULL COMMENT 'GEDCOM DATA.TEXT',
    entry_date    VARCHAR(100) NULL COMMENT 'DATA.DATE – Datum des Eintrags in der Quelle',
    cited_event   VARCHAR(120) NULL COMMENT 'EVEN – Ereignis, für das die Quelle angelegt wurde',
    cited_role    VARCHAR(120) NULL COMMENT 'EVEN.ROLE – Rolle der Person darin (Kürzel oder Freitext)',
    notes         TEXT         NULL COMMENT 'NOTE zur Quellenangabe',
    url           VARCHAR(500) NULL,
    quality       TINYINT UNSIGNED NULL COMMENT 'QUAY – Verlässlichkeit 0–3',
    sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (name_id)   REFERENCES person_names(id) ON DELETE CASCADE,
    FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE SET NULL,
    INDEX idx_name (name_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mediathek (GEDCOM OBJE): Dateien liegen im Dateisystem (MEDIA_DIR, Standard data/media/<Baum>/)
CREATE TABLE media (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tree_id       INT UNSIGNED NOT NULL,
    title         VARCHAR(300) NULL     COMMENT 'TITL',
    file_name     VARCHAR(100) NULL     COMMENT 'Dateiname im Medienordner des Baums; NULL = Datei fehlt (siehe file_ref)',
    original_name VARCHAR(255) NULL     COMMENT 'ursprünglicher Dateiname (Upload bzw. FILE)',
    file_ref      VARCHAR(1000) NULL    COMMENT 'FILE aus GEDCOM (Pfad oder URL), solange die Datei fehlt',
    mime_type     VARCHAR(100) NOT NULL DEFAULT 'application/octet-stream',
    media_type    VARCHAR(30)  NULL     COMMENT 'FILE.FORM.TYPE / MEDI – Art des Mediums (PHOTO, BOOK …)',
    file_size     BIGINT UNSIGNED NOT NULL DEFAULT 0,
    width         INT UNSIGNED NULL,
    height        INT UNSIGNED NULL,
    checksum      CHAR(40)     NULL     COMMENT 'SHA-1 des Inhalts (gleiche Datei nur einmal je Baum); NULL ohne Datei',
    media_date    VARCHAR(100) NULL     COMMENT 'Aufnahmedatum als GEDCOM-Datum',
    notes         TEXT         NULL     COMMENT 'NOTE',
    file_regions  TEXT         NULL     COMMENT 'In der Datei markierte Personen (XMP-Regionen) als JSON; NULL = noch nicht gelesen',
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE,
    INDEX idx_checksum (tree_id, checksum)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Weitere Dateien eines Mediums (GEDCOM: zweites und jedes weitere FILE im OBJE)
CREATE TABLE media_files (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    media_id      INT UNSIGNED NOT NULL,
    title         VARCHAR(300)  NULL COMMENT 'FILE.TITL',
    file_name     VARCHAR(100)  NULL COMMENT 'Dateiname im Medienordner des Baums; NULL = Datei fehlt (siehe file_ref)',
    original_name VARCHAR(255)  NULL COMMENT 'ursprünglicher Dateiname (Upload bzw. FILE)',
    file_ref      VARCHAR(1000) NULL COMMENT 'FILE aus GEDCOM (Pfad oder URL), solange die Datei fehlt',
    mime_type     VARCHAR(100)  NOT NULL DEFAULT 'application/octet-stream',
    media_type    VARCHAR(30)   NULL COMMENT 'FILE.FORM.TYPE / MEDI',
    file_size     BIGINT UNSIGNED NOT NULL DEFAULT 0,
    width         INT UNSIGNED  NULL,
    height        INT UNSIGNED  NULL,
    checksum      CHAR(40)      NULL COMMENT 'SHA-1 des Inhalts; NULL ohne Datei',
    sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE,
    INDEX idx_media (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Quellenangaben zu einem Medium (OBJE.SOUR)
CREATE TABLE media_citations (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    media_id      INT UNSIGNED NOT NULL,
    source_id     INT UNSIGNED NULL COMMENT 'FK → sources',
    page          VARCHAR(250) NULL COMMENT 'GEDCOM PAGE',
    transcription TEXT         NULL COMMENT 'GEDCOM DATA.TEXT',
    entry_date    VARCHAR(100) NULL COMMENT 'DATA.DATE – Datum des Eintrags in der Quelle',
    cited_event   VARCHAR(120) NULL COMMENT 'EVEN – Ereignis, für das die Quelle angelegt wurde',
    cited_role    VARCHAR(120) NULL COMMENT 'EVEN.ROLE',
    notes         TEXT         NULL COMMENT 'NOTE zur Quellenangabe',
    url           VARCHAR(500) NULL,
    quality       TINYINT UNSIGNED NULL COMMENT 'QUAY – Verlässlichkeit 0–3',
    sort_order    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (media_id)  REFERENCES media(id)   ON DELETE CASCADE,
    FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE SET NULL,
    INDEX idx_media (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kennungen von Familien, Quellen, Archiven und Medien (REFN mit TYPE, UID/_UID, GEDCOM 7 EXID mit TYPE);
-- bei Personen sind es Kennnummern (IDNO-Ereignisse)
CREATE TABLE family_identifiers (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    family_id  INT UNSIGNED NOT NULL,
    kind       VARCHAR(10)  NOT NULL COMMENT 'REFN, UID oder EXID',
    value      VARCHAR(250) NOT NULL,
    type       VARCHAR(250) NULL     COMMENT 'REFN.TYPE bzw. EXID.TYPE (URI)',
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
    INDEX idx_owner (family_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE source_identifiers (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_id  INT UNSIGNED NOT NULL,
    kind       VARCHAR(10)  NOT NULL COMMENT 'REFN, UID oder EXID',
    value      VARCHAR(250) NOT NULL,
    type       VARCHAR(250) NULL     COMMENT 'REFN.TYPE bzw. EXID.TYPE (URI)',
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE CASCADE,
    INDEX idx_owner (source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE repository_identifiers (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    repository_id INT UNSIGNED NOT NULL,
    kind       VARCHAR(10)  NOT NULL COMMENT 'REFN, UID oder EXID',
    value      VARCHAR(250) NOT NULL,
    type       VARCHAR(250) NULL     COMMENT 'REFN.TYPE bzw. EXID.TYPE (URI)',
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (repository_id) REFERENCES repositories(id) ON DELETE CASCADE,
    INDEX idx_owner (repository_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE media_identifiers (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    media_id   INT UNSIGNED NOT NULL,
    kind       VARCHAR(10)  NOT NULL COMMENT 'REFN, UID oder EXID',
    value      VARCHAR(250) NOT NULL,
    type       VARCHAR(250) NULL     COMMENT 'REFN.TYPE bzw. EXID.TYPE (URI)',
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE,
    INDEX idx_owner (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE person_media (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    person_id  INT UNSIGNED NOT NULL,
    media_id   INT UNSIGNED NOT NULL,
    is_primary TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Hauptbild der Person (_PRIM)',
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    -- Ausschnitt der Person auf dem Bild (Anteile 0–1 des richtig gedrehten Bilds; NULL = ganzes Bild)
    crop_left   DECIMAL(7,6) NULL COMMENT 'Ausschnitt: linker Rand als Anteil der Bildbreite (0–1)',
    crop_top    DECIMAL(7,6) NULL COMMENT 'oberer Rand als Anteil der Bildhöhe',
    crop_width  DECIMAL(7,6) NULL COMMENT 'Breite als Anteil der Bildbreite',
    crop_height DECIMAL(7,6) NULL COMMENT 'Höhe als Anteil der Bildhöhe',
    crop_shape  VARCHAR(10)  NULL COMMENT 'rect oder ellipse (nur Darstellung der Markierung)',
    FOREIGN KEY (person_id) REFERENCES persons(id) ON DELETE CASCADE,
    FOREIGN KEY (media_id)  REFERENCES media(id)   ON DELETE CASCADE,
    INDEX idx_person (person_id, is_primary),
    INDEX idx_media (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE family_media (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    family_id  INT UNSIGNED NOT NULL,
    media_id   INT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
    FOREIGN KEY (media_id)  REFERENCES media(id)    ON DELETE CASCADE,
    INDEX idx_family (family_id),
    INDEX idx_media (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE event_media (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_id   INT UNSIGNED NOT NULL COMMENT '→ person_events',
    media_id   INT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (event_id) REFERENCES person_events(id) ON DELETE CASCADE,
    FOREIGN KEY (media_id) REFERENCES media(id)         ON DELETE CASCADE,
    INDEX idx_event (event_id),
    INDEX idx_media (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE family_event_media (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_id   INT UNSIGNED NOT NULL COMMENT '→ family_events',
    media_id   INT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (event_id) REFERENCES family_events(id) ON DELETE CASCADE,
    FOREIGN KEY (media_id) REFERENCES media(id)         ON DELETE CASCADE,
    INDEX idx_event (event_id),
    INDEX idx_media (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE source_media (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_id  INT UNSIGNED NOT NULL,
    media_id   INT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE CASCADE,
    FOREIGN KEY (media_id)  REFERENCES media(id)   ON DELETE CASCADE,
    INDEX idx_source (source_id),
    INDEX idx_media (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Medien an Quellenangaben (GEDCOM SOUR.OBJE), z. B. der Scan des zitierten Kirchenbucheintrags,
-- mit dem Bereich, den die Transkription wiedergibt
CREATE TABLE person_citation_media (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    citation_id INT UNSIGNED NOT NULL COMMENT '→ person_citations',
    media_id    INT UNSIGNED NOT NULL,
    sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    -- Bereich der Transkription auf dem Bild (Anteile 0–1 des richtig gedrehten Bilds; NULL = ganzes Bild)
    crop_left   DECIMAL(7,6) NULL COMMENT 'Bereich der Transkription: linker Rand als Anteil der Bildbreite (0–1)',
    crop_top    DECIMAL(7,6) NULL COMMENT 'oberer Rand als Anteil der Bildhöhe',
    crop_width  DECIMAL(7,6) NULL COMMENT 'Breite als Anteil der Bildbreite',
    crop_height DECIMAL(7,6) NULL COMMENT 'Höhe als Anteil der Bildhöhe',
    FOREIGN KEY (citation_id) REFERENCES person_citations(id) ON DELETE CASCADE,
    FOREIGN KEY (media_id)    REFERENCES media(id) ON DELETE CASCADE,
    INDEX idx_citation (citation_id),
    INDEX idx_media (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE family_citation_media (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    citation_id INT UNSIGNED NOT NULL COMMENT '→ family_citations',
    media_id    INT UNSIGNED NOT NULL,
    sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    -- Bereich der Transkription auf dem Bild (Anteile 0–1 des richtig gedrehten Bilds; NULL = ganzes Bild)
    crop_left   DECIMAL(7,6) NULL COMMENT 'Bereich der Transkription: linker Rand als Anteil der Bildbreite (0–1)',
    crop_top    DECIMAL(7,6) NULL COMMENT 'oberer Rand als Anteil der Bildhöhe',
    crop_width  DECIMAL(7,6) NULL COMMENT 'Breite als Anteil der Bildbreite',
    crop_height DECIMAL(7,6) NULL COMMENT 'Höhe als Anteil der Bildhöhe',
    FOREIGN KEY (citation_id) REFERENCES family_citations(id) ON DELETE CASCADE,
    FOREIGN KEY (media_id)    REFERENCES media(id) ON DELETE CASCADE,
    INDEX idx_citation (citation_id),
    INDEX idx_media (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE event_citation_media (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    citation_id INT UNSIGNED NOT NULL COMMENT '→ event_citations',
    media_id    INT UNSIGNED NOT NULL,
    sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    -- Bereich der Transkription auf dem Bild (Anteile 0–1 des richtig gedrehten Bilds; NULL = ganzes Bild)
    crop_left   DECIMAL(7,6) NULL COMMENT 'Bereich der Transkription: linker Rand als Anteil der Bildbreite (0–1)',
    crop_top    DECIMAL(7,6) NULL COMMENT 'oberer Rand als Anteil der Bildhöhe',
    crop_width  DECIMAL(7,6) NULL COMMENT 'Breite als Anteil der Bildbreite',
    crop_height DECIMAL(7,6) NULL COMMENT 'Höhe als Anteil der Bildhöhe',
    FOREIGN KEY (citation_id) REFERENCES event_citations(id) ON DELETE CASCADE,
    FOREIGN KEY (media_id)    REFERENCES media(id) ON DELETE CASCADE,
    INDEX idx_citation (citation_id),
    INDEX idx_media (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE family_event_citation_media (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    citation_id INT UNSIGNED NOT NULL COMMENT '→ family_event_citations',
    media_id    INT UNSIGNED NOT NULL,
    sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    -- Bereich der Transkription auf dem Bild (Anteile 0–1 des richtig gedrehten Bilds; NULL = ganzes Bild)
    crop_left   DECIMAL(7,6) NULL COMMENT 'Bereich der Transkription: linker Rand als Anteil der Bildbreite (0–1)',
    crop_top    DECIMAL(7,6) NULL COMMENT 'oberer Rand als Anteil der Bildhöhe',
    crop_width  DECIMAL(7,6) NULL COMMENT 'Breite als Anteil der Bildbreite',
    crop_height DECIMAL(7,6) NULL COMMENT 'Höhe als Anteil der Bildhöhe',
    FOREIGN KEY (citation_id) REFERENCES family_event_citations(id) ON DELETE CASCADE,
    FOREIGN KEY (media_id)    REFERENCES media(id) ON DELETE CASCADE,
    INDEX idx_citation (citation_id),
    INDEX idx_media (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE person_name_citation_media (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    citation_id INT UNSIGNED NOT NULL COMMENT '→ person_name_citations',
    media_id    INT UNSIGNED NOT NULL,
    sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    crop_left   DECIMAL(7,6) NULL COMMENT 'Bereich der Transkription: linker Rand als Anteil der Bildbreite (0–1)',
    crop_top    DECIMAL(7,6) NULL COMMENT 'oberer Rand als Anteil der Bildhöhe',
    crop_width  DECIMAL(7,6) NULL COMMENT 'Breite als Anteil der Bildbreite',
    crop_height DECIMAL(7,6) NULL COMMENT 'Höhe als Anteil der Bildhöhe',
    FOREIGN KEY (citation_id) REFERENCES person_name_citations(id) ON DELETE CASCADE,
    FOREIGN KEY (media_id)    REFERENCES media(id) ON DELETE CASCADE,
    INDEX idx_citation (citation_id),
    INDEX idx_media (media_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verknüpfte Personen direkt an Personen (INDI.ASSO) und an Familienereignissen (Trauzeugen …)
CREATE TABLE person_associations (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    person_id    INT UNSIGNED NOT NULL COMMENT 'Person, bei der die Verknüpfung steht',
    associate_id INT UNSIGNED NOT NULL COMMENT 'verknüpfte Person (ASSO @I…@)',
    role         VARCHAR(20)  NULL     COMMENT 'GEDCOM 7.0 ROLE enumeration',
    role_phrase  VARCHAR(200) NULL     COMMENT 'PHRASE bzw. RELA-Freitext (bei OTHER)',
    notes        TEXT         NULL     COMMENT 'NOTE zur Verknüpfung',
    sort_order   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (person_id)    REFERENCES persons(id) ON DELETE CASCADE,
    FOREIGN KEY (associate_id) REFERENCES persons(id) ON DELETE CASCADE,
    INDEX idx_person (person_id),
    INDEX idx_associate (associate_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE family_event_associations (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_id    INT UNSIGNED NOT NULL COMMENT '→ family_events',
    person_id   INT UNSIGNED NULL     COMMENT 'NULL: nur der Name ist bekannt (name)',
    name        VARCHAR(250) NULL     COMMENT 'Beteiligte ohne Person im Stammbaum (_WITN, _GODP; 7.0 ASSO @VOID@ + PHRASE)',
    role        VARCHAR(20)  NULL     COMMENT 'GEDCOM 7.0 ROLE enumeration',
    role_phrase VARCHAR(200) NULL     COMMENT 'PHRASE bzw. RELA-Freitext (bei OTHER)',
    notes       TEXT         NULL     COMMENT 'ASSO.NOTE',
    sort_order  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (event_id)  REFERENCES family_events(id) ON DELETE CASCADE,
    FOREIGN KEY (person_id) REFERENCES persons(id)       ON DELETE CASCADE,
    INDEX idx_event  (event_id),
    INDEX idx_person (person_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Links einer Person (z. B. ihr Eintrag bei MyHeritage); werden nie exportiert, nur für Angemeldete sichtbar
CREATE TABLE person_links (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    person_id  INT UNSIGNED  NOT NULL,
    label      VARCHAR(120)  NULL     COMMENT 'Bezeichnung, z. B. MyHeritage',
    url        VARCHAR(1000) NOT NULL COMMENT 'http(s)-Adresse',
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (person_id) REFERENCES persons(id) ON DELETE CASCADE,
    INDEX idx_person (person_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Aufgaben an Personen und Familien (GEDCOM _TODO nach dem Entscheidungsvorschlag der Gedcom-L, backend/lib/Tasks.php)
CREATE TABLE tasks (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tree_id        INT UNSIGNED NOT NULL,
    person_id      INT UNSIGNED NULL     COMMENT 'Aufgabe an einer Person (INDI._TODO) …',
    family_id      INT UNSIGNED NULL     COMMENT '… oder an einer Familie (FAM._TODO)',
    description    VARCHAR(500) NOT NULL COMMENT 'DESC – Beschreibung (einzeilig)',
    category       VARCHAR(120) NULL     COMMENT '_CAT – Kategorie',
    priority       TINYINT UNSIGNED NULL COMMENT '_PRTY – 0 hoch … 5 mittel … 8 niedrig',
    task_type      TINYINT UNSIGNED NULL COMMENT 'TYPE – 0 Forschung, 1 Briefverkehr, 2 Sonstiges',
    status         VARCHAR(10)  NOT NULL DEFAULT 'open' COMMENT 'STAT – open, completed, auto (vom Programm erzeugt)',
    created_date   DATE         NULL     COMMENT 'DATE – angelegt',
    completed_date DATE         NULL     COMMENT '_CDATE – erledigt',
    reminder_date  DATE         NULL     COMMENT '_RDATE – Erinnerung',
    details        TEXT         NULL     COMMENT 'NOTE – Aufgabe ausführlich',
    solution       TEXT         NULL     COMMENT 'DATA – Ergebnis, Lösung',
    repository_id  INT UNSIGNED NULL     COMMENT 'REPO – Archiv, an das sich die Aufgabe richtet',
    uid            VARCHAR(100) NULL     COMMENT '_UID',
    sort_order     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (tree_id)       REFERENCES trees(id)        ON DELETE CASCADE,
    FOREIGN KEY (person_id)     REFERENCES persons(id)      ON DELETE CASCADE,
    FOREIGN KEY (family_id)     REFERENCES families(id)     ON DELETE CASCADE,
    FOREIGN KEY (repository_id) REFERENCES repositories(id) ON DELETE SET NULL,
    INDEX idx_tree (tree_id, status),
    INDEX idx_person (person_id),
    INDEX idx_family (family_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Änderungsprotokoll: jede erfolgreiche schreibende Anfrage (backend/lib/ChangeLog.php, zentral in index.php).
-- Bezeichnung und Benutzername als Schnappschuss, damit gelöschte Datensätze und Benutzer lesbar bleiben.
-- Ein Import ist ein Eintrag (Statistik in details), keine Zeile je Person.
CREATE TABLE change_log (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tree_id      INT UNSIGNED NOT NULL,
    user_id      INT UNSIGNED NULL,
    user_name    VARCHAR(120) NOT NULL,
    entity_type  VARCHAR(20)  NOT NULL COMMENT 'person, family, source, repository, place, media, tree',
    entity_id    INT UNSIGNED NULL     COMMENT 'NULL bei Sammelaktionen (z. B. unbenutzte Orte löschen)',
    entity_label VARCHAR(255) NULL,
    action       VARCHAR(30)  NOT NULL COMMENT 'Aktion der Route: store, update, destroy, addMember, commitImport …',
    details      TEXT         NULL     COMMENT 'JSON, z. B. Import-Statistik oder betroffene Person',
    created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_tree   (tree_id, id),
    INDEX idx_entity (tree_id, entity_type, entity_id, id),
    INDEX idx_user   (tree_id, user_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dublettensuche: Paare, die ein Bearbeiter als „keine Dublette“ markiert hat (backend/lib/DuplicateFinder.php).
-- Ohne Fremdschlüssel auf die Datensätze (fünf Arten); Paare gelöschter Datensätze stören nicht.
-- Orte gelten für alle Stammbäume, ihre Markierung trotzdem nur für den Baum, in dem sie gesetzt wurde.
CREATE TABLE duplicate_ignores (
    tree_id    INT UNSIGNED NOT NULL,
    kind       VARCHAR(20)  NOT NULL COMMENT 'persons, families, sources, repositories, places',
    id_a       INT UNSIGNED NOT NULL COMMENT 'kleinere ID des Paars',
    id_b       INT UNSIGNED NOT NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tree_id, kind, id_a, id_b),
    FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lesezeichen: Datensätze, die sich ein Benutzer in einem Stammbaum merkt (backend/api/BookmarkController.php).
-- Ohne Fremdschlüssel auf die Datensätze (sechs Arten); Lesezeichen gelöschter Datensätze entfallen beim Abrufen.
CREATE TABLE bookmarks (
    user_id     INT UNSIGNED NOT NULL,
    tree_id     INT UNSIGNED NOT NULL,
    entity_type VARCHAR(20)  NOT NULL COMMENT 'person, family, source, repository, place, media',
    entity_id   INT UNSIGNED NOT NULL,
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, tree_id, entity_type, entity_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Erweiterte Suche: gespeicherte Suchen je Stammbaum (backend/api/AdvancedSearchController.php).
CREATE TABLE saved_searches (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tree_id    INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NULL     COMMENT 'wer sie angelegt hat (NULL: Benutzer gelöscht)',
    name       VARCHAR(120) NOT NULL,
    kind       VARCHAR(10)  NOT NULL DEFAULT 'person' COMMENT 'person, family',
    definition TEXT         NOT NULL COMMENT 'Regeln als JSON: { match, rules: [...] }',
    shared     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = für alle Bearbeiter des Baums',
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (tree_id) REFERENCES trees(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_tree (tree_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Notizblock in der Seitenleiste: Notizen je Benutzer und Stammbaum (einzeln für alle Bearbeiter freizugeben)
CREATE TABLE user_notes (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
