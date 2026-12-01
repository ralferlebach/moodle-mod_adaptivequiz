# Lebenszyklus eines Versuchs (#27) und Kosten je Slot (#29) – Stand 01.12.2026

Gilt ab `mod_adaptivequiz` 2026120101 (v-3.0) und 2026120100 (ALiSe-v-1.2.0-legacy). Code:
`classes/local/attempt/lifecycle.php`, in beiden Linien gleich.

## Vertrag

**Sperren, in dieser Reihenfolge:**
1. Moodle-Sperre der Person, wo ein Pfad eine braucht: `adaptivequiz_itemadministration_<Aktivität>_<Person>`, dann
   `adaptivequiz_attemptcreate_<Aktivität>_<Person>`. Kein Pfad wartet auf eine Moodle-Sperre, während er eine
   Datenbank-Sperre dieses Vertrags hält.
2. Die Zeile der Aktivität (`adaptivequiz`), in einer Transaktion:
   - **geteilt** (`FOR SHARE` / `LOCK IN SHARE MODE`) für alles, was zu einem Versuch hinzufügt: den ersten Start und
     jedes Schreiben einer Usage;
   - **exklusiv** (`FOR UPDATE`) für den Kurs-Reset und das Löschen der Aktivität.
3. Die Zeile des Versuchs: geteilt beim Schreiben seiner Usage, exklusiv beim Löschen dieses Versuchs.

**Warum die Zeile der Aktivität und keine Moodle-Sperre je Aktivität:** Moodle-Sperren kennen keinen geteilten Modus.
Eine exklusive Sperre je Aktivität ließe alle ersten Starts einer Klasse aufeinander warten. Geteilte Zeilensperren
warten nicht aufeinander. Ein Reset wartet, bis laufende Starts und Schreibvorgänge committet sind. Starts, die danach
kommen, warten bis zum Ende des Resets. Alle Datenbank-Sperren sieht die Datenbank; einen Deadlock unter ihnen erkennt
und bricht sie selbst.

**Start (AK02), zwei atomare Schritte:**
1. `lifecycle::initialize()`: Aktivität geteilt, Insert, Callback `post_create_attempt_callback` des CAT-Modells,
   Commit – eine Transaktion. Ein Fehler hinterlässt keine Zeile und keine CAT-Zeile.
2. `lifecycle::bind()` mit der ersten Frage: Zeile des Versuchs exklusiv und geprüft (noch da, in Bearbeitung, noch
   keine Usage), Usage speichern, `uniqueid` binden, Commit – eine Transaktion. Ein Fehler hinterlässt keine Usage.

Zwischen beiden Schritten ist `uniqueid = 0` ein konsistenter Zustand: Es gibt keine Usage, also kann keine verwaisen.
Der nächste Request macht dort weiter. Vor der Ausgabe einer Frage ist die Usage immer gebunden (AK01, dazu
`page_binding` vom 27.11.).

**Warum nicht Zeile und Usage in einer Transaktion:** Das war der erste Entwurf dieser Runde. Engine-Tests, das
CLI-Benchmark der Engine und Adapter-Tests verlassen sich darauf, dass `uniqueid = 0` vor der ersten Frage gilt:
- `progress` merkt sich die Usage, sobald sie nicht 0 ist;
- Werkzeuge binden mit `set_quba_id()` eine eigene Usage;
- Adapter-Tests prüfen „keine Usage“ bei einem abgelehnten Start.

Mit einer Usage ab der Zeile scheiterten 4 von 4 geprüften Engine-Testdateien und 5 Adapter-Fälle. Die zwei Schritte
halten diese Schnittstelle. Atomar ist jeder Schritt für sich, und zwischen ihnen liegt kein inkonsistenter Zustand.

**Was eine Transaktion nicht zurücknimmt:** der Sitzungs-Cache des CAT-Modells (Startzeit je Versuch-ID) und ein
Generationszähler seiner Statistik. Beides wird für einen nicht existierenden Versuch nie gelesen. Ein CAT-Modell
kann solchen Zustand in `post_abort_attempt_callback($adaptivequiz, $attemptrow)` verwerfen; der Host ruft ihn nach
dem Rollback, wenn es ihn gibt. Der CATquiz-Adapter bietet ihn noch nicht an (Adapter #13).

**Schreiben einer Usage (AK01, AK05):** über `lifecycle::write()` bzw. `save_usage()`:
- die erste Frage und weitere Fragen (`cat_session`, eingebauter Pfad in `attempt::get_question_ready()`);
- die Antwort;
- „neue Frage“ nach Zeitablauf (`resume_actions`).

Ist der Versuch weg, nicht mehr in Bearbeitung oder gehört ihm die Usage nicht, endet der Request mit `attemptlost`
(debuginfo `lifecycle:<usage|state|attempt|activity>:<id>`). Dann wird nichts geschrieben, auch keine
Question-Attempts für eine gelöschte Usage. Die Rechnung des CAT-Modells läuft bewusst außerhalb der Transaktion:
Sie kann Sekunden dauern und nutzt eigene Sperren und Caches, die andere Prozesse sehen müssen.

**Reset (AK03):** pro Aktivität eine Transaktion:
- Aktivität exklusiv;
- Versuche lesen;
- genau diese löschen, jeweils mit Usage und CAT-Callback.

Ein danach gestarteter Versuch gehört zu keiner gelesenen Generation und bleibt.

**Löschen der Aktivität:** Die Aktivität wird zuerst exklusiv gesperrt; danach ist ein Lesen der Versuche
vollständig. Starts, die gewartet haben, finden die Aktivität danach nicht mehr (`attemptlost`).

**Löschen eines Versuchs** (`delattempt.php`):
- Aktivität geteilt;
- Zeile exklusiv;
- gelöscht wird die Zeile, wie sie jetzt ist.

Ist sie schon weg (Reset, zweiter Klick), passiert nichts. Vorher wurde über die übergebene Kopie gelöscht.

**`set_quba_id()`** (Werkzeuge und Tests, die eine eigene Usage bauen): läuft jetzt unter denselben Sperren
(`lifecycle::adopt_usage()`), nur für einen Versuch in Bearbeitung. Eine Usage mit Fragen wird nie ersetzt.

**Abbruch einer gescheiterten Initialisierung (AK04):** `lifecycle::abort_initialization($adaptivequiz, $attemptid)`,
auch für das Lab. `uniqueid = 0` allein beweist nichts. Entfernt wird nur, wenn alles zutrifft:
- in Bearbeitung;
- mindestens `ABORT_MINIMUM_AGE` (60 s) alt;
- Item- und Erstellungs-Sperre der Person frei;
- kein Question-Attempt in der Usage;
- unter den Sperren erneut geprüft.

Rückgabe: `aborted` oder der Grund dagegen (`gone`, `state`, `young`, `busy`, `questions`).

**Inventur (AK05):** `lifecycle::inventory(?int $instanceid)` liest nur. Sie zählt:
- Zeilen ohne Usage;
- Versuche in Bearbeitung ohne Usage (zwischen Start und erster Frage oder abgebrochen – informativ, kein Befund für
  sich);
- Usages des Moduls ohne Zeile.

Je Art liefert sie bis zu 50 IDs. Repariert wird nichts.

**Diagnose (AK06):** Spans `lifecycle_lock` mit `activity`, `exclusive`, `locked`, `found`; Fehler `attemptlost` mit
maschinenlesbarem debuginfo.

## Tests

| Test | Linie | Belegt |
|---|---|---|
| `tests/local/catmodel/lifecycle_catmodel_test.php` | v-3.0 (Test-CAT-Modell) | Start gebunden, CAT-Modell einmal; ein scheiterndes CAT-Modell hinterlässt nichts; Fault-Injection vor jedem Start-Schritt (`lock`, `insert`, `callback`, `commit`), jedem Schritt der ersten Bindung und jedem Schreib-Schritt (je `lock`, `write`, `commit`); Antwort nach Reset schreibt nichts; Versuch ohne Usage wird mit der ersten Frage gebunden; echte Prozesse: Löschen der Aktivität während eines Starts, echte Prozesse: Reset während eines Starts, Starts/Antworten/Reset/Löschen gleichzeitig über Personen und Aktivitäten mit Fingerabdruck fremder Daten |
| `tests/local/attempt/lifecycle_start_test.php` | Legacy (eingebauter Algorithmus) | dasselbe ohne Test-CAT-Modell; die Barriere sitzt im Fault-Hook am Schritt `callback` |
| `tests/local/attempt/lifecycle_test.php` | beide | Abbruch-API (abgebrochen/jung/beschäftigt/mit Fragen/abgeschlossen/weg), Inventur liest nur, Sperre braucht Transaktion, Löschen eines inzwischen gelöschten Versuchs, Löschen über die aktuelle Zeile |
| `tests/local/attempt/lifecycle_generation_test.php` | beide | Reset nach Generation (27.11.), Löschen der Aktivität jetzt in ihrer Transaktion |

Rot gegen den Stand vor dieser Version (v-3.0, gleiche Tests, alter Code):
- „scheiterndes CAT-Modell“: Die Zeile bleibt.
- „Reset während eines Starts“: Der Reset löschte die Zeile mitten im Start; die Usage wurde danach gespeichert und
  blieb ohne Zeile.
- „Antwort nach Reset“: Die Schritte der Antwort wurden geschrieben; der Fehler kam erst danach.
- „gleichzeitig“: ein Prozess mit `uniquenotpartofattempt`.

Die übrigen Tests brauchen die neue API und scheitern dort mit einem Fehler. Ihr verhaltensbezogenes Rot zeigen die
Zahntests.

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

**Nicht gemacht:**
- isolierter Vorher/Nachher-Benchmark mit Perzentilen (DoD03);
- Worker-E2E (DoD02);
- andere Fragetypen als `truefalse`.
