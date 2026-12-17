<?php

require __DIR__ . '/../includes/bootstrap.php';
require_can('insert');
$book = require_curve_lab_book();
$bookId = (int) $book['lab_book_id'];
$ui = lab_book_ui($book);
$assayTypes = $ui['assay_types'] ?? ['dose-response', 'enzyme kinetics', 'time course'];
$defaultAssay = (string) ($ui['default_assay'] ?? 'dose-response');
if (!in_array($defaultAssay, $assayTypes, true)) {
    $defaultAssay = $assayTypes[0] ?? 'dose-response';
}

$user = current_user();
$compoundStmt = db()->prepare('SELECT compound_id, name FROM compound WHERE lab_book_id = ? ORDER BY name');
$compoundStmt->execute([$bookId]);
$compounds = $compoundStmt->fetchAll();
$cellStmt = db()->prepare('SELECT cell_line_id, name FROM cell_line WHERE lab_book_id = ? ORDER BY name');
$cellStmt->execute([$bookId]);
$cellLines = $cellStmt->fetchAll();
$techStmt = db()->prepare("
    SELECT r.researcher_id, r.name
    FROM lab_book_member m
    JOIN researcher r ON r.researcher_id = m.researcher_id
    WHERE m.lab_book_id = ? AND m.role IN (" . recording_role_sql() . ")
    ORDER BY r.name
");
$techStmt->execute([$bookId]);
$technicians = $techStmt->fetchAll();

$postedAssay = $_POST['assay_type'] ?? $defaultAssay;
if (!in_array($postedAssay, $assayTypes, true)) {
    $postedAssay = $defaultAssay;
}

$values = [
    'compound_id' => $_POST['compound_id'] ?? ($compounds[0]['compound_id'] ?? ''),
    'cell_line_id' => $_POST['cell_line_id'] ?? ($cellLines[0]['cell_line_id'] ?? ''),
    'technician_id' => $_POST['technician_id'] ?? $user['researcher_id'],
    'assay_type' => $postedAssay,
    'temperature' => $_POST['temperature'] ?? '37',
    'experiment_date' => $_POST['experiment_date'] ?? date('Y-m-d'),
    'enzyme_name' => trim($_POST['enzyme_name'] ?? ''),
];
$postedX = $_POST['meas_x'] ?? ['', '', '', '', ''];
$postedY = $_POST['meas_y'] ?? ['', '', '', '', ''];
$plateId = trim($_POST['plate_id'] ?? '');
$readerChannel = trim($_POST['reader_channel'] ?? '');
$readAt = trim($_POST['read_at'] ?? '');
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_assay'])) {
    csrf_check();
    $assay = $values['assay_type'];
    if (!in_array($assay, $assayTypes, true)) {
        $errors[] = 'Choose an assay type.';
    } else {
        $plate = simulate_plate($assay);
        $postedX = $plate['x'];
        $postedY = $plate['y'];
        $plateId = $plate['plate_id'];
        $readerChannel = $plate['reader_channel'];
        $readAt = $plate['read_at'];
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $assay = $values['assay_type'];
    if (!in_array($assay, $assayTypes, true)) {
        $errors[] = 'Choose an assay type.';
    }
    if (!is_numeric($values['temperature'])) {
        $errors[] = 'Temperature must be a number.';
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $values['experiment_date'])) {
        $errors[] = 'Choose the date of the experiment.';
    }
    if ($assay === 'enzyme kinetics' && $values['enzyme_name'] === '') {
        $errors[] = 'Name the enzyme for a kinetics run.';
    }
    $enzymeName = $assay === 'enzyme kinetics' ? $values['enzyme_name'] : null;

    $compoundOk = db()->prepare('SELECT 1 FROM compound WHERE compound_id = ? AND lab_book_id = ?');
    $compoundOk->execute([(int) $values['compound_id'], $bookId]);
    if (!$compoundOk->fetch()) {
        $errors[] = 'Choose a ' . $ui['compound_singular'] . ' from this lab book.';
    }
    $cellOk = db()->prepare('SELECT 1 FROM cell_line WHERE cell_line_id = ? AND lab_book_id = ?');
    $cellOk->execute([(int) $values['cell_line_id'], $bookId]);
    if (!$cellOk->fetch()) {
        $errors[] = 'Choose a ' . $ui['culture_singular'] . ' from this lab book.';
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

    $points = [];
    $seen = [];
    foreach ($postedX as $index => $x) {
        $x = trim((string) $x);
        $y = trim((string) ($postedY[$index] ?? ''));
        if ($x === '' && $y === '') {
            continue;
        }
        if ($x === '' || $y === '' || !is_numeric($x) || !is_numeric($y)) {
            $errors[] = 'Each measurement needs both a dose or time and a response.';
            break;
        }
        $key = (string) (float) $x;
        if (isset($seen[$key])) {
            $errors[] = 'Two measurements share the same dose or time.';
            break;
        }
        $seen[$key] = true;
        $points[] = [(float) $x, (float) $y];
    }
    if (count($points) < 2 && !$errors) {
        $errors[] = 'Enter at least two points on the curve.';
    }
    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('
                INSERT INTO experiment (
                    lab_book_id, compound_id, cell_line_id, technician_id, assay_type, enzyme_name, temperature, experiment_date,
                    plate_id, reader_channel, read_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $stmt->execute([
                $bookId,
                (int) $values['compound_id'],
                (int) $values['cell_line_id'],
                $technicianId,
                $assay,
                $enzymeName,
                $values['temperature'],
                $values['experiment_date'],
                $plateId !== '' ? $plateId : null,
                $readerChannel !== '' ? $readerChannel : null,
                $readAt !== '' ? $readAt : null,
            ]);
            $newId = (int) $pdo->lastInsertId();
            $insertPoint = $pdo->prepare('INSERT INTO measurement (experiment_id, x_value, response) VALUES (?, ?, ?)');
            foreach ($points as $point) {
                $insertPoint->execute([$newId, $point[0], $point[1]]);
            }
            $pdo->commit();
            // Analysts can continue into the fit page; technicians return to the run list.
            redirect(can('fit') ? ('experiment.php?id=' . $newId) : 'experiments.php');
        } catch (Throwable $exception) {
            $pdo->rollBack();
            throw $exception;
        }
    }
}

render_header('Record an experiment', 'experiments');
$formId = 'record-experiment';
?>
<section class="page-guide record-guide">
    <p class="crumb"><a href="experiments.php" data-turn="back"><?= h($ui['experiments_nav']) ?></a></p>
    <p class="eyebrow">New run</p>
    <h1>Record</h1>
    <p class="guide-lede">Choose materials and assay here. Enter measurement points on the facing page.</p>

    <div class="record-setup">
        <div class="field">
            <label for="compound_id"><?= h(ucfirst($ui['compound_singular'])) ?></label>
            <select id="compound_id" name="compound_id" form="<?= h($formId) ?>"><?php render_options($compounds, 'compound_id', 'name', $values['compound_id']); ?></select>
        </div>
        <div class="field">
            <label for="cell_line_id"><?= h(ucfirst($ui['culture_singular'])) ?></label>
            <select id="cell_line_id" name="cell_line_id" form="<?= h($formId) ?>"><?php render_options($cellLines, 'cell_line_id', 'name', $values['cell_line_id']); ?></select>
        </div>
        <div class="field">
            <label for="assay_type">Assay</label>
            <select id="assay_type" name="assay_type" form="<?= h($formId) ?>">
                <?php foreach ($assayTypes as $type): ?>
                    <option value="<?= h($type) ?>"<?= $values['assay_type'] === $type ? ' selected' : '' ?>><?= h(assay_label($type)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field" id="enzyme-field">
            <label for="enzyme_name">Enzyme</label>
            <input id="enzyme_name" name="enzyme_name" form="<?= h($formId) ?>" type="text" value="<?= h($values['enzyme_name']) ?>">
        </div>
    </div>

    <p class="guide-actions guide-return">
        <a class="button ghost" href="experiments.php" data-turn="back">Return</a>
    </p>
</section>

<section class="experiment-stage record-stage">
    <form id="<?= h($formId) ?>" method="post" action="experiment-new.php">
        <?= csrf_field() ?>
        <input type="hidden" name="plate_id" value="<?= h($plateId) ?>">
        <input type="hidden" name="reader_channel" value="<?= h($readerChannel) ?>">
        <input type="hidden" name="read_at" value="<?= h($readAt) ?>">

        <div class="record-meta">
            <div class="field">
                <label for="temperature">Temp (°C)</label>
                <input id="temperature" name="temperature" type="number" step="any" value="<?= h((string) $values['temperature']) ?>">
            </div>
            <div class="field">
                <label for="experiment_date">Date</label>
                <input id="experiment_date" name="experiment_date" type="date" value="<?= h($values['experiment_date']) ?>">
            </div>
            <?php if (current_book_role($bookId) === 'lab_lead'): ?>
                <div class="field">
                    <label for="technician_id">Technician</label>
                    <select id="technician_id" name="technician_id"><?php render_options($technicians, 'researcher_id', 'name', $values['technician_id']); ?></select>
                </div>
            <?php else: ?>
                <div class="field">
                    <label>Technician</label>
                    <input type="text" value="<?= h($user['name']) ?>" disabled>
                    <input type="hidden" name="technician_id" value="<?= (int) $user['researcher_id'] ?>">
                </div>
            <?php endif; ?>
        </div>

        <h2 class="guide-label">Points</h2>
        <div class="table-wrap">
            <table class="data" id="points">
                <thead>
                    <tr>
                        <th id="x-heading">Dose (µM)</th>
                        <th id="y-heading">% inhibition</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $rows = max(count($postedX), 5);
                    for ($i = 0; $i < $rows; $i++):
                    ?>
                        <tr>
                            <td><input name="meas_x[]" type="number" step="any" value="<?= h($postedX[$i] ?? '') ?>"></td>
                            <td><input name="meas_y[]" type="number" step="any" value="<?= h($postedY[$i] ?? '') ?>"></td>
                        </tr>
                    <?php endfor; ?>
                </tbody>
            </table>
        </div>
        <p class="actions">
            <button class="button ghost small" type="submit" name="run_assay" value="1">Read from reader</button>
            <button class="button ghost small" type="button" id="add-point">Add point</button>
            <button class="button small" type="submit">Save</button>
        </p>
    </form>
</section>
<?php if ($errors): ?>
<dialog class="page-notice" id="record-notice">
    <p><?= h(count($errors) === 1 ? $errors[0] : 'Check the setup and measurement values.') ?></p>
    <form method="dialog">
        <button class="button" type="submit" autofocus>OK</button>
    </form>
</dialog>
<script>
(function () {
    var notice = document.getElementById('record-notice');
    if (!notice || typeof notice.showModal !== 'function') {
        return;
    }
    document.body.appendChild(notice);
    notice.showModal();
})();
</script>
<?php endif; ?>
<script>
var headings = {
    'dose-response': <?= json_encode([x_label('dose-response', $book), y_label('dose-response', $book)], JSON_UNESCAPED_UNICODE) ?>,
    'enzyme kinetics': <?= json_encode([x_label('enzyme kinetics', $book), y_label('enzyme kinetics', $book)], JSON_UNESCAPED_UNICODE) ?>,
    'time course': <?= json_encode([x_label('time course', $book), y_label('time course', $book)], JSON_UNESCAPED_UNICODE) ?>
};
function syncRecord() {
    var assay = document.getElementById('assay_type');
    var enzyme = document.getElementById('enzyme-field');
    if (assay && enzyme) {
        enzyme.classList.toggle('is-hidden', assay.value !== 'enzyme kinetics');
    }
    if (!assay) return;
    var pair = headings[assay.value] || headings['dose-response'];
    var x = document.getElementById('x-heading');
    var y = document.getElementById('y-heading');
    if (x) x.textContent = pair[0];
    if (y) y.textContent = pair[1];
}
var assaySelect = document.getElementById('assay_type');
if (assaySelect) {
    assaySelect.addEventListener('change', syncRecord);
}
syncRecord();
var addPoint = document.getElementById('add-point');
if (addPoint) {
    addPoint.addEventListener('click', function () {
        var body = document.querySelector('#points tbody');
        if (!body || !body.lastElementChild) return;
        var row = body.lastElementChild.cloneNode(true);
        row.querySelectorAll('input').forEach(function (input) { input.value = ''; });
        body.appendChild(row);
    });
}
</script>
<?php
render_footer();
