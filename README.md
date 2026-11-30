# Clean Air Finder

A small PHP web service and UI that answers: **which Bulgarian city had the cleanest air over a given period?** It ranks Sofia, Plovdiv, Varna, Burgas and Ruse by average PM2.5 (µg/m³), using real hourly measurements stored locally.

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

- `GET /api/ranking?from=YYYY-MM-DD&to=YYYY-MM-DD` — cleanest city, ranking, coverage and confidence per city
- `GET /api/status` — stored data window, sources and last download

```bash
curl 'http://localhost:8000/api/ranking?from=2026-08-01&to=2026-08-31'
```

Invalid dates, `from` after `to`, future dates and periods outside the stored window return `400` with an explanation.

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

**Trade-off:** all five cities are shown, but Plovdiv and Burgas cannot win against cities with official data. The alternative, a correction factor for low-cost sensors, would need co-located reference data to calibrate against, which these cities don't have.

**Known limitation:** the outlier filter catches only values that are too high. One Burgas sensor (#53351) reads a constant ~1.7 µg/m³ and is not removed. It does not affect `cleanest`, because Burgas is in the low-confidence group.

## Layout

```
bin/ingest.php      download EEA (+ OpenAQ / sensor.community fallbacks) → SQLite
bin/scheduler.php   refresh every 6 hours
public/index.php    web UI + JSON API
src/                application code
```
