<?php

require __DIR__ . '/../includes/bootstrap.php';
$bookId = calib_lab_book_id();
$id = (int) ($_GET['id'] ?? 0);

$stmt = db()->prepare("
    SELECT r.*, t.name AS technician_name,
           c.slope, c.intercept, c.r_squared, c.fit_date, m.name AS modeler_name
    FROM calib_run r
    JOIN researcher t ON t.researcher_id = r.technician_id
    LEFT JOIN calib_curve c ON c.calib_run_id = r.calib_run_id
    LEFT JOIN researcher m ON m.researcher_id = c.modeler_id
    WHERE r.calib_run_id = ? AND r.lab_book_id = ?
");
$stmt->execute([$id, $bookId]);
$run = $stmt->fetch();
if (!$run) {
    http_response_code(404);
    exit('Calibration run not found.');
}

$wellStmt = db()->prepare('SELECT * FROM calib_well WHERE calib_run_id = ? ORDER BY well_role DESC, calib_well_id');
$wellStmt->execute([$id]);
$wells = $wellStmt->fetchAll();

$rows = [];
$rows[] = ['run', 'calib_run_id', $run['calib_run_id']];
$rows[] = ['run', 'assay_name', $run['assay_name']];
$rows[] = ['run', 'plate_id', $run['plate_id']];
$rows[] = ['run', 'reader_channel', $run['reader_channel']];
$rows[] = ['run', 'read_at', $run['read_at']];
$rows[] = ['run', 'blank_od', $run['blank_od']];
$rows[] = ['run', 'technician', $run['technician_name']];
$rows[] = ['run', 'run_date', $run['run_date']];
if ($run['slope'] !== null) {
    $rows[] = ['curve', 'slope', $run['slope']];
    $rows[] = ['curve', 'intercept', $run['intercept']];
    $rows[] = ['curve', 'r_squared', $run['r_squared']];
    $rows[] = ['curve', 'analyst', $run['modeler_name']];
    $rows[] = ['curve', 'fit_date', $run['fit_date']];
}
foreach ($wells as $well) {
    $interp = $well['well_role'] === 'sample'
        ? calib_interpolate(
            (float) $well['od_corrected'],
            $run['slope'] !== null ? (float) $run['slope'] : null,
            $run['intercept'] !== null ? (float) $run['intercept'] : null
        )
        : $well['concentration'];
    $rows[] = [
        $well['well_role'],
        $well['label'],
        $well['od_raw'],
        $well['od_corrected'],
        $interp,
    ];
}

send_csv_download(
    'calib-run-' . $id . '.csv',
    ['section_or_role', 'field_or_label', 'value_or_od_raw', 'od_corrected', 'conc_or_interpolated'],
    $rows
);
