<?php

require __DIR__ . '/../includes/bootstrap.php';
$book = require_hts_lab_book();
$bookId = (int) $book['lab_book_id'];
$ui = lab_book_ui($book);
ensure_hts_support(db());

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_plate'])) {
    csrf_check();
    require_can('delete');
    $id = (int) ($_POST['hts_plate_id'] ?? 0);
    $stmt = db()->prepare('DELETE FROM hts_plate WHERE hts_plate_id = ? AND lab_book_id = ?');
    $stmt->execute([$id, $bookId]);
    flash($stmt->rowCount() === 1 ? 'Screen plate removed.' : 'That plate was not found.', $stmt->rowCount() === 1 ? 'ok' : 'error');
    redirect('hts-plates.php');
}

$stmt = db()->prepare('
    SELECT p.hts_plate_id, p.plate_barcode, p.library_name, p.reader_channel, p.run_date,
           p.z_prime, p.control_cv, r.name AS technician_name,
           SUM(CASE WHEN w.is_hit = 1 THEN 1 ELSE 0 END) AS hit_count,
           COUNT(w.hts_well_id) AS well_count
    FROM hts_plate p
    JOIN researcher r ON r.researcher_id = p.technician_id
    LEFT JOIN hts_well w ON w.hts_plate_id = p.hts_plate_id
    WHERE p.lab_book_id = ?
    GROUP BY p.hts_plate_id, p.plate_barcode, p.library_name, p.reader_channel, p.run_date,
             p.z_prime, p.control_cv, r.name
    ORDER BY p.run_date DESC, p.hts_plate_id DESC
');
$stmt->execute([$bookId]);
$rows = $stmt->fetchAll();

render_header($ui['plates_nav'], 'hts-plates');
?>
<section class="page-guide">
    <p class="eyebrow">Primary screen</p>
    <h1><?= h($ui['plates_nav']) ?></h1>
    <p class="guide-lede">Plate maps, controls, Z′, and hit calls for this HTS lab book.</p>
    <div class="guide-facts">
        <div><span>Plates</span><strong><?= count($rows) ?></strong></div>
        <div><span>Hits</span><strong><?= (int) array_sum(array_map(static fn ($r) => (int) $r['hit_count'], $rows)) ?></strong></div>
    </div>
    <?php if (can('insert')): ?>
        <p class="guide-actions"><a class="button" href="hts-new.php"><?= h($ui['new_plate']) ?></a></p>
    <?php endif; ?>
</section>

<div class="table-wrap">
    <table class="data">
        <thead>
            <tr>
                <th>Barcode</th>
                <th>Library</th>
                <th>Date</th>
                <th class="num">Z′</th>
                <th class="num">Hits</th>
                <th class="num">Wells</th>
                <?php if (can('delete')): ?><th class="researchers-actions-col"></th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $row): ?>
                <?php $plateHref = 'hts-plate.php?id=' . (int) $row['hts_plate_id']; ?>
                <tr class="is-click-row" data-href="<?= h($plateHref) ?>">
                    <td><a class="row-stretch-link" href="<?= h($plateHref) ?>"><?= h($row['plate_barcode']) ?></a></td>
                    <td><?= h($row['library_name']) ?></td>
                    <td><?= h(format_date($row['run_date'])) ?></td>
                    <td class="num"><?= $row['z_prime'] !== null ? h(format_num($row['z_prime'])) : '—' ?></td>
                    <td class="num"><?= (int) $row['hit_count'] ?></td>
                    <td class="num"><?= (int) $row['well_count'] ?></td>
                    <?php if (can('delete')): ?>
                        <td class="researchers-actions-col">
                            <form method="post" action="hts-plates.php" class="inline-form" onsubmit="return confirm('Remove this screen plate and its wells?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="hts_plate_id" value="<?= (int) $row['hts_plate_id'] ?>">
                                <button class="button danger small" type="submit" name="delete_plate" value="1">Remove</button>
                            </form>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?>
                <tr><td colspan="<?= can('delete') ? 7 : 6 ?>">No screen plates yet.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
<?php
render_footer();
