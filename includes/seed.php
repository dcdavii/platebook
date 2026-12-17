<?php

function create_schema(PDO $pdo): void
{
    $tables = [
        "CREATE TABLE researcher (
            researcher_id INT NOT NULL AUTO_INCREMENT,
            name VARCHAR(80) NOT NULL,
            role ENUM('viewer', 'student', 'technician', 'facility_operator', 'analyst', 'lab_lead') NOT NULL,
            username VARCHAR(40) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            deleted_at DATETIME NULL,
            PRIMARY KEY (researcher_id),
            UNIQUE KEY username (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE lab_book (
            lab_book_id INT NOT NULL AUTO_INCREMENT,
            name VARCHAR(120) NOT NULL,
            kind ENUM('protein_quant','endpoint_elisa','cell_viability','kinetic_assay','binding_affinity','microbial_growth','hts_screen') NOT NULL,
            summary VARCHAR(400) NOT NULL,
            created_by INT NOT NULL,
            created_at DATE NOT NULL,
            deleted_at DATETIME NULL,
            PRIMARY KEY (lab_book_id),
            UNIQUE KEY lab_book_name (name),
            CONSTRAINT lab_book_creator FOREIGN KEY (created_by) REFERENCES researcher (researcher_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE cell_line (
            cell_line_id INT NOT NULL AUTO_INCREMENT,
            lab_book_id INT NOT NULL,
            name VARCHAR(80) NOT NULL,
            species VARCHAR(40) NOT NULL,
            tissue VARCHAR(40) NOT NULL,
            created_by INT NULL,
            PRIMARY KEY (cell_line_id),
            UNIQUE KEY cell_line_book_name (lab_book_id, name),
            CONSTRAINT cell_line_book FOREIGN KEY (lab_book_id) REFERENCES lab_book (lab_book_id) ON DELETE CASCADE,
            CONSTRAINT cell_line_creator FOREIGN KEY (created_by) REFERENCES researcher (researcher_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE compound (
            compound_id INT NOT NULL AUTO_INCREMENT,
            lab_book_id INT NOT NULL,
            name VARCHAR(80) NOT NULL,
            compound_class VARCHAR(80) NOT NULL,
            molecular_weight DOUBLE NOT NULL,
            created_by INT NULL,
            PRIMARY KEY (compound_id),
            UNIQUE KEY compound_book_name (lab_book_id, name),
            CONSTRAINT compound_book FOREIGN KEY (lab_book_id) REFERENCES lab_book (lab_book_id) ON DELETE CASCADE,
            CONSTRAINT compound_creator FOREIGN KEY (created_by) REFERENCES researcher (researcher_id),
            CONSTRAINT compound_weight CHECK (molecular_weight > 0)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE experiment (
            experiment_id INT NOT NULL AUTO_INCREMENT,
            lab_book_id INT NOT NULL,
            compound_id INT NOT NULL,
            cell_line_id INT NOT NULL,
            technician_id INT NOT NULL,
            assay_type ENUM('dose-response', 'enzyme kinetics', 'time course') NOT NULL,
            enzyme_name VARCHAR(80) NULL,
            temperature DOUBLE NOT NULL,
            experiment_date DATE NOT NULL,
            plate_id VARCHAR(40) NULL,
            reader_channel VARCHAR(40) NULL,
            read_at DATETIME NULL,
            PRIMARY KEY (experiment_id),
            CONSTRAINT experiment_book FOREIGN KEY (lab_book_id) REFERENCES lab_book (lab_book_id) ON DELETE CASCADE,
            CONSTRAINT experiment_compound FOREIGN KEY (compound_id) REFERENCES compound (compound_id),
            CONSTRAINT experiment_cell_line FOREIGN KEY (cell_line_id) REFERENCES cell_line (cell_line_id),
            CONSTRAINT experiment_technician FOREIGN KEY (technician_id) REFERENCES researcher (researcher_id),
            CONSTRAINT experiment_enzyme CHECK (
                (assay_type = 'enzyme kinetics' AND enzyme_name IS NOT NULL)
                OR (assay_type <> 'enzyme kinetics' AND enzyme_name IS NULL)
            )
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE measurement (
            measurement_id INT NOT NULL AUTO_INCREMENT,
            experiment_id INT NOT NULL,
            x_value DOUBLE NOT NULL,
            response DOUBLE NOT NULL,
            PRIMARY KEY (measurement_id),
            UNIQUE KEY experiment_point (experiment_id, x_value),
            CONSTRAINT measurement_experiment FOREIGN KEY (experiment_id) REFERENCES experiment (experiment_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE model_fit (
            fit_id INT NOT NULL AUTO_INCREMENT,
            experiment_id INT NOT NULL,
            model_name ENUM('Hill', 'Michaelis-Menten') NOT NULL,
            ec50_or_km DOUBLE NOT NULL,
            hill_or_vmax DOUBLE NOT NULL,
            response_low DOUBLE NULL,
            response_high DOUBLE NULL,
            r_squared DOUBLE NOT NULL,
            modeler_id INT NOT NULL,
            fit_date DATE NOT NULL,
            PRIMARY KEY (fit_id),
            UNIQUE KEY one_fit (experiment_id),
            CONSTRAINT fit_experiment FOREIGN KEY (experiment_id) REFERENCES experiment (experiment_id) ON DELETE CASCADE,
            CONSTRAINT fit_modeler FOREIGN KEY (modeler_id) REFERENCES researcher (researcher_id),
            CONSTRAINT fit_midpoint CHECK (ec50_or_km > 0),
            CONSTRAINT fit_r2 CHECK (r_squared <= 1),
            CONSTRAINT fit_plateaus CHECK (
                (model_name = 'Hill' AND response_low IS NOT NULL AND response_high IS NOT NULL AND response_high > response_low)
                OR (model_name = 'Michaelis-Menten' AND response_low IS NULL AND response_high IS NULL)
            )
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE calib_run (
            calib_run_id INT NOT NULL AUTO_INCREMENT,
            lab_book_id INT NOT NULL,
            assay_name VARCHAR(120) NOT NULL,
            plate_id VARCHAR(40) NOT NULL,
            reader_channel VARCHAR(40) NOT NULL,
            read_at DATETIME NOT NULL,
            blank_od DOUBLE NOT NULL,
            technician_id INT NOT NULL,
            run_date DATE NOT NULL,
            PRIMARY KEY (calib_run_id),
            CONSTRAINT calib_run_book FOREIGN KEY (lab_book_id) REFERENCES lab_book (lab_book_id) ON DELETE CASCADE,
            CONSTRAINT calib_run_technician FOREIGN KEY (technician_id) REFERENCES researcher (researcher_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE calib_well (
            calib_well_id INT NOT NULL AUTO_INCREMENT,
            calib_run_id INT NOT NULL,
            well_role ENUM('standard', 'sample') NOT NULL,
            label VARCHAR(40) NOT NULL,
            concentration DOUBLE NULL,
            od_raw DOUBLE NOT NULL,
            od_corrected DOUBLE NOT NULL,
            PRIMARY KEY (calib_well_id),
            CONSTRAINT calib_well_run FOREIGN KEY (calib_run_id) REFERENCES calib_run (calib_run_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE calib_curve (
            curve_id INT NOT NULL AUTO_INCREMENT,
            calib_run_id INT NOT NULL,
            slope DOUBLE NOT NULL,
            intercept DOUBLE NOT NULL,
            r_squared DOUBLE NOT NULL,
            modeler_id INT NOT NULL,
            fit_date DATE NOT NULL,
            PRIMARY KEY (curve_id),
            UNIQUE KEY one_calib_curve (calib_run_id),
            CONSTRAINT calib_curve_run FOREIGN KEY (calib_run_id) REFERENCES calib_run (calib_run_id) ON DELETE CASCADE,
            CONSTRAINT calib_curve_modeler FOREIGN KEY (modeler_id) REFERENCES researcher (researcher_id),
            CONSTRAINT calib_curve_r2 CHECK (r_squared <= 1)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];

    foreach ($tables as $sql) {
        $pdo->exec($sql);
    }
}

function seed_database(PDO $pdo): void
{
    $hash = password_hash('archive', PASSWORD_DEFAULT);

    $researchers = [
        ['Sam Rivera', 'viewer', 'srivera'],
        ['Alex Kim', 'student', 'akim'],
        ['Maya Chen', 'technician', 'mchen'],
        ['Omar Haddad', 'technician', 'ohaddad'],
        ['Priya Shah', 'technician', 'pshah'],
        ['Chris Nguyen', 'facility_operator', 'cnguyen'],
        ['Jonah Adler', 'analyst', 'jadler'],
        ['Lila Okonkwo', 'analyst', 'lokonkwo'],
        ['Helen Park', 'lab_lead', 'hpark'],
    ];

    $pdo->beginTransaction();
    $insertResearcher = $pdo->prepare('INSERT INTO researcher (name, role, username, password_hash) VALUES (?, ?, ?, ?)');
    foreach ($researchers as $row) {
        $insertResearcher->execute([$row[0], $row[1], $row[2], $hash]);
    }
    $pdo->commit();
}

function seed_reader_channel_for_assay(string $assay): string
{
    if (function_exists('reader_channel_for_assay')) {
        return reader_channel_for_assay($assay);
    }
    if ($assay === 'enzyme kinetics') {
        return 'Abs 340 nm';
    }
    if ($assay === 'time course') {
        return 'Fluor 485/520 nm';
    }
    return 'Abs 570 nm';
}

function backfill_curve_experiment_reader_meta(PDO $pdo): void
{
    $exists = $pdo->query("SHOW COLUMNS FROM experiment LIKE 'plate_id'")->fetch();
    if (!$exists) {
        return;
    }
    $rows = $pdo->query("
        SELECT experiment_id, assay_type, experiment_date
        FROM experiment
        WHERE plate_id IS NULL OR plate_id = ''
        ORDER BY experiment_id
    ")->fetchAll();
    if (!$rows) {
        return;
    }
    $update = $pdo->prepare('
        UPDATE experiment
        SET plate_id = ?, reader_channel = ?, read_at = COALESCE(read_at, ?)
        WHERE experiment_id = ?
    ');
    foreach ($rows as $row) {
        $id = (int) $row['experiment_id'];
        $assay = (string) $row['assay_type'];
        $date = (string) ($row['experiment_date'] ?? date('Y-m-d'));
        $update->execute([
            sprintf('PB-DEMO-%03d', $id),
            seed_reader_channel_for_assay($assay),
            $date . ' 12:00:00',
            $id,
        ]);
    }
}

function seed_kinetic_lab_contents(PDO $pdo, int $labBookId): void
{
    $cellLines = [
        ['MCF-7', 'human', 'breast'],
        ['A549', 'human', 'lung'],
        ['HEK293', 'human', 'kidney'],
        ['HepG2', 'human', 'liver'],
        ['HeLa', 'human', 'cervix'],
        ['PC-3', 'human', 'prostate'],
        ['Jurkat', 'human', 'blood'],
        ['SH-SY5Y', 'human', 'brain'],
        ['U2OS', 'human', 'bone'],
        ['T47D', 'human', 'breast'],
    ];

    $compounds = [
        ['Doxorubicin', 'anthracycline', 543.52],
        ['Tamoxifen', 'SERM', 371.51],
        ['Imatinib', 'kinase inhibitor', 493.60],
        ['Gefitinib', 'kinase inhibitor', 446.90],
        ['Cisplatin', 'platinum agent', 300.05],
        ['Paclitaxel', 'taxane', 853.91],
        ['Metformin', 'biguanide', 129.16],
        ['Rapamycin', 'mTOR inhibitor', 914.17],
        ['Vorinostat', 'HDAC inhibitor', 264.32],
        ['Olaparib', 'PARP inhibitor', 434.46],
        ['Erlotinib', 'kinase inhibitor', 393.44],
        ['5-Fluorouracil', 'antimetabolite', 130.08],
        ['Lapatinib', 'kinase inhibitor', 581.06],
        ['Bortezomib', 'proteasome inhibitor', 384.24],
        ['Chloroquine', 'antimalarial', 319.87],
        ['Resveratrol', 'polyphenol', 228.24],
        ['Glucose', 'enzyme substrate', 180.16],
    ];

    // noise "rough" is large enough that the calculated R² falls below 0.9.
    $tight = [-1.1, 0.8, -0.5, 1.0, -0.7, 0.4];
    $rough = [12, -6, 16, -14, 6, -12];
    $kinetics = [0.4, -0.3, 0.5, -0.6, 0.2, -0.4];
    $experiments = [
        hill_run('Doxorubicin', 'MCF-7', 'mchen', 37, '2026-11-12', 0.42, 1.3, $tight, 'jadler', '2026-11-14'),
        hill_run('Doxorubicin', 'A549', 'ohaddad', 37, '2026-11-08', 1.80, 1.1, $tight, 'lokonkwo', '2026-11-09'),
        hill_run('Tamoxifen', 'MCF-7', 'pshah', 37, '2026-10-28', 2.40, 1.6, $tight, 'jadler', '2026-10-30'),
        hill_run('Tamoxifen', 'MCF-7', 'mchen', 37, '2026-09-30', 3.10, 1.4, $tight, 'lokonkwo', '2026-10-02'),
        hill_run('Gefitinib', 'A549', 'mchen', 37, '2026-11-18', 9.5, 1.1, $rough, 'lokonkwo', '2026-11-19'),
        hill_run('Cisplatin', 'HeLa', 'ohaddad', 37, '2026-09-02', 8.50, 0.9, $rough, 'jadler', '2026-09-04'),
        hill_run('Paclitaxel', 'MCF-7', 'pshah', 37, '2026-11-20', 0.08, 1.8, $tight, null, null),
        [
            'compound' => 'Glucose',
            'cell_line' => 'HepG2',
            'technician' => 'mchen',
            'assay_type' => 'enzyme kinetics',
            'enzyme' => 'Glucokinase',
            'temperature' => 25,
            'date' => '2026-11-04',
            'model' => 'Michaelis-Menten',
            'mid' => 8000,
            'second' => 48,
            'low' => null,
            'high' => null,
            'xs' => [1000, 2000, 4000, 8000, 16000, 32000],
            'residuals' => $kinetics,
            'modeler' => 'lokonkwo',
            'fit_date' => '2026-11-05',
        ],
        hill_run('Olaparib', 'PC-3', 'ohaddad', 37, '2026-07-15', 3.20, 1.2, $tight, 'jadler', '2026-07-18'),
        [
            'compound' => 'Rapamycin',
            'cell_line' => 'Jurkat',
            'technician' => 'pshah',
            'assay_type' => 'time course',
            'enzyme' => null,
            'temperature' => 37,
            'date' => '2026-11-01',
            'model' => 'time',
            'points' => [[0, 4.2], [2, 18.6], [4, 41.0], [8, 70.4], [12, 83.7], [24, 91.2]],
            'modeler' => null,
        ],
        hill_run('Metformin', 'HepG2', 'mchen', 37, '2026-08-20', 900, 0.8, $tight, 'lokonkwo', '2026-08-22'),
        hill_run('Erlotinib', 'A549', 'ohaddad', 37, '2026-11-15', 6.4, 1.4, $tight, 'jadler', '2026-11-16'),
        hill_run('Vorinostat', 'SH-SY5Y', 'pshah', 37, '2026-05-11', 1.10, 1.0, $tight, 'lokonkwo', '2026-05-13'),
        hill_run('5-Fluorouracil', 'HeLa', 'mchen', 37, '2026-11-10', 6.40, 1.2, $tight, 'jadler', '2026-11-11'),
        hill_run('Doxorubicin', 'HEK293', 'ohaddad', 37, '2026-06-18', 1.05, 1.1, $tight, null, null),
    ];

    $usernames = [];
    foreach ($pdo->query('SELECT researcher_id, username FROM researcher') as $row) {
        $usernames[$row['username']] = (int) $row['researcher_id'];
    }
    if ($usernames === []) {
        throw new RuntimeException('Seed researchers before filling a kinetic assay lab book.');
    }

    $ownerId = (int) ($usernames['mchen'] ?? $usernames['hpark'] ?? reset($usernames));
    $insertCell = $pdo->prepare('INSERT INTO cell_line (lab_book_id, name, species, tissue, created_by) VALUES (?, ?, ?, ?, ?)');
    $cellIds = [];
    foreach ($cellLines as $row) {
        $insertCell->execute([$labBookId, $row[0], $row[1], $row[2], $ownerId]);
        $cellIds[$row[0]] = (int) $pdo->lastInsertId();
    }

    $insertCompound = $pdo->prepare('INSERT INTO compound (lab_book_id, name, compound_class, molecular_weight, created_by) VALUES (?, ?, ?, ?, ?)');
    $compoundIds = [];
    foreach ($compounds as $row) {
        $insertCompound->execute([$labBookId, $row[0], $row[1], $row[2], $ownerId]);
        $compoundIds[$row[0]] = (int) $pdo->lastInsertId();
    }

    $insertExperiment = $pdo->prepare('
        INSERT INTO experiment (
            lab_book_id, compound_id, cell_line_id, technician_id, assay_type, enzyme_name, temperature, experiment_date,
            plate_id, reader_channel, read_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');
    $insertPoint = $pdo->prepare('INSERT INTO measurement (experiment_id, x_value, response) VALUES (?, ?, ?)');
    $insertFit = $pdo->prepare('
        INSERT INTO model_fit (
            experiment_id, model_name, ec50_or_km, hill_or_vmax, response_low, response_high, r_squared, modeler_id, fit_date
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');

    $demoPlate = 0;
    foreach ($experiments as $row) {
        $demoPlate++;
        $assayType = (string) $row['assay_type'];
        $channel = seed_reader_channel_for_assay($assayType);
        $plateId = sprintf('PB-DEMO-%03d', $demoPlate);
        $readAt = $row['date'] . ' 12:00:00';
        $insertExperiment->execute([
            $labBookId,
            $compoundIds[$row['compound']],
            $cellIds[$row['cell_line']],
            $usernames[$row['technician']],
            $assayType,
            $row['enzyme'],
            $row['temperature'],
            $row['date'],
            $plateId,
            $channel,
            $readAt,
        ]);
        $experimentId = (int) $pdo->lastInsertId();
        $points = $row['model'] === 'time' ? $row['points'] : measured_points($row);
        foreach ($points as $point) {
            $insertPoint->execute([$experimentId, $point[0], $point[1]]);
        }

        if ($row['modeler'] === null) {
            continue;
        }
        $low = $row['low'];
        $high = $row['high'];
        $r2 = round(coefficient_of_determination($points, $row['model'], $row['mid'], $row['second'], $low, $high), 4);
        $insertFit->execute([
            $experimentId,
            $row['model'],
            $row['mid'],
            $row['second'],
            $low,
            $high,
            min(1, $r2),
            $usernames[$row['modeler']],
            $row['fit_date'],
        ]);
    }
}

function ensure_researcher_roles(PDO $pdo): void
{
    // Expand ENUM (keep legacy modeler briefly), migrate, then lock the final set.
    $pdo->exec("
        ALTER TABLE researcher MODIFY role ENUM(
            'viewer', 'student', 'technician', 'facility_operator', 'analyst', 'lab_lead', 'modeler'
        ) NOT NULL
    ");
    $pdo->exec("UPDATE researcher SET role = 'analyst' WHERE role = 'modeler'");
    $pdo->exec("
        ALTER TABLE researcher MODIFY role ENUM(
            'viewer', 'student', 'technician', 'facility_operator', 'analyst', 'lab_lead'
        ) NOT NULL
    ");

    $hash = password_hash('archive', PASSWORD_DEFAULT);
    $insert = $pdo->prepare('INSERT INTO researcher (name, role, username, password_hash) VALUES (?, ?, ?, ?)');
    foreach (
        [
            ['Sam Rivera', 'viewer', 'srivera'],
            ['Alex Kim', 'student', 'akim'],
            ['Chris Nguyen', 'facility_operator', 'cnguyen'],
        ] as [$name, $role, $username]
    ) {
        $exists = $pdo->prepare('SELECT 1 FROM researcher WHERE username = ?');
        $exists->execute([$username]);
        if (!$exists->fetchColumn()) {
            $insert->execute([$name, $role, $username, $hash]);
        }
    }
}

function ensure_lab_book_support(PDO $pdo): void
{
    ensure_researcher_roles($pdo);

    $hasLabBook = (bool) $pdo->query("SHOW TABLES LIKE 'lab_book'")->fetchColumn();
    if (!$hasLabBook) {
        $pdo->exec("
            CREATE TABLE lab_book (
                lab_book_id INT NOT NULL AUTO_INCREMENT,
                name VARCHAR(120) NOT NULL,
                kind ENUM('protein_quant','endpoint_elisa','cell_viability','kinetic_assay','binding_affinity','microbial_growth','hts_screen') NOT NULL,
                summary VARCHAR(400) NOT NULL,
                created_by INT NOT NULL,
                created_at DATE NOT NULL,
                deleted_at DATETIME NULL,
                PRIMARY KEY (lab_book_id),
                UNIQUE KEY lab_book_name (name),
                CONSTRAINT lab_book_creator FOREIGN KEY (created_by) REFERENCES researcher (researcher_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } else {
        $pdo->exec("
            ALTER TABLE lab_book MODIFY kind ENUM(
                'protein_quant','endpoint_elisa','cell_viability','kinetic_assay',
                'binding_affinity','microbial_growth','hts_screen'
            ) NOT NULL
        ");
        $deletedCol = $pdo->query("SHOW COLUMNS FROM lab_book LIKE 'deleted_at'")->fetch();
        if (!$deletedCol) {
            $pdo->exec('ALTER TABLE lab_book ADD COLUMN deleted_at DATETIME NULL');
        }
    }

    $needsBackfill = false;
    foreach (['compound', 'cell_line', 'experiment'] as $table) {
        $cols = $pdo->query("SHOW COLUMNS FROM {$table} LIKE 'lab_book_id'")->fetchAll();
        if ($cols) {
            continue;
        }
        $needsBackfill = true;
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN lab_book_id INT NULL AFTER " . ($table === 'experiment' ? 'experiment_id' : "{$table}_id"));
    }

    $bookCount = (int) $pdo->query('SELECT COUNT(*) FROM lab_book')->fetchColumn();
    $orphanCount = (int) $pdo->query('SELECT COUNT(*) FROM experiment WHERE lab_book_id IS NULL')->fetchColumn()
        + (int) $pdo->query('SELECT COUNT(*) FROM compound WHERE lab_book_id IS NULL')->fetchColumn()
        + (int) $pdo->query('SELECT COUNT(*) FROM cell_line WHERE lab_book_id IS NULL')->fetchColumn();

    if ($needsBackfill || $orphanCount > 0) {
        $creatorId = (int) $pdo->query("SELECT researcher_id FROM researcher ORDER BY researcher_id LIMIT 1")->fetchColumn();
        if ($creatorId < 1) {
            return;
        }
        if ($bookCount < 1) {
            $stmt = $pdo->prepare('
                INSERT INTO lab_book (name, kind, summary, created_by, created_at)
                VALUES (?, ?, ?, ?, ?)
            ');
            $stmt->execute([
                'Kinetic Assay Archive',
                'kinetic_assay',
                'Stores compounds, cell cultures, experiments, measurements from the microplate reader, and model fits (EC50 or Km, and R²) for a kinetic assay laboratory.',
                $creatorId,
                date('Y-m-d'),
            ]);
            $bookCount = 1;
        }
        $bookId = (int) $pdo->query('SELECT lab_book_id FROM lab_book ORDER BY lab_book_id LIMIT 1')->fetchColumn();
        $pdo->exec("UPDATE compound SET lab_book_id = {$bookId} WHERE lab_book_id IS NULL");
        $pdo->exec("UPDATE cell_line SET lab_book_id = {$bookId} WHERE lab_book_id IS NULL");
        $pdo->exec("UPDATE experiment SET lab_book_id = {$bookId} WHERE lab_book_id IS NULL");
    }

    foreach (
        [
            'compound' => 'compound_book',
            'cell_line' => 'cell_line_book',
            'experiment' => 'experiment_book',
        ] as $table => $fk
    ) {
        $nullable = $pdo->query("SHOW COLUMNS FROM {$table} LIKE 'lab_book_id'")->fetch();
        if ($nullable && strtoupper((string) $nullable['Null']) === 'YES') {
            $pdo->exec("ALTER TABLE {$table} MODIFY lab_book_id INT NOT NULL");
        }
        $fks = $pdo->query("
            SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND CONSTRAINT_NAME = '{$fk}'
        ")->fetchAll();
        if (!$fks) {
            $pdo->exec("ALTER TABLE {$table} ADD CONSTRAINT {$fk} FOREIGN KEY (lab_book_id) REFERENCES lab_book (lab_book_id) ON DELETE CASCADE");
        }
    }

    // Prefer scoped unique names inside a book over global unique names.
    foreach (
        [
            'compound' => ['old' => 'name', 'new' => 'compound_book_name'],
            'cell_line' => ['old' => 'name', 'new' => 'cell_line_book_name'],
        ] as $table => $keys
    ) {
        $indexes = $pdo->query("SHOW INDEX FROM {$table}")->fetchAll();
        $hasOld = false;
        $hasNew = false;
        foreach ($indexes as $index) {
            if ($index['Key_name'] === $keys['old'] && (int) $index['Non_unique'] === 0) {
                $hasOld = true;
            }
            if ($index['Key_name'] === $keys['new']) {
                $hasNew = true;
            }
        }
        if ($hasOld) {
            $pdo->exec("ALTER TABLE {$table} DROP INDEX `{$keys['old']}`");
        }
        if (!$hasNew) {
            $pdo->exec("ALTER TABLE {$table} ADD UNIQUE KEY {$keys['new']} (lab_book_id, name)");
        }
    }

    ensure_reader_and_calib_support($pdo);
    ensure_lab_book_membership($pdo);
    ensure_library_ownership($pdo);
}

/** Adds created_by on compound / cell_line and backfills from the book creator when missing. */
function ensure_library_ownership(PDO $pdo): void
{
    foreach (['compound', 'cell_line'] as $table) {
        $exists = $pdo->query("SHOW COLUMNS FROM {$table} LIKE 'created_by'")->fetch();
        if (!$exists) {
            $pdo->exec("ALTER TABLE {$table} ADD COLUMN created_by INT NULL");
            $fk = $table === 'compound' ? 'compound_creator' : 'cell_line_creator';
            $hasFk = $pdo->query("
                SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND CONSTRAINT_NAME = '{$fk}'
            ")->fetchColumn();
            if (!$hasFk) {
                try {
                    $pdo->exec("
                        ALTER TABLE {$table}
                        ADD CONSTRAINT {$fk} FOREIGN KEY (created_by) REFERENCES researcher (researcher_id)
                    ");
                } catch (Throwable $ignored) {
                    // FK may fail on odd legacy rows; column alone is enough for app checks.
                }
            }
        }
        $pdo->exec("
            UPDATE {$table} t
            JOIN lab_book b ON b.lab_book_id = t.lab_book_id
            SET t.created_by = b.created_by
            WHERE t.created_by IS NULL
        ");
    }
}

/**
 * One shared MySQL database; one sample lab book per kind on the shelf.
 * Creates a missing kind, or clears and rebuilds demo books when the revision bumps.
 * Demo volumes use a "Sample …" title so user-facing default names stay free.
 * Safe to call on every request.
 */
const PLATEBOOK_DEMO_SEED_REVISION = '6';

function platebook_demo_seed_revision_file(): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . '.demo_seed_revision';
}

function demo_lab_book_name(array $meta): string
{
    $base = trim((string) ($meta['default_name'] ?? ($meta['label'] ?? 'Lab Book')));
    if ($base === '') {
        $base = 'Lab Book';
    }
    return 'Sample ' . $base;
}

function find_demo_lab_book_id(PDO $pdo, string $kind, array $meta): int
{
    $sampleName = demo_lab_book_name($meta);
    $defaultName = trim((string) ($meta['default_name'] ?? ''));
    $findByName = $pdo->prepare('
        SELECT lab_book_id FROM lab_book
        WHERE kind = ? AND deleted_at IS NULL AND name = ?
        ORDER BY lab_book_id
        LIMIT 1
    ');
    $findByName->execute([$kind, $sampleName]);
    $id = (int) $findByName->fetchColumn();
    if ($id > 0) {
        return $id;
    }
    // Legacy demos used the user-facing default title before Sample-prefixing.
    if ($defaultName !== '' && $defaultName !== $sampleName) {
        $findByName->execute([$kind, $defaultName]);
        $id = (int) $findByName->fetchColumn();
        if ($id > 0) {
            return $id;
        }
    }
    return 0;
}

function ensure_demo_lab_book_title(PDO $pdo, int $bookId, array $meta): void
{
    $wanted = demo_lab_book_name($meta);
    $stmt = $pdo->prepare('SELECT name FROM lab_book WHERE lab_book_id = ?');
    $stmt->execute([$bookId]);
    $current = (string) $stmt->fetchColumn();
    if ($current === $wanted) {
        return;
    }
    $taken = $pdo->prepare('
        SELECT lab_book_id FROM lab_book
        WHERE name = ? AND deleted_at IS NULL AND lab_book_id <> ?
        LIMIT 1
    ');
    $taken->execute([$wanted, $bookId]);
    if ($taken->fetchColumn()) {
        return;
    }
    if (function_exists('release_soft_deleted_lab_book_name')) {
        release_soft_deleted_lab_book_name($wanted);
    }
    $pdo->prepare('UPDATE lab_book SET name = ? WHERE lab_book_id = ?')->execute([$wanted, $bookId]);
}

function clear_lab_book_workspace_data(PDO $pdo, int $bookId, array $meta): void
{
    if (!empty($meta['has_curve_workspace'])) {
        $pdo->prepare('DELETE FROM experiment WHERE lab_book_id = ?')->execute([$bookId]);
        $pdo->prepare('DELETE FROM compound WHERE lab_book_id = ?')->execute([$bookId]);
        $pdo->prepare('DELETE FROM cell_line WHERE lab_book_id = ?')->execute([$bookId]);
        return;
    }
    if (!empty($meta['has_calib_workspace'])) {
        $pdo->prepare('DELETE FROM calib_run WHERE lab_book_id = ?')->execute([$bookId]);
        return;
    }
    if (!empty($meta['has_hts_workspace'])) {
        if ((bool) $pdo->query("SHOW TABLES LIKE 'hts_plate'")->fetchColumn()) {
            $pdo->prepare('DELETE FROM hts_plate WHERE lab_book_id = ?')->execute([$bookId]);
        }
    }
}

function seed_demo_shelf(PDO $pdo): void
{
    if (!function_exists('lab_book_kinds') || !function_exists('create_lab_book')) {
        return;
    }
    if (!function_exists('seed_calib_lab_contents')) {
        require_once __DIR__ . '/calib.php';
    }
    if (!function_exists('seed_hts_lab_contents')) {
        require_once __DIR__ . '/hts.php';
    }

    $fallbackCreator = (int) $pdo->query("SELECT researcher_id FROM researcher WHERE username = 'hpark'")->fetchColumn();
    if ($fallbackCreator < 1) {
        $fallbackCreator = (int) $pdo->query('SELECT researcher_id FROM researcher ORDER BY researcher_id LIMIT 1')->fetchColumn();
    }
    if ($fallbackCreator < 1) {
        return;
    }

    $revFile = platebook_demo_seed_revision_file();
    $currentRev = is_file($revFile) ? trim((string) file_get_contents($revFile)) : '';
    $forceRefresh = $currentRev !== PLATEBOOK_DEMO_SEED_REVISION;

    $touched = [];
    $demoBooks = [];
    foreach (lab_book_kinds() as $kind => $meta) {
        $leadId = demo_lead_researcher_id($pdo, $kind) ?: $fallbackCreator;
        $bookId = find_demo_lab_book_id($pdo, $kind, $meta);
        if ($bookId < 1) {
            $name = demo_lab_book_name($meta);
            try {
                $book = create_lab_book($name, $kind, $leadId, true);
                $bookId = (int) ($book['lab_book_id'] ?? 0);
                if ($bookId > 0) {
                    $touched[] = [$bookId, $kind];
                    $demoBooks[] = [$bookId, $kind, $leadId];
                }
            } catch (Throwable $ignored) {
                // Name clash or partial seed — leave the shelf as-is for this kind.
            }
            continue;
        }

        $demoBooks[] = [$bookId, $kind, $leadId];

        try {
            ensure_demo_lab_book_title($pdo, $bookId, $meta);
        } catch (Throwable $ignored) {
            // Keep working even if a rename races with another volume.
        }

        $empty = demo_lab_book_is_empty($pdo, $bookId, $meta);
        if (!$empty && !$forceRefresh) {
            continue;
        }
        try {
            if (!$empty) {
                clear_lab_book_workspace_data($pdo, $bookId, $meta);
            }
            seed_demo_lab_book_contents($pdo, $bookId, $kind, $meta);
            $touched[] = [$bookId, $kind];
        } catch (Throwable $ignored) {
            // Leave as-is rather than abort the whole shelf seed.
        }
    }

    // Apply kind-specific rosters whenever demos are created/refreshed, or on a revision bump
    // so role diversity updates even if content was already present mid-revision.
    if ($forceRefresh || $touched !== []) {
        $setCreator = $pdo->prepare('UPDATE lab_book SET created_by = ? WHERE lab_book_id = ?');
        foreach ($demoBooks as [$bookId, $kind, $leadId]) {
            try {
                $setCreator->execute([$leadId, $bookId]);
                seed_demo_roster_for_book($pdo, $bookId, $kind, $leadId);
            } catch (Throwable $ignored) {
                // Leave roster as-is for this volume.
            }
        }
    }

    if ($forceRefresh) {
        @file_put_contents($revFile, PLATEBOOK_DEMO_SEED_REVISION);
    }
}

function demo_lab_book_is_empty(PDO $pdo, int $bookId, array $meta): bool
{
    if (!empty($meta['has_curve_workspace'])) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM experiment WHERE lab_book_id = ?');
        $stmt->execute([$bookId]);
        return (int) $stmt->fetchColumn() < 1;
    }
    if (!empty($meta['has_calib_workspace'])) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM calib_run WHERE lab_book_id = ?');
        $stmt->execute([$bookId]);
        return (int) $stmt->fetchColumn() < 1;
    }
    if (!empty($meta['has_hts_workspace'])) {
        if (!(bool) $pdo->query("SHOW TABLES LIKE 'hts_plate'")->fetchColumn()) {
            return true;
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM hts_plate WHERE lab_book_id = ?');
        $stmt->execute([$bookId]);
        return (int) $stmt->fetchColumn() < 1;
    }
    return false;
}

function seed_demo_lab_book_contents(PDO $pdo, int $bookId, string $kind, array $meta): void
{
    if (!empty($meta['has_curve_workspace'])) {
        if ($kind === 'kinetic_assay') {
            seed_kinetic_lab_contents($pdo, $bookId);
        } else {
            seed_curve_lab_contents($pdo, $bookId, $kind);
        }
        return;
    }
    if (!empty($meta['has_calib_workspace'])) {
        if ($kind === 'protein_quant') {
            seed_protein_quant_lab_contents($pdo, $bookId);
        } else {
            seed_calib_lab_contents($pdo, $bookId);
        }
        return;
    }
    if (!empty($meta['has_hts_workspace'])) {
        seed_hts_lab_contents($pdo, $bookId);
    }
}

/**
 * Per-kind demo memberships. Lab lead rotates so Helen Park is not sole lead on every volume.
 *
 * @return array<string, string> username => book role
 */
function demo_roster_for_kind(string $kind): array
{
    $rosters = [
        'protein_quant' => [
            'lokonkwo' => 'lab_lead',
            'jadler' => 'analyst',
            'mchen' => 'technician',
            'ohaddad' => 'technician',
            'cnguyen' => 'facility_operator',
            'akim' => 'student',
            'hpark' => 'viewer',
            'srivera' => 'viewer',
        ],
        'endpoint_elisa' => [
            'jadler' => 'lab_lead',
            'lokonkwo' => 'analyst',
            'pshah' => 'technician',
            'mchen' => 'technician',
            'cnguyen' => 'facility_operator',
            'akim' => 'student',
            'srivera' => 'viewer',
            'hpark' => 'analyst',
        ],
        'cell_viability' => [
            'mchen' => 'lab_lead',
            'jadler' => 'analyst',
            'lokonkwo' => 'analyst',
            'ohaddad' => 'technician',
            'pshah' => 'technician',
            'cnguyen' => 'facility_operator',
            'akim' => 'student',
            'hpark' => 'viewer',
        ],
        'kinetic_assay' => [
            'hpark' => 'lab_lead',
            'jadler' => 'analyst',
            'lokonkwo' => 'analyst',
            'mchen' => 'technician',
            'ohaddad' => 'technician',
            'pshah' => 'technician',
            'cnguyen' => 'facility_operator',
            'akim' => 'student',
            'srivera' => 'viewer',
        ],
        'binding_affinity' => [
            'pshah' => 'lab_lead',
            'lokonkwo' => 'analyst',
            'jadler' => 'analyst',
            'mchen' => 'technician',
            'ohaddad' => 'technician',
            'cnguyen' => 'facility_operator',
            'akim' => 'student',
            'hpark' => 'viewer',
        ],
        'microbial_growth' => [
            'ohaddad' => 'lab_lead',
            'mchen' => 'technician',
            'pshah' => 'technician',
            'jadler' => 'analyst',
            'cnguyen' => 'facility_operator',
            'akim' => 'student',
            'srivera' => 'viewer',
            'hpark' => 'analyst',
        ],
        'hts_screen' => [
            'cnguyen' => 'lab_lead',
            'hpark' => 'analyst',
            'jadler' => 'analyst',
            'mchen' => 'technician',
            'pshah' => 'technician',
            'ohaddad' => 'facility_operator',
            'akim' => 'student',
            'srivera' => 'viewer',
        ],
    ];

    return $rosters[$kind] ?? [
        'hpark' => 'lab_lead',
        'jadler' => 'analyst',
        'mchen' => 'technician',
        'cnguyen' => 'facility_operator',
        'akim' => 'student',
        'srivera' => 'viewer',
    ];
}

function demo_lead_username_for_kind(string $kind): string
{
    foreach (demo_roster_for_kind($kind) as $username => $role) {
        if ($role === 'lab_lead') {
            return $username;
        }
    }
    return 'hpark';
}

function demo_lead_researcher_id(PDO $pdo, string $kind): int
{
    $username = demo_lead_username_for_kind($kind);
    $stmt = $pdo->prepare('SELECT researcher_id FROM researcher WHERE username = ? AND deleted_at IS NULL');
    $stmt->execute([$username]);
    return (int) $stmt->fetchColumn();
}

function seed_demo_roster_for_book(PDO $pdo, int $bookId, string $kind, int $creatorId): void
{
    $roster = demo_roster_for_kind($kind);

    // Upsert so revision refreshes rewrite demo roles (INSERT IGNORE left Helen as lead forever).
    $upsert = $pdo->prepare('
        INSERT INTO lab_book_member (lab_book_id, researcher_id, role, added_by, created_at)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE role = VALUES(role), added_by = VALUES(added_by)
    ');
    $find = $pdo->prepare('SELECT researcher_id FROM researcher WHERE username = ? AND deleted_at IS NULL');
    $now = date('Y-m-d H:i:s');
    foreach ($roster as $username => $role) {
        $find->execute([$username]);
        $researcherId = (int) $find->fetchColumn();
        if ($researcherId > 0) {
            $upsert->execute([$bookId, $researcherId, $role, $creatorId, $now]);
        }
    }
}

function ensure_reader_and_calib_support(PDO $pdo): void
{
    foreach (
        [
            'plate_id' => 'VARCHAR(40) NULL',
            'reader_channel' => 'VARCHAR(40) NULL',
            'read_at' => 'DATETIME NULL',
        ] as $column => $definition
    ) {
        $exists = $pdo->query("SHOW COLUMNS FROM experiment LIKE '{$column}'")->fetch();
        if (!$exists) {
            $pdo->exec("ALTER TABLE experiment ADD COLUMN {$column} {$definition}");
        }
    }

    // One-time rename from the old ELISA-only table names to shared calib_* names.
    migrate_elisa_tables_to_calib($pdo);

    if (!$pdo->query("SHOW TABLES LIKE 'calib_run'")->fetchColumn()) {
        $pdo->exec("
            CREATE TABLE calib_run (
                calib_run_id INT NOT NULL AUTO_INCREMENT,
                lab_book_id INT NOT NULL,
                assay_name VARCHAR(120) NOT NULL,
                plate_id VARCHAR(40) NOT NULL,
                reader_channel VARCHAR(40) NOT NULL,
                read_at DATETIME NOT NULL,
                blank_od DOUBLE NOT NULL,
                technician_id INT NOT NULL,
                run_date DATE NOT NULL,
                PRIMARY KEY (calib_run_id),
                CONSTRAINT calib_run_book FOREIGN KEY (lab_book_id) REFERENCES lab_book (lab_book_id) ON DELETE CASCADE,
                CONSTRAINT calib_run_technician FOREIGN KEY (technician_id) REFERENCES researcher (researcher_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }
    if (!$pdo->query("SHOW TABLES LIKE 'calib_well'")->fetchColumn()) {
        $pdo->exec("
            CREATE TABLE calib_well (
                calib_well_id INT NOT NULL AUTO_INCREMENT,
                calib_run_id INT NOT NULL,
                well_role ENUM('standard', 'sample') NOT NULL,
                label VARCHAR(40) NOT NULL,
                concentration DOUBLE NULL,
                od_raw DOUBLE NOT NULL,
                od_corrected DOUBLE NOT NULL,
                PRIMARY KEY (calib_well_id),
                CONSTRAINT calib_well_run FOREIGN KEY (calib_run_id) REFERENCES calib_run (calib_run_id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }
    if (!$pdo->query("SHOW TABLES LIKE 'calib_curve'")->fetchColumn()) {
        $pdo->exec("
            CREATE TABLE calib_curve (
                curve_id INT NOT NULL AUTO_INCREMENT,
                calib_run_id INT NOT NULL,
                slope DOUBLE NOT NULL,
                intercept DOUBLE NOT NULL,
                r_squared DOUBLE NOT NULL,
                modeler_id INT NOT NULL,
                fit_date DATE NOT NULL,
                PRIMARY KEY (curve_id),
                UNIQUE KEY one_calib_curve (calib_run_id),
                CONSTRAINT calib_curve_run FOREIGN KEY (calib_run_id) REFERENCES calib_run (calib_run_id) ON DELETE CASCADE,
                CONSTRAINT calib_curve_modeler FOREIGN KEY (modeler_id) REFERENCES researcher (researcher_id),
                CONSTRAINT calib_curve_r2 CHECK (r_squared <= 1)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    backfill_curve_experiment_reader_meta($pdo);
    if (function_exists('ensure_hts_support')) {
        ensure_hts_support($pdo);
    } else {
        // hts.php may not be loaded during early CLI schema bootstrap; create inline if needed.
        require_once __DIR__ . '/hts.php';
        ensure_hts_support($pdo);
    }
}

function migrate_elisa_tables_to_calib(PDO $pdo): void
{
    $hasOld = (bool) $pdo->query("SHOW TABLES LIKE 'elisa_run'")->fetchColumn();
    $hasNew = (bool) $pdo->query("SHOW TABLES LIKE 'calib_run'")->fetchColumn();
    if ($hasOld && !$hasNew) {
        // Drop FKs that block renames, then rename tables and primary/foreign key columns.
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $pdo->exec('RENAME TABLE elisa_run TO calib_run, elisa_well TO calib_well, elisa_curve TO calib_curve');
        $pdo->exec('ALTER TABLE calib_run CHANGE elisa_run_id calib_run_id INT NOT NULL AUTO_INCREMENT');
        $pdo->exec('ALTER TABLE calib_well CHANGE elisa_well_id calib_well_id INT NOT NULL AUTO_INCREMENT');
        $pdo->exec('ALTER TABLE calib_well CHANGE elisa_run_id calib_run_id INT NOT NULL');
        $pdo->exec('ALTER TABLE calib_curve CHANGE elisa_run_id calib_run_id INT NOT NULL');
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    // Cosmetic: rename leftover elisa_* constraint names when present.
    $renames = [
        ['calib_run', 'elisa_run_book', 'calib_run_book'],
        ['calib_run', 'elisa_run_technician', 'calib_run_technician'],
        ['calib_well', 'elisa_well_run', 'calib_well_run'],
        ['calib_curve', 'elisa_curve_run', 'calib_curve_run'],
        ['calib_curve', 'elisa_curve_modeler', 'calib_curve_modeler'],
        ['calib_curve', 'elisa_curve_r2', 'calib_curve_r2'],
    ];
    foreach ($renames as [$table, $old, $new]) {
        if (!(bool) $pdo->query("SHOW TABLES LIKE '{$table}'")->fetchColumn()) {
            continue;
        }
        $exists = $pdo->query("
            SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND CONSTRAINT_NAME = '{$old}'
        ")->fetchColumn();
        if (!$exists) {
            continue;
        }
        $taken = $pdo->query("
            SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND CONSTRAINT_NAME = '{$new}'
        ")->fetchColumn();
        if ($taken) {
            continue;
        }
        try {
            $pdo->exec("ALTER TABLE `{$table}` RENAME KEY `{$old}` TO `{$new}`");
        } catch (Throwable $ignored) {
            // CHECK / FK rename support varies; ignore if MySQL rejects this form.
        }
    }
}

function hill_run(string $compound, string $cellLine, string $technician, float $temperature, string $date, float $ec50, float $hill, array $residuals, ?string $modeler, ?string $fitDate): array
{
    return [
        'compound' => $compound,
        'cell_line' => $cellLine,
        'technician' => $technician,
        'assay_type' => 'dose-response',
        'enzyme' => null,
        'temperature' => $temperature,
        'date' => $date,
        'model' => 'Hill',
        'mid' => $ec50,
        'second' => $hill,
        'low' => 8,
        'high' => 100,
        'xs' => [0.01, 0.1, 1, 10, 100, 1000],
        'residuals' => $residuals,
        'modeler' => $modeler,
        'fit_date' => $fitDate,
    ];
}

function measured_points(array $row): array
{
    $points = [];
    foreach ($row['xs'] as $i => $x) {
        $ideal = predict_response($row['model'], (float) $x, $row['mid'], $row['second'], $row['low'], $row['high']);
        $points[] = [(float) $x, round($ideal + ($row['residuals'][$i] ?? 0), 1)];
    }
    return $points;
}

/** Sample data for viability / binding / growth curve books. */
function seed_curve_lab_contents(PDO $pdo, int $labBookId, string $kind): void
{
    $usernames = [];
    foreach ($pdo->query('SELECT researcher_id, username FROM researcher') as $row) {
        $usernames[$row['username']] = (int) $row['researcher_id'];
    }
    if ($usernames === []) {
        throw new RuntimeException('Seed researchers before filling a curve lab book.');
    }

    $tight = [-1.1, 0.8, -0.5, 1.0, -0.7, 0.4];
    $rough = [12, -6, 16, -14, 6, -12];

    if ($kind === 'cell_viability') {
        $cellLines = [
            ['MCF-7', 'human', 'breast'],
            ['A549', 'human', 'lung'],
            ['HeLa', 'human', 'cervix'],
            ['HepG2', 'human', 'liver'],
            ['PC-3', 'human', 'prostate'],
            ['T47D', 'human', 'breast'],
            ['U2OS', 'human', 'bone'],
            ['HCT116', 'human', 'colon'],
        ];
        $compounds = [
            ['Doxorubicin', 'anthracycline', 543.52],
            ['Tamoxifen', 'SERM', 371.51],
            ['Cisplatin', 'platinum agent', 300.05],
            ['Paclitaxel', 'taxane', 853.91],
            ['5-Fluorouracil', 'antimetabolite', 130.08],
            ['Gemcitabine', 'nucleoside analog', 263.20],
            ['Vinblastine', 'vinca alkaloid', 810.98],
            ['Etoposide', 'topoisomerase inhibitor', 588.56],
            ['Staurosporine', 'kinase inhibitor', 466.53],
            ['Camptothecin', 'topo I poison', 348.35],
        ];
        $experiments = [
            hill_run('Doxorubicin', 'MCF-7', 'mchen', 37, '2026-11-12', 0.55, 1.2, $tight, 'jadler', '2026-11-14'),
            hill_run('Doxorubicin', 'A549', 'ohaddad', 37, '2026-11-08', 1.45, 1.1, $tight, 'lokonkwo', '2026-11-09'),
            hill_run('Tamoxifen', 'MCF-7', 'pshah', 37, '2026-10-28', 2.1, 1.5, $tight, 'lokonkwo', '2026-10-30'),
            hill_run('Tamoxifen', 'T47D', 'mchen', 37, '2026-10-22', 1.8, 1.4, $tight, 'jadler', '2026-10-24'),
            hill_run('Cisplatin', 'HeLa', 'ohaddad', 37, '2026-09-02', 7.8, 0.9, $rough, 'jadler', '2026-09-04'),
            hill_run('Cisplatin', 'HCT116', 'pshah', 37, '2026-11-16', 5.2, 1.0, $tight, 'lokonkwo', '2026-11-17'),
            hill_run('Paclitaxel', 'A549', 'mchen', 37, '2026-11-20', 0.12, 1.7, $tight, null, null),
            hill_run('Paclitaxel', 'MCF-7', 'ohaddad', 37, '2026-11-21', 0.09, 1.8, $tight, 'jadler', '2026-11-22'),
            hill_run('5-Fluorouracil', 'HeLa', 'pshah', 37, '2026-11-10', 6.4, 1.2, $tight, 'lokonkwo', '2026-11-11'),
            hill_run('Gemcitabine', 'A549', 'mchen', 37, '2026-11-18', 0.85, 1.3, $tight, 'jadler', '2026-11-19'),
            hill_run('Vinblastine', 'HepG2', 'ohaddad', 37, '2026-08-14', 0.35, 1.1, $rough, 'lokonkwo', '2026-08-16'),
            hill_run('Etoposide', 'U2OS', 'pshah', 37, '2026-07-20', 2.6, 0.95, $tight, 'jadler', '2026-07-22'),
            hill_run('Staurosporine', 'PC-3', 'mchen', 37, '2026-11-25', 0.04, 1.6, $tight, null, null),
            hill_run('Camptothecin', 'HCT116', 'ohaddad', 37, '2026-06-05', 0.28, 1.2, $tight, 'lokonkwo', '2026-06-07'),
            hill_run('Doxorubicin', 'PC-3', 'pshah', 37, '2026-05-18', 1.9, 1.0, $tight, null, null),
        ];
        foreach ($experiments as &$exp) {
            $exp['low'] = 5;
            $exp['high'] = 100;
        }
        unset($exp);
    } elseif ($kind === 'binding_affinity') {
        $cellLines = [
            ['EGFR ECD', 'human', 'receptor'],
            ['β2AR membrane', 'human', 'receptor'],
            ['Androgen R', 'human', 'receptor'],
            ['HER2 ECD', 'human', 'receptor'],
            ['Estrogen Rα', 'human', 'receptor'],
            ['mGluR5', 'human', 'receptor'],
            ['PD-L1 ECD', 'human', 'receptor'],
        ];
        $compounds = [
            ['Gefitinib', 'kinase competitor', 446.90],
            ['Erlotinib', 'kinase competitor', 393.44],
            ['Lapatinib', 'kinase competitor', 581.06],
            ['Propranolol', 'GPCR antagonist', 259.34],
            ['Carvedilol', 'GPCR antagonist', 406.47],
            ['Enzalutamide', 'AR antagonist', 464.44],
            ['Bicalutamide', 'AR antagonist', 430.37],
            ['Fulvestrant', 'ER antagonist', 606.77],
            ['MPEP', 'mGluR5 NAM', 229.28],
            ['Atezolizumab mimetic', 'checkpoint binder', 145000.0],
        ];
        $experiments = [
            hill_run('Gefitinib', 'EGFR ECD', 'mchen', 25, '2026-11-10', 0.18, 1.1, $tight, 'jadler', '2026-11-11'),
            hill_run('Erlotinib', 'EGFR ECD', 'ohaddad', 25, '2026-11-12', 0.42, 1.0, $tight, 'lokonkwo', '2026-11-13'),
            hill_run('Lapatinib', 'HER2 ECD', 'pshah', 25, '2026-11-15', 0.09, 1.25, $tight, 'jadler', '2026-11-16'),
            hill_run('Lapatinib', 'EGFR ECD', 'mchen', 25, '2026-11-16', 0.55, 1.05, $tight, 'lokonkwo', '2026-11-17'),
            hill_run('Propranolol', 'β2AR membrane', 'pshah', 25, '2026-10-05', 3.5, 1.3, $tight, 'jadler', '2026-10-06'),
            hill_run('Carvedilol', 'β2AR membrane', 'ohaddad', 25, '2026-11-20', 1.8, 1.15, $tight, 'lokonkwo', '2026-11-21'),
            hill_run('Enzalutamide', 'Androgen R', 'mchen', 25, '2026-11-18', 1.2, 1.4, $rough, null, null),
            hill_run('Bicalutamide', 'Androgen R', 'pshah', 25, '2026-09-12', 4.8, 1.1, $tight, 'jadler', '2026-09-14'),
            hill_run('Fulvestrant', 'Estrogen Rα', 'ohaddad', 25, '2026-11-22', 0.65, 1.35, $tight, 'lokonkwo', '2026-11-23'),
            hill_run('MPEP', 'mGluR5', 'mchen', 25, '2026-08-08', 12.0, 0.9, $rough, 'jadler', '2026-08-10'),
            hill_run('Atezolizumab mimetic', 'PD-L1 ECD', 'pshah', 25, '2026-11-25', 0.8, 1.5, $tight, null, null),
            hill_run('Gefitinib', 'HER2 ECD', 'ohaddad', 25, '2026-06-20', 8.5, 0.85, $tight, 'lokonkwo', '2026-06-22'),
            hill_run('Propranolol', 'mGluR5', 'mchen', 25, '2026-05-14', 95.0, 0.7, $rough, 'jadler', '2026-05-16'),
        ];
        foreach ($experiments as &$exp) {
            $exp['low'] = 10;
            $exp['high'] = 100;
        }
        unset($exp);
    } else {
        // microbial_growth
        $cellLines = [
            ['E. coli K-12', 'bacteria', 'lab strain'],
            ['B. subtilis 168', 'bacteria', 'lab strain'],
            ['S. cerevisiae', 'yeast', 'lab strain'],
            ['P. putida KT2440', 'bacteria', 'soil isolate'],
            ['L. lactis', 'bacteria', 'dairy strain'],
            ['C. albicans', 'yeast', 'clinical isolate'],
        ];
        $compounds = [
            ['LB broth', 'rich media', 1.0],
            ['M9 glucose', 'minimal media', 1.0],
            ['YPD', 'yeast media', 1.0],
            ['TSB', 'tryptic soy', 1.0],
            ['M9 glycerol', 'minimal media', 1.0],
            ['RPMI yeast', 'defined media', 1.0],
        ];
        $experiments = [
            [
                'compound' => 'LB broth',
                'cell_line' => 'E. coli K-12',
                'technician' => 'mchen',
                'assay_type' => 'time course',
                'enzyme' => null,
                'temperature' => 37,
                'date' => '2026-11-01',
                'model' => 'time',
                'points' => [[0, 0.05], [1, 0.08], [2, 0.22], [3, 0.55], [4, 0.95], [6, 1.20]],
                'modeler' => 'jadler',
                'fit_date' => '2026-11-02',
                'store_hill' => true,
                'mid' => 3.2,
                'second' => 1.4,
                'low' => 0.05,
                'high' => 1.25,
                'r2' => 0.97,
            ],
            [
                'compound' => 'M9 glucose',
                'cell_line' => 'E. coli K-12',
                'technician' => 'ohaddad',
                'assay_type' => 'time course',
                'enzyme' => null,
                'temperature' => 37,
                'date' => '2026-11-03',
                'model' => 'time',
                'points' => [[0, 0.04], [2, 0.06], [4, 0.18], [6, 0.40], [8, 0.72], [10, 0.90]],
                'modeler' => 'lokonkwo',
                'fit_date' => '2026-11-04',
                'store_hill' => true,
                'mid' => 6.5,
                'second' => 1.1,
                'low' => 0.04,
                'high' => 0.95,
                'r2' => 0.95,
            ],
            [
                'compound' => 'YPD',
                'cell_line' => 'S. cerevisiae',
                'technician' => 'pshah',
                'assay_type' => 'time course',
                'enzyme' => null,
                'temperature' => 30,
                'date' => '2026-11-08',
                'model' => 'time',
                'points' => [[0, 0.10], [2, 0.15], [4, 0.35], [6, 0.70], [8, 1.05], [12, 1.30]],
                'modeler' => 'jadler',
                'fit_date' => '2026-11-09',
                'store_hill' => true,
                'mid' => 5.5,
                'second' => 1.2,
                'low' => 0.1,
                'high' => 1.35,
                'r2' => 0.94,
            ],
            [
                'compound' => 'TSB',
                'cell_line' => 'B. subtilis 168',
                'technician' => 'mchen',
                'assay_type' => 'time course',
                'enzyme' => null,
                'temperature' => 37,
                'date' => '2026-11-12',
                'model' => 'time',
                'points' => [[0, 0.06], [1, 0.10], [2, 0.28], [3, 0.62], [5, 1.05], [7, 1.28]],
                'modeler' => 'lokonkwo',
                'fit_date' => '2026-11-13',
                'store_hill' => true,
                'mid' => 2.8,
                'second' => 1.5,
                'low' => 0.06,
                'high' => 1.30,
                'r2' => 0.96,
            ],
            [
                'compound' => 'M9 glycerol',
                'cell_line' => 'P. putida KT2440',
                'technician' => 'ohaddad',
                'assay_type' => 'time course',
                'enzyme' => null,
                'temperature' => 30,
                'date' => '2026-11-18',
                'model' => 'time',
                'points' => [[0, 0.05], [2, 0.07], [4, 0.15], [6, 0.32], [8, 0.58], [12, 0.85]],
                'modeler' => null,
            ],
            [
                'compound' => 'LB broth',
                'cell_line' => 'L. lactis',
                'technician' => 'pshah',
                'assay_type' => 'time course',
                'enzyme' => null,
                'temperature' => 30,
                'date' => '2026-11-20',
                'model' => 'time',
                'points' => [[0, 0.08], [2, 0.12], [4, 0.30], [6, 0.55], [8, 0.78], [10, 0.92]],
                'modeler' => 'jadler',
                'fit_date' => '2026-11-21',
                'store_hill' => true,
                'mid' => 5.0,
                'second' => 1.0,
                'low' => 0.08,
                'high' => 0.95,
                'r2' => 0.72,
            ],
            [
                'compound' => 'RPMI yeast',
                'cell_line' => 'C. albicans',
                'technician' => 'mchen',
                'assay_type' => 'time course',
                'enzyme' => null,
                'temperature' => 37,
                'date' => '2026-09-05',
                'model' => 'time',
                'points' => [[0, 0.12], [2, 0.18], [4, 0.40], [6, 0.75], [10, 1.10], [14, 1.35]],
                'modeler' => 'lokonkwo',
                'fit_date' => '2026-09-06',
                'store_hill' => true,
                'mid' => 6.0,
                'second' => 1.3,
                'low' => 0.12,
                'high' => 1.40,
                'r2' => 0.93,
            ],
            [
                'compound' => 'YPD',
                'cell_line' => 'S. cerevisiae',
                'technician' => 'ohaddad',
                'assay_type' => 'time course',
                'enzyme' => null,
                'temperature' => 30,
                'date' => '2026-11-24',
                'model' => 'time',
                'points' => [[0, 0.09], [2, 0.14], [4, 0.32], [6, 0.68], [8, 1.00], [12, 1.25]],
                'modeler' => null,
            ],
            [
                'compound' => 'TSB',
                'cell_line' => 'B. subtilis 168',
                'technician' => 'pshah',
                'assay_type' => 'time course',
                'enzyme' => null,
                'temperature' => 37,
                'date' => '2026-07-11',
                'model' => 'time',
                'points' => [[0, 0.05], [1, 0.09], [2, 0.25], [4, 0.80], [6, 1.15], [8, 1.22]],
                'modeler' => 'jadler',
                'fit_date' => '2026-07-12',
                'store_hill' => true,
                'mid' => 3.0,
                'second' => 1.6,
                'low' => 0.05,
                'high' => 1.25,
                'r2' => 0.81,
            ],
            [
                'compound' => 'M9 glucose',
                'cell_line' => 'P. putida KT2440',
                'technician' => 'mchen',
                'assay_type' => 'time course',
                'enzyme' => null,
                'temperature' => 30,
                'date' => '2026-05-22',
                'model' => 'time',
                'points' => [[0, 0.04], [3, 0.08], [6, 0.22], [9, 0.48], [12, 0.70]],
                'modeler' => null,
            ],
        ];
    }

    $ownerId = (int) $pdo->query("SELECT researcher_id FROM researcher WHERE username = 'mchen'")->fetchColumn();
    if ($ownerId < 1) {
        $ownerId = (int) $pdo->query('SELECT researcher_id FROM researcher ORDER BY researcher_id LIMIT 1')->fetchColumn();
    }
    $insertCell = $pdo->prepare('INSERT INTO cell_line (lab_book_id, name, species, tissue, created_by) VALUES (?, ?, ?, ?, ?)');
    $cellIds = [];
    foreach ($cellLines as $row) {
        $insertCell->execute([$labBookId, $row[0], $row[1], $row[2], $ownerId]);
        $cellIds[$row[0]] = (int) $pdo->lastInsertId();
    }

    $insertCompound = $pdo->prepare('INSERT INTO compound (lab_book_id, name, compound_class, molecular_weight, created_by) VALUES (?, ?, ?, ?, ?)');
    $compoundIds = [];
    foreach ($compounds as $row) {
        $insertCompound->execute([$labBookId, $row[0], $row[1], $row[2], $ownerId]);
        $compoundIds[$row[0]] = (int) $pdo->lastInsertId();
    }

    $insertExp = $pdo->prepare('
        INSERT INTO experiment (
            lab_book_id, compound_id, cell_line_id, technician_id, assay_type, enzyme_name, temperature, experiment_date,
            plate_id, reader_channel, read_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');
    $insertMeas = $pdo->prepare('INSERT INTO measurement (experiment_id, x_value, response) VALUES (?, ?, ?)');
    $insertFit = $pdo->prepare('
        INSERT INTO model_fit (
            experiment_id, model_name, ec50_or_km, hill_or_vmax, response_low, response_high, r_squared, modeler_id, fit_date
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');

    foreach ($experiments as $i => $row) {
        $techId = $usernames[$row['technician']] ?? reset($usernames);
        $assayType = (string) $row['assay_type'];
        $date = (string) $row['date'];
        $channel = $assayType === 'time course' ? 'OD600' : seed_reader_channel_for_assay($assayType);
        $insertExp->execute([
            $labBookId,
            $compoundIds[$row['compound']],
            $cellIds[$row['cell_line']],
            $techId,
            $assayType,
            $row['enzyme'],
            $row['temperature'],
            $date,
            sprintf('PB-%s-%03d', strtoupper(substr($kind, 0, 3)), $i + 1),
            $channel,
            $date . ' 12:00:00',
        ]);
        $expId = (int) $pdo->lastInsertId();

        if ($assayType === 'time course' && isset($row['points'])) {
            foreach ($row['points'] as [$x, $y]) {
                $insertMeas->execute([$expId, $x, $y]);
            }
            if (!empty($row['store_hill']) && !empty($row['modeler'])) {
                $modelerId = $usernames[$row['modeler']] ?? $techId;
                $r2 = isset($row['r2']) ? (float) $row['r2'] : 0.94;
                $insertFit->execute([
                    $expId, 'Hill', $row['mid'], $row['second'], $row['low'], $row['high'], $r2, $modelerId, $row['fit_date'],
                ]);
            }
            continue;
        }

        $points = measured_points($row);
        foreach ($points as [$x, $y]) {
            $insertMeas->execute([$expId, $x, $y]);
        }
        if (!empty($row['modeler']) && ($row['model'] ?? '') === 'Hill') {
            $modelerId = $usernames[$row['modeler']] ?? $techId;
            $ideal = [];
            foreach ($points as [$x, $y]) {
                $ideal[] = predict_response('Hill', (float) $x, (float) $row['mid'], (float) $row['second'], (float) $row['low'], (float) $row['high']);
            }
            $ssRes = 0.0;
            $ssTot = 0.0;
            $mean = array_sum(array_column($points, 1)) / count($points);
            foreach ($points as $j => [$x, $y]) {
                $ssRes += ($y - $ideal[$j]) ** 2;
                $ssTot += ($y - $mean) ** 2;
            }
            $r2 = $ssTot > 0 ? max(0, 1 - $ssRes / $ssTot) : 1.0;
            $insertFit->execute([
                $expId, 'Hill', $row['mid'], $row['second'], $row['low'], $row['high'], round($r2, 4), $modelerId, $row['fit_date'],
            ]);
        }
    }
}

function seed_protein_quant_lab_contents(PDO $pdo, int $labBookId): void
{
    $techId = (int) $pdo->query("SELECT researcher_id FROM researcher WHERE username = 'mchen'")->fetchColumn();
    $modelerId = (int) $pdo->query("SELECT researcher_id FROM researcher WHERE username = 'jadler'")->fetchColumn();
    $techAlt = (int) $pdo->query("SELECT researcher_id FROM researcher WHERE username = 'ohaddad'")->fetchColumn();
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

    $seedCalibPlate = static function (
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
            $insertCurve->execute([$runId, 0.0011, 0.12, 0.74, $modelerId, $fitDate]);
            return;
        }
        $fit = fit_calib_linear($standards);
        if ($fit) {
            $insertCurve->execute([$runId, $fit['slope'], $fit['intercept'], $fit['r_squared'], $modelerId, $fitDate]);
        }
    };

    $seedCalibPlate(
        'Bradford protein assay',
        'PB-20261118-Q1',
        'Abs 595 nm',
        '2026-11-18 11:10:00',
        '2026-11-18',
        0.042,
        $techId,
        [
            ['standard', 'BSA-0', 0, 0.045],
            ['standard', 'BSA-125', 125, 0.22],
            ['standard', 'BSA-250', 250, 0.41],
            ['standard', 'BSA-500', 500, 0.78],
            ['standard', 'BSA-750', 750, 1.12],
            ['standard', 'BSA-1000', 1000, 1.45],
            ['sample', 'Lysate-A', null, 0.55],
            ['sample', 'Lysate-B', null, 0.92],
            ['sample', 'Elution-1', null, 0.33],
            ['sample', 'Flow-through', null, 0.18],
        ],
        '2026-11-19'
    );

    $seedCalibPlate(
        'BCA protein assay',
        'PB-20261122-Q2',
        'Abs 562 nm',
        '2026-11-22 15:40:00',
        '2026-11-22',
        0.038,
        $techAlt,
        [
            ['standard', 'BSA-0', 0, 0.040],
            ['standard', 'BSA-200', 200, 0.35],
            ['standard', 'BSA-400', 400, 0.68],
            ['standard', 'BSA-600', 600, 0.98],
            ['standard', 'BSA-800', 800, 1.25],
            ['standard', 'BSA-1000', 1000, 1.52],
            ['sample', 'Prep-1', null, 0.52],
            ['sample', 'Prep-2', null, 0.88],
            ['sample', 'Prep-3', null, 1.10],
        ],
        '2026-11-23'
    );

    $seedCalibPlate(
        'Bradford protein assay',
        'PB-20261126-Q3',
        'Abs 595 nm',
        '2026-11-26 09:30:00',
        '2026-11-26',
        0.045,
        $techId,
        [
            ['standard', 'BSA-0', 0, 0.050],
            ['standard', 'BSA-250', 250, 0.48],
            ['standard', 'BSA-500', 500, 0.55],
            ['standard', 'BSA-750', 750, 1.30],
            ['standard', 'BSA-1000', 1000, 0.95],
            ['sample', 'Column-A', null, 0.62],
            ['sample', 'Column-B', null, 0.41],
        ],
        '2026-11-27',
        true
    );

    $seedCalibPlate(
        'Lowry protein assay',
        'PB-20261128-Q4',
        'Abs 750 nm',
        '2026-11-28 14:05:00',
        '2026-11-28',
        0.055,
        $techAlt,
        [
            ['standard', 'BSA-0', 0, 0.058],
            ['standard', 'BSA-100', 100, 0.21],
            ['standard', 'BSA-250', 250, 0.48],
            ['standard', 'BSA-500', 500, 0.90],
            ['sample', 'Serum-1', null, 0.36],
            ['sample', 'Serum-2', null, 0.71],
        ],
        null
    );

    $seedCalibPlate(
        'BCA protein assay',
        'PB-20260910-Q5',
        'Abs 562 nm',
        '2026-09-10 10:20:00',
        '2026-09-10',
        0.040,
        $techId,
        [
            ['standard', 'BSA-0', 0, 0.042],
            ['standard', 'BSA-250', 250, 0.44],
            ['standard', 'BSA-500', 500, 0.82],
            ['standard', 'BSA-1000', 1000, 1.55],
            ['sample', 'Archive-1', null, 0.60],
        ],
        '2026-09-11'
    );

    $seedCalibPlate(
        'Lowry protein assay',
        'PB-20260615-Q6',
        'Abs 750 nm',
        '2026-06-15 16:00:00',
        '2026-06-15',
        0.050,
        $techAlt,
        [
            ['standard', 'BSA-0', 0, 0.052],
            ['standard', 'BSA-200', 200, 0.38],
            ['standard', 'BSA-400', 400, 0.70],
            ['sample', 'Old-prep', null, 0.45],
        ],
        '2026-06-16'
    );
}
