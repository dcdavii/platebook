<?php

require __DIR__ . '/../includes/bootstrap.php';
$book = require_hts_lab_book();
$bookId = (int) $book['lab_book_id'];
$ui = lab_book_ui($book);
ensure_hts_support(db());

$id = (int) ($_GET['id'] ?? 0);
$stmt = db()->prepare('
    SELECT p.*, r.name AS technician_name
    FROM hts_plate p
    JOIN researcher r ON r.researcher_id = p.technician_id
    WHERE p.hts_plate_id = ? AND p.lab_book_id = ?
');
$stmt->execute([$id, $bookId]);
$plate = $stmt->fetch();
if (!$plate) {
    flash('That screen plate was not found.', 'error');
    redirect('hts-plates.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_hit'])) {
    csrf_check();
    require_can('fit');
    $wellId = (int) ($_POST['hts_well_id'] ?? 0);
    db()->prepare('
        UPDATE hts_well w
        JOIN hts_plate p ON p.hts_plate_id = w.hts_plate_id
        SET w.is_hit = IF(w.is_hit = 1, 0, 1)
        WHERE w.hts_well_id = ? AND p.lab_book_id = ? AND w.well_role = \'compound\'
    ')->execute([$wellId, $bookId]);
    redirect('hts-plate.php?id=' . $id);
}

$wells = db()->prepare('
    SELECT * FROM hts_well WHERE hts_plate_id = ?
    ORDER BY well_role = \'compound\', well_coord
');
$wells->execute([$id]);
$rows = $wells->fetchAll();
$hits = array_values(array_filter($rows, static fn ($w) => (int) $w['is_hit'] === 1));

render_header($plate['plate_barcode'], 'hts-plates');
?>
<section class="page-guide">
    <p class="crumb"><a href="hts-plates.php" data-turn="back"><?= h($ui['plates_nav']) ?></a></p>
    <p class="eyebrow"><?= h($plate['library_name']) ?></p>
    <h1><?= h($plate['plate_barcode']) ?></h1>
    <p class="guide-lede"><?= h(format_date($plate['run_date'])) ?> · <?= h($plate['reader_channel']) ?></p>
    <div class="guide-facts">
        <div><span>Z′</span><strong><?= $plate['z_prime'] !== null ? h(format_num($plate['z_prime'])) : '—' ?></strong></div>
        <div><span>CV %</span><strong><?= $plate['control_cv'] !== null ? h(format_num($plate['control_cv'])) : '—' ?></strong></div>
        <div><span>Hits</span><strong><?= count($hits) ?></strong></div>
        <div><span>Wells</span><strong><?= count($rows) ?></strong></div>
    </div>
    <dl class="meta">
        <dt>Technician</dt><dd><?= h($plate['technician_name']) ?></dd>
        <?php if ($plate['notes']): ?>
            <dt>Notes</dt><dd><?= h($plate['notes']) ?></dd>
        <?php endif; ?>
    </dl>

    <p class="guide-actions guide-return">
        <a class="button ghost" href="hts-plates.php" data-turn="back">Return</a>
    </p>
</section>

<section class="experiment-stage">
    <?= reader_strip_html(
        (string) $plate['plate_barcode'],
        (string) $plate['reader_channel'],
        count($rows) . ' wells',
        [
            'kind' => (string) $book['kind'],
            'meter' => $plate['z_prime'] !== null ? max(0, min(1, ((float) $plate['z_prime'] + 1) / 2)) : null,
            'meter_label' => 'Z′',
        ]
    ) ?>
    <?php render_hts_plate_map($rows); ?>

    <h2 class="guide-label">Hit list</h2>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th>Well</th>
                    <th>Compound</th>
                    <th class="num">Raw</th>
                    <th class="num">Norm</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($hits as $row): ?>
                    <tr>
                        <td><?= h($row['well_coord']) ?></td>
                        <td><?= h($row['compound_label'] ?: '—') ?></td>
                        <td class="num"><?= h(format_num($row['raw_value'])) ?></td>
                        <td class="num"><?= $row['norm_value'] !== null ? h(format_num($row['norm_value'])) : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$hits): ?>
                    <tr><td colspan="4">No hits flagged on this plate.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <h2 class="guide-label">All wells</h2>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th>Well</th>
                    <th>Role</th>
                    <th>Label</th>
                    <th class="num">Raw</th>
                    <th class="num">Norm</th>
                    <th>Hit</th>
                    <?php if (can('fit')): ?><th class="researchers-actions-col"></th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><?= h($row['well_coord']) ?></td>
                        <td><?= h($row['well_role']) ?></td>
                        <td><?= h($row['compound_label'] ?: '—') ?></td>
                        <td class="num"><?= h(format_num($row['raw_value'])) ?></td>
                        <td class="num"><?= $row['norm_value'] !== null ? h(format_num($row['norm_value'])) : '—' ?></td>
                        <td><?= (int) $row['is_hit'] === 1 ? 'Yes' : '—' ?></td>
                        <?php if (can('fit') && $row['well_role'] === 'compound'): ?>
                            <td class="researchers-actions-col">
                                <form method="post" action="hts-plate.php?id=<?= $id ?>" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="hts_well_id" value="<?= (int) $row['hts_well_id'] ?>">
                                    <button class="button ghost small" type="submit" name="toggle_hit" value="1">
                                        <?= (int) $row['is_hit'] === 1 ? 'Clear' : 'Hit' ?>
                                    </button>
                                </form>
                            </td>
                        <?php elseif (can('fit')): ?>
                            <td></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php
render_footer();
