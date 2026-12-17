<?php

require __DIR__ . '/../includes/bootstrap.php';
require_can('insert');
$book = require_calib_lab_book();
$bookId = (int) $book['lab_book_id'];
$ui = lab_book_ui($book);
$user = current_user();
$defaultAssayName = ($book['kind'] ?? '') === 'protein_quant'
    ? 'Bradford protein assay'
    : 'Human IL-6 sandwich ELISA';

$techStmt = db()->prepare("
    SELECT r.researcher_id, r.name
    FROM lab_book_member m
    JOIN researcher r ON r.researcher_id = m.researcher_id
    WHERE m.lab_book_id = ? AND m.role IN (" . recording_role_sql() . ")
    ORDER BY r.name
");
$techStmt->execute([$bookId]);
$technicians = $techStmt->fetchAll();

$values = [
    'assay_name' => trim($_POST['assay_name'] ?? $defaultAssayName),
    'run_date' => $_POST['run_date'] ?? date('Y-m-d'),
    'technician_id' => $_POST['technician_id'] ?? $user['researcher_id'],
    'blank_od' => $_POST['blank_od'] ?? '',
];
$plateId = trim($_POST['plate_id'] ?? '');
$readerChannel = trim($_POST['reader_channel'] ?? '');
$readAt = trim($_POST['read_at'] ?? '');
$roles = $_POST['well_role'] ?? [];
$labels = $_POST['well_label'] ?? [];
$concs = $_POST['well_conc'] ?? [];
$ods = $_POST['well_od'] ?? [];
$errors = [];
$plateNote = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_assay'])) {
    csrf_check();
    $plate = simulate_calib_plate();
    if (($book['kind'] ?? '') === 'protein_quant') {
        $plate['reader_channel'] = 'Abs 595 nm';
    }
    $plateId = $plate['plate_id'];
    $readerChannel = $plate['reader_channel'];
    $readAt = $plate['read_at'];
    $values['blank_od'] = (string) $plate['blank_od'];
    $roles = [];
    $labels = [];
    $concs = [];
    $ods = [];
    foreach ($plate['wells'] as $well) {
        $roles[] = $well['role'];
        $labels[] = $well['label'];
        $concs[] = $well['concentration'] === null ? '' : (string) $well['concentration'];
        $ods[] = (string) $well['od_raw'];
    }
    $plateNote = (string) ($plate['note'] ?? 'Demo plate loaded from the reader.');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if ($values['assay_name'] === '') {
        $errors[] = 'Name the assay or kit.';
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $values['run_date'])) {
        $errors[] = 'Choose the run date.';
    }
    if ($values['blank_od'] === '' || !is_numeric($values['blank_od'])) {
        $errors[] = 'Blank OD must be a number.';
    }
    if ($plateId === '' || $readerChannel === '' || $readAt === '') {
        $errors[] = 'Read the plate from the microplate reader before saving, or keep the plate fields from a prior read.';
    }

    $technicianId = (int) $user['researcher_id'];
    if (current_book_role($bookId) === 'lab_lead') {
        $technicianId = (int) $values['technician_id'];
        $techOk = db()->prepare("
            SELECT 1 FROM lab_book_member
            WHERE lab_book_id = ? AND researcher_id = ? AND role IN (" . recording_role_sql() . ")
        ");
        $techOk->execute([$bookId, $technicianId]);
        if (!$techOk->fetch()) {
            $errors[] = 'Choose the technician who ran the assay.';
        }
    }

    $wells = [];
    foreach ($roles as $i => $role) {
        $role = (string) $role;
        $label = trim((string) ($labels[$i] ?? ''));
        $conc = trim((string) ($concs[$i] ?? ''));
        $od = trim((string) ($ods[$i] ?? ''));
        if ($label === '' && $od === '' && $conc === '') {
            continue;
        }
        if ($label === '' || $od === '' || !is_numeric($od)) {
            $errors[] = 'Each well needs a label and a numeric raw OD.';
            break;
        }
        if ($role !== 'standard' && $role !== 'sample') {
            $errors[] = 'Well role must be standard or sample.';
            break;
        }
        if ($role === 'standard' && ($conc === '' || !is_numeric($conc))) {
            $errors[] = 'Standards need a known concentration.';
            break;
        }
        $wells[] = [
            'role' => $role,
            'label' => $label,
            'concentration' => $role === 'standard' ? (float) $conc : null,
            'od_raw' => (float) $od,
        ];
    }
    $standardCount = count(array_filter($wells, static fn($w) => $w['role'] === 'standard'));
    if ($standardCount < 2 && !$errors) {
        $errors[] = 'Include at least two standards for a calibration curve.';
    }

    if (!$errors) {
        $blank = (float) $values['blank_od'];
        $pdo = db();
        $pdo->beginTransaction();
        $insert = $pdo->prepare('
            INSERT INTO calib_run (lab_book_id, assay_name, plate_id, reader_channel, read_at, blank_od, technician_id, run_date)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $insert->execute([
            $bookId,
            $values['assay_name'],
            $plateId,
            $readerChannel,
            $readAt,
            $blank,
            $technicianId,
            $values['run_date'],
        ]);
        $runId = (int) $pdo->lastInsertId();
        $insertWell = $pdo->prepare('
            INSERT INTO calib_well (calib_run_id, well_role, label, concentration, od_raw, od_corrected)
            VALUES (?, ?, ?, ?, ?, ?)
        ');
        foreach ($wells as $well) {
            $corrected = round(max(0, $well['od_raw'] - $blank), 3);
            $insertWell->execute([
                $runId,
                $well['role'],
                $well['label'],
                $well['concentration'],
                $well['od_raw'],
                $corrected,
            ]);
        }
        $pdo->commit();
        flash(ucfirst($ui['runs_singular']) . ' ' . $runId . ' ingested from plate ' . $plateId . '.');
        // Analysts can continue into the curve page; technicians return to the run list.
        redirect(can('fit') ? ('calib-run.php?id=' . $runId) : 'calib-runs.php');
    }
}

if (!$roles) {
    for ($i = 0; $i < 8; $i++) {
        $roles[] = $i < 5 ? 'standard' : 'sample';
        $labels[] = '';
        $concs[] = '';
        $ods[] = '';
    }
}

render_header($ui['new_run'], 'calib-runs');
$formId = 'record-calib';
?>
<section class="page-guide record-guide">
    <p class="crumb"><a href="calib-runs.php" data-turn="back"><?= h($ui['runs_nav']) ?></a></p>
    <p class="eyebrow">Plate read</p>
    <h1>Record</h1>
    <p class="guide-lede">Set the kit and blank here. Enter standards and samples on the facing page.</p>

    <div class="record-setup">
        <div class="field">
            <label for="assay_name"><?= h($ui['assay_name_label']) ?></label>
            <input id="assay_name" name="assay_name" form="<?= h($formId) ?>" type="text" value="<?= h($values['assay_name']) ?>">
        </div>
        <div class="field">
            <label for="run_date">Date</label>
            <input id="run_date" name="run_date" form="<?= h($formId) ?>" type="date" value="<?= h($values['run_date']) ?>">
        </div>
        <div class="field">
            <label for="blank_od">Blank OD</label>
            <input id="blank_od" name="blank_od" form="<?= h($formId) ?>" type="number" step="any" value="<?= h((string) $values['blank_od']) ?>">
        </div>
        <?php if (current_book_role($bookId) === 'lab_lead'): ?>
            <div class="field">
                <label for="technician_id">Technician</label>
                <select id="technician_id" name="technician_id" form="<?= h($formId) ?>"><?php render_options($technicians, 'researcher_id', 'name', $values['technician_id']); ?></select>
            </div>
        <?php else: ?>
            <div class="field">
                <label>Technician</label>
                <input type="text" value="<?= h($user['name']) ?>" disabled>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($plateId !== ''): ?>
        <p class="reader-status"><span class="reader-dot" aria-hidden="true"></span> Reader · plate <?= h($plateId) ?> · <?= h($readerChannel) ?></p>
    <?php else: ?>
        <p class="reader-status"><span class="reader-dot" aria-hidden="true"></span> Microplate reader · ready</p>
    <?php endif; ?>

    <p class="guide-actions guide-return">
        <a class="button ghost" href="calib-runs.php" data-turn="back">Return</a>
    </p>
</section>

<section class="experiment-stage record-stage">
    <form id="<?= h($formId) ?>" method="post" action="calib-new.php">
        <?= csrf_field() ?>
        <input type="hidden" name="plate_id" value="<?= h($plateId) ?>">
        <input type="hidden" name="reader_channel" value="<?= h($readerChannel) ?>">
        <input type="hidden" name="read_at" value="<?= h($readAt) ?>">
        <?php if (current_book_role($bookId) !== 'lab_lead'): ?>
            <input type="hidden" name="technician_id" value="<?= (int) $user['researcher_id'] ?>">
        <?php endif; ?>

        <h2 class="guide-label">Wells</h2>
        <div class="table-wrap wells-sheet">
            <table class="data" id="wells">
                <thead>
                    <tr>
                        <th>Role</th>
                        <th>Label</th>
                        <th>Concentration</th>
                        <th>OD raw</th>
                    </tr>
                </thead>
                <tbody>
                    <?php for ($i = 0; $i < count($roles); $i++): ?>
                        <tr>
                            <td>
                                <select name="well_role[]">
                                    <option value="standard"<?= ($roles[$i] ?? '') === 'standard' ? ' selected' : '' ?>>Standard</option>
                                    <option value="sample"<?= ($roles[$i] ?? '') === 'sample' ? ' selected' : '' ?>>Sample</option>
                                </select>
                            </td>
                            <td><input name="well_label[]" type="text" value="<?= h($labels[$i] ?? '') ?>"></td>
                            <td><input name="well_conc[]" type="number" step="any" value="<?= h($concs[$i] ?? '') ?>"></td>
                            <td><input name="well_od[]" type="number" step="any" value="<?= h($ods[$i] ?? '') ?>"></td>
                        </tr>
                    <?php endfor; ?>
                </tbody>
            </table>
        </div>

        <aside class="plate-map pipette-map record-preview" data-pipette-map>
            <h2 class="guide-label">Plate preview</h2>
            <p class="caption">Focus a well row above to highlight that position.</p>
            <div class="plate-map-grid"></div>
        </aside>

        <?php if ($plateNote): ?>
            <p class="caption"><?= h($plateNote) ?></p>
        <?php endif; ?>
        <p class="actions">
            <button class="button ghost small" type="submit" name="run_assay" value="1">Read from reader</button>
            <button class="button small" type="submit">Save <?= h($ui['runs_singular']) ?></button>
        </p>
    </form>
</section>
<?php if ($errors): ?>
<dialog class="page-notice" id="calib-notice">
    <p><?= h(count($errors) === 1 ? $errors[0] : 'Check the run fields and try again.') ?></p>
    <form method="dialog"><button class="button" type="submit" autofocus>OK</button></form>
</dialog>
<script>
(function () {
    var notice = document.getElementById('calib-notice');
    if (!notice || typeof notice.showModal !== 'function') return;
    document.body.appendChild(notice);
    notice.showModal();
})();
</script>
<?php endif; ?>
<?php
render_footer();
