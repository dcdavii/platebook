<?php

function ensure_hts_support(PDO $pdo): void
{
    if (!$pdo->query("SHOW TABLES LIKE 'hts_plate'")->fetchColumn()) {
        $pdo->exec("
            CREATE TABLE hts_plate (
                hts_plate_id INT NOT NULL AUTO_INCREMENT,
                lab_book_id INT NOT NULL,
                plate_barcode VARCHAR(40) NOT NULL,
                library_name VARCHAR(120) NOT NULL,
                reader_channel VARCHAR(40) NOT NULL,
                run_date DATE NOT NULL,
                technician_id INT NOT NULL,
                z_prime DOUBLE NULL,
                control_cv DOUBLE NULL,
                notes VARCHAR(255) NULL,
                PRIMARY KEY (hts_plate_id),
                CONSTRAINT hts_plate_book FOREIGN KEY (lab_book_id) REFERENCES lab_book (lab_book_id) ON DELETE CASCADE,
                CONSTRAINT hts_plate_technician FOREIGN KEY (technician_id) REFERENCES researcher (researcher_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }
    if (!$pdo->query("SHOW TABLES LIKE 'hts_well'")->fetchColumn()) {
        $pdo->exec("
            CREATE TABLE hts_well (
                hts_well_id INT NOT NULL AUTO_INCREMENT,
                hts_plate_id INT NOT NULL,
                well_coord VARCHAR(8) NOT NULL,
                well_role ENUM('compound', 'pos', 'neg') NOT NULL,
                compound_label VARCHAR(80) NULL,
                raw_value DOUBLE NOT NULL,
                norm_value DOUBLE NULL,
                is_hit TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (hts_well_id),
                UNIQUE KEY hts_plate_coord (hts_plate_id, well_coord),
                CONSTRAINT hts_well_plate FOREIGN KEY (hts_plate_id) REFERENCES hts_plate (hts_plate_id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }
}

function seed_hts_lab_contents(PDO $pdo, int $labBookId): void
{
    ensure_hts_support($pdo);
    $techId = (int) $pdo->query("SELECT researcher_id FROM researcher WHERE username = 'mchen'")->fetchColumn();
    $techAlt = (int) $pdo->query("SELECT researcher_id FROM researcher WHERE username = 'ohaddad'")->fetchColumn();
    if ($techId < 1) {
        $techId = (int) $pdo->query('SELECT researcher_id FROM researcher ORDER BY researcher_id LIMIT 1')->fetchColumn();
    }
    if ($techAlt < 1) {
        $techAlt = $techId;
    }

    $insertPlate = $pdo->prepare('
        INSERT INTO hts_plate (
            lab_book_id, plate_barcode, library_name, reader_channel, run_date, technician_id, z_prime, control_cv, notes
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');
    $insertWell = $pdo->prepare('
        INSERT INTO hts_well (hts_plate_id, well_coord, well_role, compound_label, raw_value, norm_value, is_hit)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ');

    $addPlate = static function (
        string $barcode,
        string $library,
        string $channel,
        string $date,
        int $technicianId,
        ?float $zPrime,
        ?float $controlCv,
        string $notes,
        array $controls,
        array $compounds
    ) use ($pdo, $labBookId, $insertPlate, $insertWell): void {
        $insertPlate->execute([
            $labBookId, $barcode, $library, $channel, $date, $technicianId, $zPrime, $controlCv, $notes,
        ]);
        $plateId = (int) $pdo->lastInsertId();
        foreach ($controls as [$coord, $role, $raw, $norm]) {
            $insertWell->execute([$plateId, $coord, $role, null, $raw, $norm, 0]);
        }
        foreach ($compounds as [$coord, $label, $raw, $norm, $hit]) {
            $insertWell->execute([$plateId, $coord, 'compound', $label, $raw, $norm, $hit]);
        }
    };

    $addPlate(
        'HTS-2026-001',
        'Kinase primary set A',
        'Luminescence',
        '2026-11-14',
        $techId,
        0.72,
        8.5,
        '96-well primary screen; strong controls',
        [
            ['A01', 'pos', 1200, 100.0],
            ['A02', 'pos', 1180, 98.0],
            ['A03', 'pos', 1210, 101.0],
            ['H10', 'neg', 210, -1.0],
            ['H11', 'neg', 220, 0.0],
            ['H12', 'neg', 240, 2.0],
        ],
        [
            ['B03', 'CMPD-1001', 980, 76.0, 0],
            ['B04', 'CMPD-1002', 410, 18.0, 1],
            ['B05', 'CMPD-1003', 1050, 84.0, 0],
            ['C05', 'CMPD-1004', 360, 12.0, 1],
            ['C06', 'CMPD-1005', 890, 68.0, 0],
            ['D07', 'CMPD-1006', 300, 6.0, 1],
            ['D08', 'CMPD-1007', 940, 72.0, 0],
            ['E08', 'CMPD-1008', 870, 66.0, 0],
            ['E09', 'CMPD-1009', 280, 4.0, 1],
            ['F09', 'CMPD-1010', 910, 70.0, 0],
            ['F10', 'CMPD-1011', 520, 28.0, 0],
            ['G10', 'CMPD-1012', 450, 22.0, 0],
        ]
    );

    $addPlate(
        'HTS-2026-002',
        'Kinase primary set A',
        'Luminescence',
        '2026-11-15',
        $techAlt,
        0.61,
        11.2,
        'Follow-up plate; borderline Z′',
        [
            ['A01', 'pos', 1100, 100.0],
            ['A02', 'pos', 1080, 98.0],
            ['H11', 'neg', 240, 0.0],
            ['H12', 'neg', 260, 2.5],
        ],
        [
            ['B02', 'CMPD-2001', 420, 20.0, 1],
            ['B03', 'CMPD-2002', 950, 78.0, 0],
            ['C03', 'CMPD-2003', 880, 70.0, 0],
            ['C04', 'CMPD-2004', 330, 10.0, 1],
            ['D05', 'CMPD-2005', 760, 58.0, 0],
            ['E06', 'CMPD-2006', 390, 16.0, 1],
            ['F07', 'CMPD-2007', 820, 64.0, 0],
            ['G08', 'CMPD-2008', 700, 52.0, 0],
        ]
    );

    $addPlate(
        'HTS-2026-003',
        'GPCR fragment set B',
        'Fluorescence',
        '2026-11-20',
        $techId,
        0.38,
        14.5,
        'Low Z′ — revisit control layout',
        [
            ['A01', 'pos', 980, 100.0],
            ['A02', 'pos', 860, 85.0],
            ['H11', 'neg', 310, 5.0],
            ['H12', 'neg', 290, 2.0],
        ],
        [
            ['B02', 'FRAG-3101', 540, 35.0, 0],
            ['B04', 'FRAG-3102', 250, 8.0, 1],
            ['C05', 'FRAG-3103', 710, 58.0, 0],
            ['D06', 'FRAG-3104', 220, 4.0, 1],
            ['E07', 'FRAG-3105', 640, 48.0, 0],
            ['F08', 'FRAG-3106', 480, 28.0, 0],
            ['G09', 'FRAG-3107', 190, 1.0, 1],
        ]
    );

    $addPlate(
        'HTS-2026-004',
        'GPCR fragment set B',
        'Fluorescence',
        '2026-11-22',
        $techAlt,
        0.68,
        24.8,
        'High control CV — tip clog suspected',
        [
            ['A01', 'pos', 1250, 100.0],
            ['A02', 'pos', 900, 68.0],
            ['A03', 'pos', 1180, 94.0],
            ['H10', 'neg', 180, -2.0],
            ['H11', 'neg', 320, 12.0],
            ['H12', 'neg', 240, 4.0],
        ],
        [
            ['B03', 'FRAG-3201', 880, 66.0, 0],
            ['C04', 'FRAG-3202', 360, 14.0, 1],
            ['D05', 'FRAG-3203', 920, 72.0, 0],
            ['E06', 'FRAG-3204', 410, 20.0, 1],
            ['F07', 'FRAG-3205', 780, 56.0, 0],
            ['G08', 'FRAG-3206', 850, 64.0, 0],
            ['G09', 'FRAG-3207', 300, 8.0, 1],
            ['G10', 'FRAG-3208', 690, 48.0, 0],
        ]
    );

    $addPlate(
        'HTS-2026-005',
        'Kinase primary set A',
        'Luminescence',
        '2026-11-25',
        $techId,
        0.81,
        6.2,
        'Confirmation plate — clean window',
        [
            ['A01', 'pos', 1220, 100.0],
            ['A02', 'pos', 1210, 99.0],
            ['A03', 'pos', 1235, 101.5],
            ['H10', 'neg', 205, -0.5],
            ['H11', 'neg', 215, 0.5],
            ['H12', 'neg', 210, 0.0],
        ],
        [
            ['B02', 'CMPD-1002', 380, 14.0, 1],
            ['B03', 'CMPD-1004', 340, 10.0, 1],
            ['C04', 'CMPD-1006', 290, 5.0, 1],
            ['C05', 'CMPD-1013', 960, 74.0, 0],
            ['D06', 'CMPD-1014', 890, 68.0, 0],
            ['E07', 'CMPD-1015', 430, 20.0, 1],
            ['F08', 'CMPD-1016', 910, 70.0, 0],
            ['G09', 'CMPD-1017', 870, 66.0, 0],
            ['G10', 'CMPD-1018', 500, 26.0, 0],
        ]
    );

    $addPlate(
        'HTS-2026-006',
        'Epigenetic probe set C',
        'Luminescence',
        '2026-09-10',
        $techAlt,
        0.55,
        12.0,
        'Archive library — last run before pause',
        [
            ['A01', 'pos', 1050, 100.0],
            ['H12', 'neg', 230, 0.0],
        ],
        [
            ['B02', 'EPI-4101', 480, 26.0, 0],
            ['C03', 'EPI-4102', 310, 9.0, 1],
            ['D04', 'EPI-4103', 820, 68.0, 0],
            ['E05', 'EPI-4104', 280, 6.0, 1],
        ]
    );

    $addPlate(
        'HTS-2026-007',
        'Epigenetic probe set C',
        'Luminescence',
        '2026-06-18',
        $techId,
        0.42,
        18.5,
        'Early pilot plate',
        [
            ['A01', 'pos', 1000, 100.0],
            ['A02', 'pos', 920, 88.0],
            ['H12', 'neg', 280, 4.0],
        ],
        [
            ['B03', 'EPI-4001', 560, 36.0, 0],
            ['C04', 'EPI-4002', 260, 5.0, 1],
            ['D05', 'EPI-4003', 740, 58.0, 0],
        ]
    );
}

function hts_plate_stats(int $bookId): array
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM hts_plate WHERE lab_book_id = ?');
    $stmt->execute([$bookId]);
    $plateCount = (int) $stmt->fetchColumn();

    $hitStmt = db()->prepare('
        SELECT COUNT(*) FROM hts_well w
        JOIN hts_plate p ON p.hts_plate_id = w.hts_plate_id
        WHERE p.lab_book_id = ? AND w.is_hit = 1
    ');
    $hitStmt->execute([$bookId]);
    $hits = (int) $hitStmt->fetchColumn();

    $zStmt = db()->prepare('SELECT AVG(z_prime) FROM hts_plate WHERE lab_book_id = ? AND z_prime IS NOT NULL');
    $zStmt->execute([$bookId]);
    $avgZ = $zStmt->fetchColumn();

    $ctrlStmt = db()->prepare("
        SELECT COUNT(*) FROM hts_well w
        JOIN hts_plate p ON p.hts_plate_id = w.hts_plate_id
        WHERE p.lab_book_id = ? AND w.well_role IN ('pos', 'neg')
    ");
    $ctrlStmt->execute([$bookId]);
    $controls = (int) $ctrlStmt->fetchColumn();

    return [
        'plates' => $plateCount,
        'hits' => $hits,
        'avg_z' => $avgZ !== false && $avgZ !== null ? (float) $avgZ : null,
        'controls' => $controls,
    ];
}
