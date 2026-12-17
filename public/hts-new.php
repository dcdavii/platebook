<?php

require __DIR__ . '/../includes/bootstrap.php';
require_can('insert');
$book = require_hts_lab_book();
$bookId = (int) $book['lab_book_id'];
$ui = lab_book_ui($book);
ensure_hts_support(db());
$user = current_user();

$values = [
    'plate_barcode' => trim($_POST['plate_barcode'] ?? ''),
    'library_name' => trim($_POST['library_name'] ?? ''),
    'reader_channel' => trim($_POST['reader_channel'] ?? 'Luminescence'),
    'run_date' => $_POST['run_date'] ?? date('Y-m-d'),
    'z_prime' => trim($_POST['z_prime'] ?? ''),
    'control_cv' => trim($_POST['control_cv'] ?? ''),
    'notes' => trim($_POST['notes'] ?? ''),
    'wells_text' => (string) ($_POST['wells_text'] ?? "A01,pos,,1200,100,0\nH12,neg,,220,0,0\nB03,compound,CMPD-1,400,15,1\n"),
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if ($values['plate_barcode'] === '' || $values['library_name'] === '') {
        $errors[] = 'Plate barcode and library name are required.';
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $values['run_date'])) {
        $errors[] = 'Choose a valid run date.';
    }
    $zPrime = $values['z_prime'] === '' ? null : (float) $values['z_prime'];
    $cv = $values['control_cv'] === '' ? null : (float) $values['control_cv'];
    if ($values['z_prime'] !== '' && !is_numeric($values['z_prime'])) {
        $errors[] = 'Z′ must be a number.';
    }
    if ($values['control_cv'] !== '' && !is_numeric($values['control_cv'])) {
        $errors[] = 'Control CV must be a number.';
    }

    $wells = [];
    $lines = preg_split('/\R/', $values['wells_text']) ?: [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) {
            continue;
        }
        $parts = array_map('trim', explode(',', $line));
        if (count($parts) < 4) {
            $errors[] = 'Each well line needs coord, role, label, raw[, norm[, hit]].';
            break;
        }
        $role = strtolower($parts[1]);
        if (!in_array($role, ['compound', 'pos', 'neg'], true)) {
            $errors[] = 'Well role must be compound, pos, or neg.';
            break;
        }
        if (!is_numeric($parts[3])) {
            $errors[] = 'Well raw value must be numeric.';
            break;
        }
        $norm = isset($parts[4]) && $parts[4] !== '' ? (float) $parts[4] : null;
        $hit = isset($parts[5]) && (int) $parts[5] === 1 ? 1 : 0;
        $wells[] = [
            'coord' => strtoupper($parts[0]),
            'role' => $role,
            'label' => $parts[2] !== '' ? $parts[2] : null,
            'raw' => (float) $parts[3],
            'norm' => $norm,
            'hit' => $hit,
        ];
    }
    if (!$wells && !$errors) {
        $errors[] = 'Add at least one well row.';
    }

    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('
                INSERT INTO hts_plate (
                    lab_book_id, plate_barcode, library_name, reader_channel, run_date, technician_id, z_prime, control_cv, notes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ')->execute([
                $bookId,
                $values['plate_barcode'],
                $values['library_name'],
                $values['reader_channel'] !== '' ? $values['reader_channel'] : 'Luminescence',
                $values['run_date'],
                (int) $user['researcher_id'],
                $zPrime,
                $cv,
                $values['notes'] !== '' ? $values['notes'] : null,
            ]);
            $plateId = (int) $pdo->lastInsertId();
            $insertWell = $pdo->prepare('
                INSERT INTO hts_well (hts_plate_id, well_coord, well_role, compound_label, raw_value, norm_value, is_hit)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ');
            foreach ($wells as $well) {
                $insertWell->execute([
                    $plateId,
                    $well['coord'],
                    $well['role'],
                    $well['label'],
                    $well['raw'],
                    $well['norm'],
                    $well['hit'],
                ]);
            }
            $pdo->commit();
            flash('Screen plate ' . $values['plate_barcode'] . ' was recorded.');
            // Hit flagging needs fit permission; technicians return to the plate list.
            redirect(can('fit') ? ('hts-plate.php?id=' . $plateId) : 'hts-plates.php');
        } catch (Throwable $exception) {
            $pdo->rollBack();
            $errors[] = 'Could not save that plate. Check for duplicate well coordinates.';
        }
    }
}

render_header($ui['new_plate'], 'hts-plates');
$formId = 'record-hts';
?>
<section class="page-guide record-guide">
    <p class="crumb"><a href="hts-plates.php" data-turn="back"><?= h($ui['plates_nav']) ?></a></p>
    <p class="eyebrow">New plate</p>
    <h1>Record</h1>
    <p class="guide-lede">Name the plate here. Add QC fields and well lines on the facing page.</p>

    <div class="record-setup">
        <div class="field">
            <label for="plate_barcode">Barcode</label>
            <input id="plate_barcode" name="plate_barcode" form="<?= h($formId) ?>" type="text" value="<?= h($values['plate_barcode']) ?>" required>
        </div>
        <div class="field">
            <label for="library_name">Library</label>
            <input id="library_name" name="library_name" form="<?= h($formId) ?>" type="text" value="<?= h($values['library_name']) ?>" required>
        </div>
    </div>

    <p class="guide-actions guide-return">
        <a class="button ghost" href="hts-plates.php" data-turn="back">Return</a>
    </p>
</section>

<section class="experiment-stage record-stage">
    <form id="<?= h($formId) ?>" method="post" action="hts-new.php" class="stack-form">
        <?= csrf_field() ?>
        <div class="record-meta">
            <div class="field">
                <label for="reader_channel">Channel</label>
                <input id="reader_channel" name="reader_channel" type="text" value="<?= h($values['reader_channel']) ?>">
            </div>
            <div class="field">
                <label for="run_date">Date</label>
                <input id="run_date" name="run_date" type="date" value="<?= h($values['run_date']) ?>">
            </div>
            <div class="field">
                <label for="z_prime">Z′</label>
                <input id="z_prime" name="z_prime" type="number" step="any" value="<?= h($values['z_prime']) ?>">
            </div>
            <div class="field">
                <label for="control_cv">Control CV %</label>
                <input id="control_cv" name="control_cv" type="number" step="any" value="<?= h($values['control_cv']) ?>">
            </div>
            <div class="field">
                <label for="notes">Notes</label>
                <input id="notes" name="notes" type="text" value="<?= h($values['notes']) ?>">
            </div>
        </div>

        <h2 class="guide-label">Wells</h2>
        <div class="field">
            <label for="wells_text">CSV lines</label>
            <textarea id="wells_text" name="wells_text" rows="10"><?= h($values['wells_text']) ?></textarea>
            <p class="caption">Format: <code>coord,role,label,raw[,norm[,hit]]</code> — example <code>B03,compound,CMPD-1,400,15,1</code></p>
        </div>
        <p class="actions">
            <button class="button small" type="submit">Save plate</button>
        </p>
    </form>
</section>
<?php if ($errors): ?>
<dialog class="page-notice" id="hts-notice">
    <p><?= h(count($errors) === 1 ? $errors[0] : 'Check the plate fields and try again.') ?></p>
    <form method="dialog"><button class="button" type="submit" autofocus>OK</button></form>
</dialog>
<script>
(function () {
    var notice = document.getElementById('hts-notice');
    if (!notice || typeof notice.showModal !== 'function') return;
    document.body.appendChild(notice);
    notice.showModal();
})();
</script>
<?php endif; ?>
<?php
render_footer();
