<?php

require __DIR__ . '/../includes/bootstrap.php';
$book = require_curve_lab_book();
$bookId = (int) $book['lab_book_id'];
$ui = lab_book_ui($book);

$errors = [];
$name = trim($_POST['name'] ?? '');
$class = trim($_POST['compound_class'] ?? '');
$weight = trim($_POST['molecular_weight'] ?? '');
$editId = (int) ($_POST['compound_id'] ?? $_GET['edit'] ?? 0);
$editing = null;

if ($editId > 0 && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $lookup = db()->prepare('
        SELECT c.compound_id, c.name, c.compound_class, c.molecular_weight, c.created_by,
               (SELECT COUNT(*) FROM experiment e WHERE e.compound_id = c.compound_id) AS experiment_count
        FROM compound c
        WHERE c.compound_id = ? AND c.lab_book_id = ?
    ');
    $lookup->execute([$editId, $bookId]);
    $editing = $lookup->fetch() ?: null;
    if ($editing && can_edit_library_row(isset($editing['created_by']) ? (int) $editing['created_by'] : null, $bookId)) {
        $name = (string) $editing['name'];
        $class = (string) $editing['compound_class'];
        $weight = (string) $editing['molecular_weight'];
        $editId = (int) $editing['compound_id'];
    } else {
        if ($editing) {
            flash('Only a lab lead or the person who added that compound can edit it.', 'error');
        }
        $editId = 0;
        $editing = null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_compound'])) {
    csrf_check();
    $id = (int) ($_POST['compound_id'] ?? 0);
    $lookup = db()->prepare('SELECT name, created_by FROM compound WHERE compound_id = ? AND lab_book_id = ?');
    $lookup->execute([$id, $bookId]);
    $existing = $lookup->fetch();
    if (!$existing) {
        flash('That compound is not in this lab book.', 'error');
        redirect('compounds.php');
    }
    require_can_edit_library_row(isset($existing['created_by']) ? (int) $existing['created_by'] : null, $bookId);
    $stmt = db()->prepare('
        DELETE FROM compound
        WHERE compound_id = ? AND lab_book_id = ?
          AND NOT EXISTS (SELECT 1 FROM experiment WHERE experiment.compound_id = ?)
    ');
    $stmt->execute([$id, $bookId, $id]);
    if ($stmt->rowCount() === 1) {
        flash(($existing['name'] ?? 'The compound') . ' was removed from the library.');
    } else {
        flash('That compound still has experiments, so it stays in the library.', 'error');
    }
    redirect('compounds.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $isUpdate = isset($_POST['update_compound']);
    if ($isUpdate) {
        $editId = (int) ($_POST['compound_id'] ?? 0);
        $lookup = db()->prepare('
            SELECT compound_id, name, compound_class, molecular_weight, created_by
            FROM compound
            WHERE compound_id = ? AND lab_book_id = ?
        ');
        $lookup->execute([$editId, $bookId]);
        $editing = $lookup->fetch() ?: null;
        if (!$editing) {
            flash('That compound is not in this lab book.', 'error');
            redirect('compounds.php');
        }
        require_can_edit_library_row(isset($editing['created_by']) ? (int) $editing['created_by'] : null, $bookId);
    } else {
        require_can('insert');
    }

    if ($name === '' || $class === '') {
        $errors[] = 'A compound needs a name and a class.';
    }
    if ($weight === '' || !is_numeric($weight) || (float) $weight <= 0) {
        $errors[] = 'Molecular weight must be a number greater than zero.';
    }
    if (!$errors) {
        try {
            if ($isUpdate) {
                $stmt = db()->prepare('
                    UPDATE compound
                    SET name = ?, compound_class = ?, molecular_weight = ?
                    WHERE compound_id = ? AND lab_book_id = ?
                ');
                $stmt->execute([$name, $class, $weight, $editId, $bookId]);
                flash($name . ' was updated.');
            } else {
                $stmt = db()->prepare('
                    INSERT INTO compound (lab_book_id, name, compound_class, molecular_weight, created_by)
                    VALUES (?, ?, ?, ?, ?)
                ');
                $stmt->execute([$bookId, $name, $class, $weight, (int) current_user()['researcher_id']]);
                flash($name . ' was added to the compound library.');
            }
            redirect('compounds.php');
        } catch (PDOException $exception) {
            $errors[] = 'That compound name is already in this lab book.';
        }
    }
    if ($isUpdate && $editing) {
        // Keep the edit form open after validation errors.
        $editId = (int) $editing['compound_id'];
    }
}

$stmt = db()->prepare("
    SELECT c.compound_id, c.name, c.compound_class, c.molecular_weight, c.created_by,
           COUNT(DISTINCT e.experiment_id) AS experiment_count
    FROM compound c
    LEFT JOIN experiment e ON e.compound_id = c.compound_id AND e.lab_book_id = c.lab_book_id
    WHERE c.lab_book_id = ?
    GROUP BY c.compound_id, c.name, c.compound_class, c.molecular_weight, c.created_by
    ORDER BY c.name
");
$stmt->execute([$bookId]);
$rows = $stmt->fetchAll();

$unused = [];
foreach ($rows as $row) {
    if ((int) $row['experiment_count'] === 0) {
        $unused[] = $row;
    }
}
$unusedCount = count($unused);
$showEditCol = can('insert') || can('delete');
$isEditing = $editId > 0 && $editing && can_edit_library_row(isset($editing['created_by']) ? (int) $editing['created_by'] : null, $bookId);
if ($isEditing && !isset($editing['experiment_count'])) {
    foreach ($rows as $row) {
        if ((int) $row['compound_id'] === $editId) {
            $editing['experiment_count'] = $row['experiment_count'];
            break;
        }
    }
}
$canDeleteEditing = $isEditing && (int) ($editing['experiment_count'] ?? 0) === 0;

render_header($ui['compounds_nav'], 'compounds');
?>
<section class="page-guide">
    <p class="eyebrow">Materials</p>
    <h1><?= h($ui['compounds_nav']) ?></h1>
    <p class="guide-lede">Store each <?= h($ui['compound_singular']) ?> once, then reuse it across runs in this lab book.</p>

    <div class="guide-facts">
        <div><span><?= h($ui['compounds_nav']) ?></span><strong><?= count($rows) ?></strong></div>
        <div><span>In use</span><strong><?= count($rows) - $unusedCount ?></strong></div>
        <div><span>Unused</span><strong><?= $unusedCount ?></strong></div>
    </div>

    <?php if (can('insert') || $isEditing): ?>
        <section class="add-strip<?= $isEditing ? ' is-editing' : '' ?>">
            <?php if ($isEditing): ?>
                <p class="add-strip-label">Editing <?= h($name !== '' ? $name : 'compound') ?></p>
            <?php endif; ?>
            <form method="post" action="compounds.php" class="add-strip-form">
                <?= csrf_field() ?>
                <?php if ($isEditing): ?>
                    <input type="hidden" name="compound_id" value="<?= $editId ?>">
                <?php endif; ?>
                <div class="field"><label for="name">Name</label><input id="name" name="name" type="text" value="<?= h($name) ?>"<?= $isEditing ? ' autofocus' : '' ?>></div>
                <div class="field"><label for="compound_class">Class</label><input id="compound_class" name="compound_class" type="text" value="<?= h($class) ?>"></div>
                <div class="field"><label for="molecular_weight">Molecular Weight</label><input id="molecular_weight" name="molecular_weight" type="number" step="any" value="<?= h($weight) ?>"></div>
                <div class="add-strip-actions">
                    <?php if ($isEditing): ?>
                        <button class="button" type="submit" name="update_compound" value="1">Save</button>
                        <?php if ($canDeleteEditing): ?>
                            <button class="button danger" type="submit" name="delete_compound" value="1" formnovalidate onclick="return confirm('Remove this compound from the library?');">Delete</button>
                        <?php endif; ?>
                        <a class="button ghost" href="compounds.php">Cancel</a>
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
                <th>Class</th>
                <th class="num">Molecular Weight</th>
                <th class="num">Expts</th>
                <?php if ($showEditCol): ?><th class="researchers-actions-col"></th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $row): ?>
                <?php $rowEditable = can_edit_library_row(isset($row['created_by']) ? (int) $row['created_by'] : null, $bookId); ?>
                <tr<?= $isEditing && (int) $row['compound_id'] === $editId ? ' class="is-editing-row"' : '' ?>>
                    <td><?= h($row['name']) ?></td>
                    <td><?= h($row['compound_class']) ?></td>
                    <td class="num"><?= h(format_num($row['molecular_weight'])) ?></td>
                    <td class="num"><?= (int) $row['experiment_count'] ?></td>
                    <?php if ($showEditCol): ?>
                        <td class="researchers-actions-col">
                            <?php if ($rowEditable): ?>
                                <a class="button ghost small" href="compounds.php?edit=<?= (int) $row['compound_id'] ?>">Edit</a>
                            <?php endif; ?>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?>
                <tr><td colspan="<?= $showEditCol ? 5 : 4 ?>">No compounds yet.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
<?php if ($errors): ?>
<dialog class="page-notice" id="library-notice">
    <p><?= h(count($errors) === 1 ? $errors[0] : 'Check the compound fields and try again.') ?></p>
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
