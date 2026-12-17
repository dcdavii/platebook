<?php

require __DIR__ . '/../includes/bootstrap.php';
$book = require_calib_lab_book();
$bookId = (int) $book['lab_book_id'];
$ui = lab_book_ui($book);
$id = (int) ($_GET['id'] ?? $_POST['calib_run_id'] ?? 0);

function load_calib_run(int $id, int $bookId): ?array
{
    $stmt = db()->prepare("
        SELECT r.*, t.name AS technician_name,
               c.curve_id, c.slope, c.intercept, c.r_squared, c.fit_date,
               m.name AS modeler_name
        FROM calib_run r
        JOIN researcher t ON t.researcher_id = r.technician_id
        LEFT JOIN calib_curve c ON c.calib_run_id = r.calib_run_id
        LEFT JOIN researcher m ON m.researcher_id = c.modeler_id
        WHERE r.calib_run_id = ? AND r.lab_book_id = ?
    ");
    $stmt->execute([$id, $bookId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['delete_run'])) {
        require_can('delete');
        $stmt = db()->prepare('DELETE FROM calib_run WHERE calib_run_id = ? AND lab_book_id = ?');
        $stmt->execute([$id, $bookId]);
        flash(ucfirst($ui['runs_singular']) . ' ' . $id . ' was deleted.');
        redirect('calib-runs.php');
    }
    if (isset($_POST['delete_curve'])) {
        require_can('fit');
        $owns = db()->prepare('SELECT 1 FROM calib_run WHERE calib_run_id = ? AND lab_book_id = ?');
        $owns->execute([$id, $bookId]);
        if ($owns->fetch()) {
            db()->prepare('DELETE FROM calib_curve WHERE calib_run_id = ?')->execute([$id]);
        }
        flash('The calibration curve was removed. The wells are still in the lab book.');
        redirect('calib-run.php?id=' . $id);
    }
    if (isset($_POST['store_curve'])) {
        require_can('fit');
        $run = load_calib_run($id, $bookId);
        if (!$run) {
            flash('That ' . $ui['runs_singular'] . ' was not found.', 'error');
            redirect('calib-runs.php');
        }
        $wellStmt = db()->prepare("SELECT concentration, od_corrected FROM calib_well WHERE calib_run_id = ? AND well_role = 'standard'");
        $wellStmt->execute([$id]);
        $fit = fit_calib_linear($wellStmt->fetchAll());
        if (!$fit) {
            $errors[] = 'Need at least two standards with known concentrations.';
        } else {
            $fitDate = $_POST['fit_date'] ?? date('Y-m-d');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fitDate)) {
                $errors[] = 'Choose the fit date.';
            } else {
                db()->prepare('DELETE FROM calib_curve WHERE calib_run_id = ?')->execute([$id]);
                $insert = db()->prepare('
                    INSERT INTO calib_curve (calib_run_id, slope, intercept, r_squared, modeler_id, fit_date)
                    VALUES (?, ?, ?, ?, ?, ?)
                ');
                $insert->execute([
                    $id,
                    $fit['slope'],
                    $fit['intercept'],
                    $fit['r_squared'],
                    current_user()['researcher_id'],
                    $fitDate,
                ]);
                flash('Calibration curve stored (R² ' . $fit['r_squared'] . ').');
                redirect('calib-runs.php');
            }
        }
    }
}

$run = load_calib_run($id, $bookId);
if (!$run) {
    http_response_code(404);
    render_header(ucfirst($ui['runs_singular']) . ' not found', 'calib-runs');
    echo '<p class="lede">That ' . h($ui['runs_singular']) . ' is not in this lab book.</p>';
    render_footer();
    exit;
}

$wellStmt = db()->prepare('SELECT * FROM calib_well WHERE calib_run_id = ? ORDER BY well_role DESC, calib_well_id');
$wellStmt->execute([$id]);
$wells = $wellStmt->fetchAll();
$standards = array_values(array_filter($wells, static fn($w) => $w['well_role'] === 'standard'));
$samples = array_values(array_filter($wells, static fn($w) => $w['well_role'] === 'sample'));
$curvePoints = array_map(static fn($w) => ['x_value' => $w['concentration'], 'response' => $w['od_corrected']], $standards);
$selfUrl = 'calib-run.php?id=' . $id;

render_header(ucfirst($ui['runs_singular']) . ' ' . $id, 'calib-runs');
?>
<section class="page-guide fit-guide experiment-guide">
    <p class="crumb"><a href="calib-runs.php" data-turn="back"><?= h($ui['runs_nav']) ?></a></p>
    <p class="eyebrow">Plate read <?= (int) $run['calib_run_id'] ?></p>
    <h1><?= h($run['assay_name']) ?></h1>
    <p class="guide-lede"><?= h(format_date($run['run_date'])) ?> · blank OD <?= h(format_num($run['blank_od'])) ?></p>

    <div class="guide-facts">
        <div><span>Plate</span><strong><?= h($run['plate_id']) ?></strong></div>
        <div><span>Channel</span><strong><?= h($run['reader_channel']) ?></strong></div>
        <div><span>Standards</span><strong><?= count($standards) ?></strong></div>
    </div>

    <dl class="meta">
        <dt>Samples</dt><dd><?= count($samples) ?></dd>
        <dt>Read at</dt><dd><?= h($run['read_at']) ?></dd>
        <dt>Technician</dt><dd><?= h($run['technician_name']) ?></dd>
        <?php if ($run['curve_id']): ?>
            <dt>Curve R²</dt><dd><?= h(format_num($run['r_squared'])) ?> · <?= h($run['modeler_name']) ?></dd>
        <?php else: ?>
            <dt>Curve</dt><dd>Not stored</dd>
        <?php endif; ?>
    </dl>

    <?php if ($errors): ?>
        <ul class="errors"><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>

    <?php if (can('fit')): ?>
        <form method="post" action="<?= h($selfUrl) ?>" class="fit-form">
            <?= csrf_field() ?>
            <input type="hidden" name="calib_run_id" value="<?= (int) $id ?>">
            <div class="form-grid">
                <div class="field">
                    <label for="fit_date">Fit date</label>
                    <input id="fit_date" name="fit_date" type="date" value="<?= h($run['fit_date'] ?: date('Y-m-d')) ?>">
                </div>
            </div>
            <div class="fit-actions">
                <button class="button" type="submit" name="store_curve" value="1">
                    <?= $run['curve_id'] ? 'Replace calibration curve' : 'Store calibration curve' ?>
                </button>
                <?php if ($run['curve_id']): ?>
                    <button class="button ghost small" type="submit" name="delete_curve" value="1">Remove curve</button>
                <?php endif; ?>
            </div>
        </form>
        <?php if ($run['curve_id']): ?>
            <p class="caption">OD<sub>corr</sub> = slope × concentration + intercept · slope <?= h(format_num($run['slope'])) ?>, intercept <?= h(format_num($run['intercept'])) ?></p>
        <?php endif; ?>
    <?php elseif ($run['curve_id']): ?>
        <p class="caption">Calibration is stored. Ask an analyst to change the curve.</p>
    <?php else: ?>
        <p class="caption">Standards are on the plate; an analyst stores the calibration curve.</p>
    <?php endif; ?>

    <?php if (can('delete')): ?>
        <form method="post" action="<?= h($selfUrl) ?>" class="danger-zone" onsubmit="return confirm('Delete this <?= h(addslashes($ui['runs_singular'])) ?>?');">
            <?= csrf_field() ?>
            <input type="hidden" name="calib_run_id" value="<?= (int) $id ?>">
            <button class="button danger" type="submit" name="delete_run" value="1">Delete run</button>
        </form>
    <?php endif; ?>

    <p class="guide-actions guide-return">
        <a class="button ghost" href="calib-runs.php" data-turn="back">Return</a>
    </p>
</section>

<?php
$odVals = array_map(static fn ($w) => (float) $w['od_corrected'], $wells);
$odMeter = $odVals ? min(1, max($odVals) / max(max($odVals), 3)) : null;
if ($run['r_squared'] !== null) {
    $odMeter = max(0, min(1, (float) $run['r_squared']));
    $odMeterLabel = 'R²';
} else {
    $odMeterLabel = 'Peak OD';
}
?>
<section class="experiment-stage detail-stage">
    <?= reader_strip_html(
        (string) $run['plate_id'],
        (string) $run['reader_channel'],
        count($wells) . ' wells',
        ['kind' => (string) $book['kind'], 'meter' => $odMeter, 'meter_label' => $odMeterLabel]
    ) ?>
    <?php render_calib_plate_map($wells); ?>
    <?= curve_svg($curvePoints, 'Concentration (pg/mL)', 'Blank-corrected OD', null) ?>
    <div class="stage-toolbar">
        <ul class="key">
            <li><i class="swatch dot"></i> Standards</li>
        </ul>
        <a class="button ghost small" href="calib-export.php?id=<?= (int) $id ?>">Export CSV</a>
    </div>
    <p class="caption">Standards drive the curve. Unknown concentrations are interpolated from blank-corrected OD after a curve is stored.</p>
    <div class="table-wrap points-compact">
        <table class="data">
            <thead>
                <tr>
                    <th>Role</th>
                    <th>Label</th>
                    <th class="num">Conc. (pg/mL)</th>
                    <th class="num">OD raw</th>
                    <th class="num">OD corrected</th>
                    <th class="num">Interpolated</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($wells as $well): ?>
                    <?php
                    $interp = $well['well_role'] === 'sample'
                        ? calib_interpolate(
                            (float) $well['od_corrected'],
                            $run['slope'] !== null ? (float) $run['slope'] : null,
                            $run['intercept'] !== null ? (float) $run['intercept'] : null
                        )
                        : null;
                    ?>
                    <tr>
                        <td><?= h($well['well_role']) ?></td>
                        <td><?= h($well['label']) ?></td>
                        <td class="num"><?= $well['concentration'] === null ? '—' : h(format_num($well['concentration'])) ?></td>
                        <td class="num"><?= h(format_num($well['od_raw'])) ?></td>
                        <td class="num"><?= h(format_num($well['od_corrected'])) ?></td>
                        <td class="num"><?= $interp === null ? '—' : h(format_num($interp)) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php
render_footer();
