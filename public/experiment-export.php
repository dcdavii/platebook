<?php

require __DIR__ . '/../includes/bootstrap.php';
$bookId = curve_lab_book_id();
$id = (int) ($_GET['id'] ?? 0);

$stmt = db()->prepare("
    SELECT e.experiment_id, e.assay_type, e.enzyme_name, e.temperature, e.experiment_date,
           e.plate_id, e.reader_channel, e.read_at,
           c.name AS compound_name, cl.name AS cell_line_name, t.name AS technician_name,
           f.model_name, f.ec50_or_km, f.hill_or_vmax, f.response_low, f.response_high, f.r_squared
    FROM experiment e
    JOIN compound c ON c.compound_id = e.compound_id
    JOIN cell_line cl ON cl.cell_line_id = e.cell_line_id
    JOIN researcher t ON t.researcher_id = e.technician_id
    LEFT JOIN model_fit f ON f.experiment_id = e.experiment_id
    WHERE e.experiment_id = ? AND e.lab_book_id = ?
");
$stmt->execute([$id, $bookId]);
$experiment = $stmt->fetch();
if (!$experiment) {
    http_response_code(404);
    exit('Experiment not found.');
}

$points = db()->prepare('SELECT x_value, response FROM measurement WHERE experiment_id = ? ORDER BY x_value');
$points->execute([$id]);
$points = $points->fetchAll();

$rows = [];
$rows[] = ['section', 'field', 'value'];
$rows[] = ['experiment', 'experiment_id', $experiment['experiment_id']];
$rows[] = ['experiment', 'assay_type', $experiment['assay_type']];
$rows[] = ['experiment', 'compound', $experiment['compound_name']];
$rows[] = ['experiment', 'cell_culture', $experiment['cell_line_name']];
$rows[] = ['experiment', 'technician', $experiment['technician_name']];
$rows[] = ['experiment', 'temperature_c', $experiment['temperature']];
$rows[] = ['experiment', 'experiment_date', $experiment['experiment_date']];
$rows[] = ['experiment', 'plate_id', $experiment['plate_id']];
$rows[] = ['experiment', 'reader_channel', $experiment['reader_channel']];
$rows[] = ['experiment', 'read_at', $experiment['read_at']];
if ($experiment['model_name']) {
    $rows[] = ['fit', 'model_name', $experiment['model_name']];
    $rows[] = ['fit', 'ec50_or_km', $experiment['ec50_or_km']];
    $rows[] = ['fit', 'hill_or_vmax', $experiment['hill_or_vmax']];
    $rows[] = ['fit', 'response_low', $experiment['response_low']];
    $rows[] = ['fit', 'response_high', $experiment['response_high']];
    $rows[] = ['fit', 'r_squared', $experiment['r_squared']];
}
foreach ($points as $point) {
    $rows[] = ['measurement', $point['x_value'], $point['response']];
}

send_csv_download('experiment-' . $id . '.csv', ['section', 'field_or_x', 'value_or_response'], $rows);
