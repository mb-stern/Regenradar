# Regenradar für IP-Symcon

Ein modernes HTML-Visualisierungsmodul für **IP-Symcon**, das Wetterdaten aus **OpenWeather OneCall** und der eigenen Wetterstation mit einem animierten Regenradar kombiniert.

Voraussetzung für die Wettervorhersage ist ein installiertes und konfiguriertes **OpenWeatherOneCall** Modul.

Das Modul wurde für Desktop, Tablet und Smartphone optimiert und legt besonderen Wert auf eine schnelle Darstellung sowie möglichst wenig unnötigen Netzwerkverkehr.

---

## Funktionen

* 🌧️ Animiertes Regenradar

  * RainViewer
  * Rainbow API
* 🗺️ Mehrere Kartenstile

  * OpenStreetMap
  * Topo
  * OpenTopo
  * HOT
  * NatGeo
  * Satellite
  * OSM France
* 🌡️ Aktuelle Wetterdaten

  * Temperatur
  * Luftfeuchtigkeit
  * Wind
  * Niederschlag
  * Bewölkung
* 📅 Mehrtages-Wettervorhersage
* ▶️ Radaranimation mit Play/Pause
* ⏮️ Vor-/Zurückblättern der Radarframes
* 🎚️ Zeitschieberegler
* 🌙 Hell- und Dunkelmodus
* 📱 Optimierte Darstellung für Smartphone, Tablet und Desktop
* 🔍 Optionales Tile-Debug für Entwickler

---

## Unterstützte Radarprovider

### RainViewer

Kostenlos nutzbar. Keine Vorhersage des Regenradars möglich. Bilder im Abstand von 10 min.

### Rainbow

Die Anzahl inbegriffener Kacheln hängt vom gewählten Tarif ab. Vorhersage des Regenradars möglich. Es wird ein API-Zugang benötigt. Bilder im Abstand von 10 min.

### MeteoSwiss

Kostenlos nutzbar. Radarbilder für die Schweiz. Bilder im Abstand von 5 min. Kann aber auch für den Süddeutschen Raum verwendet werden.

---

## Aktualisierung

Standardmässig wird die Standortprognose im Hintergrund nicht abgerufen.

Das Radar wird

* sofort gestartet, sobald die Kachel sichtbar ist,
* anschliessend alle 60 Sekunden für alle drei Anbieter,
* ausschließlich solange die Visualisierung geöffnet bzw. sichtbar ist.

Beim Öffnen und Wiederöffnen nutzt die Kachel weniger als 60 Sekunden alte Radardaten direkt. Fehlen aktuelle Daten, fordert sie diese einmal an. Nach einer Verbindungsunterbrechung versucht sie den Abruf nach 5 und 15 Sekunden, danach im Minutentakt. In den ersten drei Sekunden nach dem Start lädt sie jeweils nur eine Radarkachel gleichzeitig.

Die [Rainbow-Snapshot-Abfrage](https://doc.rainbow.ai/) ist kostenlos. Neu abgerufene Kartenbilder zählen zum Kontingent. Die optionale Standortprognose hat einen eigenen Zeitplan.

---

### Optionale Standortprognose

Unter **Radar → Rainbow-Standortprognose und Variablen aktivieren** einschalten. Voraussetzung sind ein gespeicherter Rainbow-Schlüssel und ein Standort aus OpenWeather OneCall oder der Symcon-Standorteinstellung. Die Funktion ist standardmässig aus. Nach dem Einschalten sendet Symcon die Standortkoordinaten auch bei geschlossener Kachel an Rainbow. Die Auswahl des Kartenanbieters bleibt unabhängig davon.

Die [Global-Prognose](https://doc.rainbow.ai/switch-to-global/) deckt bis zu vier Stunden ab. Bei trockenem Ausblick ruft Symcon sie alle 30 Minuten ab, bei späterem Niederschlag alle 15 Minuten und bei Niederschlag innerhalb der nächsten 30 Minuten alle 5 Minuten. Der Countdown wird jede Minute lokal aktualisiert. Bei durchgehendem Betrieb sind das je nach Wetter etwa 1.440 bis 8.640 Standortabrufe in 30 Tagen, zusätzlich zu den Kartenabrufen.

**Für Automationen zuerst `ForecastValid` prüfen.** Bei Fehlern oder nach dem Abschalten bleiben die zuletzt bekannten Werte und ihre Variablen-IDs erhalten. `ForecastStatus` nennt den Zustand. Bei HTTP 429 pausiert der Standortabruf eine Stunde.

| Variable | Bedeutung |
|---|---|
| `RainNow` | Regen oder Mischregen laut Prognose für die aktuelle Minute |
| `RainStart`, `RainEnd` | Erstes zusammenhängendes Regenereignis als Unix-Zeit. 0 bedeutet kein bekannter Zeitpunkt. Bei laufendem Regen zählt der früheste bekannte Beginn. |
| `RainIn` | Minuten bis zum Regen, 0 bei laufendem Regen, −1 ohne Regen im Zeitraum |
| `RainDuration` | Verbleibende bzw. erwartete Minuten des ersten Ereignisses, −1 bei offenem Ende, 0 ohne Regen |
| `PrecipType` | Aktuelle oder nächste Niederschlagsart, einschliesslich Schnee |
| `PrecipMax`, `PrecipAmount` | Höchste Intensität in mm/h und aufsummierte Menge in mm im verbleibenden Prognosezeitraum |
| `ForecastUpdated`, `ForecastUntil` | Letzter erfolgreicher Abruf und Ende der verfügbaren Prognose |

Bei abgelehntem API-Schlüssel, fehlender Berechtigung oder erreichtem Limit erscheint der Hinweis automatisch unter **Radar** und beim betroffenen Abruf in der Kachel oder im Prognosestatus. Rainbow meldet ein verbrauchtes Monatskontingent über `quota_exceeded`.

Der Abschnitt **Radar** zeigt beim Öffnen die Abrufe dieser Instanz im aktuellen Kalendermonat. Auch fehlgeschlagene HTTP-Versuche zählen, Cachetreffer dagegen nicht. Der Zähler trennt Kartenbilder, Standortprognosen und kostenlose Snapshots. Die verbindliche Abrechnung richtet sich nach dem [Rainbow-Tarif](https://developer.rainbow.ai/#pricing).

## Voraussetzungen

* IP-Symcon 8.2 oder neuer
* OpenWeather OneCall Modul (für die Wettervorhersage und Anzeige der Istwerte ohne Wetterstation)

---

## Konfiguration

### Wetter

Es können entweder

* die Variablen des OpenWeather-Moduls verwendet werden

oder

* eigene Variablen (Temperatur, Luftfeuchtigkeit, Wind und Niederschlag) ausgewählt werden.

### Radar

Einstellbar sind

* Radarprovider
* Autoplay (erhöht die Anzahl der Kachelabrufe, insbesondere bei Rainbow)
* Tile-Debug
* Rainbow-API-Schlüssel und Vorhersagedauer

Die Instanz speichert Radarmetadaten für 30 Sekunden zwischen. Bei fehlenden Bildern erfolgen bis zu drei Wiederholungen nach 5, 15 und 60 Sekunden. Bei einem Anfragelimit pausiert der Abruf mindestens eine Minute.

RainViewer lädt höchstens 90 Radarkacheln pro Minute und Ansicht. Bei grossen Karten kann die Animation während des ersten Durchlaufs warten. Mehrere Geräte mit derselben IP teilen sich dieses lokale Limit nicht.

Rainbow verwendet für alle Niederschlagsbilder `precip-global` mit der Farbpalette 8 und liefert seine PNGs über den HTML-SDK-Kanal von Symcon. Der API-Schlüssel bleibt auf dem Server. Die statische Kachelvorschau ohne aktive SDK-Verbindung kann deshalb keine Rainbow-Bilder laden.

Die Zeitangabe warnt bei MeteoSchweiz nach 15 Minuten und bei den übrigen Anbietern nach 25 Minuten vor alten Daten. Für Rainbow zählt der Snapshot, auch wenn gerade eine Prognose angezeigt wird.

### Darstellung

* Kartenstil (Standard Street)
* Startzoom

Die Kachel übernimmt automatisch das helle oder dunkle Design der Symcon-Visualisierung. Massgeblich sind ausschliesslich die Hintergrund- und Textfarbe der Kachel in Symcon.

Für OpenFreeMap stehen Liberty, Bright und Positron zur Auswahl. Bisherige Einstellungen für Automatisch, Dark und Fiord verwenden Positron. Die Karte bleibt auch bei dunklen Bedienfeldern hell.

Nur bei diesen Optionen lädt die Kachel [MapLibre GL JS](https://github.com/maplibre/maplibre-gl-js) und [MapLibre GL Leaflet](https://github.com/maplibre/maplibre-gl-leaflet) von unpkg.com. [OpenFreeMap](https://openfreemap.org/) liefert die Karte ohne API-Schlüssel. Bei fehlendem WebGL oder wenn der Kartenstil nicht geladen werden kann, verwendet die Kachel Street.

---

## Einheitliche Radarfarben und Zoom

Alle drei Provider verwenden die offizielle Universal-Blue-Intensitätsskala. Die schmale Legende zeigt geschätzte Niederschlagsintensitäten; die Einheit mm/h steht direkt hinter jedem Wert. dBZ-Angaben und die zusätzliche Überschrift entfallen. Die Umrechnung zwischen Reflektivität und Niederschlagsrate ist eine Näherung; unterschiedliche Messverfahren werden dadurch nicht identisch. Die Regenpalette ist einheitlich; Rainbow liefert fertig eingefärbte Universal-Blue-Bilder. Dessen Schneefarben können von der MeteoSchweiz-Darstellung abweichen.

Kartenzoom ist bis 18 möglich. RainViewer liefert native Radardetails bis Zoom 7, Rainbow bis Zoom 12, MeteoSchweiz ein 1-km-Raster. Darüber werden die vorhandenen Daten nur vergrößert.

RainViewer zeigt etwa zwei Stunden Vergangenheit ohne Vorschau. Rainbow zeigt zwei Stunden Vergangenheit und je nach Einstellung bis vier Stunden Vorschau (Standard eine Stunde). MeteoSchweiz zeigt bis zu 25 Messbilder aus zwei Stunden, auch über Mitternacht UTC hinweg. Es gibt keine Vorschau.

## Bedienung

Den Radarprovider direkt im Auswahlfeld über der Farbskala wechseln. Beim Wechsel lädt Symcon die Kachel neu. Für Rainbow muss ein API-Schlüssel in der Modulkonfiguration hinterlegt sein.

Die Visualisierung bietet

* Play/Pause
* Vorheriger Frame
* Nächster Frame
* Zeitschieberegler
* Wettervorhersage mit Detailinformationen
* automatische Aktualisierung der Radarbilder
* umschalten des Radar-Provider

---

## Performance

Das Modul verwendet mehrere Optimierungen:

* Wiederverwendung bereits geladener Radar-Tiles duch Java Cache
* Aktualisierung nur bei sichtbarer Visualisierung
* automatische Größenanpassung für Desktop und Mobilgeräte
* minimale Netzwerklast

---

## Entwicklung

Das Modul wurde speziell für den Einsatz in IP-Symcon entwickelt.

Feedback, Verbesserungsvorschläge und Pull Requests sind jederzeit willkommen.

---

## Versionen

**Version 1.8 (27.12.2026)**
* Rainbow Global mit optionaler Standortprognose, Regenbeginn und Regenende sowie monatlichem Abrufzähler.
* Neue OpenFreeMap-Kartenstile Liberty, Bright und Positron. Die Bedienfelder übernehmen das Symcon-Design.
* Sofortiger Radarstart, weniger doppelte Anfragen und automatische Wiederholung bei Verbindungsproblemen.

**Version 1.7 (16.12.2026)**
* MeteoSwiss zeigt zwei Stunden Radarhistorie. Fehlende Bilder werden automatisch nachgeladen.
* Der Rainbow-Schlüssel bleibt auf dem Server. Der Bildpuffer ist auf 64 KiB begrenzt.

**Version 1.6 (15.11.2026)**
* Schmalere Legende mit mm/h direkt am Wert, ohne dBZ und Zusatzüberschrift.
* Teilweise fehlende Radarbilder und MeteoSwiss-Tageswechsel korrigiert.

**Version 1.5 (25.10.2026)**
* Radar-Anzeige und Aktualisierung verbessert, Vollbildunterstützung ergänzt.

**Version 1.4 (08.08.2026)**
* Codebereinigung nach Store-Review.

**Version 1.3 (03.08.2026)**
* Vorschau mit Rainbow nun bis 4 Stunden möglich. Der Wert ist konfigurierbar. Achtung hoher API-Call Verbrauch.

**Version 1.2 (14.07.2026)**
* Neuer Radar-Provider 'Meteo Swiss' liefert Bilder im fünf Minuten Abstand, leider nur rings um die Schweiz.
* Vereinheitlichung der Farben über alle Radar-Provider und Anzeige der Regenmenge in Millimeter.
* Radar Konfiguration vereinfacht
* Umschalten des Radarprovider über die Visu
* Diverse kleinere Anpassungen

**Version 1.1 (12.07.2026)**
* Rückfall auf Location Control bei nicht oder nicht komplett konfigurierter OpenWeatherOneCall-Instanz.

**Version 1.0 (11.07.2026)**
* Inititale Version.

---

## Lizenz

MIT License

---

## Unterstützung

Falls dir das Modul gefällt und du die Weiterentwicklung unterstützen möchtest:

**PayPal:** https://paypal.me/mbstern
