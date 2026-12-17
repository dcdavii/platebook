<?php

require __DIR__ . '/../includes/bootstrap.php';
$book = require_curve_lab_book();
$bookId = (int) $book['lab_book_id'];
$ui = lab_book_ui($book);

$errors = [];
$name = trim($_POST['name'] ?? '');
$species = trim($_POST['species'] ?? '');
$tissue = trim($_POST['tissue'] ?? '');
$editId = (int) ($_POST['cell_line_id'] ?? $_GET['edit'] ?? 0);
$editing = null;

if ($editId > 0 && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $lookup = db()->prepare('
        SELECT cl.cell_line_id, cl.name, cl.species, cl.tissue, cl.created_by,
               (SELECT COUNT(*) FROM experiment e WHERE e.cell_line_id = cl.cell_line_id) AS experiment_count
        FROM cell_line cl
        WHERE cl.cell_line_id = ? AND cl.lab_book_id = ?
    ');
    $lookup->execute([$editId, $bookId]);
    $editing = $lookup->fetch() ?: null;
    if ($editing && can_edit_library_row(isset($editing['created_by']) ? (int) $editing['created_by'] : null, $bookId)) {
        $name = (string) $editing['name'];
        $species = (string) $editing['species'];
        $tissue = (string) $editing['tissue'];
        $editId = (int) $editing['cell_line_id'];
    } else {
        if ($editing) {
            flash('Only a lab lead or the person who added that culture can edit it.', 'error');
        }
        $editId = 0;
        $editing = null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_cell_line'])) {
    csrf_check();
    $id = (int) ($_POST['cell_line_id'] ?? 0);
    $lookup = db()->prepare('SELECT name, created_by FROM cell_line WHERE cell_line_id = ? AND lab_book_id = ?');
    $lookup->execute([$id, $bookId]);
    $existing = $lookup->fetch();
    if (!$existing) {
        flash('That culture is not in this lab book.', 'error');
        redirect('cell-lines.php');
    }
    require_can_edit_library_row(isset($existing['created_by']) ? (int) $existing['created_by'] : null, $bookId);
    $stmt = db()->prepare('
        DELETE FROM cell_line
        WHERE cell_line_id = ? AND lab_book_id = ?
          AND NOT EXISTS (SELECT 1 FROM experiment WHERE experiment.cell_line_id = ?)
    ');
    $stmt->execute([$id, $bookId, $id]);
    if ($stmt->rowCount() === 1) {
        flash(($existing['name'] ?? 'The culture') . ' was removed from the library.');
    } else {
        flash('That culture still has experiments, so it stays in the library.', 'error');
    }
    redirect('cell-lines.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $isUpdate = isset($_POST['update_cell_line']);
    if ($isUpdate) {
        $editId = (int) ($_POST['cell_line_id'] ?? 0);
        $lookup = db()->prepare('
            SELECT cell_line_id, name, species, tissue, created_by
            FROM cell_line
            WHERE cell_line_id = ? AND lab_book_id = ?
        ');
        $lookup->execute([$editId, $bookId]);
        $editing = $lookup->fetch() ?: null;
        if (!$editing) {
            flash('That culture is not in this lab book.', 'error');
            redirect('cell-lines.php');
        }
        require_can_edit_library_row(isset($editing['created_by']) ? (int) $editing['created_by'] : null, $bookId);
    } else {
        require_can('insert');
    }

    if ($name === '' || $species === '' || $tissue === '') {
        $errors[] = 'A cell culture needs a name, a species, and a tissue.';
    }
    if (!$errors) {
        try {
            if ($isUpdate) {
                $stmt = db()->prepare('
                    UPDATE cell_line
                    SET name = ?, species = ?, tissue = ?
                    WHERE cell_line_id = ? AND lab_book_id = ?
                ');
                $stmt->execute([$name, $species, $tissue, $editId, $bookId]);
                flash($name . ' was updated.');
            } else {
                $stmt = db()->prepare('
                    INSERT INTO cell_line (lab_book_id, name, species, tissue, created_by)
                    VALUES (?, ?, ?, ?, ?)
                ');
                $stmt->execute([$bookId, $name, $species, $tissue, (int) current_user()['researcher_id']]);
                flash($name . ' was added to the cell culture list.');
            }
            redirect('cell-lines.php');
        } catch (PDOException $exception) {
            $errors[] = 'That cell culture name is already in this lab book.';
        }
    }
    if ($isUpdate && $editing) {
        $editId = (int) $editing['cell_line_id'];
    }
}

$stmt = db()->prepare("
    SELECT cl.cell_line_id, cl.name, cl.species, cl.tissue, cl.created_by,
           COUNT(DISTINCT e.experiment_id) AS experiment_count,
           MAX(e.experiment_date) AS last_experiment
    FROM cell_line cl
    LEFT JOIN experiment e ON e.cell_line_id = cl.cell_line_id AND e.lab_book_id = cl.lab_book_id
    WHERE cl.lab_book_id = ?
    GROUP BY cl.cell_line_id, cl.name, cl.species, cl.tissue, cl.created_by
    ORDER BY cl.name
");
$stmt->execute([$bookId]);
$rows = $stmt->fetchAll();

$quiet = [];
foreach ($rows as $row) {
    if ((int) $row['experiment_count'] === 0) {
        $quiet[] = $row;
    }
}
$quietCount = count($quiet);
$activeCount = count($rows) - $quietCount;
$showEditCol = can('insert') || can('delete');
$isEditing = $editId > 0 && $editing && can_edit_library_row(isset($editing['created_by']) ? (int) $editing['created_by'] : null, $bookId);
if ($isEditing && !isset($editing['experiment_count'])) {
    foreach ($rows as $row) {
        if ((int) $row['cell_line_id'] === $editId) {
            $editing['experiment_count'] = $row['experiment_count'];
            break;
        }
    }
}
$canDeleteEditing = $isEditing && (int) ($editing['experiment_count'] ?? 0) === 0;

render_header($ui['cultures_nav'], 'cell-lines');
?>
<section class="page-guide">
    <p class="eyebrow">Library</p>
    <h1><?= h($ui['cultures_nav']) ?></h1>
    <p class="guide-lede">Keep each <?= h($ui['culture_singular']) ?> named here so the same assay can be repeated on a known entry.</p>

    <div class="guide-facts">
        <div><span><?= h($ui['cultures_nav']) ?></span><strong><?= count($rows) ?></strong></div>
        <div><span>Assayed</span><strong><?= $activeCount ?></strong></div>
        <div><span>Inactive</span><strong><?= $quietCount ?></strong></div>
    </div>

    <?php if (can('insert') || $isEditing): ?>
        <section class="add-strip<?= $isEditing ? ' is-editing' : '' ?>">
            <?php if ($isEditing): ?>
                <p class="add-strip-label">Editing <?= h($name !== '' ? $name : 'culture') ?></p>
            <?php endif; ?>
            <form method="post" action="cell-lines.php" class="add-strip-form">
                <?= csrf_field() ?>
                <?php if ($isEditing): ?>
                    <input type="hidden" name="cell_line_id" value="<?= $editId ?>">
                <?php endif; ?>
                <div class="field"><label for="name">Name</label><input id="name" name="name" type="text" value="<?= h($name) ?>"<?= $isEditing ? ' autofocus' : '' ?>></div>
                <div class="field"><label for="species">Species</label><input id="species" name="species" type="text" value="<?= h($species) ?>"></div>
                <div class="field"><label for="tissue">Tissue</label><input id="tissue" name="tissue" type="text" value="<?= h($tissue) ?>"></div>
                <div class="add-strip-actions">
                    <?php if ($isEditing): ?>
                        <button class="button" type="submit" name="update_cell_line" value="1">Save</button>
                        <?php if ($canDeleteEditing): ?>
                            <button class="button danger" type="submit" name="delete_cell_line" value="1" formnovalidate onclick="return confirm('Remove this culture from the library?');">Delete</button>
                        <?php endif; ?>
                        <a class="button ghost" href="cell-lines.php">Cancel</a>
                    <?php else: ?>
                        <button class="button" type="submit">Add</button>
                    <?php endif; ?>
                </div>
            </form>
        </section>
    <?php endif; ?>
</section>

<div class="table-wrap">
    <table class="data">
        <thead>
            <tr>
                <th>Name</th>
                <th>Species</th>
                <th>Tissue</th>
                <th class="num">Expts</th>
                <th>Last</th>
                <?php if ($showEditCol): ?><th class="researchers-actions-col"></th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $row): ?>
                <?php $rowEditable = can_edit_library_row(isset($row['created_by']) ? (int) $row['created_by'] : null, $bookId); ?>
                <tr<?= $isEditing && (int) $row['cell_line_id'] === $editId ? ' class="is-editing-row"' : '' ?>>
                    <td><?= h($row['name']) ?></td>
                    <td><?= h($row['species']) ?></td>
                    <td><?= h($row['tissue']) ?></td>
                    <td class="num"><?= (int) $row['experiment_count'] ?></td>
                    <td><?= h(format_date($row['last_experiment'])) ?></td>
                    <?php if ($showEditCol): ?>
                        <td class="researchers-actions-col">
                            <?php if ($rowEditable): ?>
                                <a class="button ghost small" href="cell-lines.php?edit=<?= (int) $row['cell_line_id'] ?>">Edit</a>
                            <?php endif; ?>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?>
                <tr><td colspan="<?= $showEditCol ? 6 : 5 ?>">No cultures yet.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
<?php if ($errors): ?>
<dialog class="page-notice" id="library-notice">
    <p><?= h(count($errors) === 1 ? $errors[0] : 'Check the culture fields and try again.') ?></p>
    <form method="dialog"><button class="button" type="submit" autofocus>OK</button></form>
</dialog>
<script>
(function () {
    var notice = document.getElementById('library-notice');
    if (!notice || typeof notice.showModal !== 'function') return;
    document.body.appendChild(notice);
    notice.showModal();
})();
</script>
<?php endif; ?>
<?php
render_footer();
