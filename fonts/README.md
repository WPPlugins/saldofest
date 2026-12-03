# Schrift der Rechnungs-PDF

Die Rechnung wird mit **Liberation Sans** gesetzt, und die Schrift ist in
jede erzeugte Datei **eingebettet**.

## Warum überhaupt eine mitgelieferte Schrift

ZUGFeRD 2.5 verlangt PDF/A-3 (ISO 19005-3), und ISO 19005-3 verlangt, dass
**alle** Schriften eingebettet sind — auch die vierzehn Standardschriften, die
jeder PDF-Betrachter ohnehin kennt. FPDF benutzt ohne `AddFont()` genau diese
Standardschriften und bettet nichts ein. Die erzeugte Datei fiel damit bei
jedem PDF/A-Prüfer durch und behauptete in ihren eigenen XMP-Metadaten das
Gegenteil. In einem Steuerdokument ist das eine falsche
Konformitätsaussage.

## Warum Liberation Sans

Metrisch kompatibel zu Helvetica/Arial: Zeichenbreiten und Zeilenabstände sind
identisch, das bestehende Rechnungslayout verrutscht durch die Umstellung
nicht um einen Millimeter.

Die Lizenz ist die SIL Open Font License 1.1. Sie ist **nicht** mit der GPL
verträglich – Absatz 5 der OFL verlangt, dass die Schrift nur unter der OFL
weitergegeben wird. Das WordPress-Verzeichnis lässt OFL-Schriften trotzdem zu,
und zwar als eigenständige Dateien neben dem Code („mere aggregation“; Plugin
Team, „Font Awesome is permitted in the Plugin Repository“, 01.05.2013). So
liegt sie hier: eigene Dateien mit eigenem Lizenztext, nicht in den Quelltext
des Plugins eingebaut.

## Herkunft

| | |
|---|---|
| Schriftfamilie | Liberation Sans 2.1.5 |
| Bezugsquelle | Debian-Paket `fonts-liberation2` 2.1.5-1 (`all`) |
| Paket-URL | `http://deb.debian.org/debian/pool/main/f/fonts-liberation2/fonts-liberation2_2.1.5-1_all.deb` |
| SHA-256 des Pakets | `35ffaa54f117e633e89a5da89af235a073b34dbe582726fbf6989568f7fd9bda` |
| Lizenztext | `LICENSE-OFL-1.1.txt`, wörtlich aus `liberation-fonts-2.1.5/LICENSE` |
| Lizenz-URL | `https://github.com/liberationfonts/liberation-fonts/archive/refs/tags/2.1.5.tar.gz` |

Die Herausgeber (liberationfonts auf GitHub) veröffentlichen zur Freigabe
2.1.5 auch gebaute Schnitte (`liberation-fonts-ttf-2.1.5.tar.gz`). Bezogen
wurden die drei Dateien tatsächlich aus dem Debian-Paket oben; deshalb steht
es als Bezugsquelle hier, mit seiner Prüfsumme.

Die drei verwendeten Schnitte liegen unverändert im Quelltext des Plugins
und werden vor jeder Erzeugung gegen ihre SHA-256 geprüft:

| Datei | SHA-256 |
|---|---|
| `LiberationSans-Regular.ttf` | `8d91388f1d3604b3b8ae0e3ee2d140e50cd6122f9214514f4aca772540a4076d` |
| `LiberationSans-Bold.ttf` | `ba0e0dc3f7aca5b0afbc31e800531ee43be3aa79ae35b2ef1f6470a9547765c4` |
| `LiberationSans-Italic.ttf` | `01f559e5c501d3d5777647c6a92b3ff37a4523bcf4f3b6e97ae052af567618b1` |

## Warum die ausgelieferte Schrift anders heißt

Der Lizenzkopf sagt: „Copyright (c) 2012 Red Hat, Inc. **with Reserved Font
Name Liberation**". Absatz 3 der OFL 1.1 verbietet einer *Modified Version*,
diesen Namen zu benutzen — und Absatz 1 nennt jede Ableitung eine Modified
Version, die Bestandteile „hinzufügt, löscht oder ersetzt". Das Umschreiben
der Namenstabelle ersetzt Bestandteile, und jede in eine Rechnung eingebettete
Teilschrift löscht Glyphen. Die Schnitte sind damit eine Modified Version und
dürfen nicht „Liberation" heißen.

Der Name ist dabei nicht bloß ein Dateiname: FPDF schreibt ihn als
`/BaseFont` in **jede erzeugte Rechnung**. Die ausgelieferten Schnitte heißen
deshalb **`SfInvoiceSans`** – auch **im Schriftprogramm selbst**: Der Bau schreibt
die Namenstabelle neu (Familie, Kennung, voller Name, PostScript-Name,
bevorzugte Familie und Stil) und lässt den Markenhinweis von Red Hat weg,
weil die Schrift die Marke nicht mehr trägt. Urheber- und Lizenzeinträge der
Namenstabelle bleiben unverändert.

**Die Herkunft bleibt genannt** — hier und in `NOTICE`. Absatz 3 verlangt, den Namen nicht
zu *benutzen*, nicht die Herkunft zu verschweigen; Absatz 2 verlangt den
Urhebervermerk und den Lizenztext ohnehin, und beide liegen bei.

## Was hier liegt

`SfInvoiceSans-Regular.ttf`, `-Bold.ttf` und `-Italic.ttf`: die drei
Schnitte von Liberation Sans, **ganz** und umbenannt. Die Rechnungsseite wird
mit tFPDF gesetzt; tFPDF liest
den Schnitt und bettet je Rechnung genau die Glyphen ein, die sie braucht
(Präfix `MPDFAA+` im Dokument). Damit druckt die Rechnung jeden Buchstaben,
den die Schrift kennt – Polnisch, Tschechisch, Türkisch, Griechisch,
Kyrillisch –, und nicht nur den CP1252-Vorrat wie bis dahin. Was die Schrift
nicht kennt (chinesische Schriftzeichen, Emoji), wird zum Fragezeichen, und
der Hinweis zur Rechnung nennt es.

tFPDF kopiert die Namenstabelle des Schnitts in jede eingebettete
Teilschrift; auch dort heißt sie deshalb `SfInvoiceSans`. Zwischendateien
legt das Plugin hier keine ab (`InvoicePdf::schrift()`).

Eingebettet wird, was gebraucht wird: normal und fett immer, kursiv nur, wenn
der Händler einen Fußtext hinterlegt hat.

## Neu erzeugen

Die Schnitte entstehen beim Bau des Plugins aus den Quellschnitten oben: Ein Skript prüft zuerst
deren Prüfsummen und schreibt dann die Namenstabelle neu. Es braucht kein Werkzeug außerhalb des
Quelltexts, und das Ergebnis ist aus denselben Eingaben wiederholbar identisch; eine Probe liest die
ausgelieferten Schnitte und hält die Namen fest.
