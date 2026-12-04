# Lebenszyklus eines Versuchs (#27) und Kosten je Slot (#29) – Stand 02.12.2026

Gilt ab `mod_adaptivequiz` 2026120201 (v-3.0) und 2026120200 (ALiSe-v-1.2.0-legacy); erste Fassung 2026120101 /
2026120100. Code: `classes/local/attempt/lifecycle.php`, in beiden Linien gleich.

## Vertrag

**Sperren, in dieser Reihenfolge:**
1. **Moodle-Sperren der Person:** `adaptivequiz_itemadministration_<Aktivität>_<Person>`, dann
   `adaptivequiz_attemptcreate_<Aktivität>_<Person>` (`lifecycle::lock_person()`).
   - Jede Anfrage einer Person hält die erste, ein Start zusätzlich die zweite.
   - **Neu (02.12.):** Auch der Kurs-Reset, das Löschen eines Versuchs (`delattempt.php`, Abbruch) und das Löschen der
     Aktivität nehmen sie, für jede betroffene Person, aufsteigend nach Personen-ID – vor jeder Datenbank-Sperre.
   - Damit läuft keine Phase einer Anfrage (Antwort mit Callback des CAT-Modells, Abschluss, Note) für einen Versuch,
     während er entfernt wird.
   - Wartet eine Entfernung länger als `lifecycle::$personlocktimeout` (30 s), entfernt sie nichts:
     - das Löschen endet mit `attemptbusy`;
     - der Reset lässt die Versuche dieser Person stehen und meldet ihre Zahl (`resetattemptsbusy`);
     - Abbruch: `busy`.
   - Kein Pfad wartet auf eine Moodle-Sperre, während er eine Datenbank-Sperre dieses Vertrags hält.
   - **Neu (02.12. abends, Re-Audit):** Das Löschen der Aktivität liest die Personen nach dem Claim der Aktivität noch
     einmal. Wer nach dem ersten Lesen gestartet hat, wird ohne Warten versucht (Sperre mit Timeout 0); läuft seine Phase
     noch, löscht die Löschung nichts (`attemptbusy`). Danach gibt sie die Personensperren frei – vor Callback und
     Commit. Jede Phase einer Person prüft deshalb nach ihrer Item-Sperre die Zeile der Aktivität geteilt
     (`lifecycle::admit()`): Sie wartet bis zum Commit einer laufenden Löschung, auch in einer äußeren Transaktion von
     Moodle, und endet dann mit `attemptlost`, bevor sie etwas schreibt.
2. **Die Zeile der Aktivität** (`adaptivequiz`), in einer Transaktion:
   - **geteilt** (`FOR SHARE` / `LOCK IN SHARE MODE`) für alles, was zu einem Versuch hinzufügt: den ersten Start und
     jedes Schreiben einer Usage;
   - **exklusiv** (`FOR UPDATE`) für das Lesen der Generation beim Reset und für das Löschen der Aktivität.
3. **Die Zeile des Versuchs:** geteilt beim Schreiben seiner Usage, exklusiv beim Binden der ersten Usage und beim
   Löschen dieses Versuchs.

**Warum die Zeile der Aktivität und keine Moodle-Sperre je Aktivität:** Moodle-Sperren kennen keinen geteilten Modus.
Eine exklusive Sperre je Aktivität ließe alle ersten Starts einer Klasse aufeinander warten. Geteilte Zeilensperren
warten nicht aufeinander. Alle Datenbank-Sperren sieht die Datenbank; einen Deadlock unter ihnen erkennt und bricht sie
selbst.

**Start (AK02), zwei atomare Schritte:**
1. `lifecycle::initialize()`: Aktivität geteilt, Insert, Callback `post_create_attempt_callback` des CAT-Modells,
   Commit – eine Transaktion. Ein Fehler hinterlässt keine Zeile und keine CAT-Zeile. Danach ruft der Host
   `post_abort_attempt_callback` des CAT-Modells mit der eingefügten Zeile (siehe unten).
2. `lifecycle::bind()` mit der ersten Frage, eine Transaktion:
   - Identität: Die Usage im Speicher gehört zu dieser Aktivität (Komponente, Kontext ihres Kursmoduls); eine schon
     gespeicherte Usage, die ein anderer Versuch hält, wird nie ein zweites Mal gebunden (`attemptlost`,
     `lifecycle:foreignusage|boundusage:<id>`).
   - Zeile des Versuchs exklusiv und geprüft: noch da, dieser Aktivität, in Bearbeitung, noch ohne Usage.
   - Usage speichern, `uniqueid` binden; die Bindung löscht eine frühere Fehlermarke (`initfailed = 0`).
   - Ein technischer Fehler (kein `attemptlost`, kein Programmierfehler) setzt nach dem Rollback die Marke
     `adaptivequiz_attempt.initfailed` (Zeitpunkt) – das positive Kriterium für den Abbruch. Innerhalb einer äußeren
     Transaktion wird nicht markiert (die Marke ginge mit deren Rollback).

Zwischen beiden Schritten ist `uniqueid = 0` ein konsistenter Zustand: Es gibt keine Usage, also kann keine verwaisen.
Der nächste Request macht dort weiter. Vor der Ausgabe einer Frage ist die Usage immer gebunden (AK01).

**Warum nicht Zeile und Usage in einer Transaktion:** Das war der erste Entwurf am 01.12. Engine-Tests, das
CLI-Benchmark der Engine und Adapter-Tests verlassen sich darauf, dass `uniqueid = 0` vor der ersten Frage gilt. Mit
einer Usage ab der Zeile scheiterten 4 von 4 geprüften Engine-Testdateien und 5 Adapter-Fälle. Die zwei Schritte halten
diese Schnittstelle.

**Was eine Transaktion nicht zurücknimmt:** Zustand des CAT-Modells außerhalb der Datenbank. Der Host ruft nach dem
Rollback des Starts `post_abort_attempt_callback($adaptivequiz, $attemptrow)`. Der CATquiz-Adapter (2026120201 /
2026120200, Adapter #13) nimmt damit genau das zurück, was dieser Start gesetzt hat: die Startzeit dieses Versuchs im
Sitzungs-Cache und die Erneuerung der Fragenstatistik der Sitzung – jeweils nur, solange es noch der Wert dieses Starts
ist; idempotent. Ein Fehler im Callback ändert am Rollback nichts (nur `debugging`).

**Schreiben einer Usage (AK01, AK05):** über `lifecycle::write()` bzw. `save_usage()`, eine Transaktion:
- die erste Frage und weitere Fragen (`cat_session`, eingebauter Pfad in `attempt::get_question_ready()`);
- die Antwort (danach der Checkpoint `answer:saved`, dann der Callback des CAT-Modells);
- „neue Frage“ nach Zeitablauf (`resume_actions`).

Geprüft wird:
- die Usage im Speicher gehört zur Aktivität (`lifecycle:foreignusage:<id>`);
- Aktivität geteilt;
- der Versuch, der die Usage hält, wird gesucht und dann gesperrt; **unter der Sperre erneut geprüft** (Schritt
  `write:found` dazwischen): hält er sie noch (`lifecycle:usage:<id>`), ist er in Bearbeitung (`lifecycle:state:<id>`).

Sonst endet der Request mit `attemptlost`, und nichts wird geschrieben. Die Rechnung des CAT-Modells läuft bewusst
außerhalb der Transaktion: Sie kann Sekunden dauern und nutzt eigene Sperren und Caches.

**Generationenlücke zwischen Antwort und Callback (neu 02.12.):** Zwischen dem Speichern einer Antwort und dem Callback
des CAT-Modells hält die Anfrage die Item-Sperre der Person. Reset und Löschen nehmen diese Sperre zuerst; sie warten
also, bis die Phase der Antwort mit ihrem Callback durch ist, und entfernen dann den Versuch samt CAT-Daten. Vorher
konnte ein Reset zwischen beiden laufen, und der Callback schrieb CAT-Daten für einen gelöschten Versuch.

**Frische der Usage (neu 02.12., v-3.0):** Die Item-Administration lädt die Usage unter der Item-Sperre neu
(`attempt::refresh_quba()`). Eine vor der Sperre geladene Usage (z. B. `attempt.php` vor dem Warten) wird nicht
verwendet. Nur eine noch ungespeicherte neue Usage eines Versuchs ohne Bindung bleibt im Speicher. In der Legacy-Linie
lädt die Item-Administration die Usage unter der Sperre und nimmt sie nur innerhalb derselben Anfrage wieder.

**Seite (neu 02.12.):** `page_binding::verify_and_render()` prüft Versuch, Usage und Slot und rendert die Frage unter der
Item-Sperre der Person. Ist sie belegt: `attemptbusy`. Hält die gespeicherte Usage den Slot nicht: `attemptlost`
(`lifecycle:slot:<usage>:<slot>`). Ein nicht mehr laufender Versuch bekommt kein Formular.

**Kein Rückschreiben der ganzen Zeile (neu 02.12.):** `set_attempt_uniqueid()` schrieb nach dem Speichern der Usage die
ganze Versuchszeile so zurück, wie die Anfrage sie zu Beginn gelesen hatte – außerhalb jeder Sperre, mit Zählern, die
eine andere Phase inzwischen geändert hatte. Die Bindung schreibt jetzt `bind()` in ihrer Transaktion, nur
`uniqueid` und `initfailed`.

**Reset (AK03), zwei Phasen (neu 02.12.):**
1. Aktivität exklusiv, die Generation lesen (ID und Person jedes Versuchs), Commit.
2. Je Person, aufsteigend: ihre Moodle-Sperren; dann in einer Transaktion jeden ihrer gelesenen Versuche sperren
   (`claim_attempt()`) und genau so löschen, wie er jetzt ist – mit der Usage, die er jetzt hält, und dem Callback des
   CAT-Modells. Ein inzwischen gelöschter Versuch wird übersprungen. Ist die Person beschäftigt: stehen lassen, zählen.

Ein danach gestarteter Versuch gehört zu keiner gelesenen Generation und bleibt.

**Löschen der Aktivität:** zuerst die Moodle-Sperren aller Personen mit Versuchen, dann die Aktivität exklusiv; danach
ist ein Lesen der Versuche vollständig. Starts, die gewartet haben, finden die Aktivität danach nicht mehr
(`attemptlost`). Ist eine Person beschäftigt, wird nichts gelöscht (`attemptbusy`); das Löschen kann erneut laufen.
Am Ende löscht es zuerst das Bewertungsobjekt, solange die Aktivität noch existiert, dann ihren Datensatz (03.12.). Umgekehrt
fand `grade_item::delete()` die Aktivität bei veraltetem Kurs-Cache nicht mehr und meldete „The instance of this module
does not exist“ (Adapter-CI, Wiederholung nach `attemptbusy`). Test: `delete_instance_grade_item_test`.

**Löschen eines Versuchs** (`delattempt.php`): Moodle-Sperren der Person, dann Aktivität geteilt, Zeile exklusiv;
gelöscht wird die Zeile, wie sie jetzt ist. Ist sie schon weg (Reset, zweiter Klick), passiert nichts.

**`set_quba_id()`** (Werkzeuge und Tests, die eine eigene Usage bauen): `lifecycle::adopt_usage()` unter denselben
Sperren, nur für einen Versuch dieser Aktivität in Bearbeitung. Antwort `adopted` oder der Grund dagegen:

| Grund | Bedeutung | `set_quba_id()` |
|---|---|---|
| `missing` | die Usage gibt es nicht | `coding_exception` mit Grund |
| `foreign` | nicht von dieser Aktivität (Komponente, Kontext ihres Kursmoduls) | `coding_exception` mit Grund |
| `bound` | ein anderer Versuch hält sie | `coding_exception` mit Grund |
| `occupied` | der Versuch hält schon diese, eine mit Fragen oder eine fremde | alte Meldung |

Ersetzt – und gelöscht, damit nichts verwaist – wird nur eine leere eigene Usage dieser Aktivität.

**Abbruch einer gescheiterten Initialisierung (AK04):**
`lifecycle::abort_initialization($adaptivequiz, $attemptid, $userid, $timecreated)`, die einzige Stelle dafür, auch für
das Lab. `uniqueid = 0`, Alter und Leere beweisen nichts: Ein Start kann auf seine erste Frage warten (ein CAT-Modell,
das erst nach Korrektur seiner Einstellungen weiter kann) oder von einer späteren Anfrage fortgesetzt werden. Entfernt
wird nur, wenn alles zutrifft – geprüft unter den Sperren:

| Bedingung | sonst |
|---|---|
| der Aufrufer nennt Besitzer und Generation (`timecreated`) des Versuchs, den er geprüft hat | `generation` |
| positives Kriterium: die Bindung der ersten Usage scheiterte technisch (`initfailed`) | `notfailed` |
| … vor mindestens `ABORT_MINIMUM_AGE` (60 s), seitdem keine erfolgreiche Bindung | `young` |
| in Bearbeitung, dieser Aktivität | `state`, `gone` |
| Sperren der Person frei (keine Anfrage arbeitet daran) | `busy` |
| seine Usage, falls eine, hält keinen Question-Attempt | `questions` |

Gelöscht wird wie über `delattempt.php`, mit dem Callback des CAT-Modells.

**Inventur (AK05):** `lifecycle::inventory(?int $instanceid)` liest nur. Jede Art hat eine Klasse:

| Art | Klasse | Bedeutung |
|---|---|---|
| `unbound_valid` | valid | in Bearbeitung ohne Usage und ohne Fehlermarke (zwischen Start und erster Frage, oder wartend) |
| `unbound_finished` | valid | beendet ohne Usage (vor der ersten Frage gestoppt) |
| `unbound_failed` | failed | in Bearbeitung, Bindung der ersten Usage gescheitert (`abort_initialization()` darf entfernen) |
| `attempt_without_usage` | orphan | Zeile, deren Usage fehlt |
| `usage_without_attempt` | orphan | Usage des Moduls, die keine Zeile hält (für eine Aktivität: nur ihr Kontext) |
| `usage_foreign` | foreign | Zeile, deren Usage nicht zu ihrer Aktivität gehört |
| `usage_shared` | foreign | Usage, die mehr als eine Zeile hält |

Unter `catmodel` steht, was jedes CAT-Modell über seine eigenen Daten meldet (`lifecycle_inventory_callback`); der
CATquiz-Adapter meldet CAT-Versuche, Arbeitsstände, Parameter und Fähigkeiten, deren Versuch weg ist (Klasse orphan).
`lifecycle::problems()` zählt alle Arten außer `valid`, die des Hosts und die der CAT-Modelle. Je Art bis zu 50 IDs.
Repariert wird nichts.

**Diagnose (AK06):** Spans `lifecycle_lock` (`activity`, `exclusive`, `locked`, `found`) und `lifecycle_person`
(`acquired`); Fehler `attemptlost` und `attemptbusy` mit maschinenlesbarem debuginfo (`lifecycle:<was>:<id>`), nur IDs.

## Tests

| Test | Linie | Belegt |
|---|---|---|
| `tests/local/attempt/lifecycle_test.php` | beide (v-3.0 zusätzlich: Zähler im eingebauten Pfad) | Abbruch-API mit allen Gründen; `adopt_usage()` mit allen Gründen; fremde Usage weder geschrieben noch gebunden; Bindung nur an einen laufenden Versuch ohne Usage; Schreiben nur in einen laufenden Versuch, erneute Prüfung unter der Sperre; Fehlermarke gesetzt und gelöscht; Inventur nach Klassen, liest nur; `problems()` mit Meldungen der CAT-Modelle; Reset löscht die Versuche, wie sie beim Sperren sind; Sperre braucht Transaktion; Löschen eines inzwischen gelöschten Versuchs; Löschen über die aktuelle Zeile; Entfernungen warten auf die Person und melden `busy` |
| `tests/local/catmodel/lifecycle_catmodel_test.php` | v-3.0 (Test-CAT-Modell) | Start gebunden, CAT-Modell einmal; ein scheiterndes CAT-Modell hinterlässt nichts und bekommt den Abbruch-Callback; Fault-Injection vor jedem Start-Schritt, jedem Schritt der ersten Bindung und jedem Schreib-Schritt (`lock`, `found`, `write`, `commit`); Antwort nach Reset schreibt nichts; Versuch ohne Usage wird mit der ersten Frage gebunden; echte Prozesse: Reset bzw. Löschen während eines Starts, Reset bzw. Löschen während der Phase einer Antwort (Handshake), alle Pfade gleichzeitig mit Fingerabdruck fremder Daten; Usage unter der Sperre neu gelesen; Frage unter der Sperre gerendert |
| `tests/local/attempt/lifecycle_start_test.php` | Legacy (eingebauter Algorithmus) | dasselbe ohne Test-CAT-Modell; Zähler einer anderen Phase bleiben |
| `tests/local/attempt/lifecycle_generation_test.php` | beide | Reset nach Generation (27.11.), Löschen der Aktivität in ihrer Transaktion |
| `tests/delete_instance_grade_item_test.php` | beide | Löschen bei veraltetem Kurs-Cache: Bewertungsobjekt und Noten weg, keine Debug-Meldung (03.12.) |

**Handshake statt Pause (02.12.):** Die Prozess-Tests warten nicht mehr auf Zeit:
- auf eine Zeilensperre über `pg_locks` bzw. `INNODB_LOCK_WAITS` – dort nur mit dem Recht `PROCESS`, sonst
  `unobservable` mit 0,5 s Rückfall; die CI hat das Recht, die lokale MariaDB nicht;
- auf die Moodle-Sperren der Person über Barrieren an den Schritten `person:locking` und `person:locked`. Moodle-Sperren
  pollen und hinterlassen keine Spur in `pg_locks`.

Jeder Test meldet, welcher Handshake griff (`seen`).

**Pflichtliste der CI:** `.github/ci-required-tests.txt` verlangt je Testklasse eine Mindestzahl ausgeführter Fälle
(`>=N`); `ci_evidence.py` meldet „N test cases ran, at least M required“.

## #29: Kosten je Slot

`request_timing` zählt jetzt je Span `dbreads` und `dbwrites` (siehe `request-timing.md`). Die Tests `slot_scaling_test`
(v-3.0 unter `tests/local/catmodel/`, Legacy unter `tests/local/`) messen eine Antwort und eine nächste Frage bei 1, 100
und 625 Slots.

| Phase (v-3.0, Test-CAT-Modell; Anzahl/Lesen/Schreiben) | 1 Slot | 100 Slots | 625 Slots |
|---|---|---|---|
| Antwort `quba_load` | 1/3/0 | 1/3/0 | 1/3/0 |
| Antwort `quba_load`, Peak-Zuwachs | 0 KB | 171 KB | 1499 KB |
| Antwort `quba_save`, Schreibanweisungen vorher | 4 | **103** | **628** |
| Antwort `quba_save`, jetzt | 1/3/4 | 1/3/4 | 1/3/4 |
| nächste Frage `quba_load` | 1/3/0 | 1/3/0 | 1/3/0 |
| nächste Frage `quba_save` | 1/3/2 | 1/3/2 | 1/3/2 |

Legacy (eingebauter Algorithmus) jetzt: Antwort `quba_save` 1/3/4, nächste Frage `quba_load` einmal (vorher zweimal),
`select_item` 1/16/3 – bei jeder Länge gleich.

**Behoben:**
- **N+1 beim Speichern einer Antwort:** `finish_all_questions()` markierte jede Frage der Usage als geändert.
  `cat_session::process_response()` beendet nur die offenen Fragen. Das ist gleichwertig, weil `deferredfeedback` ein
  zweites Beenden verwirft.
- **Doppeltes Laden der Usage:**
  - Legacy, eingebauter Algorithmus: `start_attempt()` lud die Usage ein zweites Mal, unter derselben Item-Sperre.
  - v-3.0, CAT-Modell-Pfad: Die Usage eines neuen Versuchs wurde nach dem ersten Speichern noch einmal geladen
    (`set_quba_id()`). Jetzt bindet `bind()` die gespeicherte Usage, ohne sie neu zu lesen.

  In der Legacy-Linie nimmt `initialize_quba()` die Usage, die der Request unter derselben Sperre schon hält. Über
  Requests hinweg wird nichts wiederverwendet.

**Nicht behoben, Kern:** Das Laden einer Usage bleibt bei 3 Anweisungen. Mit der Länge wachsen deren Zeilen und der
Speicher des Question-Engines. Das ist kein N+1 im Host; ein Peak allein ist kein Leck (AK05).

**Weitere Fragetypen und 2.500 Slots (02.12.2026), `tests/local/process_response_test.php`:**

| Fragetyp | Golden `finish_all_questions()` = `process_response()` | Schreibzugriffe neu, 1/100/625/2500 Slots | `finish_all_questions()` |
|---|---|---|---|
| truefalse | Zustand, Fraction, Mark, Antwort, richtige Antwort, Schritte; im Speicher und neu geladen | 4/4/4/4 | 4/103/628/2503 |
| multichoice (eine Antwort, ohne Mischen) | dto. | 4/4/4/4 | 4/103/628/2503 |
| shortanswer | dto. | 4/4/4/4 | 4/103/628/2503 |
| numerical | dto. | 4/4/4/4 | 4/103/628/2503 |
| match (Antwortteile sortiert verglichen) | dto. | 4/4/4/4 | 4/103/628/2503 |

- Je Typ eine richtige und eine falsche Antwort, gleiche Schritte und Zustände in beiden Wegen.
- Das Profil liegt mit `MOD_ADAPTIVEQUIZ_PROFILE_DIR` als JSON vor.
- STACK ist in dieser Umgebung nicht installiert, also nicht geprüft.
- Manuell bewertete Typen (essay) brauchen keinen Abschluss durch die Auswahl; nicht Teil des Tests.

**Speicherprofil bis 10.000 Slots (03.12.2026, #29 DoD01/AK05):** Langlauf
`slot_scaling_test::test_the_memory_of_a_request_up_to_10000_slots`, nur mit `MOD_ADAPTIVEQUIZ_SLOTPROFILE=1` (kein
teurer Lauf in jeder Push-CI). Das Profil schreibt er nach `MOD_ADAPTIVEQUIZ_PROFILE_DIR`.

v-3.0, Test-CAT-Modell, 5.1/PostgreSQL. Je Phase: Lesen/Schreiben · Netto-Speicher der Phase.

| Phase | 1 | 100 | 625 | 2.500 | 10.000 Slots |
|---|---|---|---|---|---|
| Antwort `quba_load` | 3/0 · 4 KB | 3/0 · 422 KB | 3/0 · 2.642 KB | 3/0 · 6.151 KB | 3/0 · 24.608 KB |
| Antwort `quba_process` | 0/0 · 2 KB | 0/0 · 6 KB | 0/0 · 22 KB | 0/0 · 81 KB | 0/0 · 315 KB |
| Antwort `quba_save` | 4/4 · –31 KB | 4/4 · 2 KB | 4/4 · 2 KB | 4/4 · 2 KB | 4/4 · 2 KB |
| nächste Frage `quba_load` | 3/0 · 6 KB | 3/0 · 424 KB | 3/0 · 2.900 KB | 3/0 · –76 KB | 3/0 · –311 KB |
| nächste Frage `quba_save` | 4/2 · 3 KB | 4/2 · 3 KB | 4/2 · 3 KB | 4/2 · 3 KB | 4/2 · 3 KB |
| nächste Frage `select_item`, `quba_start` | 0/0 · 3 bzw. 1 KB | dto. | dto. | dto. | dto. |
| Prozess Peak / RSS | 76 / 114 MB | 76 / 115 MB | 82 / 122 MB | 94 / 139 MB | 152 / 218 MB |

Lesart:

- Die SQL jeder Phase ist bei 1 bis 10.000 Slots gleich.
- Mit der Länge wächst nur das Laden der Usage: die Zeilen der Question-Engine, rund 2,5 KB je Slot. Das sind
  notwendige Kosten des Kerns.
- Die eigenen Phasen des Hosts bleiben konstant bei 1–3 KB. Eine Materialisierung des Hosts, die mit der Länge wächst,
  gibt es nicht (AK05).
- Negative Werte beim zweiten Laden: Dort gibt PHP den Speicher der vorigen Usage frei.
- Peak und RSS des Prozesses enthalten das Wachsen der Fixture im selben Prozess.

Legacy, eingebauter Algorithmus, 4.5/PostgreSQL, Pool 10.050 Fragen:

| Phase | 1 | 100 | 625 | 2.500 | 10.000 Slots |
|---|---|---|---|---|---|
| Antwort `quba_load` | 3/0 · 4 KB | 3/0 · 414 KB | 3/0 · 2.593 KB | 3/0 · 10.361 KB | 3/0 · 9.922 KB |
| Antwort `quba_save` | 4/4 · –2 KB | 4/4 · 2 KB | 4/4 · 2 KB | 4/4 · 2 KB | 4/4 · 2 KB |
| nächste Frage `select_item` | 17/2 · 19 KB | 17/2 · 18 KB | 17/2 · 18 KB | 17/2 · 18 KB | 17/2 · 18 KB |
| nächste Frage `quba_save`, `quba_add`, `quba_start` | 4/2 · 3 KB; 0/0 · 1 KB | dto. | dto. | dto. | dto. |
| Prozess Peak / RSS | 142 / 180 MB | 142 / 181 MB | 144 / 183 MB | 150 / 196 MB | 216 / 282 MB |

**SQL-Spur** (`MOD_ADAPTIVEQUIZ_SQLLOG=1`, Moodles Query-Log nur für die zwei gemessenen Requests): je Fingerprint
Typ, Anzahl, DB-Zeit und Callsite.

| Request | v-3.0, 1 → 10.000 Slots | Legacy, 1 → 10.000 Slots |
|---|---|---|
| Antwort | 19 Anweisungen, DB 2,2 → 124 ms | 23 Anweisungen, DB 4,7 → 133 ms |
| nächste Frage | 15 Anweisungen, DB 1,8 → 115 ms | 27 Anweisungen, DB 24,5 → 163 ms |

- Der Zuwachs liegt fast ganz in einer Anweisung: `FETCH` des Cursors der Usage in `question/engine/datalib.php`, also
  im Kern.
- Host-eigene Anweisungen bleiben unter 1 ms.
- Zeilen je Anweisung erfasst das Query-Log nicht.

**Zeilen, Blockzugriffe und WAL je Fingerprint (#29 AK01, Nacharbeitsauftrag 04.12.2026; Formulierung korrigiert im
konsolidierten Auftrag vom 04.12.):** Wo die Test-Datenbank
`pg_stat_statements` hat (PostgreSQL), liest die SQL-Spur deren Zähler vor und nach dem Request. Gemessen auf dem
lokalen Test-Cluster PostgreSQL 16: v-3.0 auf 5.1, Legacy auf 4.5, Fixture 1/100/625 Slots. Alle Fingerprints sind
zugeordnet (v-3.0 17 + 14, Legacy 21 + 24). Nicht zugeordnet bleiben nur `SAVEPOINT`/`RELEASE` des Treibers, ohne
Zeilen und ohne WAL.

| Linie, Request | Zeilen 1 / 100 / 625 Slots | davon `FETCH` der Usage (Kern) | Host-eigene Zeilen | Blöcke Treffer (8 KiB) | WAL-Bytes |
|---|---|---|---|---|---|
| v-3.0 Antwort | 18 / 414 / 2.514 | 6 / 402 / 2.502 | 9 / 9 / 9 | 76 / 760 / 6.970 | 1.796 / 1.517 / 1.630 |
| v-3.0 nächste Frage | 15 / 411 / 2.511 | 5 / 401 / 2.501 | 8 / 8 / 8 | 47 / 744 / 6.949 | 894 / 894 / 894 |
| Legacy Antwort | 27 / 423 / 2.523 | 6 / 402 / 2.502 | 11 / 11 / 11 | 93 / 774 / 6.983 | 1.796 / 1.525 / 1.646 |
| Legacy nächste Frage | 157 / 631 / 3.152 | 5 / 401 / 2.501 | 141 / 219 / 640 | 1.289 / 1.861 / 9.183 | 894 / 894 / 894 |

- Gelesen werden etwa 4 Zeilen je Slot, alle im `FETCH` der Usage im Kern. Das ist das Laden der Usage, das jede Antwort
  und jede nächste Frage braucht.
- Die WAL-Bytes je Request bleiben konstant (Schreiben von Schritt und Daten). Es werden keine Blöcke von der Platte
  gelesen (Cache warm).
- Auf Legacy wachsen beim erneuten Fragen nach einem Duplikat die Host-eigenen Zeilen. Ursache ist
  `attempt::get_all_questions_in_attempt()`, die Ausschlussliste des eingebauten Algorithmus:
  - eine Anweisung, eine Zeile je Slot (`id`, `questionid`);
  - bei 625 Slots 625 Zeilen, 14 Blöcke, 0,43 ms.
  - Sie ist fachlich nötig (gespielte Fragen ausschließen) und kein N+1. Einen Refactor gibt es deshalb nicht.
  - v-3.0 kommt in dieser Fixture nicht auf diesen Pfad.
- **Keine Resultset-Bytes.** `pg_stat_statements` zählt Zeilen, Blockzugriffe (8 KiB) und WAL-Bytes, nicht die Bytes
  der gelieferten Ergebnismengen. Blöcke und WAL sind deshalb kein Maß für übertragene Daten; die Tabelle nennt keine
  Resultset-Bytes.
- **MariaDB ist nicht gemessen.** Auf der Test-Site ist `performance_schema` aus; Zeilen, Blöcke und WAL gibt es dort
  nicht. Die Werte oben gelten nur für PostgreSQL. Gleich auf beiden Datenbanken sind nur die Fingerprints und die
  Zahl der Anweisungen (SQL-Spur 03.12.). Ob PostgreSQL als Nachweis für beide gilt, entscheidet der Betreiber.
- Rohdaten: `nachweise/29/slot-profile-*.json` (je Fingerprint `pgss`: `calls`, `rows`, `blockshit`, `blocksread`,
  `blocksdirtied`, `blockswritten`, `walbytes`).

Aufbau der Langlauf-Fixture (nicht gemessen):

- Fragen-Definitionen werden in einem Zug geladen.
- Events werden beim Anlegen umgeleitet.
- Statistiken werden auf PostgreSQL nachgeführt (`ANALYZE`).

**HTTP-Last (DoD03), Stand 04.12.2026:**

- 5.1/PostgreSQL: 02.12., vorher/nachher gegen 20.11. (`host:quba_save` p95 569 → 43 ms).
- Legacy/MariaDB: 04.12., Pläne `pool` und `full`, je 3 Wiederholungen. Nachweis-ZIP `k6-45-mariadb/`.
- Einen HTTP-Lauf auf Legacy vor dem Schreibfix gibt es nicht.
- Die Prozess-Tests mit echtem Adapter decken POST und Reset gleichzeitig ab (`lifecycle_race_test`).
