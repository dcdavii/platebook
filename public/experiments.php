<?php

require __DIR__ . '/../includes/bootstrap.php';
$book = require_curve_lab_book();
$bookId = (int) $book['lab_book_id'];
$ui = lab_book_ui($book);
$assayTypes = $ui['assay_types'] ?? ['dose-response', 'enzyme kinetics', 'time course'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_experiment'])) {
    csrf_check();
    require_login();
    $id = (int) ($_POST['experiment_id'] ?? 0);
    $owns = db()->prepare('SELECT experiment_id, technician_id FROM experiment WHERE experiment_id = ? AND lab_book_id = ?');
    $owns->execute([$id, $bookId]);
    $existing = $owns->fetch();
    $role = current_book_role($bookId);
    $me = (int) (current_user()['researcher_id'] ?? 0);
    $canRemove = $existing && (
        $role === 'lab_lead'
        || ((int) $existing['technician_id'] === $me)
    );
    if ($canRemove) {
        $stmt = db()->prepare('DELETE FROM experiment WHERE experiment_id = ? AND lab_book_id = ?');
        $stmt->execute([$id, $bookId]);
        flash('Experiment ' . $id . ' was deleted, along with its measurements and fit.');
    } elseif ($existing) {
        flash('Only the lab lead or that run’s technician can remove this experiment.', 'error');
    } else {
        flash('That experiment is not in this lab book.', 'error');
    }
    $query = [];
    if (!empty($_POST['return_assay_type'])) {
        $query['assay_type'] = (string) $_POST['return_assay_type'];
    }
    if (!empty($_POST['return_fit_status'])) {
        $query['fit_status'] = (string) $_POST['return_fit_status'];
    }
    if (!empty($_POST['return_sort'])) {
        $query['sort'] = (string) $_POST['return_sort'];
    }
    redirect('experiments.php' . ($query ? ('?' . http_build_query($query)) : ''));
}

$assay = $_GET['assay_type'] ?? '';
$fitStatus = $_GET['fit_status'] ?? '';
$sort = $_GET['sort'] ?? 'newest';
$allowed = $assayTypes;
$sortAllowed = ['newest', 'oldest', 'number', 'missing_first'];
if (!in_array($sort, $sortAllowed, true)) {
    $sort = 'newest';
}

$params = [$bookId];
$where = 'WHERE e.lab_book_id = ?';
if (in_array($assay, $allowed, true)) {
    $where .= ' AND e.assay_type = ?';
    $params[] = $assay;
}
if ($fitStatus === 'fitted') {
    $where .= ' AND EXISTS (SELECT 1 FROM model_fit f0 WHERE f0.experiment_id = e.experiment_id)';
} elseif ($fitStatus === 'missing') {
    $where .= ' AND EXISTS (SELECT 1 FROM measurement m0 WHERE m0.experiment_id = e.experiment_id)';
    $where .= ' AND NOT EXISTS (SELECT 1 FROM model_fit f0 WHERE f0.experiment_id = e.experiment_id)';
}

$orderBy = 'e.experiment_date DESC, e.experiment_id DESC';
if ($sort === 'oldest') {
    $orderBy = 'e.experiment_date ASC, e.experiment_id ASC';
} elseif ($sort === 'number') {
    $orderBy = 'e.experiment_id ASC';
} elseif ($sort === 'missing_first') {
    $orderBy = '(f.fit_id IS NULL) DESC, e.experiment_date DESC, e.experiment_id DESC';
}

$stmt = db()->prepare("
    SELECT e.experiment_id, e.experiment_date, e.assay_type, e.enzyme_name, e.temperature,
           e.technician_id, e.plate_id, e.reader_channel,
           c.name AS compound_name, cl.name AS cell_line_name,
           t.name AS technician_name,
           f.fit_id, f.model_name, f.ec50_or_km, f.r_squared
    FROM experiment e
    JOIN compound c ON c.compound_id = e.compound_id
    JOIN cell_line cl ON cl.cell_line_id = e.cell_line_id
    JOIN researcher t ON t.researcher_id = e.technician_id
    LEFT JOIN model_fit f ON f.experiment_id = e.experiment_id
    $where
    ORDER BY $orderBy
");
$stmt->execute($params);
$rows = $stmt->fetchAll();
$filteredCount = count($rows);

$totalStmt = db()->prepare('SELECT COUNT(*) FROM experiment WHERE lab_book_id = ?');
$totalStmt->execute([$bookId]);
$totalCount = (int) $totalStmt->fetchColumn();

$missingStmt = db()->prepare("
    SELECT COUNT(*)
    FROM experiment e
    WHERE e.lab_book_id = ?
      AND EXISTS (SELECT 1 FROM measurement m WHERE m.experiment_id = e.experiment_id)
      AND NOT EXISTS (SELECT 1 FROM model_fit f WHERE f.experiment_id = e.experiment_id)
");
$missingStmt->execute([$bookId]);
$missingCount = (int) $missingStmt->fetchColumn();

render_header($ui['experiments_nav'], 'experiments');
?>
<section class="page-guide">
    <p class="eyebrow">All runs</p>
    <h1><?= h($ui['experiments_nav']) ?></h1>
    <p class="guide-lede">Hover a run for details, then open it to work with the curve and fit.</p>

    <div class="guide-facts">
        <div><span>Runs</span><strong><?= $totalCount ?></strong></div>
        <div><span>Matching</span><strong><?= $filteredCount ?></strong></div>
        <div><span>Missing fits</span><strong><?= $missingCount ?></strong></div>
    </div>

    <form class="filters" method="get" action="experiments.php">
        <div class="field">
            <label for="assay_type">Assay</label>
            <select id="assay_type" name="assay_type">
                <option value="">All assays</option>
                <?php foreach ($allowed as $type): ?>
                    <option value="<?= h($type) ?>"<?= $assay === $type ? ' selected' : '' ?>><?= h(assay_label($type)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="fit_status">Fit</label>
            <select id="fit_status" name="fit_status">
                <option value="">All fits</option>
                <option value="fitted"<?= $fitStatus === 'fitted' ? ' selected' : '' ?>>Fitted</option>
                <option value="missing"<?= $fitStatus === 'missing' ? ' selected' : '' ?>>Missing fit</option>
            </select>
        </div>
        <div class="field">
            <label for="sort">Sort</label>
            <select id="sort" name="sort">
                <option value="newest"<?= $sort === 'newest' ? ' selected' : '' ?>>Newest first</option>
                <option value="oldest"<?= $sort === 'oldest' ? ' selected' : '' ?>>Oldest first</option>
                <option value="number"<?= $sort === 'number' ? ' selected' : '' ?>>By number</option>
                <option value="missing_first"<?= $sort === 'missing_first' ? ' selected' : '' ?>>Missing fit first</option>
            </select>
        </div>
        <button class="button ghost" type="submit">Apply</button>
    </form>

    <?php if (can('insert')): ?>
        <p class="guide-actions">
            <a class="button" href="experiment-new.php">Record an experiment</a>
        </p>
    <?php endif; ?>
</section>

<?php
render_experiments_list($rows, 'No experiments match these filters.', [
    'allow_remove' => true,
    'return' => [
        'assay_type' => $assay,
        'fit_status' => $fitStatus,
        'sort' => $sort,
    ],
]);
render_footer();
