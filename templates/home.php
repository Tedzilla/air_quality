<?php
/** @var array $status */
/** @var string $defaultFrom */
/** @var string $defaultTo */
/** @var string $min */
/** @var string $max */
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Air quality ranking</title>
    <style>
        :root {
            --bg: #f4f1ea;
            --ink: #1c1915;
            --muted: #5c564c;
            --card: #fffdf8;
            --line: #d9d1c3;
            --accent: #2f6f4e;
            --warn: #8a3b2a;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: "Iowan Old Style", "Palatino Linotype", Palatino, serif;
            background: var(--bg);
            color: var(--ink);
        }
        main {
            max-width: 720px;
            margin: 0 auto;
            padding: 3rem 1.25rem 4rem;
        }
        h1 { font-size: 2.1rem; font-weight: 600; margin: 0 0 0.4rem; }
        .lede { color: var(--muted); margin: 0 0 2rem; line-height: 1.45; }
        form {
            display: grid;
            grid-template-columns: 1fr 1fr auto;
            gap: 0.75rem;
            align-items: end;
            background: var(--card);
            border: 1px solid var(--line);
            padding: 1rem;
            margin-bottom: 1.5rem;
        }
        label { display: block; font-size: 0.85rem; color: var(--muted); margin-bottom: 0.3rem; }
        input[type="date"] {
            width: 100%;
            padding: 0.55rem 0.6rem;
            border: 1px solid var(--line);
            background: #fff;
            font: inherit;
        }
        button {
            padding: 0.62rem 1.1rem;
            border: 0;
            background: var(--accent);
            color: #fff;
            font: inherit;
            cursor: pointer;
        }
        button:disabled { opacity: 0.6; cursor: wait; }
        .meta { font-size: 0.9rem; color: var(--muted); margin-bottom: 1.25rem; }
        .error {
            border: 1px solid #e3b6ac;
            background: #fff4f1;
            color: var(--warn);
            padding: 0.9rem 1rem;
            margin-bottom: 1rem;
        }
        .winner {
            background: var(--card);
            border: 1px solid var(--line);
            padding: 1.25rem 1.35rem;
            margin-bottom: 1rem;
        }
        .winner h2 { margin: 0 0 0.35rem; font-size: 1.5rem; }
        .winner .value { font-size: 2rem; }
        table { width: 100%; border-collapse: collapse; background: var(--card); }
        th, td { text-align: left; padding: 0.65rem 0.8rem; border-bottom: 1px solid var(--line); }
        th { font-size: 0.8rem; color: var(--muted); font-weight: 600; }
        .muted { color: var(--muted); }
        .small { font-size: 0.85rem; }
        .warn { color: var(--warn); }
        .tag {
            display: inline-block;
            font-size: 0.75rem;
            padding: 0.05rem 0.4rem;
            border: 1px solid var(--line);
            margin-right: 0.25rem;
        }
        .table-wrap { overflow-x: auto; margin-bottom: 1rem; }
        h3 { font-size: 1.05rem; margin: 1.5rem 0 0.5rem; }
        .about {
            background: var(--card);
            border: 1px solid var(--line);
            padding: 0.75rem 1rem;
            margin: -1rem 0 1.5rem;
            line-height: 1.45;
        }
        .about summary { cursor: pointer; font-weight: 600; }
        .about ul { margin: 0.6rem 0 0; padding-left: 1.2rem; }
        .about li { margin-bottom: 0.4rem; }
        @media (max-width: 640px) {
            form { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<main>
    <h1>Cleanest air, by city</h1>
    <p class="lede">
        Pick a period to rank Sofia, Plovdiv, Varna, Burgas and Ruse by average fine particulate matter
        (PM2.5, µg/m³). Measurements are downloaded regularly and stored locally.
    </p>

    <details class="about">
        <summary>What is compared, and why</summary>
        <ul>
            <li><strong>PM2.5 is the main measure.</strong> Official (reference) PM2.5 monitors exist only in
                Sofia, Varna and Ruse. Their data comes from the European Environment Agency (EEA).</li>
            <li><strong>Plovdiv and Burgas have no official PM2.5 monitor.</strong> Their PM2.5 comes from
                low-cost sensors (OpenAQ, sensor.community). These read noticeably lower than official
                monitors, in Burgas roughly 2–3 times lower. So only Sofia, Varna and Ruse can be named the
                cleanest city, and Plovdiv and Burgas are shown in a separate table.</li>
            <li><strong>PM10 is measured by official monitors in all five cities.</strong> PM10 includes
                PM2.5 plus coarser dust, so its values are higher. The PM10 ranking is the fair comparison of
                all five cities on official data.</li>
            <li>Averages use every valid hourly measurement in the period. Dates are in UTC.</li>
        </ul>
    </details>

    <form id="query-form">
        <div>
            <label for="from">From</label>
            <input id="from" name="from" type="date" required value="<?= htmlspecialchars($defaultFrom) ?>" min="<?= htmlspecialchars($min) ?>" max="<?= htmlspecialchars($max) ?>">
        </div>
        <div>
            <label for="to">To</label>
            <input id="to" name="to" type="date" required value="<?= htmlspecialchars($defaultTo) ?>" min="<?= htmlspecialchars($min) ?>" max="<?= htmlspecialchars($max) ?>">
        </div>
        <button type="submit" id="submit">Show ranking</button>
    </form>

    <?php if (empty($status['initial_ingest_complete'])): ?>
        <div class="error">
            <?php if (!empty($status['ingest_running'])): ?>
                Air-quality data is being downloaded for the first time. This takes a few minutes;
                reload the page when it has finished.
            <?php else: ?>
                No data download has completed yet<?= !empty($status['last_ingest_error']) ? ': ' . htmlspecialchars($status['last_ingest_error']) : '' ?>.
                It will be retried automatically.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <p class="meta" id="status-line">
        <?php if (!empty($status['data_window'])): ?>
            Local history: <?= htmlspecialchars($status['data_window']['from']) ?>
            to <?= htmlspecialchars($status['data_window']['to']) ?>
            (<?= (int) $status['data_window']['samples'] ?> hourly samples).
            <?php if (!empty($status['last_updated'])): ?>
                Last download: <?= htmlspecialchars($status['last_updated']) ?>.
            <?php endif; ?>
        <?php else: ?>
            No local data yet. The first EEA download may still be running.
        <?php endif; ?>
        <?php if (!empty($status['last_ingest_error'])): ?>
            Last download error: <?= htmlspecialchars($status['last_ingest_error']) ?>
        <?php endif; ?>
    </p>

    <div id="result"></div>
</main>
<script>
const form = document.getElementById('query-form');
const result = document.getElementById('result');
const button = document.getElementById('submit');

form.addEventListener('submit', async (event) => {
    event.preventDefault();
    result.innerHTML = '';
    button.disabled = true;
    const from = document.getElementById('from').value;
    const to = document.getElementById('to').value;
    try {
        const response = await fetch(`/api/ranking?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`);
        const data = await response.json();
        if (!response.ok) {
            result.innerHTML = `<div class="error">${escapeHtml(data.error || 'Request failed')}</div>`;
            return;
        }
        result.innerHTML = render(data);
    } catch (error) {
        result.innerHTML = `<div class="error">${escapeHtml(error.message)}</div>`;
    } finally {
        button.disabled = false;
    }
});

function render(data) {
    const sourceNames = { eea: 'EEA', openaq: 'OpenAQ', sensor_community: 'sensor.community' };
    const row = (row, rank) => `
        <tr>
            <td>${rank}</td>
            <td>${escapeHtml(row.city)}</td>
            <td>${row.average_pm25.toFixed(2)}</td>
            <td class="${row.coverage.complete ? '' : 'warn'}">
                ${row.coverage.percent.toFixed(1)}%${row.coverage.complete ? '' : ' ⚠'}
                <div class="muted small">${row.coverage.hours_covered} / ${row.coverage.hours_expected} h</div>
            </td>
            <td>
                ${row.sources.map((s) => `<span class="tag">${escapeHtml(sourceNames[s] || s)}</span>`).join('')}
                <div class="muted small">${row.station_count} station${row.station_count === 1 ? '' : 's'}${Object.entries(row.coverage.hours_by_source).filter(([s]) => s !== 'eea').map(([s, h]) => `, ${h} h from ${escapeHtml(sourceNames[s] || s)}`).join('')}</div>
            </td>
        </tr>
    `;
    const table = (rows, startRank) => `
        <div class="table-wrap">
        <table>
            <thead>
                <tr><th>#</th><th>City</th><th>Average PM2.5</th><th>Coverage</th><th>Source</th></tr>
            </thead>
            <tbody>${rows.map((r, i) => row(r, startRank === null ? '–' : startRank + i)).join('')}</tbody>
        </table>
        </div>
    `;
    const high = data.ranking.filter((r) => r.confidence === 'high');
    const low = data.ranking.filter((r) => r.confidence === 'low');
    const incomplete = data.ranking.filter((r) => !r.coverage.complete).map((r) => r.city);
    const missing = (data.unavailable || []).map((r) =>
        `<li><strong>${escapeHtml(r.city)}</strong> — ${escapeHtml(r.reason)}</li>`
    ).join('');
    return `
        <section class="winner">
            <div class="muted">Cleanest city in this period</div>
            <h2>${escapeHtml(data.cleanest.city)}${data.cleanest.confidence === 'low' ? ' <span class="tag warn">lower confidence</span>' : ''}</h2>
            <div class="value">${data.cleanest.average_pm25.toFixed(2)} <span class="muted">${escapeHtml(data.unit)}</span></div>
            <div class="muted small">${escapeHtml(data.cleanest_basis)}</div>
        </section>
        ${incomplete.length ? `<div class="error">Incomplete data (below ${data.coverage_threshold_percent}% of hours) for ${incomplete.map(escapeHtml).join(', ')}. Their averages may not be representative.</div>` : ''}
        ${high.length ? `<h3>Reference monitors</h3>${table(high, 1)}` : ''}
        ${low.length ? `
            <h3>Low-cost sensors only <span class="tag warn">lower confidence</span></h3>
            <p class="muted small">These cities have no official PM2.5 monitor, only low-cost sensors (senstate, SDS011).
            These sensors are uncalibrated and read noticeably lower than official monitors, so the values are not comparable with the table above.
            For a comparison of all five cities on official data, see the PM10 ranking below.</p>
            ${table(low, high.length ? null : 1)}` : ''}
        ${missing ? `<p class="muted" style="margin-top:1rem">Not ranked</p><ul>${missing}</ul>` : ''}
        ${renderPm10(data.pm10)}
    `;
}

function renderPm10(pm10) {
    if (!pm10 || !pm10.ranking.length) {
        return '';
    }
    const rows = pm10.ranking.map((r, i) => `
        <tr>
            <td>${i + 1}</td>
            <td>${escapeHtml(r.city)}</td>
            <td>${r.average_pm10.toFixed(2)}</td>
            <td class="${r.coverage.complete ? '' : 'warn'}">
                ${r.coverage.percent.toFixed(1)}%${r.coverage.complete ? '' : ' ⚠'}
                <div class="muted small">${r.coverage.hours_covered} / ${r.coverage.hours_expected} h</div>
            </td>
            <td>${r.station_count}</td>
        </tr>
    `).join('');
    const missing = pm10.unavailable.length
        ? `<p class="muted small">No official PM10 data in this period for ${pm10.unavailable.map(escapeHtml).join(', ')}.</p>`
        : '';
    return `
        <h3>All five cities on official monitors: PM10</h3>
        <p class="muted small">Every city has official EEA monitors for PM10, so this table compares all five on equal terms.
        PM10 includes PM2.5 plus coarser dust, so the values are higher than PM2.5 and the two tables are not directly comparable.</p>
        <div class="table-wrap">
        <table>
            <thead>
                <tr><th>#</th><th>City</th><th>Average PM10</th><th>Coverage</th><th>Stations</th></tr>
            </thead>
            <tbody>${rows}</tbody>
        </table>
        </div>
        ${missing}
    `;
}

function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, (char) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[char]));
}
</script>
</body>
</html>
