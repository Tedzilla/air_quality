# Clean Air Finder

A small PHP web service and UI that answers: **which Bulgarian city had the cleanest air over a given period?** It ranks Sofia, Plovdiv, Varna, Burgas and Ruse by average PM2.5 (µg/m³), using real hourly measurements stored locally.

Official PM2.5 monitors exist only in Sofia, Varna and Ruse. The app therefore also ranks all five cities by **PM10**, which official monitors measure in every city. See [PM10: comparing all five cities on official data](#pm10-comparing-all-five-cities-on-official-data).

For a walkthrough of how data flows from the sources to the answer, see [How it works](docs/how-it-works.md).

## Run

```bash
docker compose up --build
```

Open [http://localhost:8000](http://localhost:8000). The web server starts right away and the first download runs in the background: EEA takes a few seconds, the fallback sources a minute or two.

For Plovdiv, OpenAQ needs a free API key (https://explore.openaq.org → account settings) in `.env`:

```
OPENAQ_API_KEY=...
```

Without it OpenAQ is skipped.

## API

User requests only read the local SQLite database; they never call a third party.

- `GET /api/ranking?from=YYYY-MM-DD&to=YYYY-MM-DD` — cleanest city by PM2.5, ranking, coverage and confidence per city, and a `pm10` block with the PM10 ranking of all cities
- `GET /api/status` — stored data window, sources and last download
- `GET /health` — service health for monitoring (see below)

```bash
curl 'http://localhost:8000/api/ranking?from=2026-08-01&to=2026-08-31'
```

Invalid dates, `from` after `to`, future dates and periods outside the stored window return `400` with an explanation.

Until the first data download has completed, `/api/ranking` returns `503` with a `Retry-After: 60` header and the UI shows a "data is being downloaded" notice. A half-filled database would otherwise name the wrong city as cleanest. Later refreshes do not block requests: they only add or update rows, so the previous data stays available.

### Health check

`GET /health` returns `200` when the service can answer and `503` when it cannot:

| `status` | HTTP | Meaning |
|---|---|---|
| `ok` | 200 | The last download succeeded and is recent |
| `degraded` | 200 | The last download failed, but the stored data is recent enough to keep serving |
| `starting` | 503 | The first download is still running |
| `failing` | 503 | No download has completed yet and none is running |
| `stale` | 503 | No successful download for more than 2 × `REFRESH_HOURS` + 1 hours (13 h by default) |
| `unhealthy` | 503 | The database cannot be read |

"Is a download running" is read from the ingest lock (`flock`), not from a database flag. The OS releases the lock when the process exits, even after a crash, so the status cannot get stuck on "running".

A download run counts as failed when the EEA download fails for every city. Cities where EEA simply has no data (Plovdiv, Burgas) are not failures, and a failing fallback source only affects its own city. A failed run records `last_ingest_error` and keeps `last_ingest_at` at the previous success, so the data's age keeps growing until `/health` reports `stale`.

## Data sources

| Priority | Source | Used for | Sensors |
|---|---|---|---|
| 1 | [EEA air quality download service](https://www.eea.europa.eu/en/datahub/datahubitem-view/778ef9f5-6293-4846-badd-56a29c70880d) (Up-To-Date / E2a) | Sofia, Varna, Ruse | official reference monitors |
| 2 | [OpenAQ](https://openaq.org) v3 API | Plovdiv | 1 low-cost sensor (senstate) within 20 km |
| 3 | [sensor.community](https://sensor.community) daily archive ([ODbL](https://opendatacommons.org/licenses/odbl/)) | Burgas | up to 10 low-cost SDS011 sensors within 10 km |

- **EEA first.** Stations are assigned to a city by EEA's own city mapping. Only samples with validity flags 1–3 are kept; negatives and missing values are dropped.
- **Coverage check.** After each download the app computes, per city, the share of hours in the 6-month window that have data. A lower-priority source is used for a city only when the sources above it cover less than 75% of the hours.
- **No double counting.** For each city and hour only the highest-priority source with data is used.
- **Refresh.** Data is downloaded every 6 hours inside the container. Later runs fetch only new hours. History older than 6 months is pruned.

EEA currently has no hourly PM2.5 for Plovdiv and Burgas, which is why the fallback sources exist.

PM10 is downloaded from EEA only, for all five cities, and stored in its own table (`pm10_measurements`). It does not use fallbacks or the PM2.5 source precedence.

## Low-cost sensors and why Plovdiv and Burgas are ranked separately

Plovdiv and Burgas are measured only by **low-cost sensors**, while Sofia, Varna and Ruse have official reference monitors. The two kinds of data are not directly comparable.

**What the data showed:**

| Period | Sofia | Varna | Ruse | Plovdiv (low-cost) | Burgas (low-cost) |
|---|---|---|---|---|---|
| June 2026 | 9.17 | 10.32 | 10.00 | 6.14 | 3.22 |
| August 2026 | 10.27 | 9.65 | 12.08 | 6.58 | 3.46 |
| November 2026 | 10.12 | 7.76 | 14.87 | 15.71 | 3.55 |

- Burgas reads about 3–4 µg/m³ in every month, roughly a third of the reference cities. Low-cost optical sensors such as the SDS011 are known to under-read, and their accuracy depends on humidity and calibration. The low numbers say more about the sensors than about the air.
- Plovdiv relies on a single sensor, so one device's bias decides the city's result. It comes out cleanest in summer and dirtiest in November.
- If all five cities were ranked together, Burgas would be the "cleanest city" almost every month because of its sensors.

**What the app does:**

1. **Outlier filter.** When a city has at least 3 low-cost sensors from the same source, an hourly value more than 3× the median of the others and more than 10 µg/m³ above it is marked `excluded`. It stays in the database but is ignored by coverage and ranking. This removed a broken Burgas sensor (#23418) that read up to 991 µg/m³: 969 of its hours were excluded and its August mean fell from 68.4 to 3.3.
2. **Confidence.** Each station is graded `reference` (EEA, and OpenAQ locations flagged as monitors) or `low_cost` (senstate, sensor.community). A city has `high` confidence when at least 75% of its covered hours come from reference monitors, `low` otherwise.
3. **Separate ranking.** `cleanest` is chosen only among high-confidence cities. Low-confidence cities are still listed in `ranking` after them, and the UI shows them in a separate "lower confidence" table. If no city has reference data for the period, `cleanest` falls back to the low-confidence cities and is marked as such.

**Trade-off:** all five cities are shown, but Plovdiv and Burgas cannot win the PM2.5 ranking against cities with official data. The alternative, a correction factor for low-cost sensors, would need co-located reference data to calibrate against, which these cities don't have. The PM10 ranking below fills that gap.

**Known limitation:** the outlier filter catches only values that are too high. One Burgas sensor (#53351) reads a constant ~1.7 µg/m³ and is not removed. It does not affect `cleanest`, because Burgas is in the low-confidence group.

## PM10: comparing all five cities on official data

**Why PM10.** I looked for official PM2.5 data for Plovdiv and Burgas and found none:

- The EEA up-to-date dataset has only **4 PM2.5 stations in all of Bulgaria**: two in Sofia, one in Varna and one in Ruse. EEA receives this data from the Bulgarian Executive Environment Agency, so the national network has no other PM2.5 monitors to offer.
- The EEA verified dataset (E1a) has no PM2.5 for Plovdiv or Burgas since 2023.
- Other aggregators (e.g. WAQI) only republish low-cost or the same official data, mostly without history.

Both cities do have **two official PM10 monitors each, with about 98% hourly coverage**. PM10 is all particles up to 10 µm, so it includes PM2.5 plus coarser dust. It is not the same measure, but it is real, official and available for every city.

**Why not estimate PM2.5 from PM10.** I compared both at the stations that measure both (May–November 2026):

| Station | PM2.5 / PM10 ratio | Hourly correlation |
|---|---|---|
| Ruse | 0.54 | 0.58 |
| Sofia (BG0050A) | 0.36 | 0.63 |
| Varna | 0.49 | 0.56 |

The ratio differs between stations (0.36–0.54) and between months (0.27–0.66). An estimated PM2.5 would carry an error of roughly ±30%, more than the differences between the cities. It would also no longer be a real measurement. So PM10 is shown as its own ranking, not converted.

**What it shows:**

| Period | PM10, cleanest → dirtiest (µg/m³) |
|---|---|
| June 2026 | Burgas 18.3, Varna 20.6, Plovdiv 21.1, Sofia 22.8, Ruse 24.0 |
| August 2026 | Burgas 19.1, Varna 19.2, Plovdiv 21.1, Ruse 21.9, Sofia 24.1 |
| November 2026 | Varna 16.4, Ruse 20.6, Sofia 21.9, Burgas 23.7, Plovdiv 29.1 |

On official data Burgas is close to Varna, the cleanest reference city, and not 2–3 times cleaner as its low-cost PM2.5 sensors suggest. In November it is in fourth place while its low-cost sensors still read ~3.4 µg/m³. This confirms the decision to keep low-cost PM2.5 out of the main ranking.

**How it is shown.** The API returns PM10 in a separate `pm10` block. The UI shows it as a third table, "All five cities on official monitors: PM10", below the PM2.5 results, and explains on the page what is compared and why. The PM2.5 answer stays the main result, because PM2.5 is what the assignment asks for and is the more health-relevant measure.

**Limitations:** a city's PM10 average mixes stations of different types. For example, the two Burgas stations average about 13 and 27.5 µg/m³ over six months. A city with more traffic or industrial stations can look worse than one measured only at background sites.

## Tests

```bash
docker compose run --rm test
```

This builds a separate `test` image (the app plus PHPUnit) and runs the whole suite in about 3 seconds. No network access is needed: external sources are replaced by fakes. Add `vendor/bin/phpunit --testdox` at the end to list the tests by name.

**Unit** (`tests/Unit`, real SQLite in a temporary directory):
- **Date validation:** missing, malformed and impossible dates, reversed periods, future dates, periods outside the stored history, an empty database.
- **Ranking:** order by average, averaging over all stations, source precedence per hour (a fallback only fills gaps and is never double counted), the confidence rule, low-cost cities not being named cleanest, excluded samples, coverage, unavailable cities, the PM10 ranking.
- **Outlier filter:** what is and is not excluded, re-evaluation on every run, isolation between sources.
- **Coverage:** covered hours per source, longest gap.

**Integration** (`tests/Integration`):
- **API:** the real app in PHP's built-in server: `200` for a valid ranking, `400` with a message for each kind of bad request, `404` for unknown paths, `/api/status` and the HTML page.
- **Ingest resilience:** EEA replaced by a local fake server that returns HTTP 500, a non-zip body or nothing at all. Stored data must survive and the app must keep answering. Also covered: a fallback with one failing sensor, a fallback that cannot list sensors, fallbacks skipped when EEA coverage is complete, a successful EEA download of PM2.5 and PM10, and refusing a second ingest while one is running.
- **Parquet reading:** DuckDB keeps only valid (flags 1–3), non-negative hourly values.

## Layout

```
bin/ingest.php      download EEA (+ OpenAQ / sensor.community fallbacks) → SQLite
bin/scheduler.php   refresh every 6 hours
public/index.php    web UI + JSON API
src/                application code
tests/              PHPUnit tests (Unit, Integration, Support = fakes and helpers)
```
