<?php

require __DIR__ . '/../includes/bootstrap.php';
$book = require_lab_book();
$bookId = (int) $book['lab_book_id'];
$meta = lab_book_kind_meta($book['kind']) ?? [
    'label' => lab_book_kind_label($book['kind']),
    'stores' => [],
    'has_curve_workspace' => false,
];
$isCurve = lab_book_has_curve_workspace($book);
$isCalib = lab_book_has_calib_workspace($book);
$isHts = lab_book_has_hts_workspace($book);
$ui = lab_book_ui($book);
$canManage = can('manage_members', $bookId);
$me = (int) current_user()['researcher_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    require_can('manage_members');
    $action = $_POST['action'] ?? '';
    $researcherId = (int) ($_POST['researcher_id'] ?? 0);

    try {
        if ($action === 'set_role') {
            $role = (string) ($_POST['role'] ?? '');
            $label = update_lab_book_member_role($bookId, $researcherId, $role);
            flash('Updated role to ' . $label . '.');
        } elseif ($action === 'remove_member') {
            $name = remove_lab_book_member($bookId, $researcherId);
            flash($name . ' was removed from this lab book.');
            if ($researcherId === $me) {
                redirect('books.php');
            }
        } else {
            flash('Choose a collaborator action.', 'error');
        }
    } catch (InvalidArgumentException $exception) {
        flash($exception->getMessage(), 'error');
    }
    redirect('index.php');
}

$leafTotal = 2;
$leaf = (int) ($_GET['leaf'] ?? 1);
if ($leaf < 1 || $leaf > $leafTotal) {
    $leaf = 1;
}
leaf_pager(
    $leaf,
    $leafTotal,
    $leaf > 1 ? 'index.php?leaf=' . ($leaf - 1) : null,
    $leaf < $leafTotal ? 'index.php?leaf=' . ($leaf + 1) : null,
    'Previous page',
    'Next page'
);

$membersStmt = db()->prepare("
    SELECT r.researcher_id, r.name, m.role
    FROM lab_book_member m
    JOIN researcher r ON r.researcher_id = m.researcher_id
    WHERE m.lab_book_id = ?
      AND r.deleted_at IS NULL
    ORDER BY " . role_sort_sql('m') . ", r.name
");
$membersStmt->execute([$bookId]);
$members = $membersStmt->fetchAll();
$roles = lab_book_roles();
$leadCount = count_lab_book_leads($bookId);

if ($isCurve) {
    $countCompound = db()->prepare('SELECT COUNT(*) FROM compound WHERE lab_book_id = ?');
    $countCompound->execute([$bookId]);
    $compoundCount = (int) $countCompound->fetchColumn();

    $countCell = db()->prepare('SELECT COUNT(*) FROM cell_line WHERE lab_book_id = ?');
    $countCell->execute([$bookId]);
    $cellCount = (int) $countCell->fetchColumn();

    $countExperiment = db()->prepare('SELECT COUNT(*) FROM experiment WHERE lab_book_id = ?');
    $countExperiment->execute([$bookId]);
    $experimentCount = (int) $countExperiment->fetchColumn();

    $missingStmt = db()->prepare("
        SELECT COUNT(*)
        FROM experiment e
        WHERE e.lab_book_id = ?
          AND EXISTS (SELECT 1 FROM measurement m WHERE m.experiment_id = e.experiment_id)
          AND NOT EXISTS (SELECT 1 FROM model_fit f WHERE f.experiment_id = e.experiment_id)
    ");
    $missingStmt->execute([$bookId]);
    $missingCount = (int) $missingStmt->fetchColumn();
} elseif ($isCalib) {
    $runCountStmt = db()->prepare('SELECT COUNT(*) FROM calib_run WHERE lab_book_id = ?');
    $runCountStmt->execute([$bookId]);
    $calibRunCount = (int) $runCountStmt->fetchColumn();

    $curveCountStmt = db()->prepare('
        SELECT COUNT(*) FROM calib_curve c
        JOIN calib_run r ON r.calib_run_id = c.calib_run_id
        WHERE r.lab_book_id = ?
    ');
    $curveCountStmt->execute([$bookId]);
    $calibCurveCount = (int) $curveCountStmt->fetchColumn();

    $sampleCountStmt = db()->prepare("
        SELECT COUNT(*) FROM calib_well w
        JOIN calib_run r ON r.calib_run_id = w.calib_run_id
        WHERE r.lab_book_id = ? AND w.well_role = 'sample'
    ");
    $sampleCountStmt->execute([$bookId]);
    $calibSampleCount = (int) $sampleCountStmt->fetchColumn();

    $missingCurveStmt = db()->prepare('
        SELECT COUNT(*) FROM calib_run r
        WHERE r.lab_book_id = ?
          AND NOT EXISTS (SELECT 1 FROM calib_curve c WHERE c.calib_run_id = r.calib_run_id)
    ');
    $missingCurveStmt->execute([$bookId]);
    $calibMissingCurves = (int) $missingCurveStmt->fetchColumn();
}

render_header('Contents', 'archive');
?>
<?php if ($leaf === 1): ?>
<section class="spread-block researchers-leaf">
    <h2 class="section-label">Researchers</h2>
    <div class="table-wrap researchers-table-wrap">
        <table class="data researchers-table">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Role</th>
                    <?php if ($canManage): ?><th class="researchers-actions-col"></th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($members as $row): ?>
                    <?php
                        $memberId = (int) $row['researcher_id'];
                        $isSoleLead = $row['role'] === 'lab_lead' && $leadCount <= 1;
                    ?>
                    <tr>
                        <td>
                            <span class="researchers-name"><?= h($row['name']) ?></span>
                            <?php if ($memberId === $me): ?>
                                <span class="tag">You</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($canManage): ?>
                                <form method="post" action="index.php" class="inline-form member-role-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="set_role">
                                    <input type="hidden" name="researcher_id" value="<?= $memberId ?>">
                                    <label class="sr-only" for="role-<?= $memberId ?>">Role for <?= h($row['name']) ?></label>
                                    <select id="role-<?= $memberId ?>" name="role" <?= $isSoleLead ? 'disabled title="Keep at least one lab lead"' : '' ?>>
                                        <?php foreach ($roles as $roleKey => $roleMeta): ?>
                                            <option value="<?= h($roleKey) ?>"<?= $row['role'] === $roleKey ? ' selected' : '' ?>><?= h($roleMeta['label']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button class="button ghost small" type="submit" <?= $isSoleLead ? 'disabled' : '' ?>>Save</button>
                                </form>
                            <?php else: ?>
                                <?= h(role_label($row['role'])) ?>
                            <?php endif; ?>
                        </td>
                        <?php if ($canManage): ?>
                            <td class="researchers-actions-col">
                                <form method="post" action="index.php" class="inline-form" onsubmit="return confirm('Remove <?= h($row['name']) ?> from this lab book?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="remove_member">
                                    <input type="hidden" name="researcher_id" value="<?= $memberId ?>">
                                    <button class="button danger small" type="submit" <?= $isSoleLead ? 'disabled title="Keep at least one lab lead"' : '' ?>>Remove</button>
                                </form>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="archive-hero title-leaf well-grid-motif">
    <span class="eyebrow"><?= h($meta['label']) ?></span>
    <div class="page-head">
        <div>
            <h1><?= h($book['name']) ?></h1>
            <span class="title-leaf-rule" aria-hidden="true"></span>
            <p class="lede"><?= h((string) ($meta['summary'] ?? $book['summary'])) ?></p>
        </div>
        <?php if ($isCurve && can('insert')): ?>
            <a class="button" href="experiment-new.php">Record a run</a>
        <?php elseif ($isCalib && can('insert')): ?>
            <a class="button" href="calib-new.php"><?= h($ui['new_run']) ?></a>
        <?php elseif ($isHts && can('insert')): ?>
            <a class="button" href="hts-new.php"><?= h($ui['new_plate']) ?></a>
        <?php endif; ?>
    </div>
</section>

<?php if ($isCurve): ?>
<section class="readout">
    <div><span><?= h($ui['compounds_nav']) ?></span><strong><?= $compoundCount ?></strong></div>
    <div><span><?= h($ui['cultures_nav']) ?></span><strong><?= $cellCount ?></strong></div>
    <div><span><?= h($ui['experiments_nav']) ?></span><strong><?= $experimentCount ?></strong></div>
    <div><span>Missing fits</span><strong><?= $missingCount ?></strong></div>
</section>
<?php elseif ($isCalib): ?>
<section class="readout">
    <div><span>Plate reads</span><strong><?= $calibRunCount ?></strong></div>
    <div><span>Unknowns</span><strong><?= $calibSampleCount ?></strong></div>
    <div><span>Curves</span><strong><?= $calibCurveCount ?></strong></div>
    <div><span>Missing curves</span><strong><?= $calibMissingCurves ?></strong></div>
</section>
<?php elseif ($isHts):
    ensure_hts_support(db());
    $htsStats = hts_plate_stats($bookId);
?>
<section class="readout">
    <div><span>Plates</span><strong><?= (int) $htsStats['plates'] ?></strong></div>
    <div><span>Hits</span><strong><?= (int) $htsStats['hits'] ?></strong></div>
    <div><span>Avg Z′</span><strong><?= $htsStats['avg_z'] !== null ? h(format_num($htsStats['avg_z'])) : '—' ?></strong></div>
    <div><span>Controls</span><strong><?= (int) $htsStats['controls'] ?></strong></div>
</section>
<?php endif; ?>

<?php else: ?>
<section class="spread-block contents-assay contents-guide">
    <h2 class="section-label">The assay</h2>
    <p class="contents-lead"><?= h((string) ($meta['purpose'] ?? $meta['summary'] ?? '')) ?></p>
    <?php if (!empty($meta['stores'])): ?>
        <h3 class="contents-subhead">What this book records</h3>
        <ul class="contents-points">
            <?php foreach ($meta['stores'] as $item): ?>
                <li><?= h($item) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if (!empty($meta['workflow'])): ?>
        <h3 class="contents-subhead">How a run carries out</h3>
        <ol class="contents-steps">
            <?php foreach ($meta['workflow'] as $step): ?>
                <li><?= h($step) ?></li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
</section>

<section class="spread-block contents-instructions contents-guide kind-overview">
    <h2 class="section-label">Instructions</h2>
    <p class="contents-lead">How to navigate and manage this lab book.</p>
    <ol class="contents-steps">
        <?php foreach (($meta['instructions'] ?? []) as $step): ?>
            <li><?= h($step) ?></li>
        <?php endforeach; ?>
    </ol>
    <?php if (!empty($meta['fields'])): ?>
        <h3 class="contents-subhead">Typical fields</h3>
        <div class="table-wrap kind-fields-wrap">
            <table class="data kind-fields">
                <thead>
                    <tr>
                        <th>Field</th>
                        <th>Notes</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($meta['fields'] as $field): ?>
                        <tr>
                            <td><?= h($field[0] ?? '') ?></td>
                            <td><?= h($field[1] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php
render_footer();
