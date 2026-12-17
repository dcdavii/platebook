<?php

/** @var array $book */
/** @var int $bookId */
/** @var array $ui */
/** @var array $catalog */
/** @var string $reportKey */
/** @var array|null $report */

$cutoff = trim((string) ($_GET['cutoff'] ?? ''));
if ($cutoff === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoff)) {
    $cutoff = date('Y-m-d', strtotime('-8 weeks'));
}

$weakRows = [];
$missingRows = [];
$inactiveRows = [];

if ($reportKey === 'weak') {
    $stmt = db()->prepare("
        SELECT r.calib_run_id, r.assay_name, r.plate_id, r.run_date, r.reader_channel,
               t.name AS technician_name, m.name AS modeler_name,
               c.slope, c.intercept, c.r_squared, c.fit_date
        FROM calib_curve c
        JOIN calib_run r ON r.calib_run_id = c.calib_run_id
        JOIN researcher t ON t.researcher_id = r.technician_id
        JOIN researcher m ON m.researcher_id = c.modeler_id
        WHERE r.lab_book_id = ? AND c.r_squared < 0.9
        ORDER BY c.r_squared ASC, r.run_date DESC
    ");
    $stmt->execute([$bookId]);
    $weakRows = $stmt->fetchAll();
} elseif ($reportKey === 'missing') {
    $stmt = db()->prepare("
        SELECT r.calib_run_id, r.assay_name, r.plate_id, r.run_date, r.reader_channel,
               t.name AS technician_name,
               COUNT(w.calib_well_id) AS well_count
        FROM calib_run r
        JOIN researcher t ON t.researcher_id = r.technician_id
        LEFT JOIN calib_curve c ON c.calib_run_id = r.calib_run_id
        LEFT JOIN calib_well w ON w.calib_run_id = r.calib_run_id
        WHERE r.lab_book_id = ? AND c.curve_id IS NULL
        GROUP BY r.calib_run_id, r.assay_name, r.plate_id, r.run_date, r.reader_channel, t.name
        HAVING COUNT(w.calib_well_id) > 0
        ORDER BY r.run_date DESC, r.calib_run_id DESC
    ");
    $stmt->execute([$bookId]);
    $missingRows = $stmt->fetchAll();
} elseif ($reportKey === 'inactive') {
    $stmt = db()->prepare("
        SELECT r.assay_name,
               COUNT(r.calib_run_id) AS run_count,
               MAX(r.run_date) AS last_run
        FROM calib_run r
        WHERE r.lab_book_id = ?
        GROUP BY r.assay_name
        HAVING MAX(r.run_date) IS NULL OR MAX(r.run_date) < ?
        ORDER BY (MAX(r.run_date) IS NULL) DESC, MAX(r.run_date) ASC, r.assay_name ASC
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
<?php if ($reportKey === 'weak'): ?>
    <div class="table-wrap">
        <?php if (!$weakRows): ?>
            <p class="empty">Every stored calibration curve has an R² of 0.9 or higher.</p>
        <?php else: ?>
            <table class="data">
                <thead>
                    <tr>
                        <th>No.</th>
                        <th>Date</th>
                        <th>Assay</th>
                        <th>Plate</th>
                        <th>Tech</th>
                        <th class="num">R²</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($weakRows as $row): ?>
                        <?php $href = 'calib-run.php?id=' . (int) $row['calib_run_id']; ?>
                        <tr class="is-click-row" data-href="<?= h($href) ?>">
                            <td><a class="row-stretch-link" href="<?= h($href) ?>" data-turn="back"><?= (int) $row['calib_run_id'] ?></a></td>
                            <td><?= h(format_date($row['run_date'])) ?></td>
                            <td><?= h($row['assay_name']) ?></td>
                            <td><?= h($row['plate_id']) ?></td>
                            <td><?= h($row['technician_name']) ?></td>
                            <td class="num"><?= h(format_num($row['r_squared'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
<?php elseif ($reportKey === 'missing'): ?>
    <div class="table-wrap">
        <?php if (!$missingRows): ?>
            <p class="empty">Every plate read with wells already has a calibration curve.</p>
        <?php else: ?>
            <table class="data">
                <thead>
                    <tr>
                        <th>No.</th>
                        <th>Date</th>
                        <th>Assay</th>
                        <th>Plate</th>
                        <th>Tech</th>
                        <th class="num">Wells</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($missingRows as $row): ?>
                        <?php $href = 'calib-run.php?id=' . (int) $row['calib_run_id']; ?>
                        <tr class="is-click-row" data-href="<?= h($href) ?>">
                            <td><a class="row-stretch-link" href="<?= h($href) ?>" data-turn="back"><?= (int) $row['calib_run_id'] ?></a></td>
                            <td><?= h(format_date($row['run_date'])) ?></td>
                            <td><?= h($row['assay_name']) ?></td>
                            <td><?= h($row['plate_id']) ?></td>
                            <td><?= h($row['technician_name']) ?></td>
                            <td class="num"><?= (int) $row['well_count'] ?></td>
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
            <p class="empty">Every assay has a run on or after <?= h(format_date($cutoff)) ?>.</p>
        <?php else: ?>
            <table class="data">
                <thead>
                    <tr>
                        <th>Assay</th>
                        <th class="num">Runs</th>
                        <th>Last run</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($inactiveRows as $row): ?>
                        <tr>
                            <td><?= h($row['assay_name']) ?></td>
                            <td class="num"><?= (int) $row['run_count'] ?></td>
                            <td><?= $row['last_run'] ? h(format_date($row['last_run'])) : 'Never' ?></td>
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
