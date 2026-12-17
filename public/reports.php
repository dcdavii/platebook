<?php

require __DIR__ . '/../includes/bootstrap.php';
$book = require_lab_book();
if (
    !lab_book_has_curve_workspace($book)
    && !lab_book_has_calib_workspace($book)
    && !lab_book_has_hts_workspace($book)
) {
    flash('Reports belong to a curve, calibration, or HTS lab book. Open one from the shelf.', 'error');
    redirect('index.php');
}
$bookId = (int) $book['lab_book_id'];
$ui = lab_book_ui($book);
$midLabel = midpoint_label($book);
$catalog = reports_catalog($book);
$keys = array_keys($catalog);
$reportKey = (string) ($_GET['r'] ?? ($keys[0] ?? ''));
if ($reportKey === 'quiet') {
    $reportKey = 'inactive';
}
if ($reportKey === '' || !isset($catalog[$reportKey])) {
    $reportKey = $keys[0] ?? '';
}
$report = $reportKey !== '' ? $catalog[$reportKey] : null;

if (lab_book_has_calib_workspace($book)) {
    require __DIR__ . '/reports_calib.php';
    return;
}
if (lab_book_has_hts_workspace($book)) {
    require __DIR__ . '/reports_hts.php';
    return;
}

$compounds = [];
$cellLines = [];
if (in_array($reportKey, ['potency', 'median'], true)) {
    $compoundStmt = db()->prepare('SELECT compound_id, name FROM compound WHERE lab_book_id = ? ORDER BY name');
    $compoundStmt->execute([$bookId]);
    $compounds = $compoundStmt->fetchAll();
    $cellStmt = db()->prepare('SELECT cell_line_id, name FROM cell_line WHERE lab_book_id = ? ORDER BY name');
    $cellStmt->execute([$bookId]);
    $cellLines = $cellStmt->fetchAll();
}

$compoundId = (int) ($_GET['compound_id'] ?? 0);
$cellLineId = (int) ($_GET['cell_line_id'] ?? 0);
$start = trim((string) ($_GET['start'] ?? ''));
$end = trim((string) ($_GET['end'] ?? ''));
if ($start !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
    $start = '';
}
if ($end !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
    $end = '';
}
$threshold = $_GET['threshold'] ?? '3';
$cutoff = trim((string) ($_GET['cutoff'] ?? $_GET['weeks'] ?? ''));
if ($cutoff !== '' && ctype_digit($cutoff)) {
    // Old ?weeks=N bookmarks → convert to a cutoff date.
    $cutoff = date('Y-m-d', strtotime('-' . max(1, (int) $cutoff) . ' weeks'));
}
if ($cutoff === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoff)) {
    $cutoff = date('Y-m-d', strtotime('-8 weeks'));
}

$assays = $ui['assay_types'] ?? ['dose-response', 'enzyme kinetics', 'time course'];
$assay = (string) ($_GET['assay_type'] ?? ($assays[0] ?? 'dose-response'));
if (!in_array($assay, $assays, true)) {
    $assay = $assays[0] ?? 'dose-response';
}

$doses = [];
$selectedDose = '';
$meanRows = [];
$potencyRows = [];
$medianResults = [];
$thresholdValue = null;
$weakRows = [];
$missingRows = [];
$coverageRows = [];
$inactiveRows = [];

if ($reportKey === 'potency') {
    $sql = "
        SELECT e.experiment_id, e.experiment_date, e.assay_type, e.plate_id, e.reader_channel,
               c.name AS compound_name, cl.name AS cell_line_name,
               t.name AS technician_name,
               f.fit_id, f.model_name, f.ec50_or_km, f.r_squared, m.name AS modeler_name
        FROM experiment e
        JOIN compound c ON c.compound_id = e.compound_id
        JOIN cell_line cl ON cl.cell_line_id = e.cell_line_id
        JOIN researcher t ON t.researcher_id = e.technician_id
        LEFT JOIN model_fit f ON f.experiment_id = e.experiment_id
        LEFT JOIN researcher m ON m.researcher_id = f.modeler_id
        WHERE e.lab_book_id = ?
          AND e.assay_type = 'dose-response'
    ";
    $params = [$bookId];
    if ($compoundId > 0) {
        $sql .= ' AND e.compound_id = ?';
        $params[] = $compoundId;
    }
    if ($cellLineId > 0) {
        $sql .= ' AND e.cell_line_id = ?';
        $params[] = $cellLineId;
    }
    if ($start !== '') {
        $sql .= ' AND e.experiment_date >= ?';
        $params[] = $start;
    }
    if ($end !== '') {
        $sql .= ' AND e.experiment_date <= ?';
        $params[] = $end;
    }
    $sql .= ' ORDER BY f.ec50_or_km IS NULL, f.ec50_or_km ASC, e.experiment_date';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $potencyRows = $stmt->fetchAll();
} elseif ($reportKey === 'median') {
    $sql = "
        SELECT c.compound_id, c.name AS compound_name, c.compound_class, f.ec50_or_km
        FROM experiment e
        JOIN model_fit f ON f.experiment_id = e.experiment_id
        JOIN compound c ON c.compound_id = e.compound_id
        WHERE e.lab_book_id = ?
          AND e.assay_type = 'dose-response'
          AND f.model_name = 'Hill'
    ";
    $params = [$bookId];
    if ($cellLineId > 0) {
        $sql .= ' AND e.cell_line_id = ?';
        $params[] = $cellLineId;
    }
    $sql .= ' ORDER BY c.name, f.ec50_or_km';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $grouped = [];
    foreach ($stmt->fetchAll() as $row) {
        $id = $row['compound_id'];
        if (!isset($grouped[$id])) {
            $grouped[$id] = [
                'name' => $row['compound_name'],
                'class' => $row['compound_class'],
                'values' => [],
            ];
        }
        $grouped[$id]['values'][] = (float) $row['ec50_or_km'];
    }
    $thresholdValue = is_numeric($threshold) ? (float) $threshold : null;
    foreach ($grouped as $group) {
        $medianValue = median($group['values']);
        $medianResults[] = [
            'name' => $group['name'],
            'class' => $group['class'],
            'n' => count($group['values']),
            'median' => $medianValue,
            'below' => $thresholdValue !== null && $medianValue !== null && $medianValue < $thresholdValue,
        ];
    }
    usort($medianResults, static function ($a, $b) {
        return $a['median'] <=> $b['median'];
    });
} elseif ($reportKey === 'weak') {
    $weakStmt = db()->prepare("
        SELECT e.experiment_id, e.experiment_date, e.assay_type, e.plate_id, e.reader_channel,
               c.name AS compound_name, cl.name AS cell_line_name,
               t.name AS technician_name, m.name AS modeler_name,
               f.fit_id, f.model_name, f.ec50_or_km, f.r_squared
        FROM model_fit f
        JOIN experiment e ON e.experiment_id = f.experiment_id
        JOIN compound c ON c.compound_id = e.compound_id
        JOIN cell_line cl ON cl.cell_line_id = e.cell_line_id
        JOIN researcher t ON t.researcher_id = e.technician_id
        JOIN researcher m ON m.researcher_id = f.modeler_id
        WHERE e.lab_book_id = ? AND f.r_squared < 0.9
        ORDER BY f.r_squared ASC, e.experiment_date
    ");
    $weakStmt->execute([$bookId]);
    $weakRows = $weakStmt->fetchAll();
} elseif ($reportKey === 'missing') {
    $missingStmt = db()->prepare("
        SELECT e.experiment_id, e.experiment_date, e.assay_type, e.plate_id, e.reader_channel,
               c.name AS compound_name, cl.name AS cell_line_name, t.name AS technician_name,
               COUNT(ms.measurement_id) AS point_count
        FROM experiment e
        JOIN measurement ms ON ms.experiment_id = e.experiment_id
        JOIN compound c ON c.compound_id = e.compound_id
        JOIN cell_line cl ON cl.cell_line_id = e.cell_line_id
        JOIN researcher t ON t.researcher_id = e.technician_id
        LEFT JOIN model_fit f ON f.experiment_id = e.experiment_id
        WHERE e.lab_book_id = ? AND f.fit_id IS NULL
        GROUP BY e.experiment_id, e.experiment_date, e.assay_type, e.plate_id, e.reader_channel, c.name, cl.name, t.name
        ORDER BY e.experiment_date DESC
    ");
    $missingStmt->execute([$bookId]);
    $missingRows = $missingStmt->fetchAll();
} elseif ($reportKey === 'coverage') {
    $joinDates = '';
    $params = [];
    if ($start !== '') {
        $joinDates .= ' AND e.experiment_date >= ?';
        $params[] = $start;
    }
    if ($end !== '') {
        $joinDates .= ' AND e.experiment_date <= ?';
        $params[] = $end;
    }
    $params[] = $bookId;
    $stmt = db()->prepare("
        SELECT cl.cell_line_id, cl.name, cl.species, cl.tissue,
               COUNT(e.experiment_id) AS experiment_count,
               COUNT(DISTINCT e.compound_id) AS compound_count
        FROM cell_line cl
        LEFT JOIN experiment e
            ON e.cell_line_id = cl.cell_line_id
           AND e.lab_book_id = cl.lab_book_id
           {$joinDates}
        WHERE cl.lab_book_id = ?
        GROUP BY cl.cell_line_id, cl.name, cl.species, cl.tissue
        ORDER BY experiment_count DESC, cl.name
    ");
    $stmt->execute($params);
    $coverageRows = $stmt->fetchAll();
} elseif ($reportKey === 'mean') {
    $doseStmt = db()->prepare("
        SELECT DISTINCT ms.x_value
        FROM measurement ms
        JOIN experiment e ON e.experiment_id = ms.experiment_id
        WHERE e.lab_book_id = ? AND e.assay_type = ?
        ORDER BY ms.x_value
    ");
    $doseStmt->execute([$bookId, $assay]);
    $doses = $doseStmt->fetchAll();
    $selectedDose = (string) ($_GET['dose'] ?? ($assay === 'dose-response' ? '10' : ($doses[0]['x_value'] ?? '')));
    $known = array_map(static fn ($dose) => (float) $dose['x_value'], $doses);
    if (!is_numeric($selectedDose) || !in_array((float) $selectedDose, $known, true)) {
        $selectedDose = $doses ? (string) $doses[0]['x_value'] : '';
    }
    if ($selectedDose !== '') {
        $stmt = db()->prepare("
            SELECT c.name AS compound_name, cl.name AS cell_line_name,
                   AVG(ms.response) AS mean_response, COUNT(*) AS point_count
            FROM measurement ms
            JOIN experiment e ON e.experiment_id = ms.experiment_id
            JOIN compound c ON c.compound_id = e.compound_id
            JOIN cell_line cl ON cl.cell_line_id = e.cell_line_id
            WHERE e.lab_book_id = ?
              AND e.assay_type = ?
              AND ms.x_value = ?
            GROUP BY c.compound_id, c.name, cl.cell_line_id, cl.name
            ORDER BY c.name, cl.name
        ");
        $stmt->execute([$bookId, $assay, (float) $selectedDose]);
        $meanRows = $stmt->fetchAll();
    }
} elseif ($reportKey === 'inactive') {
    // Inactive = no experiment on or after the cutoff date.
    $stmt = db()->prepare("
        SELECT cl.name, cl.species, cl.tissue, MAX(e.experiment_date) AS last_experiment
        FROM cell_line cl
        LEFT JOIN experiment e
            ON e.cell_line_id = cl.cell_line_id
           AND e.lab_book_id = cl.lab_book_id
        WHERE cl.lab_book_id = ?
        GROUP BY cl.cell_line_id, cl.name, cl.species, cl.tissue
        HAVING MAX(e.experiment_date) IS NULL OR MAX(e.experiment_date) < ?
        ORDER BY (MAX(e.experiment_date) IS NULL) DESC, MAX(e.experiment_date) ASC, cl.name ASC
    ");
    $stmt->execute([$bookId, $cutoff]);
    $inactiveRows = $stmt->fetchAll();
}

render_header($report ? $report['title'] : 'Reports', 'reports');
?>
<section class="page-guide report-workspace">
    <p class="eyebrow">Reports</p>
    <h1><?= $report ? h($report['title']) : 'Reports' ?></h1>
    <p class="guide-lede"><?= $report ? h($report['blurb']) : 'Choose a report to read ' . h($book['name']) . '.' ?></p>

    <nav class="report-picker" aria-label="Report options">
        <?php foreach ($catalog as $key => $item): ?>
            <a
                class="report-picker-item<?= $key === $reportKey ? ' is-active' : '' ?>"
                href="reports.php?r=<?= h(urlencode($key)) ?>"
                aria-current="<?= $key === $reportKey ? 'page' : 'false' ?>"
            >
                <strong><?= h($item['label']) ?></strong>
                <span><?= h($item['blurb']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
</section>

<section class="experiment-stage report-stage">
<?php if ($reportKey === 'potency'): ?>
    <form class="filters report-filters" method="get" action="reports.php">
        <input type="hidden" name="r" value="potency">
        <div class="field">
            <label for="compound_id"><?= h(ucfirst($ui['compound_singular'])) ?></label>
            <select id="compound_id" name="compound_id">
                <option value="0"<?= $compoundId === 0 ? ' selected' : '' ?>>Any</option>
                <?php render_options($compounds, 'compound_id', 'name', $compoundId); ?>
            </select>
        </div>
        <div class="field">
            <label for="cell_line_id"><?= h(ucfirst($ui['culture_singular'])) ?></label>
            <select id="cell_line_id" name="cell_line_id">
                <option value="0"<?= $cellLineId === 0 ? ' selected' : '' ?>>Any</option>
                <?php render_options($cellLines, 'cell_line_id', 'name', $cellLineId); ?>
            </select>
        </div>
        <div class="field"><label for="start">From</label><input id="start" type="date" name="start" value="<?= h($start) ?>"></div>
        <div class="field"><label for="end">Through</label><input id="end" type="date" name="end" value="<?= h($end) ?>"></div>
        <button class="button" type="submit">Run report</button>
    </form>
    <?php render_experiments_list($potencyRows, 'No experiments match those filters.', ['turn' => 'back']); ?>
<?php elseif ($reportKey === 'median'): ?>
    <form class="filters report-filters" method="get" action="reports.php">
        <input type="hidden" name="r" value="median">
        <div class="field">
            <label for="cell_line_id"><?= h(ucfirst($ui['culture_singular'])) ?></label>
            <select id="cell_line_id" name="cell_line_id">
                <option value="0"<?= $cellLineId === 0 ? ' selected' : '' ?>>Any</option>
                <?php render_options($cellLines, 'cell_line_id', 'name', $cellLineId); ?>
            </select>
        </div>
        <div class="field">
            <label for="threshold">Threshold</label>
            <input id="threshold" name="threshold" type="number" step="any" value="<?= h((string) $threshold) ?>">
        </div>
        <button class="button" type="submit">Run report</button>
    </form>
    <div class="table-wrap">
        <?php if ($thresholdValue === null): ?>
            <p class="empty">Enter a numeric threshold.</p>
        <?php elseif (!$medianResults): ?>
            <p class="empty">No fitted <?= h($midLabel) ?> values match those filters.</p>
        <?php else: ?>
            <table class="data">
                <thead>
                    <tr>
                        <th><?= h(ucfirst($ui['compound_singular'])) ?></th>
                        <th>Class</th>
                        <th class="num">Fits</th>
                        <th class="num">Median <?= h($midLabel) ?></th>
                        <th>Below <?= h(format_num($thresholdValue)) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($medianResults as $row): ?>
                        <tr>
                            <td><?= h($row['name']) ?></td>
                            <td><?= h($row['class']) ?></td>
                            <td class="num"><?= (int) $row['n'] ?></td>
                            <td class="num"><?= h(format_num($row['median'])) ?></td>
                            <td><?= $row['below'] ? '<span class="tag ok">Yes</span>' : '<span class="tag">No</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
<?php elseif ($reportKey === 'weak'): ?>
    <?php render_experiments_list($weakRows, 'Every stored fit has an R² of 0.9 or higher.', ['turn' => 'back']); ?>
<?php elseif ($reportKey === 'missing'): ?>
    <?php render_experiments_list($missingRows, 'Every recorded experiment already has a fit.', ['turn' => 'back']); ?>
<?php elseif ($reportKey === 'coverage'): ?>
    <form class="filters report-filters" method="get" action="reports.php">
        <input type="hidden" name="r" value="coverage">
        <div class="field"><label for="start">From</label><input id="start" type="date" name="start" value="<?= h($start) ?>"></div>
        <div class="field"><label for="end">Through</label><input id="end" type="date" name="end" value="<?= h($end) ?>"></div>
        <button class="button" type="submit">Run report</button>
    </form>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th><?= h(ucfirst($ui['culture_singular'])) ?></th>
                    <th>Species</th>
                    <th>Tissue</th>
                    <th class="num">Experiments</th>
                    <th class="num"><?= h($ui['compounds_nav']) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($coverageRows as $row): ?>
                    <tr>
                        <td><?= h($row['name']) ?></td>
                        <td><?= h($row['species']) ?></td>
                        <td><?= h($row['tissue']) ?></td>
                        <td class="num"><?= (int) $row['experiment_count'] ?></td>
                        <td class="num"><?= (int) $row['compound_count'] ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php elseif ($reportKey === 'mean'): ?>
    <form class="filters report-filters" method="get" action="reports.php">
        <input type="hidden" name="r" value="mean">
        <div class="field">
            <label for="assay_type">Assay</label>
            <select id="assay_type" name="assay_type">
                <?php foreach ($assays as $type): ?>
                    <option value="<?= h($type) ?>"<?= $assay === $type ? ' selected' : '' ?>><?= h(assay_label($type)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="dose"><?= h(x_label($assay)) ?></label>
            <select id="dose" name="dose">
                <?php foreach ($doses as $dose): ?>
                    <?php $value = (string) $dose['x_value']; ?>
                    <option value="<?= h($value) ?>"<?= (float) $value === (float) $selectedDose ? ' selected' : '' ?>><?= h(format_num($dose['x_value'])) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="button" type="submit">Run report</button>
    </form>
    <div class="table-wrap">
        <?php if (!$meanRows): ?>
            <p class="empty">No measurement was recorded at that value for this assay.</p>
        <?php else: ?>
            <table class="data">
                <thead>
                    <tr>
                        <th><?= h(ucfirst($ui['compound_singular'])) ?></th>
                        <th><?= h(ucfirst($ui['culture_singular'])) ?></th>
                        <th class="num">Points</th>
                        <th class="num"><?= h(y_label($assay)) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($meanRows as $row): ?>
                        <tr>
                            <td><?= h($row['compound_name']) ?></td>
                            <td><?= h($row['cell_line_name']) ?></td>
                            <td class="num"><?= (int) $row['point_count'] ?></td>
                            <td class="num"><?= h(format_num($row['mean_response'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
<?php elseif ($reportKey === 'inactive'): ?>
    <form class="filters report-filters" method="get" action="reports.php">
        <input type="hidden" name="r" value="inactive">
        <div class="field">
            <label for="cutoff">Inactive since</label>
            <input id="cutoff" name="cutoff" type="date" value="<?= h($cutoff) ?>">
        </div>
        <button class="button" type="submit">Run report</button>
    </form>
    <div class="table-wrap">
        <?php if (!$inactiveRows): ?>
            <p class="empty">Every <?= h($ui['culture_singular']) ?> has an experiment on or after <?= h(format_date($cutoff)) ?>.</p>
        <?php else: ?>
            <table class="data">
                <thead>
                    <tr>
                        <th><?= h(ucfirst($ui['culture_singular'])) ?></th>
                        <th>Species</th>
                        <th>Tissue</th>
                        <th>Last experiment</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($inactiveRows as $row): ?>
                        <tr>
                            <td><?= h($row['name']) ?></td>
                            <td><?= h($row['species']) ?></td>
                            <td><?= h($row['tissue']) ?></td>
                            <td><?= $row['last_experiment'] ? h(format_date($row['last_experiment'])) : 'Never' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
<?php else: ?>
    <p class="empty">Choose a report on the left.</p>
<?php endif; ?>
</section>
<?php
render_footer();
