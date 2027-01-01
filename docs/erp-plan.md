# Worktide als ERP — Umbauplan

Stand 01.01.2027. Grundlage: Funktionsvergleich Worktide ↔ myfactory (Claude Doc vom 31.12.2026)
und der aktuelle Code von API, SPA und Portal.

Worktide bekommt den kaufmännischen Kern, der heute fehlt: Belege, Zahlungen, Lager, Einkauf und
Verkauf über Marktplätze. Die Stärken von Worktide (Projekte, Inbox/Helpdesk, KI-Agenten,
Kundenportal) bleiben unverändert. Die ERP-Teile kommen als zuschaltbare Module dazu, damit eine
Agentur nicht mit Lager und Marktplätzen hantieren muss.

---

## 1. Ausgangslage im Code

| Vorhanden | Stand | Was für das ERP fehlt |
|---|---|---|
| `Product` | Katalog mit SKU, Preis (Cent), Währung, `stockQty` (float), `externalIds`, `attributes` | Varianten, Einheiten, Steuerschlüssel, GTIN, Preislisten, Lieferantenartikel; Bestand als Feld statt als Buchung |
| `Customer` / `Contact` | CRM mit Kontakten, Portal | Debitorennummer, Zahlungsbedingungen, USt-IdNr., Liefer- und Rechnungsadressen, Lieferanten-Rolle |
| `ProjectOffer` | Betrag + Status | Positionen, PDF, Umwandlung in Auftrag |
| `Invoice` | nur lesend aus Lexoffice | eigene Rechnungen, Gutschriften, Storno, E-Rechnung |
| `ServiceSubscription` | Zyklus + `nextBillingOn` | der Lauf, der daraus Rechnungen erzeugt |
| `TimeEntry` | Zeiterfassung, Sperren, „billed“-Flag | Stundensätze, Übernahme in Rechnungen |
| `Channel` + `AdapterRegistry` + `EntitySync` + `SecretBox` | Adapter-Framework (Lexoffice, Jira, Redmine, Zabbix, Social …) mit verschlüsselten Zugangsdaten, Sync-Zuordnung und Egress-Freigabe | Adapter-Typ für Handel (Angebote, Bestellungen, Versand) |
| `EgressModule` | Freigabe ausgehender Verbindungen pro Modul | Modul `marketplace` |
| Permission-Matrix (`Capability`) | granular pro Workspace-Rolle | Rechte für Belege, Lager, Einkauf, Marktplätze |

Die Adapter-Schicht ist der wichtigste Baustein, der schon steht: Marktplatz-Anbindungen werden
als weitere Adapter gebaut, nicht als eigene Infrastruktur.

---

## 2. Architektur-Entscheidungen

### 2.1 Module pro Workspace

Neu: `WorkspaceModule` (Workspace × Modul-Code × aktiv). Module:

| Modul | Inhalt | hängt ab von |
|---|---|---|
| `sales` | Belege Verkauf (Angebot, Auftrag, Lieferschein, Rechnung, Gutschrift), Nummernkreise, PDF | – |
| `einvoice` | ZUGFeRD/XRechnung erzeugen und empfangen | `sales` |
| `payments` | offene Posten, Zahlungseingang, Bankimport, Mahnwesen | `sales` |
| `accounting_export` | DATEV-Export, Lexoffice-Übergabe | `sales` |
| `inventory` | Lagerorte, Bestandsbuchungen, Reservierungen, Chargen/Seriennummern | – |
| `purchasing` | Lieferanten, Bestellungen, Wareneingang, Bestellvorschlag | `inventory` |
| `commerce` | Marktplatz- und Shop-Anbindungen, Listings, Bestellimport | `sales`, `inventory` |
| `billing_services` | Stundensätze, Abrechnung von Zeiten und Abos | `sales` |

Ein abgeschaltetes Modul blendet Navigation und Endpunkte aus (API: 404 über einen
`ModuleGuard` im Security-Layer, nicht über Feature-Flags im Frontend allein).

### 2.2 Erweiterungs-Module für Marktplätze (eigene Pakete)

Jede Marktplatz-Anbindung ist ein **eigenes Composer-Paket** im Monorepo unter
`packages/commerce-<name>/` (Symfony-Bundle). Der Kern kennt nur Interfaces; ein Paket registriert
seinen Adapter über das Service-Tag des `AdapterRegistry`. Wer Amazon nicht braucht, installiert
das Paket nicht.

```
packages/
  commerce-kaufland/     Kaufland Seller API
  commerce-amazon/       Amazon Selling Partner API
  commerce-ebay/         eBay Sell APIs
  commerce-otto/         OTTO Market API
  commerce-shopware/     Shopware 6 Admin API
  commerce-wscommerce/   ws_commerce (TYPO3, eigenes Produkt)
```

Neues Interface im Kern, neben `SyncableAdapter`:

```php
interface CommerceAdapter
{
    public function getCode(): string;

    /** Was der Kanal kann: Listings, Bestand, Preis, Bestellungen, Versand, Retouren, Rechnungsupload. */
    public function capabilities(): CommerceCapabilities;

    /** Angebot anlegen/ändern (Produktdaten, Preis, Bestand). Kann gebündelt sein (Feeds). */
    public function pushListings(Channel $channel, array $listingChanges): ListingPushResult;

    /** Nur Bestand und Preis — der häufigste, zeitkritische Fall. */
    public function pushOffers(Channel $channel, array $offerChanges): OfferPushResult;

    /** Bestellungen seit Zeitpunkt; idempotent über die externe Bestellnummer. */
    public function pullOrders(Channel $channel, \DateTimeImmutable $since): array;

    /** Versandbestätigung mit Trackingnummer, Teilversand möglich. */
    public function confirmShipment(Channel $channel, ShipmentConfirmation $shipment): void;

    public function cancelOrderLines(Channel $channel, OrderCancellation $cancellation): void;

    /** Rechnung hochladen, wo der Marktplatz das verlangt (Amazon, Kaufland). */
    public function uploadInvoice(Channel $channel, InvoiceDocument $invoice): void;

    /** Kategorien und Pflichtattribute des Kanals für das Attribut-Mapping. */
    public function categoryTree(Channel $channel): array;
}
```

Neue Entities:

- **`ProductListing`**: Produkt (oder Variante) × Kanal. Felder: externe ID (ASIN, Kaufland-Unit-ID,
  eBay-Offer-ID), Kanal-Preis, Bestandsanteil oder Puffer, Status (Entwurf, aktiv, Fehler,
  pausiert), letzte Fehlermeldung des Kanals, Zeitpunkt des letzten Abgleichs.
- **`ChannelCategoryMapping`** / **`ChannelAttributeMapping`**: eigene Kategorie bzw. eigenes
  Attribut → Pflichtfeld des Kanals (Amazon Product Types, Kaufland-Kategorien).

Abläufe:

- **Bestand**: Jede Lagerbuchung erzeugt ein Domain-Event. Ein Messenger-Handler sammelt Änderungen
  pro Kanal (Debounce von wenigen Sekunden) und ruft `pushOffers`. Verfügbarer Bestand = Bestand −
  Reservierungen − Puffer pro Kanal. Überverkauf ist das Hauptrisiko im Marktplatzhandel; deshalb
  reserviert ein importierter Auftrag sofort.
- **Bestellungen**: Pull per Scheduler (Marktplätze ohne Webhooks) bzw. Benachrichtigung, wo es sie
  gibt (Amazon Notifications über SQS, eBay Notifications). Import erzeugt einen Verkaufsauftrag;
  die Zuordnung läuft über `EntitySync` (externe Bestellnummer), damit ein doppelter Import
  ausgeschlossen ist.
- **Versand**: Lieferschein gebucht → `confirmShipment` mit Trackingnummer.
- **Fehler** werden am Listing gespeichert und im Inbox-Muster angezeigt, nicht nur ins Log
  geschrieben.

Eigenheiten der APIs, die das Design schon berücksichtigt:

| Kanal | Authentifizierung | Besonderheit |
|---|---|---|
| Kaufland | API-Schlüssel + HMAC-Signatur pro Anfrage | Units statt Produkte; Bestellungen per Polling |
| Amazon SP-API | Login with Amazon (OAuth, Refresh-Token), Entwickler-Registrierung nötig | Listings über JSON-Feeds und Listings Items API; strenge Rate-Limits pro Endpunkt; Rechnungsupload; personenbezogene Daten nur mit Freigabe (Restricted Data Token) |
| eBay | OAuth (User Token) | Inventory API (Inventory Item → Offer → Publish), Fulfillment API |
| OTTO Market | OAuth Client Credentials | Partner-Zulassung nötig |
| Shopware 6 / ws_commerce | API-Schlüssel / OAuth | Shop als Kanal: auch Produktdaten, Medien und Kategorien |

Rate-Limits und Wiederholungen löst ein gemeinsamer HTTP-Client im Kern (Token-Bucket pro Kanal
und Endpunkt, Retry mit Backoff bei 429), damit nicht jedes Paket das selbst baut.

### 2.3 Belege

Ein **gemeinsames Belegmodell** statt einer Entity pro Belegart:

- `BusinessDocument` (Art: Angebot, Auftrag, Lieferschein, Rechnung, Gutschrift, Storno,
  Bestellung, Wareneingang), Nummer aus dem Nummernkreis, Partner, Adressen-Snapshot, Währung,
  Steuer-Zusammenfassung, Status.
- `BusinessDocumentLine`: Artikel-Snapshot (Name, SKU, Einheit), Menge, Einzelpreis, Rabatt,
  Steuerschlüssel, Bezug auf die Vorgänger-Zeile (Teillieferung, Teilrechnung).
- `NumberRange` pro Workspace und Belegart mit Muster (`RE-{YYYY}-{#####}`), lückenlos über eine
  gesperrte Zeile (`SELECT … FOR UPDATE`), nicht über Auto-Increment.
- Umwandlung Angebot → Auftrag → Lieferschein → Rechnung kopiert Zeilen mit Rückverweis; offene
  Mengen ergeben sich aus der Kette.
- **GoBD**: Eine gebuchte Rechnung ist unveränderbar. Korrekturen nur über Storno oder Gutschrift.
  Ein Hash über den Inhalt wird beim Buchen gespeichert; das PDF wird mit dem Buchen erzeugt und
  archiviert. Löschen ist für gebuchte Belege gesperrt (Voter + Doctrine-Guard, wie beim
  TimeEntry-Billed-Schutz).
- `ProjectOffer` und der Lexoffice-Import `Invoice` werden auf das Belegmodell migriert bzw. als
  Fremdbelege eingeordnet.

### 2.4 Geld, Mengen, Steuern

- Beträge in **Minor Units als BIGINT** plus Währung (wie heute), gerechnet mit `brick/money`.
  Einzelpreise brauchen mehr Stellen: `DECIMAL(19,4)`. Mengen `DECIMAL(15,4)` statt `float`
  (`Product::stockQty` wird migriert).
- Rundung pro Zeile kaufmännisch, Steuer pro Steuersatz auf die Summe (so wie ZUGFeRD es prüft).
- Steuerschlüssel pro Workspace: Satz, Land, Art (Regelsteuer, steuerfrei, Reverse-Charge,
  innergemeinschaftlich, Ausfuhr, OSS). Steuerermittlung über Lieferland und
  Partner-Eigenschaften (USt-IdNr., Unternehmer ja/nein).
- Mehrere Währungen (EUR, CHF) mit Kurs am Belegdatum; Workspace-Hauptwährung frei wählbar.
- **Länder DE, AT, CH von Anfang an.** Steuerschlüssel-Vorlagen pro Land: DE 19/7 %, AT 20/13/10 %,
  CH MWST 8,1/2,6/3,8 %. Grenzüberschreitend: innergemeinschaftliche Lieferung DE↔AT, Ausfuhr bzw.
  Einfuhr mit der Schweiz (Drittland), OSS für Endkunden in der EU. Die Steuerermittlung braucht
  deshalb von Beginn an Lieferland, Rechnungsland und den Status des Partners.

### 2.5 Lager

Bestand ist **eine Summe über Buchungen**, kein Feld:

- `Warehouse`, `StorageLocation` (optional Lagerplätze).
- `StockMovement` (append-only): Artikel/Variante, Lagerort, Menge ±, Grund (Wareneingang,
  Lieferung, Inventur, Umlagerung, Retoure), Bezug auf Beleg, Charge, Seriennummer.
- `StockLevel` als materialisierte Summe pro Artikel und Lagerort, im selben Transaktionsschritt
  gepflegt (für schnelle Abfragen und den Marktplatz-Abgleich).
- `StockReservation`: Auftrag reserviert, Lieferschein löst ein.
- Inventur als Beleg mit Zählliste und Differenzbuchung.

### 2.6 Rechnungsstellung und Finanzen

- **E-Rechnung**: Erzeugen mit `horstoeger/zugferd` (ZUGFeRD 2.x/Factur-X, XRechnung CII),
  PDF/A-3 mit eingebettetem XML; Prüfung gegen den KoSIT-Validator in der CI.
  Empfang: XML bzw. eingebettetes XML aus PDFs aus der vorhandenen Inbox (Mail-Kanäle) lesen und
  als Eingangsrechnung anlegen; der Inbound-Rule-Mechanismus leitet Rechnungsmails dorthin.
  Pflichten in Deutschland: Empfang seit 1.1.2025; Versand ab 2027 für Unternehmen über 800.000 €
  Vorjahresumsatz, ab 2028 für alle.
- **Österreich**: Rechnungsmerkmale nach § 11 UStG (AT); an Bundesdienststellen e-Rechnung im
  Format ebInterface oder über PEPPOL.
- **Schweiz**: Rechnungen mit QR-Zahlteil (Swiss QR Bill, ISO 20022; Bibliothek
  `sprain/php-swiss-qr-bill`), MWST-Nummer im Beleg, Zahlungsabgleich über die QR-Referenz im
  camt.054.
- **PDF**: Gotenberg als eigener Container (Chromium-Rendering aus Twig-Vorlagen), Vorlagen pro
  Workspace mit Logo und Fußzeile.
- **Zahlungen**: offene Posten aus gebuchten Rechnungen; Zahlungseingang manuell, über camt.053-
  Bankimport mit Zuordnungsvorschlag (Betrag, Verwendungszweck, Rechnungsnummer — Kandidat für
  einen KI-Agenten mit Freigabe durch Menschen) oder über Lexoffice. Mahnstufen mit Fristen und
  Gebühren, Mahnungen als Belege.
- **Buchhaltung: Übergabe statt eigener FiBu.** Beides, pro Workspace wählbar: DATEV-Export
  (EXTF-Buchungsstapel + Belegbilder) und Lexoffice-Übergabe (die vorhandene Anbindung schreibt dann
  Belege statt sie nur zu lesen). Für AT und CH ist DATEV nicht üblich (dort BMD/RZL bzw. Abacus,
  Bexio); der Export wird deshalb hinter einem Interface `AccountingExporter` gebaut, weitere
  Formate kommen bei Bedarf als eigene Pakete dazu. Eine eigene Finanzbuchhaltung mit Bilanz, GuV und UStVA über ELSTER ist
  bewusst nicht Teil dieses Plans (siehe Abschnitt 5).

### 2.7 Artikelattribute und Attribut-Sets (Modell wie ws_commerce)

Heute ist `Product.attributes` eine freie Liste aus Schlüssel und Text ohne Typen. Für Varianten,
Filter und die Pflichtfelder der Marktplätze reicht das nicht. Worktide übernimmt deshalb das
Attributmodell von ws_commerce, mit gleichen Codes und gleicher Struktur, damit das
ws_commerce-Modul Sets, Optionen und Variantenachsen direkt durchreichen kann.

- **`ProductAttribute`**: Code, Bezeichnung (übersetzbar), Eingabetyp (`text`, `textarea`,
  `number`, `decimal`, `boolean`, `date`, `select`, `multiselect`), Einheit, und die Schalter
  `isRequired`, `isTranslatable`, `isChannelScoped` (in ws_commerce `is_site_scoped`),
  `isFilterable`, `isSearchable`, `isSortable`, `isComparable`, `isVariantAxis`.
- **`ProductAttributeOption`**: Auswahlwerte mit übersetzten Bezeichnungen und Reihenfolge.
- **`ProductAttributeSet`** → **`ProductAttributeGroup`** (Reiter im Formular) → Attribute in
  Reihenfolge. Jedes Produkt gehört zu genau einem Set; das Set bestimmt Formular und
  Pflichtfelder.
- **Werte in festen, typisierten Tabellen** — eine pro Datentyp (`varchar`, `int`, `decimal`,
  `text`, `datetime`, `option`), ein Wert je Produkt × Attribut × Kanal × Sprache (leerer Kanal =
  Standardwert). Auswahlwerte als eigene Zeilen statt kommagetrennter IDs, damit sie indexierbar
  und zählbar sind. Ein neues Attribut ist eine neue Zeile, nie eine neue Spalte.
- **Wert pro Kanal** ersetzt „Wert pro Shop“: ein Amazon-Titel oder eine Kaufland-Beschreibung
  kann vom Standardwert abweichen.
- **Feste Spalten bleiben** für das Zeitkritische: SKU, Preis, Steuerklasse, Gewicht, Maße,
  Bestandsführung.
- **Varianten**: Elternprodukt mit Variantenachsen (`isVariantAxis`), die Variantenmatrix erzeugt
  Kinder je Kombination; Varianten erben Werte vom Elternprodukt, solange sie keine eigenen haben.
- **Übernahme**: Die vorhandenen JSON-Schlüssel werden zu Textattributen im Set „Standard“, ihre
  Werte wandern in die Wertetabellen. Die Facetten-Suche (`/v1/products/facets`) liest danach aus
  den Wertetabellen und zeigt nur Attribute mit `isFilterable`.
- **Schutz der Werte** (Regeln aus Abschnitt 2.9, für Attribute konkret):
  - *Archivieren statt Löschen*: Ein Attribut mit Werten lässt sich nicht löschen. „Löschen“
    archiviert es: Es verschwindet aus Formularen, Filtern, Exporten und Kanal-Syncs, die Werte
    bleiben und kommen beim Zurückholen wieder. Endgültig löschen geht nur ohne Werte, als
    eigene Admin-Aktion.
  - *Datenbank als zweite Sicherung*: Die Wertetabellen verweisen mit `ON DELETE RESTRICT` auf
    Attribut und Option, nie mit `CASCADE`. Dazu ein Doctrine-Guard wie bei den Custom Fields
    (`CustomFieldDefinitionGuardListener`), damit jeder Schreibweg abgedeckt ist. Das Löschen
    eines ganzen Workspaces räumt die Werte in einem eigenen Dienst zuerst ab.
  - *Set-Wechsel ohne Verlust*: Wird ein Attribut aus einem Set genommen oder bekommt ein
    Produkt ein anderes Set, bleiben die Werte gespeichert. Das Formular zeigt sie im Bereich
    „nicht im Set“; kommt das Attribut zurück, sind sie wieder aktiv.
  - *Auswahlwerte*: Eine benutzte Option lässt sich nicht löschen, nur mit einer anderen
    zusammenführen (alle Werte wandern mit) oder archivieren.
  - *Code und Typ*: Der Code ist nach dem Anlegen fest (Zuordnungsschlüssel für ws_commerce und
    die Kanäle). Ein Typwechsel ist nur mit Umwandlungs-Vorschau möglich, die nicht umwandelbare
    Werte auflistet; ohne Bestätigung geht kein Wert verloren.
  - *Kanäle*: Ein archiviertes Attribut wird nie als leerer Wert an einen Marktplatz gesendet,
    sonst überschriebe Worktide dort gepflegte Angaben. Vor dem Archivieren zeigt Worktide die
    betroffenen Kanal-Zuordnungen.
  - *Recht*: Das Attribut-Schema ändert nur, wer `catalog.manage_attributes` hat (neu, Standard:
    Owner/Admin). `catalog.manage` bleibt das Recht, Werte an Produkten zu pflegen.
  - *Verlauf*: Jede Wertänderung wird mit alt/neu, Person und Zeit protokolliert; ein früherer
    Wert lässt sich zurückholen.

### 2.8 Dienstleistungs-Abrechnung

- `HourlyRate` mit Auflösung Kunde/Projekt → Person → Tätigkeitsart → Workspace-Standard.
- Abrechnungslauf: abrechenbare Zeiten und fällige Abos eines Zeitraums → Rechnungsentwurf pro
  Kunde; beim Buchen werden die Zeiten auf „billed“ gesetzt (der vorhandene Billed-Schutz greift
  dann automatisch).

### 2.9 Schutz vor Datenverlust

Destruktive Aktionen sind in einem ERP teurer als in einer Aufgabenliste: Ein gelöschter
Steuerschlüssel oder ein gelöschtes Attribut trifft Hunderte Datensätze. Für alle Stammdaten
(Artikel, Partner, Attribute, Steuerschlüssel, Preislisten, Lager, Kanäle) gelten deshalb dieselben
Stufen:

1. **Rechte trennen**: Struktur ändern (Attribute, Steuerschlüssel, Nummernkreise, Kanäle) ist
   ein anderes Recht als Daten bearbeiten. Löschrechte für Struktur haben standardmäßig nur
   Owner und Admin.
2. **Archivieren statt Löschen**: Stammdaten werden als gelöscht markiert
   (`SoftDeletableTrait`, global über `SoftDeleteRemoveProcessorDecorator`) oder archiviert,
   nie sofort entfernt. Wiederherstellen geht über den **Papierkorb** (Phase E0e).
3. **Verweise schützen**: Was noch verwendet wird, lässt sich nicht löschen. Die Meldung nennt die
   Zahl („wird von 312 Produkten genutzt“) und den Ausweg (archivieren, zusammenführen). Fremd-
   schlüssel auf Stammdaten sind `RESTRICT`, ein Doctrine-Guard prüft zusätzlich. Gebuchte Belege
   sind unveränderbar (GoBD, Abschnitt 2.3); Steuerschlüssel haben deshalb gar kein Löschen,
   sondern `active` und `validTo`.
4. **Auswirkung zeigen**: Bestätigungsdialoge nennen die betroffene Menge. Bei Massenwirkung muss
   der Name eingetippt werden.
5. **Massenaktionen und Importe**: immer mit Probelauf und Vorschau; jeder Lauf bekommt eine
   Kennung und lässt sich als Ganzes zurücknehmen.
6. **Protokoll**: Wer hat wann was gelöscht oder geändert, mit dem Stand davor, damit
   Wiederherstellen ohne Backup möglich ist (`domain_events`, Werte-Verlauf).
7. **Backups** sind die letzte Rettung, nicht der Plan. Offen: prüfen, ob die
   Installationsanleitung Datenbank-Sicherung und Wiederherstellung auf einen Zeitpunkt
   (Binlog) beschreibt, und sie sonst ergänzen.

Bereits umgesetzt: Custom Fields (nur Owner/Admin ändern das Schema, benutzte Felder lassen sich
nur archivieren, Typ und Ziel sind fest), Steuerschlüssel ohne Löschen, Nummernkreise ohne
Löschen und ohne Zurücksetzen der nächsten Nummer.

---

## 3. Phasen

Jede Phase ist ein oder mehrere PRs mit Migration und Tests; nach jeder Phase ist das System
benutzbar.

| Phase | Inhalt | Ergebnis |
|---|---|---|
| **E0 — Fundament** | fünf PRs: **E0a** `WorkspaceModule` + `ModuleGuard`, Capabilities für Belege, Lager, Einkauf, Marktplätze · **E0b** `brick/money`, Mengen als Decimal, Nummernkreise, Steuerschlüssel DE/AT/CH · **E0c** Partner-Erweiterung (Debitor/Kreditor, Adressen, Zahlungsbedingungen, USt-IdNr.) · **E0d** Attribute, Optionen, Attribut-Sets mit Gruppen, typisierte Wertetabellen, Übernahme der JSON-Attribute, Schutz der Werte (Abschnitt 2.7) · **E0e** Papierkorb: gelöschte Datensätze je Workspace ansehen und wiederherstellen, automatisches Leeren nach Frist (Abschnitt 2.9) | Grundlage für alles Weitere, sichtbar sind Einstellungen, das Attribut-Set-Formular und der Papierkorb |
| **E1 — Verkaufsbelege** | `BusinessDocument` + Zeilen, Belegkette, Buchen mit GoBD-Schutz, PDF über Gotenberg, Versand per Mail aus der vorhandenen Outbound-Schicht, Portal-Ansicht der Belege | eigene Angebote und Rechnungen |
| **E2 — E-Rechnung** | ZUGFeRD/XRechnung erzeugen, KoSIT-Prüfung, Eingangsrechnungen aus der Inbox | gesetzliche Pflichten abgedeckt |
| **E3 — Dienstleistungs-Abrechnung** | Stundensätze, Abrechnungslauf für Zeiten und Abos | Agenturen rechnen komplett in Worktide ab |
| **E4 — Zahlungen** | offene Posten, camt-Import mit Zuordnung, Mahnwesen, DATEV-Export | Forderungen vollständig im Griff |
| **E5 — Artikel + Lager** | Artikelstamm erweitert (Variantenmatrix über die Achsen aus E0d, Einheiten, GTIN, Preislisten), Lager mit Buchungen, Reservierungen, Inventur, Lieferschein bucht ab | Warenwirtschaft |
| **E6 — Einkauf** | Lieferanten, Lieferantenartikel, Bestellung, Wareneingang, Bestellvorschlag aus Mindestbestand und Reservierungen | Nachschub |
| **E7 — Commerce-Kern** | `CommerceAdapter`, `ProductListing`, Mappings, Bestands-Push mit Debounce, Bestellimport, Versandbestätigung, gemeinsamer Rate-Limit-Client, Egress-Modul `marketplace` | Rahmen für alle Kanäle |
| **E8 — erste Kanäle** | `commerce-wscommerce` und `commerce-shopware`: Shop als Kanal inkl. Produktdaten, Medien und Kategorien; ws_commerce zuerst, weil wir beide Seiten in der Hand haben und die Schnittstelle dort passend ergänzen können | Verkauf über den eigenen Shop |
| **E9 — Marktplätze** | Kaufland, danach Amazon, eBay, OTTO — je ein Paket/PR | Mehrkanal-Handel |
| **später, optional** | Produktion (Stücklisten, Fertigungsaufträge), Kasse, Mehrsprachigkeit FR/IT, MIS-Auswertungen (Marge, Plan/Ist) | nach Bedarf |

**Zwei Stränge parallel** (entschieden 01.01.2027):

- **Strang A — Belege und Abrechnung:** E0 → E1 → E2 / E3 / E4
- **Strang B — Ware und Kanäle:** E0 → E5 → E6, und E5 + E1 → E7 → E8 → E9

E0 ist gemeinsame Voraussetzung. Treffpunkt der Stränge ist E7: der Bestellimport braucht
Verkaufsaufträge aus E1 und Reservierungen aus E5. Damit sich die Stränge nicht blockieren, wird in
E1 zuerst die Belegart *Auftrag* fertig, vor Mahnwesen und Gutschriften.

---

## 4. Querschnitt

- **Mandantentrennung**: alle neuen Entities `WorkspaceScoped`, Voter mit Capability, Tests nach
  Phase T (fremder Workspace, fremde Referenz in Zeilen und Belegketten).
- **Audit**: Buchen, Stornieren, Bestandskorrekturen und Preisänderungen gehen ins
  `DomainEventLog`.
- **Zugangsdaten der Marktplätze**: in `Channel.authConfig` über `SecretBox` verschlüsselt, wie bei
  den vorhandenen Adaptern.
- **Hintergrundarbeit**: Bestellimport, Bestands-Push, Feeds und Abrechnungsläufe laufen über
  Messenger (eigener Transport `commerce`, damit Marktplatz-Last die Mail- und KI-Queues nicht
  blockiert) und den Scheduler-Container.
- **KI**: Zuordnung von Zahlungseingängen, Vorschläge für Kategorie- und Attribut-Mapping,
  Produkttexte pro Kanal aus den vorhandenen Marketingtexten — immer mit Freigabe durch Menschen,
  über das bestehende Agent-Action-Fundament.
- **Portal**: Kunden sehen Angebote, Aufträge, Rechnungen und offene Posten; Angebot online
  annehmen.

---

## 5. Bewusst nicht enthalten

- **Eigene Finanzbuchhaltung** (Bilanz, GuV, Anlagenbuchhaltung, UStVA über ELSTER): fachlich und
  rechtlich ein eigenes Produkt, DATEV bzw. Steuerberater übernehmen das.
- **Lohnabrechnung**: zertifizierungspflichtig (Swissdec in der Schweiz, in Deutschland über
  DATEV LODAS und Co. üblich).
- **Kasse (POS)**: in Deutschland mit TSE-Pflicht nach KassenSichV; erst bei konkretem Bedarf.

---

## 6. Entscheidungen (01.01.2027)

| Frage | Entscheidung |
|---|---|
| Erster Anwender | Händler/Hersteller **und** Agentur gleichzeitig → zwei Stränge (Abschnitt 3) |
| Länder | DE, AT, CH von Anfang an |
| Erste Kanäle | ws_commerce und Shopware; danach Kaufland, Amazon, eBay, OTTO |
| Buchhaltungs-Übergabe | DATEV-Export und Lexoffice, pro Workspace wählbar |
| Destruktive Aktionen | Archivieren statt Löschen, Verweise schützen, Papierkorb als eigener Schritt E0e vor E1 (Abschnitt 2.9) |

Noch offen:

- Exportformate für AT/CH-Buchhaltungen (BMD, RZL, Abacus, Bexio) — erst bei konkretem Kunden.
- Amazon: Entwickler-Registrierung (SP-API) rechtzeitig vor E9 beantragen, die Prüfung dauert.
- OTTO: Partner-Zulassung ebenso.
