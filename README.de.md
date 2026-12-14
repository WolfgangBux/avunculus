[![Neueste Version](https://img.shields.io/github/v/release/WolfgangBux/avunculus)](https://github.com/WolfgangBux/avunculus/releases/latest)
[![Lizenz: AGPL v3](https://img.shields.io/badge/license-AGPL--3.0--or--later-blue)](LICENSE)
[![CI](https://github.com/WolfgangBux/avunculus/actions/workflows/ci.yml/badge.svg)](https://github.com/WolfgangBux/avunculus/actions/workflows/ci.yml)

**Deutsch** · [English](README.md)

# Avunculus – gemeinsame Ahnenforschung im Web

Avunculus ist eine Webanwendung, mit der Sie Familiengeschichte erfassen, erforschen und mit anderen teilen. Sie läuft auf einem gewöhnlichen Webhosting-Paket mit PHP und MariaDB, funktioniert in jedem aktuellen Browser und tauscht Daten über GEDCOM mit anderen Genealogieprogrammen aus. Sie ist für große Stammbäume gebaut (im Einsatz mit mehr als 50.000 Personen in einem Baum) und dafür, dass mehrere Personen an denselben Daten arbeiten.

*Avunculus* ist lateinisch und heißt Onkel mütterlicherseits.

Diese Seite beschreibt Avunculus für Anwender und für alle, die es auf einem eigenen Webspace installieren. Technische Einzelheiten (Aufbau des Programms, Bauen aus dem Quelltext, Releases) stehen nur in der [englischen README](README.md#technical-architecture).

**Die wichtigsten Funktionen**

- **Mehrere Stammbäume** in einer Installation, jeder mit eigenen Personen, Familien, Quellen und Medien. Die Orte teilen sich alle Stammbäume.
- **Personen** haben mehrere Namen, Ereignisse und Merkmale (Geburt, Taufe, Beruf, Wohnort …). Dazu kommen:
  - Quellenangaben mit Seite, Transkription, Original (Scan oder Foto des Eintrags, der transkribierte Bereich markiert), Link und Bewertung der Verlässlichkeit,
  - verknüpfte Personen (Paten, Zeugen) und Medien. Ein Pate oder Zeuge, der noch nicht im Baum ist, lässt sich direkt am Ereignis anlegen, ebenso ein fehlender Vater, eine fehlende Mutter, ein Partner oder ein Kind aus den Beziehungen der Person heraus.
  - Bei den Ereignissen einer Person erscheinen auf Wunsch auch fremde Ereignisse, an denen sie beteiligt war (Pate bei der Taufe von X, Trauzeuge bei einer Hochzeit), in zeitlicher Reihenfolge und auf ihrer Karte. Eine datierte Beteiligung gilt auch als Beleg dafür, dass die Person damals lebte. Sie wird Besuchern deshalb nicht als möglicherweise lebend verborgen.
  - Eine Quellenangabe lässt sich von einem anderen Ereignis kopieren. Geburt und Taufe, Tod und Begräbnis beruhen meist auf demselben Kirchenbucheintrag, deshalb wird das zugehörige Ereignis zuerst angeboten.
  - Ein Ereignis, das bei der falschen Person eingetragen wurde, lässt sich zu einer anderen verschieben oder kopieren, mit Quellenangaben, Originalen, Medien und verknüpften Personen.
  - Alle Formulare speichern beim Tippen. Das Entfernen eines Namens, Ereignisses oder einer Quellenangabe lässt sich rückgängig machen, und das Personenformular ist vollständig mit der Tastatur bedienbar.
- **Nachnamen-Übersicht** als Einstieg in große Bäume: Nachnamen nach Anfangsbuchstaben mit Anzahl, eine Wolke der häufigsten Namen, alle Träger eines Namens und seine Stämme (die Nachkommen, die den Namen weitergeben, mit ihren Partnern). Beim Tippen in der Suche springt die Liste zum passenden Nachnamen.
- **Schnellsuche** (Strg+K) nach Personen, Familien, Orten, Quellen und Medien, von überall in der Anwendung. Name und Ort lassen sich kombinieren („Raab Hobelsberg“ findet die Raabs, die in Hobelsberg lebten). Familien findet man über die Namen beider Partner, Personen auch über ihre Nummer.
- **Erweiterte Suche** mit Filtern nach dem Vorbild von Gramps:
  - Regeln für Name, Geschlecht, Eltern sowie Ereignisse und Merkmale (Art, Jahre, Ort samt seinen Unterorten, Wert, mit oder ohne Quellenangabe),
  - „belegt durch eine Quelle“, wahlweise eine einzelne oder alle, deren Titel einen Text enthält, etwa alle Kirchenbücher einer Pfarrei,
  - Vorfahren, Nachkommen und Blutsverwandte einer Person (wahlweise mit ihren Partnern).

  Die Regeln lassen sich in Gruppen mit *alle / eine / keine* kombinieren und verschachteln. Suchen nach Familien funktionieren genauso (Familienereignisse, Zahl der Kinder, Partner, Partner aus einer Personensuche), und Personen- und Familiensuchen lassen sich verbinden. Suchen werden je Stammbaum gespeichert, privat oder für alle Bearbeiter. Sie können aufeinander aufbauen und dienen als Filter in den Personen- und Familienlisten, den Berichten und beim GEDCOM-Export. Aus dem Ergebnis lässt sich ein eigener Stammbaum machen.
- **Familien** mit Partnern, Kindern in der Reihenfolge ihrer Geburt (mit Abstammungsart, etwa Adoption), Familienereignissen und eigenen Quellenangaben.
- **Baumansicht** mit Vorfahren, Geschwistern und Nachkommen, dazu eine Karte mit den Orten und dem Lebenslauf jeder Person, auf Wunsch mit Eltern und Großeltern.
- **Fächerdiagramm** der Vorfahren, der Nachkommen oder beider (Vorfahren oben, Nachkommen unten), über 2 bis 8 Generationen, als Fächer von 180°, 270° oder 360°. Ein Klick auf eine Person rückt sie in die Mitte.
- **Beziehungsgraph** (unter *Mehr*): Personen und Familien als Graph, angeordnet mit Graphviz. Vorfahren erscheinen über alle Elternfamilien, Ahnenschwund zeigt sich daher als eine Person mit mehreren Linien und wird markiert. Die Zahl der Generationen von Vorfahren und Nachkommen ist wählbar, Seitenlinien (Geschwister, Onkel, Tanten, Cousins …) lassen sich dazunehmen, und die Richtung ist von oben oder von links. Der Graph lässt sich verschieben und zoomen und als SVG oder als Graphviz-Datei (DOT) speichern. Er zeigt höchstens 600 Personen.
- **Quellen und Archive**, mit einer Liste aller Ereignisse, die eine Quelle zitieren.
- **Ortshierarchie** (Dorf → Gemeinde → Landkreis …) mit weiteren Namen und Schreibweisen, jeweils mit eigenen Quellenangaben („Waltkirchen“, wie es in einem Kirchenbuch steht), Koordinaten, GOV-Kennungen und Abgleich mit Wikidata. Namen, die aus Wikidata übernommen werden, nennen Wikidata als Quelle. Jeder Ort zeigt eine Karte mit sich selbst und allen Unterorten, die Koordinaten haben, hebt die Orte mit Ereignissen im Baum hervor und zeichnet einen ungefähren Umriss des Gebiets. Koordinaten setzt man mit einem Klick in die Karte oder durch Ziehen der Markierung, und ein Ort ohne Unterorte zeigt seine Nachbarorte. Jeder Ort listet seine Ereignisse nach Datum, filterbar nach Art, und die Liste lässt sich in eine erweiterte Suche umwandeln. Ist kein Ort gewählt, zählt eine Übersicht die Orte ohne Koordinaten, ohne Oberort, ohne Verknüpfung mit GOV oder Wikidata und die Orte, die in diesem oder in keinem Stammbaum benutzt werden; ein Klick auf eine Zahl filtert die Liste.
- **Kirchliche Zugehörigkeit** (Pfarrei, Gemeinde, jüdische Gemeinde …): Neben seinem politischen Oberort kann ein Ort zu einer oder mehreren kirchlichen Einheiten gehören. Das kann z. B. eine katholische und eine evangelische Pfarrei sein, oder eine Zugehörigkeit nur für einen Zeitraum, wenn sie sich geändert hat. Unterorte ohne eigene Angabe erben sie vom Oberort, und Orte, die in der Ortshierarchie unter einer Pfarrei stehen, gehören zu ihr. Die Einheit ist selbst ein Ort und listet die Orte auf, die zu ihr gehören. Eine Pfarrei kann wiederum zu einem Dekanat, Bistum oder einer Landeskirche gehören. Bei der Übernahme aus Wikidata werden auch die kirchlichen Einheiten (P5607, P708) zugeordnet. Einheiten, die noch nicht in der Datenbank sind, lassen sich mit einem Klick anlegen. Quellen wie Kirchenbücher nennen ihre Einheit.
- **Lesezeichen und Notizen** in Reitern am rechten Fensterrand, die sich öffnen, wenn die Maus darüberfährt: Personen, Familien, Quellen, Archive, Orte und Medien als Lesezeichen, dazu ein Notizblock mit Überschrift und einfach formatiertem Text (fett, kursiv, Listen, Links) je Notiz. Notizen sind privat je Benutzer und Stammbaum oder für alle Bearbeiter freigegeben.
- **Dubletten zusammenführen**: Doppelt erfasste Personen, Familien, Quellen, Archive und Orte lassen sich zusammenführen. Personen und Familien werden zuerst nebeneinander gezeigt, Unterschiede sind markiert. Namen, Ereignisse, Quellenangaben, Medien, Beziehungen und Rollen in Familien wandern zum Datensatz, der bleibt; Doppeltes fällt weg.
- **Dubletten finden**: durchsucht den ganzen Baum nach Personen, Familien, Quellen, Archiven und Orten, die vermutlich doppelt erfasst sind:
  - Personen über den Namen zusammen mit Daten, Geburtsort, Eltern und Partnern. Gleichnamige Geschwister werden an ihren Geburtsdaten erkannt.
  - Familien über ihre Partner.
  - Quellen und Archive über Titel oder Namen, auch mit Tippfehlern.
  - Orte über Namen, Schreibvariante, unvollständige Ortsangaben („Grub“ neben „Grub, Nürnberger Land, …“), GOV-Kennung und Koordinaten.

  Jedes Paar lässt sich sofort vergleichen und zusammenführen oder als „keine Dublette“ markieren; dann wird es nicht mehr gemeldet.
- **Mediathek** für Fotos, Scans, PDFs, Audio und Video, verknüpft mit Personen, Familien, Ereignissen, Quellen und Quellenangaben. Medien öffnen sich in einer zoombaren Großansicht.
  - Mit dem Markierwerkzeug werden Personen auf einem Foto mit einem Rechteck oder Oval markiert. Weitere Personen lassen sich aus der Personenliste wählen und in einem Zug mit dem Foto verknüpfen. Ihr Vorschaubild zeigt dann genau diesen Ausschnitt.
  - Markierungen aus Lightroom, digiKam und anderen Programmen (XMP-Regionen) werden als Vorschlag angeboten. Markierungen aus Avunculus werden in JPEG-Dateien geschrieben, und GEDCOM 7 `CROP` wird übernommen.
  - Medien aus einer GEDCOM-Datei bleiben dort, wo sie in der Datei stehen: an einer Quellenangabe (`SOUR.OBJE`), einem Ereignis oder einer Person.
- **GEDCOM-Import** (5.5, 5.5.1, 7.0; auch ZIP/GEDZIP mit Mediendateien) in einen neuen Stammbaum oder zusammengeführt mit einem bestehenden, mit Dublettenerkennung und Zuordnung von Hand. Dateien, die zu groß zum Hochladen im Browser sind, lassen sich per FTP in den Ordner `data/import/` der Installation kopieren und von dort importieren.
- **GEDCOM-Export** als 5.5.1 (liest fast jedes Programm) oder 7.0 (Paten und Zeugen als Rollen, Bildausschnitte als `CROP`), in UTF-8, auf Wunsch mit allen Medien als ZIP- oder GEDZIP-Archiv. Browser, die es unterstützen (Chrome, Edge), fragen, wo die Datei gespeichert werden soll.
- **Verwandten-Baum**: ein neuer Stammbaum aus allen Blutsverwandten einer Person und ihren Partnern, oder aus dem Ergebnis einer erweiterten Suche.
- **Kalender**: alle Ereignisse an einem Tag, in einem Monat, einem Jahr oder an einem Ort, frei kombiniert. Das kann jeder 4., jeder August, August 1723, der 2. August 1723 oder der 2. August in allen Jahren sein. Ein Ort umfasst seine Unterorte, und die Liste lässt sich nach Geschlecht und Ereignisart filtern.
- **Statistik** mit Diagrammen, einer Karte und Wortwolken der Nachnamen, Vornamen und Orte, speicherbar als PNG oder SVG.
- **Berichte zum Drucken oder als PDF**:
  - Ahnenliste mit Kekulé-Nummern, Ahnentafel, Nachkommenbericht, Familienblatt und Personenblatt,
  - ein Familienbuch nach Art eines *Ortsfamilienbuchs* (nummerierte Familien mit Querverweisen und Namensregister),
  - Listen der Geburten, Taufen, Sterbefälle, Heiraten, Berufe und Friedhöfe.

  Paten und Zeugen erscheinen im Familienbuch, im Familienblatt und im Personenblatt. Familienbuch und Listen lassen sich auf Jahre und einen Ort beschränken, das Familienbuch auch auf einen Nachnamen. Jeder Bericht öffnet sich als Druckansicht in einem neuen Tab, und der Browser speichert ihn als PDF.
- **Benutzer und Datenschutz**: Administratoren und Bearbeiter. Besucher, die nicht angemeldet sind, sehen nur Stammbäume, die ein Administrator freigegeben hat (Stammbaum-Menü → *Öffentlich freigeben*), und darin keine lebenden Personen.
- **Änderungsprotokoll**: wer wann was geändert hat, bis auf einzelne Felder („Geburt – Datum: 1788 → ABT 1788“).
- **Verwandtschaftsrechner**: nennt, wie zwei Personen verwandt sind (Großonkel, Cousin 2. Grades, Halbschwester, Schwager, Stiefmutter, Onkel 2. Grades, Ururgroßvater …), und zeichnet den Weg über ihre nächsten gemeinsamen Vorfahren. Bei Ahnenschwund zeigt er jeden Weg, über den sie verwandt sind.
- **Fehlersuche**: findet unplausible Daten, etwa eine zu junge oder zu alte Mutter, ein Kind, das nach dem Tod eines Elternteils geboren wurde, einen Tod vor der Geburt oder eine Heirat nach dem Tod. Ungefähre Angaben (um, vor, zwischen) lösen nie Fehlalarm aus.
- Oberfläche auf **Deutsch und Englisch**, bis hinunter zur Handygröße bedienbar: Was nicht in die Menüleiste passt, wandert in ein Menü *Mehr*. Datensätze, Suchvorschläge und Menüreiter sind echte Links: Die mittlere Maustaste oder das Kontextmenü öffnet sie in einem neuen Browser-Tab.

Avunculus steht unter der GNU Affero General Public License v3 oder später. Den vollständigen Text finden Sie in [LICENSE](LICENSE).
Die Weboberfläche enthält Open-Source-Bibliotheken unter MIT-, BSD- und ISC-Lizenzen. Deren Hinweise sind in `THIRD-PARTY-LICENSES.txt` gesammelt (im Release-Archiv und verlinkt in der Fußzeile der Anwendung). Wer eine veränderte Fassung auf einem öffentlichen Server betreibt, muss nach der AGPL seinen Nutzern den Quelltext anbieten: Tragen Sie dazu Ihr Repository als `SOURCE_URL` in `frontend/src/about.js` ein.

## Erste Schritte

### Herunterladen

Laden Sie `avunculus-<version>.zip` aus dem [neuesten Release](https://github.com/WolfgangBux/avunculus/releases/latest) herunter. Dieses Archiv ist fertig zum Hochladen, es muss nichts gebaut werden.

Der grüne Knopf „Code → Download ZIP“ auf GitHub liefert dagegen den Quelltext. Daraus muss die Oberfläche erst mit Node.js gebaut werden (siehe [Building from source](README.md#building-from-source)).

### Voraussetzungen auf dem Server

| Bestandteil | Voraussetzung |
|---|---|
| Webserver | Apache mit `mod_rewrite` und erlaubten `.htaccess`-Dateien (bei den meisten Hostern Standard) |
| PHP | 8.1 bis 8.5. Empfohlen ist 8.3 oder neuer: PHP 8.1 bekommt keine Sicherheitsupdates mehr, 8.2 nur noch bis Ende 2026. |
| Datenbank | MariaDB (entwickelt mit 11.4). MySQL 8 sollte funktionieren, ist aber nicht getestet. |
| Adresse | Eine eigene (Sub-)Domain, z. B. `https://ahnen.example.de/`, oder ein Unterordner einer bestehenden Website, z. B. `https://example.de/ahnen/` |

Nötige PHP-Erweiterungen: `pdo_mysql`, `mbstring`, `gd`, `exif`, `zip`, `fileinfo`. Empfohlen: `intl` (bessere Zuordnung von Namen in anderen Schriften bei der Dublettensuche).

Ein PHP-Speicherlimit von 128 MB genügt, um eine GEDCOM-Datei mit mehr als 50.000 Personen in einen neuen Stammbaum zu importieren. Das Zusammenführen einer großen Datei mit einem großen bestehenden Baum braucht mehr. Avunculus hebt das Limit für Importe selbst an, soweit der Hoster es erlaubt.

HTTPS wird dringend empfohlen, weil beim Anmelden Passwörter übertragen werden.

Hochgeladene Dateien (GEDCOM-Dateien, Medien) werden in kleinen Stücken gesendet, die Upload-Grenzen des Hosters spielen also keine Rolle. Der Import einer GEDCOM-Datei mit Zehntausenden Personen kann aber einige Minuten dauern. Manche Hoster brechen PHP-Skripte nach 30 oder 60 Sekunden ab (`max_execution_time`). Wird ein Import abgebrochen, erhöhen Sie diese Grenze in der Verwaltung Ihres Hostings, oder importieren Sie lokal und übertragen Sie dann die Datenbank.

### Installation

1. Legen Sie in der Verwaltung Ihres Hostings eine Datenbank an und notieren Sie Name, Benutzer, Passwort und Server.
2. Öffnen Sie die Datenbank in phpMyAdmin (oder dem Gegenstück Ihres Hosters), wählen Sie **Importieren** und importieren Sie `database/schema.sql` aus dem Archiv.
3. Benennen Sie `backend/.env.example` in `backend/.env` um und tragen Sie die Zugangsdaten der Datenbank ein (siehe [Konfiguration](#konfiguration)).
4. Laden Sie den Inhalt des Archivs in den Ordner, auf den Ihre (Sub-)Domain zeigt, oder in einen neuen Unterordner Ihrer Website (z. B. `ahnen/`). Avunculus erkennt selbst, wo es installiert ist.
5. Öffnen Sie die Adresse im Browser und legen Sie das erste Administratorkonto an. Das geht nur, solange es noch keinen Benutzer gibt. Danach legen Sie oben links mit **Stammbaum wählen → Neuer Stammbaum…** einen Stammbaum an oder importieren einen mit **Stammbaum wählen → GEDCOM importieren…**.

Medien speichert Avunculus in `data/media/`. PHP braucht dort Schreibrechte; der Ordner wird beim ersten Hochladen angelegt. Große GEDCOM-Dateien oder ZIP-Archive können Sie (per FTP oder mit dem Dateimanager Ihres Hosters) in `data/import/` legen und mit **GEDCOM importieren… → Vom Webspace** importieren. Dieser Ordner wird angelegt, wenn Sie diese Möglichkeit zum ersten Mal öffnen. Wie alles unter `data/` ist er aus dem Web nie abrufbar.

Mediendateien kommen auf zwei Wegen mit einem GEDCOM-Import:

- **In einem Archiv** mit der GEDCOM-Datei: als GEDZIP-Datei (`.gdz`, GEDCOM 7) oder als gewöhnliches ZIP-Archiv, das die `.ged`-Datei und die Mediendateien enthält.
- **Im Ordner `data/import/`**: Legen Sie die GEDCOM-Datei und ihre Mediendateien (per FTP, gern auch in Unterordnern) dort ab und importieren Sie mit **Vom Webspace**. Avunculus kopiert die benötigten Mediendateien und lässt die Originale liegen. Importieren Sie von dort ein ZIP-Archiv, werden Dateien, die im Archiv fehlen, im Ordner gesucht.

Die Ordnerstruktur spielt in beiden Fällen keine Rolle. Jeder `FILE`-Pfad in der GEDCOM-Datei wird über sein Ende mit den vorhandenen Dateien abgeglichen, bis hinunter zum bloßen Dateinamen. So werden auch absolute Windows-Pfade wie `C:\Fotos\Oma.jpg` gefunden. Mediendateien selbst nach `data/media/` zu kopieren, bewirkt nichts, weil Avunculus seine Medien in der Datenbank verwaltet.

Die Datei `.htaccess` schickt jede Anfrage über `router.php`. Das liefert nur die Oberfläche und die Programmschnittstelle aus, nie `backend/.env`, Mediendateien oder Quelltext. Ist `mod_rewrite` nicht verfügbar, sperrt die `.htaccess` lieber jeden Zugriff, als etwas preiszugeben. Bis Version 1.7.0 verwendete die Umleitungsregel die Angabe `[END]`. Bei Hostern, die PHP per FastCGI über eine interne Weiterleitung ausführen, etwa Strato, liefert das für jede Adresse „404 Not Found“. Ersetzen Sie dort die Zeile `RewriteRule ^ router.php [END]` von Hand durch `RewriteRule !^router\.php$ router.php [L]`. Spätere Versionen bringen diese Regel mit.

### Konfiguration

`backend/.env`:

| Einstellung | Bedeutung | Standard |
|---|---|---|
| `DB_HOST`, `DB_PORT` | Datenbankserver (bei Hostern oft `localhost`) | `localhost`, `3306` |
| `DB_NAME` | Name der Datenbank | `avunculus` |
| `DB_USER`, `DB_PASS` | Benutzer und Passwort der Datenbank | `root`, leer |
| `MEDIA_DIR` | Ablage der Mediendateien (je Stammbaum ein Unterordner) | `data/media` im Installationsordner |
| `UPDATE_CHECK` | Einmal täglich nach neuen Versionen suchen (`0` schaltet es ab) | `1` |
| `USAGE_STATS` | Diese Installation bei der Update-Prüfung mitzählen lassen (`0` schaltet es ab, siehe [Externe Dienste](#externe-dienste)) | `1` |

Umgebungsvariablen haben, falls gesetzt, Vorrang vor `backend/.env`.

#### Name der Website

Melden Sie sich als Administrator an, öffnen Sie im Benutzermenü *Einstellungen…* und tragen Sie einen Namen für Ihre Website ein, z. B. „Familiengeschichte Müller“. Er steht neben dem Logo und als Titel im Browser-Tab. Bleibt das Feld leer, erscheint „Avunculus“.

#### Impressum und Datenschutzerklärung

Wer eine Installation betreibt, ist für ihr Impressum und ihre Datenschutzerklärung verantwortlich. Wenn Sie Avunculus öffentlich betreiben, melden Sie sich als Administrator an, öffnen Sie im Benutzermenü *Einstellungen…* und tragen Sie die Adressen Ihrer Seiten ein. Die Links erscheinen dann in der Fußzeile und im Anmeldedialog. Ein leeres Feld bedeutet: kein Link.

#### Eigene Servereinstellungen

Manche Hoster brauchen zusätzliche Einstellungen, zum Beispiel für ein PHP-Fehlerprotokoll. Tragen Sie diese in der `.htaccess` **unterhalb der Zeile `# END Avunculus`** ein: Updates ersetzen nur den Bereich zwischen `# BEGIN Avunculus` und `# END Avunculus` und lassen alles andere stehen. Reine PHP-Einstellungen (`error_log`, `memory_limit` …) können auch in eine Datei `.user.ini` im Installationsordner, wenn Ihr Hoster das unterstützt. Diese Datei liefert Avunculus nie mit und ändert sie nie.

### Aktualisieren

Avunculus sieht höchstens einmal am Tag auf GitHub nach neuen Versionen. Gibt es eine, sehen Administratoren einen Punkt an ihrem Benutzermenü und den Eintrag **Update auf … verfügbar**. Der Update-Dialog zeigt die Versionshinweise und installiert die neue Version mit einem Klick:

1. Das Release-Archiv wird heruntergeladen und mit seiner SHA-256-Prüfsumme verglichen.
2. Die Programmdateien werden ersetzt. `backend/.env`, `data/` (Ihre Mediendateien) und Ihre eigenen Einträge in der `.htaccess` bleiben erhalten, und die bisherige Version wird in `data/updates/previous/` aufbewahrt. Geht etwas schief, wird die bisherige Version wiederhergestellt.
3. Die Seite lädt neu, und Änderungen an der Datenbank, die die neue Version braucht, werden automatisch vorgenommen.

Bitte sichern Sie vor dem Update Ihre Datenbank (phpMyAdmin → **Exportieren**). Der Dialog lässt sich das bestätigen.

Für die automatische Installation muss PHP die Programmdateien ändern und Dateien herunterladen dürfen (`curl` oder `allow_url_fopen`). Geht das bei Ihrem Hoster nicht, sagt der Dialog das. Dann aktualisieren Sie von Hand: Laden Sie die neue Version herunter und laden Sie alle Dateien hoch, wobei die alten überschrieben werden. Behalten Sie Ihre `backend/.env` und `data/`, und übernehmen Sie Ihre eigenen Zeilen aus der alten `.htaccess` (unterhalb von `# END Avunculus`) in die neue. Auch in diesem Fall werden Datenbankänderungen beim nächsten Seitenaufruf automatisch vorgenommen.

Um die Update-Prüfung abzuschalten, setzen Sie `UPDATE_CHECK=0` in `backend/.env`. Um sie zu behalten, aber nicht mitgezählt zu werden, setzen Sie `USAGE_STATS=0`.

### Externe Dienste

Kartenkacheln lädt der Browser von OpenStreetMap. Der Ortsabgleich fragt Wikidata ab, und zwar nur, wenn Sie ihn benutzen. Orte verlinken auf das Geschichtliche Ortsverzeichnis GOV (gov.genealogy.net). Der Server selbst verbindet sich nur für Updates nach außen:

- **Suche nach neuen Versionen** (höchstens einmal am Tag, nur wenn ein Administrator angemeldet ist): Die Anfrage geht an die Avunculus-Homepage (`avunculus.wolfgang-baumgartner.de`), die die Antwort von GitHub weiterreicht.
  - Gesendet werden eine zufällige Kennung der Installation, die bei der ersten Prüfung entsteht, und die Versionen von Avunculus und PHP, keine Inhalte und keine Namen.
  - Die Adresse der Installation wird nur gesendet, wenn mindestens ein Stammbaum freigegeben ist (die Website ist dann ohnehin öffentlich) oder ein Administrator unter *Einstellungen…* zugestimmt hat. Lokale Adressen (localhost, IP-Adressen, Heimnetz-Namen wie `.local` oder `fritz.box`) werden nie gesendet.
  - So erfährt das Projekt, wie viele Installationen in Gebrauch sind und welche Versionen sie verwenden. Die Homepage speichert dafür keine IP-Adressen.
  - Mit `USAGE_STATS=0` geht die Prüfung stattdessen direkt an GitHub, ebenso wenn die Homepage nicht erreichbar ist. `UPDATE_CHECK=0` schaltet die Prüfung ganz ab. Der Update-Dialog zeigt, was gilt.
- **Installation eines Updates**: Das Release-Archiv wird von GitHub heruntergeladen, wenn ein Administrator es installiert.

Wie viele Webanwendungen nennt sich die Seite außerdem in einem `<meta name="generator">`-Tag (z. B. „Avunculus 1.0.4“).

## GEDCOM-Kompatibilität

- **Import**: GEDCOM 5.5, 5.5.1 und 7.0 in UTF-8, UTF-16 oder ANSI (ANSEL näherungsweise), als einfache Datei, ZIP-Archiv oder GEDZIP (`.gdz`). Aus GEDCOM 7 liest Avunculus `SNOTE`, `ASSO` mit `ROLE`/`PHRASE` (auch unter Ereignissen), `CROP`, `PHRASE` an Datumsangaben und `EXID` an Personen. Eine `EXID` an einer Person wird zur Kennnummer (`IDNO`) mit der URI als Art, ebenso die FamilySearch-Kennung `_FSFTID` und `REFN` (mit der Art *Referenznummer*); der Export schreibt sie so zurück, wie sie kamen. Bei einer Adoption (`ADOP` mit `FAMC`) wird das Kind in dieser Familie als adoptiert eingetragen, und wer adoptiert hat, steht in der Notiz des Ereignisses.
- **GEDCOM-L und verbreitete Erweiterungen**:
  - `_GOV` und `_LOC`-Ortsdatensätze: Namen mit Zeitraum und Sprache, Art, GOV-Kennung, Koordinaten, Oberorte, Notiz, `EXID` für GOV und Wikidata,
  - `_ASSO`/`RELA`, `_RUFNAME`, `_MARNM`, `_AKA`, `_FREL`/`_MREL` und `_PRIM`,
  - einige Herstellererweiterungen, etwa von MyHeritage.
- **Orte**: Die Ortshierarchie ergibt sich aus den durch Kommas getrennten Teilen von `PLAC`. `PLAC.FORM` oder `HEAD.PLAC.FORM` legen die Ortsarten fest, wenn die Zahl der Teile übereinstimmt, und Notizen an `PLAC` werden zu Ortsnotizen.
- **Was nicht übernommen wird**, steht nach dem Import in einer Liste, je Tag mit den Stellen, an denen er vorkommt (z. B. `NOTE in INDI.BIRT.SOUR`). Ohne Eintrag in der Liste entfallen nur Änderungsdaten (`CHAN`, `_UPD`), interne Satznummern (`RIN`), was der Kopf über die Datei selbst sagt (Programm, Datum, Dateiname, Zeichensatz) und Angaben, die sich aus anderen Daten ergeben (Dateiformat von Medien, Verwandte, die auch über Familien angegeben sind).
- **Export**: GEDCOM 5.5.1 (mit `_ASSO`/`RELA` und `_GOV`) oder GEDCOM 7.0 (`ASSO`/`ROLE`, `CROP`, `EXID`), auf Wunsch als ZIP oder GEDZIP mit den Mediendateien.

## Technische Einzelheiten

Aufbau des Programms, Ablauf einer Anfrage, Module, Datenbank-Migrationen, Bauen aus dem Quelltext und Releases sind in der [englischen README](README.md#technical-architecture) beschrieben.

## Mitmachen

Fehlermeldungen, Ideen und Pull Requests sind willkommen, gern auch auf Deutsch. Siehe [CONTRIBUTING.md](CONTRIBUTING.md).
