# SEO-Ampel – Kurzanleitung für die Redaktion

Die SEO-Ampel zeigt Ihnen beim Bearbeiten einer Seite, ob sie gut bei Google gefunden werden kann – und was Sie
verbessern können. Sie ersetzt keine Fachkenntnis, nimmt Ihnen aber das Nachzählen und Nachschauen ab.

## Wo finde ich die Ampel?

1. **Seiteneigenschaften → Reiter „SEO“:** Unter „Titel für Suchmaschinen“ und „Beschreibung“ stehen die Ampel, die
   Google-Vorschau und alle Prüfpunkte.
2. **Seitenmodul („Page“):** Über den Inhalten steht ein Kasten mit der Ampel und den wichtigsten offenen Punkten.
   „SEO-Details“ öffnet die Seiteneigenschaften. Haben Sie Inhalte geändert, steht dort kurz „Inhalt geändert – wird
   neu geprüft …“; der Kasten aktualisiert sich nach wenigen Sekunden von selbst.
3. **Modul „SEO-Ampel“** (links unter „Web“): alle Seiten eines Bereichs auf einen Blick. Links im Seitenbaum eine
   Seite wählen, dann sehen Sie sie und alle Unterseiten.

## Was bedeuten die Farben?

| Ampel | Symbol | Bedeutung |
|---|---|---|
| Grün | ✓ | **Gut** – keine Probleme. |
| Gelb | ! | **Verbesserungswürdig** – die Seite ist in Ordnung, kann aber besser werden. |
| Rot | ✕ | **Probleme** – mindestens drei wichtige Punkte fehlen (z. B. Beschreibung, Überschrift, zu wenig Text). |
| Grau | i | **Hinweis** – nur zur Information, zählt nicht. |

Hinter jedem Punkt steht nach dem Pfeil (→) ein konkreter Tipp, was zu tun ist.

## So gehen Sie vor

1. **Neue Seite anlegen und einmal speichern.** Erst danach kann der Inhalt geprüft werden. Die Vorschau zeigt schon
   vorher, wie das Suchergebnis aussieht. Auch **versteckte** Seiten werden geprüft – Sie können also vor dem
   Veröffentlichen nachbessern.
2. **Fokus-Keyword eintragen** (Reiter SEO): der Begriff, mit dem man die Seite finden soll, z. B. „Fernstudium
   Pflege“. Pro Seite ein eigenes Keyword – zwei Seiten mit demselben Keyword konkurrieren miteinander.
3. **Titel für Suchmaschinen** schreiben – nur nötig, wenn der Seitentitel allein nicht passt (zu kurz, zu lang oder
   nicht aussagekräftig): 30–60 Zeichen, Keyword möglichst vorn. Der Balken „Titel-Breite“ zeigt, ob
   Google den Titel abschneidet (rot = zu lang). Der Name der Website wird automatisch angehängt.
4. **Beschreibung** schreiben: 120–160 Zeichen, was finden Besucher hier und warum sollten sie klicken?
5. **Inhalte prüfen:** genau eine Hauptüberschrift (Überschrift 1), darunter Zwischenüberschriften (Überschrift 2, 3)
   ohne Ebenen zu überspringen, genug Text, jedes Bild mit Alternativtext, Links mit sprechendem Text
   („Bewerbungsfristen“ statt „hier“).
6. **Speichern.** Die Ampel aktualisiert sich schon beim Tippen; „Neu prüfen“ prüft die Seite komplett neu.

## Studiengänge, News und andere Detailseiten

Manche Seiten gibt es nur einmal im Seitenbaum, sie zeigen aber viele Datensätze – zum Beispiel ein Studiengang-Finder
oder News. Wenn die Web-Administration das eingerichtet hat, stehen diese Detailseiten im Modul **SEO-Ampel** unten
unter **„Datensatz-Detailseiten“**, jeweils mit eigener Ampel.

- Titel, Beschreibung und Text kommen aus dem **Datensatz** (z. B. dem Studiengang), nicht aus den
  Seiteneigenschaften der Plugin-Seite. Über „Datensatz bearbeiten“ kommen Sie direkt hin.
- Ein Fokus-Keyword gibt es dort nicht – es wird nur geprüft, was die fertige Seite zeigt.

## Meta-Daten in der Liste bearbeiten

1. **Web → SEO-Ampel**, im Seitenbaum den Bereich wählen.
2. In der Spalte **„Meta-Daten“** auf **„Bearbeiten“** klicken (oder per Tab hingehen und Enter). Felder ausfüllen;
   unter Titel und Beschreibung zeigt der Balken die Breite im Google-Ergebnis („zu lang“ / „zu kurz“).
3. **„Speichern“** – die Ampel der Seite wird sofort neu berechnet. Escape oder „Abbrechen“ schließt ohne Speichern.
4. **Viele Seiten auf einmal:** „CSV-Export“, Datei in Excel/LibreOffice bearbeiten (übernommen werden nur SEO-Titel,
   Meta-Beschreibung, Fokus-Keyword, noindex und die Open-Graph-Spalten; die Seiten-ID nicht ändern), dann
   „CSV-Import der Meta-Daten“ → Datei wählen → **„Vorschau der Änderungen“** prüfen → „… Änderungen übernehmen“.
   Mit „Sicherung herunterladen“ bzw. **„Import rückgängig machen“** lässt sich alles zurücknehmen.

Graue Felder dürfen Sie nicht ändern (fehlendes Recht, oder der Wert kommt aus der Standardsprache) – der Hinweis
daneben sagt, warum.

## Seite löschen oder verstecken – Weiterleitung anlegen

Eine gelöschte oder versteckte Seite hinterlässt eine Adresse, die ins Leere führt (Google und Besucher landen auf
„Seite nicht gefunden“). Danach erscheint deshalb ein Hinweis **„Adresse führt ins Leere“**.

1. **Web → SEO-Ampel → Weiterleitungen** öffnen.
2. Das vorgeschlagene **Ziel** prüfen (meist die übergeordnete Seite) – oder eine andere Seite bzw. Adresse wählen.
3. **„Weiterleitung anlegen“** klicken (301 = dauerhaft, die richtige Wahl fast immer). Passt nichts, „Verwerfen“.

Ändern oder löschen lässt sich die Weiterleitung später im Modul „Weiterleitungen“ (Site Management). Wird nur die
URL einer Seite geändert, legt TYPO3 die Weiterleitung selbst an. Dürfen Sie keine Weiterleitungen anlegen, geben Sie
den Hinweis bitte an die Web-Administration weiter.

## Weitere Keyphrasen und interne Verlinkung

- **Weitere Keyphrasen / Synonyme** (Reiter SEO, eine pro Zeile, bis zu vier): Schreibvarianten, Singular/Plural oder
  verwandte Suchbegriffe – z. B. „Fernstudium Pflege“ und „Pflegemanagement studieren“. Nicht die Hauptkeyphrase einer
  anderen Seite nehmen. Fehlt eine Keyphrase irgendwo, ist das nur ein Tipp (gelb), nie rot.
- **Interne Verlinkung** (Kasten unten im Reiter SEO): zeigt, wie viele Seiten auf diese Seite verlinken.
  **„Verwaiste Seite“** heißt: kein Inhalt verlinkt hierher – Google und Besucher finden sie schwer. Unter „Diese
  Seiten könnten hierher verlinken“ stehen Seiten, die Ihr Keyword erwähnen; dort im Text einen Link setzen (Ziel mit
  **„Link kopieren“** übernehmen). „Von dieser Seite verlinken auf“ schlägt passende Ziele für diese Seite vor.
- Im Modul **SEO-Ampel** gibt es dazu die Listen „Verwaiste Seiten“, „Detailseiten ohne Link“ und „Konkurrierende
  Seiten“ (mehrere Seiten wollen für dasselbe Keyword gefunden werden – eine davon sollte ein anderes bekommen).

## Pro-Funktionen und Lizenz

Einige Teile gehören zu **Mignuti SEO + GEO Pro**: Detailseiten aus Datensätzen, Meta-Daten in der Liste bearbeiten
(mit CSV-Import), der Weiterleitungs-Assistent und die Verlinkungs-Listen (verwaiste Seiten, Vorschläge, konkurrierende
Seiten). Die Ampel selbst, die Vorschau, das Fokus-Keyword und die weiteren Keyphrasen gibt es immer.

- Ohne Lizenz sind die Pro-Teile ausgeblendet; am Ende des Moduls steht in der Karte **„Mignuti SEO + GEO Pro –
  Lizenz“**, was dazukommt. Ihre Daten und Einstellungen bleiben dabei erhalten.
- Den Lizenzschlüssel trägt die Web-Administration ein (System-Maintainer) – ein Schlüssel gilt für SEO und GEO.
- Auf Staging- und Entwicklungssystemen sind die Pro-Funktionen ohne Schlüssel frei.

## Häufige Fragen

- **Impressum, Datenschutz, Danke-Seiten:** Dort „Seite nicht bewerten“ einschalten – sie sollen nicht ranken.
- **URL ändern?** Nur bei neuen Seiten. Bei veröffentlichten Seiten legt TYPO3 die Weiterleitung selbst an; prüfen
  Sie sie im Modul „Weiterleitungen“.
- **„Flesch-Lesbarkeit“:** misst, wie leicht ein Text zu lesen ist (0–100, höher = leichter). Kürzere Sätze und
  kürzere Wörter helfen. Fachtexte dürfen schwerer sein – Gelb ist dann in Ordnung.
- **Keyword mit Umlauten oder mehreren Wörtern:** „Füße“ findet auch „Fuesse“, „Kurs“ auch „Kurse“. Bei mehreren
  Wörtern müssen nur die wichtigen vorkommen – „Fernstudium für Pflege“ ist auch mit „Fernstudium Pflege“ erfüllt.
- **Muss alles grün sein?** Nein. Grün ist das Ziel für wichtige Seiten; Gelb ist für viele Seiten völlig in Ordnung.
- **Daten:** Die Prüfung läuft komplett auf unserem eigenen Server. Es wird nichts an Google oder andere Dienste
  geschickt.
