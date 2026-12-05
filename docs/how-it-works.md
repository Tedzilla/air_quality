# How Clean Air Finder works

This document follows the data from the external sources to the answer a user sees. For setup, the API and design decisions, see the [README](../README.md).

## In short

- **Data is stored per hour:** one row per station per hour.
- **The user sees one number per city:** the average PM2.5 over the whole selected period.
- Hourly values are never shown. They are the raw material the average is computed from.

```mermaid
flowchart LR
    EEA["EEA<br/>hourly parquet"] --> I[Ingest<br/>every 6 h]
    OAQ["OpenAQ<br/>hourly means"] --> I
    SC["sensor.community<br/>~2.5 min readings"] --> I
    I --> DB[("SQLite<br/>one row per<br/>station per hour")]
    DB --> R["Ranking query<br/>average per city"]
    R --> API["/api/ranking"]
    API --> UI[Web UI]
```

## 1. Where the data comes from and in what form

| Source | Used for | What it returns | What the app does with it |
|---|---|---|---|
| **EEA** (European Environment Agency) | PM2.5 for Sofia, Varna and Ruse; PM10 for all five cities | A ZIP of Parquet files, one per station, with **hourly values**, each carrying a validity flag | DuckDB keeps only rows with validity flag 1–3, a non-negative value and aggregation type `hour` |
| **OpenAQ** | PM2.5 for Plovdiv | Ready-made **hourly means** per sensor (`/v3/sensors/{id}/hours`) | Drops hours built from less than 50% of the expected readings, and hours OpenAQ flags as suspect |
| **sensor.community** | PM2.5 for Burgas | A daily CSV archive per sensor with **raw readings every ~2.5 minutes** | Averages readings per hour and drops hours with fewer than 6 readings. Indoor sensors and saturated values (999.9) are skipped |

All three sources end up in the same shape: **"station X, hour Y (UTC), value Z"**.

OpenAQ and sensor.community are fallbacks. A fallback is used for a city only when the sources ranked above it cover less than 75% of the hours in the 6-month window. See the README for why Plovdiv and Burgas need them and why their low-cost sensors are ranked separately.

## 2. How it is stored

The SQLite table `measurements` holds one row per **station + hour**:

```
sampling_point        observed_at           pm25   source
BG/SPO-BG0050A_...    2026-08-01T00:00:00   9.4    eea
BG/SPO-BG0050A_...    2026-08-01T01:00:00   8.7    eea
openaq:12345          2026-08-01T00:00:00   6.1    openaq
```

Six months of hourly data is about 4,400 hours per station. That is currently around 47,000 rows for PM2.5. PM10 lives in a separate table, `pm10_measurements`, with the same structure and a similar row count.

Other columns mark samples removed by the outlier filter (`excluded`). The `stations` table records whether each station is an official reference monitor or a low-cost sensor.

## 3. How it is kept up to date

- The app downloads new data **every 6 hours** (`bin/scheduler.php`). The first download starts in the background when the container starts.
- **EEA** is downloaded again for the full 6 months each time, because it only takes a few seconds. Rows are upserted: an existing hour is updated, a new hour is added, nothing is duplicated.
- **OpenAQ** and **sensor.community** fetch only the hours after the last stored one for each sensor, because they are slow.
- Every run **deletes data older than 6 months**, so the database always holds the window the assignment requires.
- If a source is down or returns bad data, the error is recorded and the stored data is left untouched. The app keeps answering from what it already has.
- Until the **first** download has completed, the ranking is refused with `503` and the UI says the data is still downloading, because a half-filled database would give a wrong answer. `GET /health` reports the state (`starting`, `ok`, `degraded`, `stale`, ...).

User requests never call any external source. They read only the local database.

## 4. What happens when the user presses the button

Example: the user picks **1–31 August**.

1. **Validate the dates:** correct format, real calendar dates, `from` not after `to`, not in the future, inside the stored history. Otherwise the API returns `400` with a clear message.
2. **Select the hours:** all hourly rows from `2026-08-01T00:00` up to, but not including, `2026-09-01T00:00`.
3. **Pick one source per city and hour:** only data from the highest-priority source that has a value for that hour is used (EEA → OpenAQ → sensor.community). A station published by several sources is never counted twice.
4. **Average:** a city's result is the average of all those hourly values, across all its stations.
5. **Rank:** cities are sorted by average, lowest first. The "cleanest city" is chosen only among cities measured by official monitors.

The answer is **one number per city**, plus its coverage (how many of the hours have data), its sources and a confidence level. A second ranking by PM10 compares all five cities on official data.

## Why hourly and not daily

The assignment asks for the average PM2.5 over a period and does not say how data should be shown. So the **display** is a single number per city. The real question is how to **store** the data, and hourly storage has clear advantages:

- **It is the finest resolution EEA provides.** Daily averages can always be computed from hours, but not the other way round.
- **Coverage is exact:** "Varna has data for 707 of 744 hours". A daily value would hide that it was computed from, say, only 3 hours.
- **Source precedence works per hour:** OpenAQ fills exactly the hours EEA is missing, without overlap.
- **The outlier filter** compares sensors within the same hour.

The cost is more rows and a slower query for long periods. The planned fix is a precomputed table with one row per city per hour, so a query reads about 4,400 rows per city whatever the period length.

## Things worth knowing

1. **Average of hours is not the same as average of daily averages** when data has gaps. A day with 20 hours of data weighs five times more than a day with 4. Averaging hours describes the overall level over the period more accurately.
2. **A station with more measurements weighs more in its city's average.** Sofia has two PM2.5 stations; when one has a gap, the other covers that hour alone. The alternative is to average each station first and then average across stations. That treats stations equally but gives a station with a few hours of data as much weight as one with complete data.
3. **Dates are in UTC.** "1 August" starts at 03:00 Bulgarian summer time, not at local midnight.
4. **EEA data is "Up-To-Date" (E2a), not yet verified.** Verified data (E1a) is published only the following year, so for the last 6 months there is no other option.
