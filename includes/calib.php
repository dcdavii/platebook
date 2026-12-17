<?php

function lab_book_has_calib_workspace(?array $book = null): bool
{
    $book = $book ?? current_lab_book();
    if (!$book) {
        return false;
    }
    $meta = lab_book_kind_meta($book['kind']);
    return !empty($meta['has_calib_workspace']);
}

function require_calib_lab_book(): array
{
    $book = require_lab_book();
    if (!lab_book_has_calib_workspace($book)) {
        flash('Calibration runs belong to a calibration-style lab book. Open one from the shelf.', 'error');
        redirect('index.php');
    }
    return $book;
}

function calib_lab_book_id(): int
{
    return (int) require_calib_lab_book()['lab_book_id'];
}

function reader_ingest_meta(string $channel): array
{
    $stamp = new DateTimeImmutable('now');
    return [
        'plate_id' => 'PB-' . $stamp->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2))),
        'reader_channel' => $channel,
        'read_at' => $stamp->format('Y-m-d H:i:s'),
    ];
}

function reader_channel_for_assay(string $assay): string
{
    if ($assay === 'enzyme kinetics') {
        return 'Abs 340 nm';
    }
    if ($assay === 'time course') {
        return 'Fluor 485/520 nm';
    }
    return 'Abs 570 nm';
}

function simulate_calib_plate(): array
{
    $scatter = static function (float $scale): float {
        return random_int(-1000, 1000) / 1000 * $scale;
    };
    $blank = max(0.02, 0.05 + $scatter(0.01));
    $slope = 0.004 + random_int(0, 20) / 10000;
    $intercept = $blank + 0.01;
    $standards = [
        ['STD-1', 0],
        ['STD-2', 31.25],
        ['STD-3', 62.5],
        ['STD-4', 125],
        ['STD-5', 250],
        ['STD-6', 500],
        ['STD-7', 1000],
    ];
    $wells = [];
    foreach ($standards as [$label, $conc]) {
        $od = $intercept + $slope * $conc + $scatter(0.015);
        $wells[] = [
            'role' => 'standard',
            'label' => $label,
            'concentration' => $conc,
            'od_raw' => round(max(0.01, $od), 3),
        ];
    }
    $unknowns = [
        ['UNK-A', 90],
        ['UNK-B', 180],
        ['UNK-C', 420],
        ['UNK-D', 700],
    ];
    foreach ($unknowns as [$label, $trueConc]) {
        $od = $intercept + $slope * $trueConc + $scatter(0.02);
        $wells[] = [
            'role' => 'sample',
            'label' => $label,
            'concentration' => null,
            'od_raw' => round(max(0.01, $od), 3),
        ];
    }
    $meta = reader_ingest_meta('Abs 450 nm');
    return [
        'blank_od' => round($blank, 3),
        'wells' => $wells,
        'plate_id' => $meta['plate_id'],
        'reader_channel' => $meta['reader_channel'],
        'read_at' => $meta['read_at'],
        'note' => 'The microplate reader returned blank-corrected-ready OD at 450 nm. Standards define the calibration curve; unknowns are interpolated after the curve is stored.',
    ];
}

function fit_calib_linear(array $standards): ?array
{
    $points = [];
    foreach ($standards as $row) {
        if (!isset($row['concentration'], $row['od_corrected'])) {
            continue;
        }
        $points[] = [(float) $row['concentration'], (float) $row['od_corrected']];
    }
    $n = count($points);
    if ($n < 2) {
        return null;
    }
    $sumX = 0.0;
    $sumY = 0.0;
    $sumXX = 0.0;
    $sumXY = 0.0;
    foreach ($points as [$x, $y]) {
        $sumX += $x;
        $sumY += $y;
        $sumXX += $x * $x;
        $sumXY += $x * $y;
    }
    $den = ($n * $sumXX) - ($sumX * $sumX);
    if (abs($den) < 1e-12) {
        return null;
    }
    $slope = (($n * $sumXY) - ($sumX * $sumY)) / $den;
    $intercept = ($sumY - $slope * $sumX) / $n;
    $meanY = $sumY / $n;
    $ssTot = 0.0;
    $ssRes = 0.0;
    foreach ($points as [$x, $y]) {
        $pred = $slope * $x + $intercept;
        $ssTot += ($y - $meanY) ** 2;
        $ssRes += ($y - $pred) ** 2;
    }
    $r2 = $ssTot <= 1e-12 ? 1.0 : max(0.0, 1.0 - ($ssRes / $ssTot));
    return [
        'slope' => $slope,
        'intercept' => $intercept,
        'r_squared' => round($r2, 4),
    ];
}

function calib_interpolate(?float $odCorrected, ?float $slope, ?float $intercept): ?float
{
    if ($odCorrected === null || $slope === null || $intercept === null || abs($slope) < 1e-12) {
        return null;
    }
    return ($odCorrected - $intercept) / $slope;
}

function send_csv_download(string $filename, array $header, array $rows): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fputcsv($out, $header);
    foreach ($rows as $row) {
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

function seed_calib_lab_contents(PDO $pdo, int $labBookId): void
{
    $techId = (int) $pdo->query("SELECT researcher_id FROM researcher WHERE username = 'mchen'")->fetchColumn();
    $modelerId = (int) $pdo->query("SELECT researcher_id FROM researcher WHERE username = 'jadler'")->fetchColumn();
    $techAlt = (int) $pdo->query("SELECT researcher_id FROM researcher WHERE username = 'pshah'")->fetchColumn();
    if ($techId < 1) {
        $techId = (int) $pdo->query('SELECT researcher_id FROM researcher ORDER BY researcher_id LIMIT 1')->fetchColumn();
    }
    if ($modelerId < 1) {
        $modelerId = $techId;
    }
    if ($techAlt < 1) {
        $techAlt = $techId;
    }

    $insertRun = $pdo->prepare('
        INSERT INTO calib_run (lab_book_id, assay_name, plate_id, reader_channel, read_at, blank_od, technician_id, run_date)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ');
    $insertWell = $pdo->prepare('
        INSERT INTO calib_well (calib_run_id, well_role, label, concentration, od_raw, od_corrected)
        VALUES (?, ?, ?, ?, ?, ?)
    ');
    $insertCurve = $pdo->prepare('
        INSERT INTO calib_curve (calib_run_id, slope, intercept, r_squared, modeler_id, fit_date)
        VALUES (?, ?, ?, ?, ?, ?)
    ');

    $seedPlate = static function (
        string $assay,
        string $plate,
        string $channel,
        string $readAt,
        string $runDate,
        float $blank,
        int $technicianId,
        array $wells,
        ?string $fitDate,
        bool $forceWeak = false
    ) use ($pdo, $labBookId, $insertRun, $insertWell, $insertCurve, $modelerId): void {
        $insertRun->execute([$labBookId, $assay, $plate, $channel, $readAt, $blank, $technicianId, $runDate]);
        $runId = (int) $pdo->lastInsertId();
        $standards = [];
        foreach ($wells as [$role, $label, $conc, $od]) {
            $corrected = round(max(0, $od - $blank), 3);
            $insertWell->execute([$runId, $role, $label, $conc, $od, $corrected]);
            if ($role === 'standard') {
                $standards[] = ['concentration' => (float) $conc, 'od_corrected' => $corrected];
            }
        }
        if ($fitDate === null) {
            return;
        }
        if ($forceWeak) {
            $insertCurve->execute([$runId, 0.0032, 0.18, 0.78, $modelerId, $fitDate]);
            return;
        }
        $fit = fit_calib_linear($standards);
        if ($fit) {
            $insertCurve->execute([$runId, $fit['slope'], $fit['intercept'], $fit['r_squared'], $modelerId, $fitDate]);
        }
    };

    $seedPlate(
        'Human IL-6 sandwich ELISA',
        'PB-20261120-A1',
        'Abs 450 nm',
        '2026-11-20 14:22:00',
        '2026-11-20',
        0.048,
        $techId,
        [
            ['standard', 'STD-1', 0, 0.052],
            ['standard', 'STD-2', 31.25, 0.171],
            ['standard', 'STD-3', 62.5, 0.295],
            ['standard', 'STD-4', 125, 0.548],
            ['standard', 'STD-5', 250, 1.02],
            ['standard', 'STD-6', 500, 1.95],
            ['standard', 'STD-7', 1000, 3.72],
            ['sample', 'UNK-A', null, 0.41],
            ['sample', 'UNK-B', null, 0.88],
            ['sample', 'UNK-C', null, 1.55],
            ['sample', 'UNK-D', null, 2.40],
        ],
        '2026-11-21'
    );

    $seedPlate(
        'Human TNF-α sandwich ELISA',
        'PB-20261124-B3',
        'Abs 450 nm',
        '2026-11-24 09:05:00',
        '2026-11-24',
        0.051,
        $techAlt,
        [
            ['standard', 'STD-1', 0, 0.055],
            ['standard', 'STD-2', 50, 0.24],
            ['standard', 'STD-3', 100, 0.44],
            ['standard', 'STD-4', 200, 0.82],
            ['standard', 'STD-5', 400, 1.55],
            ['standard', 'STD-6', 800, 2.90],
            ['sample', 'Plasma-1', null, 0.61],
            ['sample', 'Plasma-2', null, 1.12],
            ['sample', 'Plasma-3', null, 1.85],
        ],
        '2026-11-25'
    );

    $seedPlate(
        'Human IL-6 sandwich ELISA',
        'PB-20261126-A2',
        'Abs 450 nm',
        '2026-11-26 11:40:00',
        '2026-11-26',
        0.050,
        $techId,
        [
            ['standard', 'STD-1', 0, 0.055],
            ['standard', 'STD-2', 62.5, 0.40],
            ['standard', 'STD-3', 125, 0.35],
            ['standard', 'STD-4', 250, 1.40],
            ['standard', 'STD-5', 500, 0.90],
            ['sample', 'Serum-X', null, 0.72],
            ['sample', 'Serum-Y', null, 1.05],
        ],
        '2026-11-27',
        true
    );

    $seedPlate(
        'Human IFN-γ sandwich ELISA',
        'PB-20261128-C1',
        'Abs 450 nm',
        '2026-11-28 15:15:00',
        '2026-11-28',
        0.046,
        $techAlt,
        [
            ['standard', 'STD-1', 0, 0.050],
            ['standard', 'STD-2', 15.6, 0.14],
            ['standard', 'STD-3', 31.2, 0.26],
            ['standard', 'STD-4', 62.5, 0.50],
            ['standard', 'STD-5', 125, 0.95],
            ['standard', 'STD-6', 250, 1.80],
            ['sample', 'Stim-1', null, 0.38],
            ['sample', 'Stim-2', null, 0.77],
            ['sample', 'Unstim', null, 0.12],
        ],
        null
    );

    $seedPlate(
        'Human IL-1β sandwich ELISA',
        'PB-20261129-D2',
        'Abs 450 nm',
        '2026-11-29 10:05:00',
        '2026-11-29',
        0.049,
        $techId,
        [
            ['standard', 'STD-1', 0, 0.052],
            ['standard', 'STD-2', 3.9, 0.11],
            ['standard', 'STD-3', 15.6, 0.28],
            ['standard', 'STD-4', 62.5, 0.95],
            ['standard', 'STD-5', 250, 3.10],
            ['sample', 'BAL-1', null, 0.45],
            ['sample', 'BAL-2', null, 1.20],
        ],
        '2026-11-30'
    );

    $seedPlate(
        'Human TNF-α sandwich ELISA',
        'PB-20260908-B1',
        'Abs 450 nm',
        '2026-09-08 13:20:00',
        '2026-09-08',
        0.053,
        $techAlt,
        [
            ['standard', 'STD-1', 0, 0.056],
            ['standard', 'STD-2', 50, 0.22],
            ['standard', 'STD-3', 100, 0.42],
            ['standard', 'STD-4', 200, 0.80],
            ['sample', 'Archive-P1', null, 0.55],
        ],
        '2026-09-09'
    );

    $seedPlate(
        'Human IFN-γ sandwich ELISA',
        'PB-20260612-C0',
        'Abs 450 nm',
        '2026-06-12 09:50:00',
        '2026-06-12',
        0.047,
        $techId,
        [
            ['standard', 'STD-1', 0, 0.050],
            ['standard', 'STD-2', 31.2, 0.25],
            ['standard', 'STD-3', 125, 0.90],
            ['sample', 'Old-stim', null, 0.40],
        ],
        '2026-06-13'
    );
}
