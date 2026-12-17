<?php

require __DIR__ . '/../includes/bootstrap.php';
$book = require_curve_lab_book();
$bookId = (int) $book['lab_book_id'];
$ui = lab_book_ui($book);
$midLabel = midpoint_label($book);

$id = (int) ($_GET['id'] ?? $_POST['experiment_id'] ?? 0);

function load_experiment(int $id, int $bookId): ?array
{
    $stmt = db()->prepare("
        SELECT e.experiment_id, e.assay_type, e.enzyme_name, e.temperature, e.experiment_date,
               e.plate_id, e.reader_channel, e.read_at,
               c.name AS compound_name, c.compound_class,
               cl.name AS cell_line_name, cl.species, cl.tissue,
               t.name AS technician_name,
               f.fit_id, f.model_name, f.ec50_or_km, f.hill_or_vmax, f.response_low, f.response_high,
               f.r_squared, f.fit_date,
               m.name AS modeler_name
        FROM experiment e
        JOIN compound c ON c.compound_id = e.compound_id
        JOIN cell_line cl ON cl.cell_line_id = e.cell_line_id
        JOIN researcher t ON t.researcher_id = e.technician_id
        LEFT JOIN model_fit f ON f.experiment_id = e.experiment_id
        LEFT JOIN researcher m ON m.researcher_id = f.modeler_id
        WHERE e.experiment_id = ? AND e.lab_book_id = ?
    ");
    $stmt->execute([$id, $bookId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

$estimated = null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['delete_fit'])) {
        require_can('fit');
        $owns = db()->prepare('SELECT 1 FROM experiment WHERE experiment_id = ? AND lab_book_id = ?');
        $owns->execute([$id, $bookId]);
        if ($owns->fetch()) {
            $stmt = db()->prepare('DELETE FROM model_fit WHERE experiment_id = ?');
            $stmt->execute([$id]);
        }
        redirect('experiment.php?id=' . $id);
    }

    if (isset($_POST['estimate_fit'])) {
        require_can('fit');
        $measured = db()->prepare('SELECT x_value, response FROM measurement WHERE experiment_id = ? ORDER BY x_value');
        $measured->execute([$id]);
        $estimated = estimate_hill($measured->fetchAll());
        if (!$estimated) {
            $errors[] = 'These points do not determine an ' . $midLabel . '.';
        }
    } else {
    require_can('fit');
    $model = $_POST['model_name'] ?? '';
    $primary = trim($_POST['ec50_or_km'] ?? '');
    $secondary = trim($_POST['hill_or_vmax'] ?? '');
    $low = trim($_POST['response_low'] ?? '');
    $high = trim($_POST['response_high'] ?? '');
    $fitDate = $_POST['fit_date'] ?? '';
    $errors = [];

    if (!in_array($model, ['Hill', 'Michaelis-Menten'], true)) {
        $errors[] = 'Choose Hill or Michaelis–Menten.';
    }
    if ($primary === '' || !is_numeric($primary) || (float) $primary <= 0) {
        $errors[] = $midLabel . '/Km must be greater than zero.';
    }
    if ($secondary === '' || !is_numeric($secondary)) {
        $errors[] = 'Hill n or Vmax must be a number.';
    }
    $lowValue = null;
    $highValue = null;
    if ($model === 'Hill') {
        if ($low === '' || !is_numeric($low) || $high === '' || !is_numeric($high) || (float) $high <= (float) $low) {
            $errors[] = 'Hill fits need a lower plateau below the upper plateau.';
        } else {
            $lowValue = (float) $low;
            $highValue = (float) $high;
        }
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fitDate)) {
        $errors[] = 'Choose the fit date.';
    }

    $existing = load_experiment($id, $bookId);
    if (!$existing) {
        http_response_code(404);
        render_header('Experiment not found', 'experiments');
        echo '<p class="lede">That experiment is not in this lab book.</p>';
        render_footer();
        exit;
    }

    if (!$errors) {
        $user = current_user();
        $measured = db()->prepare('SELECT x_value, response FROM measurement WHERE experiment_id = ?');
        $measured->execute([$id]);
        $r2 = coefficient_of_determination($measured->fetchAll(), $model, (float) $primary, (float) $secondary, $lowValue, $highValue);
        $r2 = min(1, round($r2, 4));
        if ($existing['fit_id']) {
            $stmt = db()->prepare('
                UPDATE model_fit
                SET model_name = ?, ec50_or_km = ?, hill_or_vmax = ?, response_low = ?, response_high = ?, r_squared = ?, modeler_id = ?, fit_date = ?
                WHERE experiment_id = ?
            ');
            $stmt->execute([$model, $primary, $secondary, $lowValue, $highValue, $r2, $user['researcher_id'], $fitDate, $id]);
        } else {
            $stmt = db()->prepare('
                INSERT INTO model_fit (experiment_id, model_name, ec50_or_km, hill_or_vmax, response_low, response_high, r_squared, modeler_id, fit_date)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $stmt->execute([$id, $model, $primary, $secondary, $lowValue, $highValue, $r2, $user['researcher_id'], $fitDate]);
        }
        redirect('experiments.php');
    }
    }
}

$experiment = load_experiment($id, $bookId);
if (!$experiment) {
    http_response_code(404);
    render_header('Experiment not found', 'experiments');
    echo '<p class="lede">That experiment is not in this lab book.</p>';
    render_footer();
    exit;
}

$points = db()->prepare('SELECT x_value, response FROM measurement WHERE experiment_id = ? ORDER BY x_value');
$points->execute([$id]);
$points = $points->fetchAll();

if ($estimated) {
    $formModel = 'Hill';
    $formPrimary = $estimated['ec50'];
    $formSecondary = $estimated['hill'];
    $formLow = $estimated['low'];
    $formHigh = $estimated['high'];
    $formDate = $experiment['fit_date'] ?: date('Y-m-d');
} else {
    $formModel = $_POST['model_name'] ?? ($experiment['model_name'] ?: 'Hill');
    $formPrimary = $_POST['ec50_or_km'] ?? ($experiment['ec50_or_km'] ?? '');
    $formSecondary = $_POST['hill_or_vmax'] ?? ($experiment['hill_or_vmax'] ?? '');
    $formLow = $_POST['response_low'] ?? ($experiment['response_low'] ?? '8');
    $formHigh = $_POST['response_high'] ?? ($experiment['response_high'] ?? '100');
    $formDate = $_POST['fit_date'] ?? ($experiment['fit_date'] ?: date('Y-m-d'));
}
$preview = null;
if ($estimated) {
    $preview = [
        'model_name' => 'Hill',
        'ec50_or_km' => $estimated['ec50'],
        'hill_or_vmax' => $estimated['hill'],
        'response_low' => $estimated['low'],
        'response_high' => $estimated['high'],
    ];
} elseif ($experiment['fit_id']) {
    $preview = $experiment;
}
$labels = param_labels($formModel, $book);
$kinetics = $experiment['assay_type'] === 'enzyme kinetics';
$heading = $kinetics
    ? $experiment['enzyme_name'] . ' with ' . $experiment['compound_name']
    : $experiment['compound_name'] . ' on ' . $experiment['cell_line_name'];

$selfUrl = 'experiment.php?id=' . $id;

render_header('Experiment ' . $id, 'experiments');
?>
<section class="page-guide fit-guide experiment-guide">
    <p class="crumb"><a href="experiments.php" data-turn="back"><?= h($ui['experiments_nav']) ?></a></p>
    <p class="eyebrow">Experiment <?= (int) $experiment['experiment_id'] ?></p>
    <h1><?= h($heading) ?></h1>
    <p class="guide-lede"><?= h(format_date($experiment['experiment_date'])) ?> · <?= h(assay_label($experiment['assay_type'])) ?></p>

    <div class="guide-facts">
        <?php if ($experiment['plate_id']): ?>
            <div><span>Plate</span><strong><?= h($experiment['plate_id']) ?></strong></div>
            <div><span>Channel</span><strong><?= h($experiment['reader_channel'] ?: '—') ?></strong></div>
            <div><span>R²</span><strong><?= $experiment['fit_id'] ? h(format_num($experiment['r_squared'])) : '—' ?></strong></div>
        <?php else: ?>
            <div><span>Points</span><strong><?= count($points) ?></strong></div>
            <div><span>R²</span><strong><?= $experiment['fit_id'] ? h(format_num($experiment['r_squared'])) : '—' ?></strong></div>
            <div><span>Temp</span><strong><?= h(format_num($experiment['temperature'])) ?>°</strong></div>
        <?php endif; ?>
    </div>

    <dl class="meta">
        <?php if ($kinetics): ?>
            <dt>Enzyme</dt><dd><?= h($experiment['enzyme_name']) ?></dd>
            <dt><?= h(ucfirst($ui['culture_singular'])) ?></dt><dd><?= h($experiment['cell_line_name']) ?> lysate · <?= h($experiment['species']) ?>, <?= h($experiment['tissue']) ?></dd>
            <dt><?= h(ucfirst($ui['compound_singular'])) ?></dt><dd><?= h($experiment['compound_name']) ?> · <?= h($experiment['compound_class']) ?></dd>
        <?php else: ?>
            <dt><?= h(ucfirst($ui['culture_singular'])) ?></dt><dd><?= h($experiment['cell_line_name']) ?> · <?= h($experiment['species']) ?>, <?= h($experiment['tissue']) ?></dd>
            <dt><?= h(ucfirst($ui['compound_singular'])) ?></dt><dd><?= h($experiment['compound_name']) ?> · <?= h($experiment['compound_class']) ?></dd>
        <?php endif; ?>
        <dt>Technician</dt><dd><?= h($experiment['technician_name']) ?></dd>
        <?php if ($experiment['plate_id']): ?>
            <dt>Points</dt><dd><?= count($points) ?> · <?= h(format_num($experiment['temperature'])) ?>°</dd>
        <?php endif; ?>
    </dl>

    <?php if (can('fit')): ?>
        <div class="fit-actions">
            <?php if ($experiment['assay_type'] === 'dose-response'): ?>
                <form class="inline-form" method="post" action="<?= h($selfUrl) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="experiment_id" value="<?= (int) $id ?>">
                    <button class="button ghost small" type="submit" name="estimate_fit" value="1">Estimate <?= h($midLabel) ?></button>
                </form>
            <?php endif; ?>
            <?php if ($experiment['fit_id']): ?>
                <form class="inline-form" method="post" action="<?= h($selfUrl) ?>" onsubmit="return confirm('Remove this fit and keep the measurements?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="experiment_id" value="<?= (int) $id ?>">
                    <button class="button ghost small" type="submit" name="delete_fit" value="1">Remove fit</button>
                </form>
            <?php endif; ?>
        </div>

        <form method="post" action="<?= h($selfUrl) ?>" class="fit-form">
            <?= csrf_field() ?>
            <input type="hidden" name="experiment_id" value="<?= (int) $id ?>">
            <div class="form-grid">
                <div class="field grow">
                    <label for="model_name">Model</label>
                    <select id="model_name" name="model_name">
                        <option value="Hill"<?= $formModel === 'Hill' ? ' selected' : '' ?>>Hill</option>
                        <option value="Michaelis-Menten"<?= $formModel === 'Michaelis-Menten' ? ' selected' : '' ?>>Michaelis–Menten</option>
                    </select>
                </div>
                <div class="field">
                    <label id="primary-label" for="ec50_or_km"><?= h($labels[0]) ?></label>
                    <input id="ec50_or_km" name="ec50_or_km" type="number" step="any" value="<?= h((string) $formPrimary) ?>">
                </div>
                <div class="field">
                    <label id="secondary-label" for="hill_or_vmax"><?= h($labels[1]) ?></label>
                    <input id="hill_or_vmax" name="hill_or_vmax" type="number" step="any" value="<?= h((string) $formSecondary) ?>">
                </div>
                <div class="field hill-only">
                    <label for="response_low">Lower plateau</label>
                    <input id="response_low" name="response_low" type="number" step="any" value="<?= h((string) $formLow) ?>">
                </div>
                <div class="field hill-only">
                    <label for="response_high">Upper plateau</label>
                    <input id="response_high" name="response_high" type="number" step="any" value="<?= h((string) $formHigh) ?>">
                </div>
                <div class="field">
                    <label for="fit_date">Fit date</label>
                    <input id="fit_date" name="fit_date" type="date" value="<?= h($formDate) ?>">
                </div>
            </div>
            <button class="button" type="submit"><?= $experiment['fit_id'] ? 'Replace fit' : 'Store fit' ?></button>
        </form>
    <?php elseif ($experiment['fit_id']): ?>
        <p class="caption">Parameters are stored. Ask an analyst to change the fit.</p>
    <?php else: ?>
        <p class="caption">Technicians record measurements; analysts store the fit.</p>
    <?php endif; ?>

    <p class="guide-actions guide-return">
        <a class="button ghost" href="experiments.php" data-turn="back">Return</a>
    </p>
</section>

<?php
$meter = null;
$meterLabel = 'R²';
if ($experiment['fit_id'] && $experiment['r_squared'] !== null) {
    $meter = max(0, min(1, (float) $experiment['r_squared']));
    $meterLabel = 'R²';
} elseif ($points) {
    $ysMeter = array_map(static fn ($p) => (float) $p['response'], $points);
    $span = max($ysMeter) - min($ysMeter);
    $meter = $span > 0 ? min(1, $span / max(abs(max($ysMeter)), 1)) : 0.35;
    $meterLabel = 'Signal span';
}
?>
<section class="experiment-stage detail-stage">
    <?= reader_strip_html(
        $experiment['plate_id'] ? (string) $experiment['plate_id'] : null,
        $experiment['reader_channel'] ? (string) $experiment['reader_channel'] : null,
        count($points) . ' points',
        ['kind' => (string) $book['kind'], 'meter' => $meter, 'meter_label' => $meterLabel]
    ) ?>
    <?= curve_svg($points, x_label($experiment['assay_type'], $book), y_label($experiment['assay_type'], $book), $preview) ?>
    <div class="stage-toolbar">
        <ul class="key">
            <li><i class="swatch dot"></i> Measurements</li>
            <?php if ($preview): ?>
                <li><i class="swatch line"></i> <?= $estimated ? 'Suggested' : 'Stored' ?></li>
                <li><i class="swatch mark"></i> <?= $kinetics ? 'Km' : h($midLabel) ?></li>
            <?php endif; ?>
            <li class="caption">Scrub the curve to read x / y</li>
        </ul>
        <a class="button ghost small" href="experiment-export.php?id=<?= (int) $id ?>">Export CSV</a>
    </div>
    <aside class="model-help" id="model-help" data-model="<?= h($formModel === 'Michaelis-Menten' ? 'Michaelis-Menten' : 'Hill') ?>">
        <div class="model-help-panel" data-for="Hill">
            <p class="model-help-title">Hill equation</p>
            <p class="model-help-eq"><span class="model-help-math">y = L + (H − L) / (1 + (<?= h($midLabel) ?> / x)<sup>n</sup>)</span></p>
            <dl class="model-help-params">
                <div data-term="mid"><dt><?= h($midLabel) ?></dt><dd>Dose where the response is halfway between L and H.</dd></div>
                <div data-term="n"><dt>n</dt><dd>Hill coefficient — how steep the transition is.</dd></div>
                <div data-term="L"><dt>L</dt><dd>Lower plateau — response at very low dose.</dd></div>
                <div data-term="H"><dt>H</dt><dd>Upper plateau — response at saturating dose.</dd></div>
            </dl>
        </div>
        <div class="model-help-panel" data-for="Michaelis-Menten">
            <p class="model-help-title">Michaelis–Menten equation</p>
            <p class="model-help-eq"><span class="model-help-math">v = Vmax · x / (Km + x)</span></p>
            <dl class="model-help-params">
                <div data-term="Km"><dt>Km</dt><dd>Substrate concentration at half of Vmax.</dd></div>
                <div data-term="Vmax"><dt>Vmax</dt><dd>Maximum velocity at saturating substrate.</dd></div>
                <div data-term="x"><dt>x</dt><dd>Substrate concentration (the x-axis).</dd></div>
                <div data-term="v"><dt>v</dt><dd>Observed rate (the y-axis).</dd></div>
            </dl>
        </div>
    </aside>
    <div class="table-wrap points-compact">
        <table class="data">
            <thead>
                <tr>
                    <th><?= h(x_label($experiment['assay_type'], $book)) ?></th>
                    <th class="num"><?= h(y_label($experiment['assay_type'], $book)) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($points as $point): ?>
                    <tr>
                        <td><?= h(format_num($point['x_value'])) ?></td>
                        <td class="num"><?= h(format_num($point['response'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<script>
document.getElementById('model_name')?.addEventListener('change', syncFitFields);
function syncModelHelp(model) {
    var help = document.getElementById('model-help');
    if (!help) return;
    var name = model === 'Michaelis-Menten' ? 'Michaelis-Menten' : 'Hill';
    help.setAttribute('data-model', name);
    help.querySelectorAll('.model-help-panel').forEach(function (panel) {
        panel.hidden = panel.getAttribute('data-for') !== name;
    });
}
function syncFitFields() {
    var select = document.getElementById('model_name');
    var model = select ? select.value : (document.getElementById('model-help')?.getAttribute('data-model') || 'Hill');
    var hill = model === 'Hill';
    var primary = document.getElementById('primary-label');
    var secondary = document.getElementById('secondary-label');
    if (primary) primary.textContent = hill ? <?= json_encode($midLabel . ' (µM)', JSON_UNESCAPED_UNICODE) ?> : 'Km (µM)';
    if (secondary) secondary.textContent = hill ? 'Hill coefficient' : 'Vmax (nmol/min/mg)';
    document.querySelectorAll('.hill-only').forEach(function (field) {
        field.classList.toggle('is-hidden', !hill);
    });
    syncModelHelp(model);
}
syncFitFields();
</script>
<?php if ($errors): ?>
<dialog class="page-notice" id="fit-notice">
    <p><?= h(count($errors) === 1 ? $errors[0] : 'Check the fit values and try again.') ?></p>
    <form method="dialog">
        <button class="button" type="submit" autofocus>OK</button>
    </form>
</dialog>
<script>
(function () {
    var notice = document.getElementById('fit-notice');
    if (!notice || typeof notice.showModal !== 'function') {
        return;
    }
    document.body.appendChild(notice);
    notice.showModal();
})();
</script>
<?php endif; ?>
<?php
render_footer();
