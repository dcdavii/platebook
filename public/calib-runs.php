<?php

require __DIR__ . '/../includes/bootstrap.php';
$book = require_calib_lab_book();
$bookId = (int) $book['lab_book_id'];
$ui = lab_book_ui($book);

$stmt = db()->prepare("
    SELECT r.calib_run_id, r.assay_name, r.plate_id, r.reader_channel, r.read_at, r.run_date, r.blank_od,
           t.name AS technician_name,
           c.r_squared,
           (SELECT COUNT(*) FROM calib_well w WHERE w.calib_run_id = r.calib_run_id AND w.well_role = 'sample') AS sample_count
    FROM calib_run r
    JOIN researcher t ON t.researcher_id = r.technician_id
    LEFT JOIN calib_curve c ON c.calib_run_id = r.calib_run_id
    WHERE r.lab_book_id = ?
    ORDER BY r.run_date DESC, r.calib_run_id DESC
");
$stmt->execute([$bookId]);
$rows = $stmt->fetchAll();

$withCurve = 0;
$sampleTotal = 0;
foreach ($rows as $row) {
    if ($row['r_squared'] !== null) {
        $withCurve++;
    }
    $sampleTotal += (int) $row['sample_count'];
}

render_header($ui['runs_nav'], 'calib-runs');
?>
<section class="page-guide">
    <p class="eyebrow">Plate reads</p>
    <h1><?= h($ui['runs_nav']) ?></h1>
    <p class="guide-lede">Each entry is one plate from the reader: standards, unknowns, and an optional calibration curve.</p>

    <div class="guide-facts">
        <div><span>Runs</span><strong><?= count($rows) ?></strong></div>
        <div><span>With curves</span><strong><?= $withCurve ?></strong></div>
        <div><span>Samples</span><strong><?= $sampleTotal ?></strong></div>
    </div>

    <h2 class="guide-label">How to use this page</h2>
    <ol class="guide-steps">
        <li>Open a run number to inspect wells, blanks, and any stored curve.</li>
        <li>Record a new plate when the reader export is ready to enter.</li>
        <li>Runs without an R² still keep their wells; add the curve when the fit is ready.</li>
    </ol>

    <?php if (can('insert')): ?>
        <a class="button" href="calib-new.php"><?= h($ui['new_run']) ?></a>
    <?php endif; ?>
</section>

<div class="table-wrap">
    <table class="data">
        <thead>
            <tr>
                <th>No.</th>
                <th>Date</th>
                <th>Assay</th>
                <th>Plate</th>
                <th>Tech</th>
                <th class="num">Samples</th>
                <th class="num">R²</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $row): ?>
                <?php $runHref = 'calib-run.php?id=' . (int) $row['calib_run_id']; ?>
                <tr class="is-click-row" data-href="<?= h($runHref) ?>">
                    <td><a class="row-stretch-link" href="<?= h($runHref) ?>"><?= (int) $row['calib_run_id'] ?></a></td>
                    <td><?= h(format_date($row['run_date'])) ?></td>
                    <td><?= h($row['assay_name']) ?></td>
                    <td><?= h($row['plate_id']) ?></td>
                    <td><?= h($row['technician_name']) ?></td>
                    <td class="num"><?= (int) $row['sample_count'] ?></td>
                    <td class="num"><?= $row['r_squared'] === null ? '—' : h(format_num($row['r_squared'])) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?>
                <tr><td colspan="7">No <?= h(strtolower($ui['runs_nav'])) ?> yet.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
<?php
render_footer();
