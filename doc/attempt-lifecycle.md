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

**Nicht gemacht:**
- isolierter Vorher/Nachher-Benchmark mit Perzentilen (DoD03, Messkampagne);
- Worker-E2E über HTTP (DoD02); die Prozess-Tests mit echtem Adapter decken POST und Reset gleichzeitig ab
  (`lifecycle_race_test`).
