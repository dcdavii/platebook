<?php

/** @var array $book */
/** @var int $bookId */
/** @var array $ui */
/** @var array $catalog */
/** @var string $reportKey */
/** @var array|null $report */

ensure_hts_support(db());

$cutoff = trim((string) ($_GET['cutoff'] ?? ''));
if ($cutoff === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoff)) {
    $cutoff = date('Y-m-d', strtotime('-8 weeks'));
}
$zThreshold = $_GET['z_threshold'] ?? '0.5';
$cvThreshold = $_GET['cv_threshold'] ?? '20';
$zValue = is_numeric($zThreshold) ? (float) $zThreshold : 0.5;
$cvValue = is_numeric($cvThreshold) ? (float) $cvThreshold : 20.0;

$lowZRows = [];
$highCvRows = [];
$hitRows = [];
$inactiveRows = [];

if ($reportKey === 'low_z') {
    $stmt = db()->prepare("
        SELECT p.hts_plate_id, p.plate_barcode, p.library_name, p.run_date, p.z_prime, p.control_cv,
               r.name AS technician_name,
               SUM(CASE WHEN w.is_hit = 1 THEN 1 ELSE 0 END) AS hit_count
        FROM hts_plate p
        JOIN researcher r ON r.researcher_id = p.technician_id
        LEFT JOIN hts_well w ON w.hts_plate_id = p.hts_plate_id
        WHERE p.lab_book_id = ? AND p.z_prime IS NOT NULL AND p.z_prime < ?
        GROUP BY p.hts_plate_id, p.plate_barcode, p.library_name, p.run_date, p.z_prime, p.control_cv, r.name
        ORDER BY p.z_prime ASC, p.run_date DESC
    ");
    $stmt->execute([$bookId, $zValue]);
    $lowZRows = $stmt->fetchAll();
} elseif ($reportKey === 'high_cv') {
    $stmt = db()->prepare("
        SELECT p.hts_plate_id, p.plate_barcode, p.library_name, p.run_date, p.z_prime, p.control_cv,
               r.name AS technician_name,
               SUM(CASE WHEN w.is_hit = 1 THEN 1 ELSE 0 END) AS hit_count
        FROM hts_plate p
        JOIN researcher r ON r.researcher_id = p.technician_id
        LEFT JOIN hts_well w ON w.hts_plate_id = p.hts_plate_id
        WHERE p.lab_book_id = ? AND p.control_cv IS NOT NULL AND p.control_cv > ?
        GROUP BY p.hts_plate_id, p.plate_barcode, p.library_name, p.run_date, p.z_prime, p.control_cv, r.name
        ORDER BY p.control_cv DESC, p.run_date DESC
    ");
    $stmt->execute([$bookId, $cvValue]);
    $highCvRows = $stmt->fetchAll();
} elseif ($reportKey === 'hits') {
    $stmt = db()->prepare("
        SELECT p.hts_plate_id, p.plate_barcode, p.library_name, p.run_date,
               w.well_coord, w.compound_label, w.raw_value, w.norm_value
        FROM hts_well w
        JOIN hts_plate p ON p.hts_plate_id = w.hts_plate_id
        WHERE p.lab_book_id = ? AND w.is_hit = 1 AND w.well_role = 'compound'
        ORDER BY p.run_date DESC, p.plate_barcode, w.well_coord
    ");
    $stmt->execute([$bookId]);
    $hitRows = $stmt->fetchAll();
} elseif ($reportKey === 'inactive') {
    $stmt = db()->prepare("
        SELECT p.library_name,
               COUNT(p.hts_plate_id) AS plate_count,
               MAX(p.run_date) AS last_run
        FROM hts_plate p
        WHERE p.lab_book_id = ?
        GROUP BY p.library_name
        HAVING MAX(p.run_date) IS NULL OR MAX(p.run_date) < ?
        ORDER BY (MAX(p.run_date) IS NULL) DESC, MAX(p.run_date) ASC, p.library_name ASC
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
<?php if ($reportKey === 'low_z'): ?>
    <form class="filters report-filters" method="get" action="reports.php">
        <input type="hidden" name="r" value="low_z">
        <div class="field">
            <label for="z_threshold">Z′ below</label>
            <input id="z_threshold" name="z_threshold" type="number" step="any" value="<?= h((string) $zThreshold) ?>">
        </div>
        <button class="button" type="submit">Run report</button>
    </form>
    <div class="table-wrap">
        <?php if (!$lowZRows): ?>
            <p class="empty">No plates have Z′ below <?= h(format_num($zValue)) ?>.</p>
        <?php else: ?>
            <table class="data">
                <thead>
                    <tr>
                        <th>Barcode</th>
                        <th>Library</th>
                        <th>Date</th>
                        <th class="num">Z′</th>
                        <th class="num">Hits</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lowZRows as $row): ?>
                        <?php $href = 'hts-plate.php?id=' . (int) $row['hts_plate_id']; ?>
                        <tr class="is-click-row" data-href="<?= h($href) ?>">
                            <td><a class="row-stretch-link" href="<?= h($href) ?>" data-turn="back"><?= h($row['plate_barcode']) ?></a></td>
                            <td><?= h($row['library_name']) ?></td>
                            <td><?= h(format_date($row['run_date'])) ?></td>
                            <td class="num"><?= h(format_num($row['z_prime'])) ?></td>
                            <td class="num"><?= (int) $row['hit_count'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
<?php elseif ($reportKey === 'high_cv'): ?>
    <form class="filters report-filters" method="get" action="reports.php">
        <input type="hidden" name="r" value="high_cv">
        <div class="field">
            <label for="cv_threshold">CV % above</label>
            <input id="cv_threshold" name="cv_threshold" type="number" step="any" value="<?= h((string) $cvThreshold) ?>">
        </div>
        <button class="button" type="submit">Run report</button>
    </form>
    <div class="table-wrap">
        <?php if (!$highCvRows): ?>
            <p class="empty">No plates have control CV above <?= h(format_num($cvValue)) ?>%.</p>
        <?php else: ?>
            <table class="data">
                <thead>
                    <tr>
                        <th>Barcode</th>
                        <th>Library</th>
                        <th>Date</th>
                        <th class="num">CV %</th>
                        <th class="num">Z′</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($highCvRows as $row): ?>
                        <?php $href = 'hts-plate.php?id=' . (int) $row['hts_plate_id']; ?>
                        <tr class="is-click-row" data-href="<?= h($href) ?>">
                            <td><a class="row-stretch-link" href="<?= h($href) ?>" data-turn="back"><?= h($row['plate_barcode']) ?></a></td>
                            <td><?= h($row['library_name']) ?></td>
                            <td><?= h(format_date($row['run_date'])) ?></td>
                            <td class="num"><?= h(format_num($row['control_cv'])) ?></td>
                            <td class="num"><?= $row['z_prime'] !== null ? h(format_num($row['z_prime'])) : '—' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
<?php elseif ($reportKey === 'hits'): ?>
    <div class="table-wrap">
        <?php if (!$hitRows): ?>
            <p class="empty">No compound wells are flagged as hits.</p>
        <?php else: ?>
            <table class="data">
                <thead>
                    <tr>
                        <th>Plate</th>
                        <th>Library</th>
                        <th>Well</th>
                        <th>Compound</th>
                        <th class="num">Raw</th>
                        <th class="num">Norm</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($hitRows as $row): ?>
                        <?php $href = 'hts-plate.php?id=' . (int) $row['hts_plate_id']; ?>
                        <tr class="is-click-row" data-href="<?= h($href) ?>">
                            <td><a class="row-stretch-link" href="<?= h($href) ?>" data-turn="back"><?= h($row['plate_barcode']) ?></a></td>
                            <td><?= h($row['library_name']) ?></td>
                            <td><?= h($row['well_coord']) ?></td>
                            <td><?= h($row['compound_label'] ?: '—') ?></td>
                            <td class="num"><?= h(format_num($row['raw_value'])) ?></td>
                            <td class="num"><?= $row['norm_value'] !== null ? h(format_num($row['norm_value'])) : '—' ?></td>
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
            <p class="empty">Every library has a plate on or after <?= h(format_date($cutoff)) ?>.</p>
        <?php else: ?>
            <table class="data">
                <thead>
                    <tr>
                        <th>Library</th>
                        <th class="num">Plates</th>
                        <th>Last plate</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($inactiveRows as $row): ?>
                        <tr>
                            <td><?= h($row['library_name']) ?></td>
                            <td class="num"><?= (int) $row['plate_count'] ?></td>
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
