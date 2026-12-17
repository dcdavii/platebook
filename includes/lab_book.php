<?php

function current_lab_book(): ?array
{
    if (empty($_SESSION['lab_book_id'])) {
        return null;
    }

    static $cachedId = null;
    static $book = null;
    $id = (int) $_SESSION['lab_book_id'];
    if ($cachedId === $id && $book !== null) {
        return $book;
    }

    $stmt = db()->prepare('SELECT lab_book_id, name, kind, summary, created_at FROM lab_book WHERE lab_book_id = ? AND deleted_at IS NULL');
    $stmt->execute([$id]);
    $book = $stmt->fetch() ?: null;
    $cachedId = $id;
    if (!$book) {
        unset($_SESSION['lab_book_id']);
        $cachedId = null;
        $book = null;
    }
    return $book;
}

function lab_book_id(): int
{
    $book = require_lab_book();
    return (int) $book['lab_book_id'];
}

function require_lab_book(): array
{
    require_login();
    $book = current_lab_book();
    if (!$book) {
        redirect('books.php');
    }
    return $book;
}

function open_lab_book(int $id): void
{
    if (!lab_book_membership($id)) {
        throw new InvalidArgumentException('You need an invite to open that lab book.');
    }
    $_SESSION['lab_book_id'] = $id;
}

function close_lab_book(): void
{
    unset($_SESSION['lab_book_id']);
}

function lab_book_kinds(): array
{
    // Shelf / create order: simpler endpoint labs → common assays → kinetic/binding → growth → screens
    return [
        'protein_quant' => [
            'label' => 'Protein / biomolecule quant laboratory',
            'default_name' => 'Protein Quant Archive',
            'summary' => 'Stores standard curves and sample concentrations for Bradford, BCA, PicoGreen, and similar plate-based quantification assays.',
            'purpose' => 'Turn a colorimetric or fluorescent plate read into concentrations for unknown samples using a standard curve on the same plate.',
            'stores' => [
                'Assay kits and standard stocks (BSA, DNA ladder, and similar)',
                'Standard curves on the plate with known concentrations',
                'Unknown sample wells and technical replicates',
                'Calculated concentrations interpolated from the curve',
            ],
            'workflow' => [
                'Choose the kit and reader channel (for example Abs 595 nm for Bradford).',
                'Load standards across a concentration series and unknowns in replicate.',
                'Ingest the plate read and blank-correct raw OD or fluorescence.',
                'Fit the standard curve and report concentration for each unknown.',
            ],
            'fields' => [
                ['Kit / method', 'Bradford, BCA, PicoGreen, Quant-iT'],
                ['Standard stock', 'Known concentration and diluent'],
                ['Sample ID', 'Lysate, elution, or prep label'],
                ['Reader channel', 'Abs or fluorescence wavelength'],
                ['Curve result', 'Slope, intercept or spline, R²'],
                ['Reported value', 'Concentration with unit (µg/mL, ng/µL)'],
            ],
            'has_sample' => true,
            'has_curve_workspace' => false,
            'has_calib_workspace' => true,
            'has_hts_workspace' => false,
            'instructions' => [
                'Open Quant runs from the rail to browse plate reads, or use Record a quant run when your role allows inserts.',
                'On a run, enter blank OD, standards with known concentrations, and unknown samples; blank-correct, then store the linear curve.',
                'Use Reports for weak R² curves, runs still missing a curve, and inactive assay kits.',
                'Lab leads change collaborator roles on this Contents page. Invite adds people; Exit returns to the shelf.',
            ],
            'ui' => [
                'runs_nav' => 'Quant runs',
                'runs_singular' => 'quant run',
                'new_run' => 'Record a quant run',
                'assay_name_label' => 'Kit / method',
                'reports' => ['weak', 'missing', 'inactive'],
            ],
        ],
        'endpoint_elisa' => [
            'label' => 'Endpoint / ELISA laboratory',
            'default_name' => 'Endpoint ELISA Archive',
            'summary' => 'Stores standards, samples, blank-corrected OD or fluorescence, and calibration curves for fixed-time endpoint and ELISA plates.',
            'purpose' => 'Archive fixed-time ELISA and endpoint plates: blank-corrected OD, linear calibration, and interpolated sample concentrations.',
            'stores' => [
                'Assay plates ingested from the microplate reader',
                'Standards and unknown samples with blank-corrected OD',
                'Linear calibration curves (slope, intercept, R²)',
                'Interpolated concentrations for unknown wells',
            ],
            'workflow' => [
                'Record the plate ID, channel, blank OD, and run date.',
                'Enter standard and sample wells with raw OD.',
                'Blank-correct each well and fit a linear calibration curve.',
                'Report interpolated concentrations for unknowns.',
            ],
            'fields' => [
                ['Assay name', 'Target or kit label'],
                ['Plate / channel', 'Reader plate ID and wavelength'],
                ['Well role', 'Standard or sample'],
                ['OD raw / corrected', 'Reader value minus blank'],
                ['Curve', 'Slope, intercept, R²'],
                ['Concentration', 'Interpolated for unknowns'],
            ],
            'has_sample' => true,
            'has_curve_workspace' => false,
            'has_calib_workspace' => true,
            'has_hts_workspace' => false,
            'instructions' => [
                'Open ELISA runs from the rail to review plates, or Record an ELISA run to ingest a new reader plate.',
                'Enter plate ID, channel, blank OD, standards, and samples. Fit the calibration curve when your role allows modeling.',
                'Use Reports for weak R² curves, runs still missing a curve, and inactive assays.',
                'Manage membership on this page. Invite collaborators; Exit closes the book and returns to the shelf.',
            ],
            'ui' => [
                'runs_nav' => 'ELISA runs',
                'runs_singular' => 'ELISA run',
                'new_run' => 'Record an ELISA run',
                'assay_name_label' => 'Assay name',
                'reports' => ['weak', 'missing', 'inactive'],
            ],
        ],
        'cell_viability' => [
            'label' => 'Cell viability / cytotoxicity laboratory',
            'default_name' => 'Cell Viability Archive',
            'summary' => 'Stores viability reagents, treated cultures, percent viability versus dose, and cytotoxicity readouts from the microplate reader.',
            'purpose' => 'Track how compounds affect living cultures: percent viability or cytotoxicity versus dose for MTT, resazurin, or luminescence kits.',
            'stores' => [
                'Viability reagents (for example MTT, resazurin, or CellTiter-Glo)',
                'Treated cell cultures and compound dose series',
                'Percent viability and cytotoxicity responses',
                'Dose–viability summaries for lab meeting',
            ],
            'workflow' => [
                'Seed cultures and apply a compound dose series with vehicle controls.',
                'Add the viability reagent and read the plate at the kit endpoint.',
                'Normalize response to untreated or vehicle wells as percent viability.',
                'Summarize dose–viability curves and flag cytotoxic doses.',
            ],
            'fields' => [
                ['Culture', 'Named cell line or primary culture'],
                ['Compound / dose', 'Treatment and concentration'],
                ['Reagent', 'MTT, resazurin, CTG, LDH'],
                ['Controls', 'Vehicle and optional kill control'],
                ['Raw signal', 'Abs, fluorescence, or luminescence'],
                ['% viability', 'Normalized to control wells'],
            ],
            'has_sample' => true,
            'has_curve_workspace' => true,
            'has_calib_workspace' => false,
            'has_hts_workspace' => false,
            'instructions' => [
                'Keep Compounds and Cultures current first; every run points at those library rows.',
                'Record a run from Contents or Runs, enter the dose series and % viability points, then store a Hill fit (IC50) when allowed.',
                'Use Reports for potency order, weak fits, coverage, and inactive cultures before lab meeting.',
                'Lab leads edit roles here. Invite adds collaborators; Exit returns to the shelf without deleting data.',
            ],
            'ui' => [
                'experiments_nav' => 'Runs',
                'compounds_nav' => 'Compounds',
                'cultures_nav' => 'Cultures',
                'compound_singular' => 'compound',
                'culture_singular' => 'culture',
                'midpoint_label' => 'IC50',
                'default_assay' => 'dose-response',
                'assay_types' => ['dose-response'],
                'y_dose_response' => '% viability',
                'fit_help' => 'Hill fit on percent viability versus dose; the midpoint is reported as IC50.',
                'reports' => ['potency', 'median', 'weak', 'coverage', 'missing', 'mean', 'inactive'],
            ],
        ],
        'kinetic_assay' => [
            'label' => 'Kinetic assay laboratory',
            'default_name' => 'Kinetic Assay Log',
            'summary' => 'Compounds, cultures, microplate reads, and model fits (EC50 or Km with R²).',
            'purpose' => 'Record dose-response, enzyme kinetics, and time-course curves, then store Hill or Michaelis–Menten fits for lab meeting and modeling.',
            'stores' => [
                'Compounds and cell cultures used in the assays',
                'Dose-response, enzyme kinetics, and time-course experiments',
                'Measurement points from the microplate reader',
                'Model fits with EC50 or Km and R²',
            ],
            'workflow' => [
                'Add compounds and cultures, then record an experiment with plate and channel.',
                'Enter measurement points (dose, time, or substrate vs response).',
                'Fit a Hill or Michaelis–Menten model and store parameters with R².',
                'Use reports for potency, weak fits, coverage, and inactive cultures.',
            ],
            'fields' => [
                ['Compound / culture', 'Library entries on this lab book'],
                ['Assay type', 'Dose-response, enzyme kinetics, time course'],
                ['Plate / channel', 'Reader plate ID and wavelength'],
                ['Measurements', 'x-value and response pairs'],
                ['Model', 'Hill or Michaelis–Menten'],
                ['Fit params', 'EC50 or Km, Hill or Vmax, R²'],
            ],
            'has_sample' => true,
            'has_curve_workspace' => true,
            'has_calib_workspace' => false,
            'has_hts_workspace' => false,
            'instructions' => [
                'Add or edit Compounds and Cultures from the rail; experiments cannot be recorded without those rows.',
                'Open Experiments (or Record a run) to enter plate, channel, and measurement points for dose-response, enzyme kinetics, or time course.',
                'On an experiment page, store or replace a Hill or Michaelis–Menten fit when your role allows modeling; watch Missing fits on Contents.',
                'Reports rank potency, flag weak or missing fits, and list inactive cultures. Manage roles on this page; Exit returns to the shelf.',
            ],
            'ui' => [
                'experiments_nav' => 'Experiments',
                'compounds_nav' => 'Compounds',
                'cultures_nav' => 'Cultures',
                'compound_singular' => 'compound',
                'culture_singular' => 'culture',
                'midpoint_label' => 'EC50',
                'default_assay' => 'dose-response',
                'assay_types' => ['dose-response', 'enzyme kinetics', 'time course'],
                'y_dose_response' => '% inhibition',
                'fit_help' => 'Hill or Michaelis–Menten fits store EC50 or Km with R².',
                'reports' => ['potency', 'median', 'weak', 'coverage', 'missing', 'mean', 'inactive'],
            ],
        ],
        'binding_affinity' => [
            'label' => 'Binding / affinity plate laboratory',
            'default_name' => 'Binding Affinity Archive',
            'summary' => 'Stores competition and saturation binding plates, ligands, and IC50 or Ki-style fits from plate-based affinity assays.',
            'purpose' => 'Capture plate-based saturation and competition binding so the lab can store bound signal and IC50 or Ki-style affinity estimates.',
            'stores' => [
                'Ligands, competitors, and binding buffers',
                'Saturation and competition plate layouts',
                'Bound signal from the microplate reader',
                'IC50 / Ki-style affinity fits',
            ],
            'workflow' => [
                'Define ligand, competitor, and buffer conditions for the plate.',
                'Run saturation (ligand titration) or competition (fixed ligand, varied competitor).',
                'Read bound signal and correct for nonspecific binding when needed.',
                'Fit IC50 or convert to Ki and store the affinity result with the plate.',
            ],
            'fields' => [
                ['Ligand', 'Labeled or unlabeled probe'],
                ['Competitor', 'Test compound or cold ligand'],
                ['Format', 'Saturation or competition'],
                ['Buffer', 'Binding buffer and blockers'],
                ['Bound signal', 'Reader channel response'],
                ['Affinity', 'IC50, Ki, or Kd estimate'],
            ],
            'has_sample' => true,
            'has_curve_workspace' => true,
            'has_calib_workspace' => false,
            'has_hts_workspace' => false,
            'instructions' => [
                'Maintain Ligands and Targets in the library pages before recording a binding run.',
                'Record a dose series of bound signal, then store a Hill midpoint (IC50); note any Ki conversion in lab practice outside the fit row.',
                'Use Reports to sort affinities, catch weak fits, and see coverage across targets.',
                'Collaborator roles live on this Contents page. Invite adds people; Exit closes the volume on the shelf.',
            ],
            'ui' => [
                'experiments_nav' => 'Binding runs',
                'compounds_nav' => 'Ligands',
                'cultures_nav' => 'Targets',
                'compound_singular' => 'ligand',
                'culture_singular' => 'target',
                'midpoint_label' => 'IC50',
                'default_assay' => 'dose-response',
                'assay_types' => ['dose-response'],
                'y_dose_response' => 'Bound signal',
                'fit_help' => 'Competition or saturation series fitted with a Hill model; midpoint is IC50 (Ki noted in lab notes when converted).',
                'reports' => ['potency', 'median', 'weak', 'coverage', 'missing', 'mean', 'inactive'],
            ],
        ],
        'microbial_growth' => [
            'label' => 'Microbial growth laboratory',
            'default_name' => 'Microbial Growth Archive',
            'summary' => 'Stores cultures, media conditions, OD600 (or similar) time courses, and growth parameters such as lag, rate, and doubling time.',
            'purpose' => 'Follow microbial cultures over time: media and conditions, OD600 curves, and derived lag, growth rate, and doubling time.',
            'stores' => [
                'Strains, media, and growth conditions',
                'OD600 or similar time-course plates',
                'Growth curves from the reader',
                'Lag, growth rate, and doubling time',
            ],
            'workflow' => [
                'Register strain, media recipe, temperature, and shaking conditions.',
                'Load the plate and collect OD600 (or similar) over time.',
                'Plot the growth curve and mark lag, exponential, and stationary phases.',
                'Store growth rate and doubling time for comparison across conditions.',
            ],
            'fields' => [
                ['Strain', 'Isolate or catalog ID'],
                ['Media', 'Recipe and carbon source'],
                ['Condition', 'Temperature, shake speed, volume'],
                ['Time course', 't vs OD600 (or similar)'],
                ['Lag', 'Time before exponential growth'],
                ['Rate / doubling', 'µ and doubling time'],
            ],
            'has_sample' => true,
            'has_curve_workspace' => true,
            'has_calib_workspace' => false,
            'has_hts_workspace' => false,
            'instructions' => [
                'Register Media and Strains first; growth curves reference those library entries.',
                'Record a time-course run with OD600 (or similar) points; store a fit when the book expects a model row.',
                'Prefer Coverage, Missing, Mean, and Inactive reports for culture health rather than potency rankings.',
                'Edit membership on Contents. Invite collaborators; Exit returns to the shelf.',
            ],
            'ui' => [
                'experiments_nav' => 'Growth curves',
                'compounds_nav' => 'Media',
                'cultures_nav' => 'Strains',
                'compound_singular' => 'medium',
                'culture_singular' => 'strain',
                'midpoint_label' => 'EC50',
                'default_assay' => 'time course',
                'assay_types' => ['time course'],
                'y_dose_response' => '% inhibition',
                'y_time_course' => 'OD600',
                'x_time_course' => 'Hours',
                'fit_help' => 'Time-course OD600 curves; optional Hill midpoints when a dose series is recorded.',
                'reports' => ['coverage', 'missing', 'mean', 'inactive', 'weak'],
            ],
        ],
        'hts_screen' => [
            'label' => 'High-throughput screen laboratory',
            'default_name' => 'HTS Screen Archive',
            'summary' => 'Stores compound libraries, plate maps, control wells, hit calling, and plate quality metrics such as Z′ for high-throughput screens.',
            'purpose' => 'Organize primary screens: library plate maps, control wells, hit calls, and plate-quality metrics such as Z′ and control CV.',
            'stores' => [
                'Compound libraries and plate maps',
                'Positive and negative control wells',
                'Primary screen readouts and hit lists',
                'Plate quality metrics (Z′, CV of controls)',
            ],
            'workflow' => [
                'Import or define the library plate map and control layout.',
                'Run the primary screen and ingest reader values per well.',
                'Compute plate quality (Z′, control CV) and normalize responses.',
                'Call hits against a threshold and export the hit list for follow-up.',
            ],
            'fields' => [
                ['Library / plate', 'Source library and plate barcode'],
                ['Well map', 'Compound ID per well'],
                ['Controls', 'Positive and negative wells'],
                ['Raw / norm', 'Reader value and plate-normalized score'],
                ['Quality', 'Z′, CV of controls'],
                ['Hit call', 'Threshold and hit flag'],
            ],
            'has_sample' => true,
            'has_curve_workspace' => false,
            'has_calib_workspace' => false,
            'has_hts_workspace' => true,
            'instructions' => [
                'Open Screen plates from the rail to review barcodes, Z′, and hit counts, or Record a screen plate for a new primary plate.',
                'Enter controls and compound wells with raw and normalized values; mark hits and note plate quality (Z′, control CV).',
                'Use Reports for low Z′, high control CV, the hit list, and inactive libraries.',
                'Lab leads manage roles here. Invite adds screen staff; Exit returns to the shelf.',
            ],
            'ui' => [
                'plates_nav' => 'Screen plates',
                'new_plate' => 'Record a screen plate',
                'reports' => ['low_z', 'high_cv', 'hits', 'inactive'],
            ],
        ],
    ];
}

function lab_book_kind_enum_sql(): string
{
    $keys = array_keys(lab_book_kinds());
    return "ENUM('" . implode("','", $keys) . "')";
}

function lab_book_kind_meta(string $kind): ?array
{
    $kinds = lab_book_kinds();
    return $kinds[$kind] ?? null;
}

function lab_book_kind_label(string $kind): string
{
    $meta = lab_book_kind_meta($kind);
    return $meta['label'] ?? $kind;
}

function lab_book_summary_for(string $kind): string
{
    $meta = lab_book_kind_meta($kind);
    if (!$meta) {
        throw new InvalidArgumentException('Choose a laboratory kind.');
    }
    return $meta['summary'];
}

function lab_book_has_curve_workspace(?array $book = null): bool
{
    $book = $book ?? current_lab_book();
    if (!$book) {
        return false;
    }
    $meta = lab_book_kind_meta($book['kind']);
    return !empty($meta['has_curve_workspace']);
}

function lab_book_has_hts_workspace(?array $book = null): bool
{
    $book = $book ?? current_lab_book();
    if (!$book) {
        return false;
    }
    $meta = lab_book_kind_meta($book['kind']);
    return !empty($meta['has_hts_workspace']);
}

function lab_book_ui(?array $book = null): array
{
    $book = $book ?? current_lab_book();
    $kind = $book['kind'] ?? '';
    $meta = lab_book_kind_meta((string) $kind) ?? [];
    $defaults = [
        'experiments_nav' => 'Experiments',
        'compounds_nav' => 'Compounds',
        'cultures_nav' => 'Cultures',
        'compound_singular' => 'compound',
        'culture_singular' => 'culture',
        'midpoint_label' => 'EC50',
        'default_assay' => 'dose-response',
        'assay_types' => ['dose-response', 'enzyme kinetics', 'time course'],
        'y_dose_response' => '% inhibition',
        'y_time_course' => 'Signal',
        'x_time_course' => 'Hours',
        'fit_help' => '',
        'reports' => ['potency', 'median', 'weak', 'coverage', 'missing', 'mean', 'inactive'],
        'runs_nav' => 'Calibration runs',
        'runs_singular' => 'calibration run',
        'new_run' => 'Record a calibration run',
        'assay_name_label' => 'Assay name',
        'plates_nav' => 'Screen plates',
        'new_plate' => 'Record a screen plate',
    ];
    return array_merge($defaults, $meta['ui'] ?? []);
}

function require_curve_lab_book(): array
{
    $book = require_lab_book();
    if (!lab_book_has_curve_workspace($book)) {
        flash('Experiments, compounds, and curve reports belong to a curve-style lab book. Open one from the shelf.', 'error');
        redirect('index.php');
    }
    return $book;
}

function curve_lab_book_id(): int
{
    return (int) require_curve_lab_book()['lab_book_id'];
}

function require_hts_lab_book(): array
{
    $book = require_lab_book();
    if (!lab_book_has_hts_workspace($book)) {
        flash('Screen plates belong to an HTS Screen lab book. Open one from the shelf.', 'error');
        redirect('index.php');
    }
    return $book;
}

function hts_lab_book_id(): int
{
    return (int) require_hts_lab_book()['lab_book_id'];
}

function archive_lab_book_name(string $name, int $bookId): string
{
    $suffix = ' · removed #' . $bookId;
    $max = 120;
    if (strlen($name) + strlen($suffix) <= $max) {
        return $name . $suffix;
    }
    return substr($name, 0, $max - strlen($suffix)) . $suffix;
}

function release_soft_deleted_lab_book_name(string $name): void
{
    $name = trim($name);
    if ($name === '') {
        return;
    }
    $pdo = db();
    $stmt = $pdo->prepare('
        SELECT lab_book_id, name
        FROM lab_book
        WHERE name = ? AND deleted_at IS NOT NULL
    ');
    $stmt->execute([$name]);
    foreach ($stmt->fetchAll() as $row) {
        $archived = archive_lab_book_name($row['name'], (int) $row['lab_book_id']);
        if ($archived === $row['name']) {
            continue;
        }
        $pdo->prepare('UPDATE lab_book SET name = ? WHERE lab_book_id = ?')->execute([
            $archived,
            (int) $row['lab_book_id'],
        ]);
    }
}

function lab_book_name_is_taken(string $name, ?int $exceptBookId = null): bool
{
    $name = trim($name);
    if ($name === '') {
        return false;
    }
    if ($exceptBookId !== null && $exceptBookId > 0) {
        $stmt = db()->prepare('
            SELECT lab_book_id FROM lab_book
            WHERE name = ? AND deleted_at IS NULL AND lab_book_id <> ?
            LIMIT 1
        ');
        $stmt->execute([$name, $exceptBookId]);
    } else {
        $stmt = db()->prepare('
            SELECT lab_book_id FROM lab_book
            WHERE name = ? AND deleted_at IS NULL
            LIMIT 1
        ');
        $stmt->execute([$name]);
    }
    return (bool) $stmt->fetchColumn();
}

/** Prefer $preferred; if taken, try "preferred 2", "preferred 3", … */
function suggest_lab_book_name(string $preferred, ?int $exceptBookId = null): string
{
    $preferred = trim($preferred);
    if ($preferred === '') {
        $preferred = 'Lab Book';
    }
    if (!lab_book_name_is_taken($preferred, $exceptBookId)) {
        return $preferred;
    }
    for ($n = 2; $n <= 99; $n++) {
        $candidate = $preferred . ' ' . $n;
        if (!lab_book_name_is_taken($candidate, $exceptBookId)) {
            return $candidate;
        }
    }
    return $preferred . ' ' . substr((string) microtime(true), -5);
}

function create_lab_book(string $name, string $kind, int $creatorId, bool $withSample): array
{
    $name = trim($name);
    if ($name === '') {
        throw new InvalidArgumentException('A lab book needs a name.');
    }
    $meta = lab_book_kind_meta($kind);
    if (!$meta) {
        throw new InvalidArgumentException('Choose a laboratory kind.');
    }

    release_soft_deleted_lab_book_name($name);

    $summary = $meta['summary'];
    $seedSample = $withSample && !empty($meta['has_sample']);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('
            INSERT INTO lab_book (name, kind, summary, created_by, created_at)
            VALUES (?, ?, ?, ?, ?)
        ');
        $stmt->execute([$name, $kind, $summary, $creatorId, date('Y-m-d')]);
        $bookId = (int) $pdo->lastInsertId();
        $pdo->prepare('
            INSERT INTO lab_book_member (lab_book_id, researcher_id, role, added_by, created_at)
            VALUES (?, ?, ?, ?, ?)
        ')->execute([$bookId, $creatorId, 'lab_lead', $creatorId, date('Y-m-d H:i:s')]);
        if ($seedSample) {
            if (!empty($meta['has_curve_workspace'])) {
                if ($kind === 'kinetic_assay') {
                    seed_kinetic_lab_contents($pdo, $bookId);
                } else {
                    seed_curve_lab_contents($pdo, $bookId, $kind);
                }
            } elseif (!empty($meta['has_calib_workspace'])) {
                if ($kind === 'protein_quant') {
                    seed_protein_quant_lab_contents($pdo, $bookId);
                } else {
                    seed_calib_lab_contents($pdo, $bookId);
                }
            } elseif (!empty($meta['has_hts_workspace'])) {
                seed_hts_lab_contents($pdo, $bookId);
            }
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    $stmt = $pdo->prepare('SELECT lab_book_id, name, kind, summary, created_at FROM lab_book WHERE lab_book_id = ?');
    $stmt->execute([$bookId]);
    return $stmt->fetch();
}

function is_lab_book_creator(int $bookId, ?int $researcherId = null): bool
{
    $researcherId = $researcherId ?? (int) (current_user()['researcher_id'] ?? 0);
    if ($researcherId < 1 || $bookId < 1) {
        return false;
    }
    $stmt = db()->prepare('SELECT created_by FROM lab_book WHERE lab_book_id = ? AND deleted_at IS NULL');
    $stmt->execute([$bookId]);
    $row = $stmt->fetch();
    return $row !== false && (int) $row['created_by'] === $researcherId;
}

function rename_lab_book(int $bookId, string $name): string
{
    $name = trim($name);
    if ($name === '') {
        throw new InvalidArgumentException('A lab book needs a name.');
    }
    $nameLen = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
    if ($nameLen > 120) {
        throw new InvalidArgumentException('Keep the name to 120 characters or fewer.');
    }
    if (!is_lab_book_creator($bookId)) {
        throw new InvalidArgumentException('Only the creator can rename this lab book.');
    }

    $pdo = db();
    $stmt = $pdo->prepare('SELECT lab_book_id, name FROM lab_book WHERE lab_book_id = ? AND deleted_at IS NULL');
    $stmt->execute([$bookId]);
    $book = $stmt->fetch();
    if (!$book) {
        throw new InvalidArgumentException('That lab book was not found.');
    }

    $pdo->prepare('UPDATE lab_book SET name = ? WHERE lab_book_id = ?')->execute([$name, $bookId]);
    return $name;
}

function delete_lab_book(int $bookId): string
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT lab_book_id, name FROM lab_book WHERE lab_book_id = ? AND deleted_at IS NULL');
    $stmt->execute([$bookId]);
    $book = $stmt->fetch();
    if (!$book) {
        throw new InvalidArgumentException('That lab book was not found.');
    }

    $originalName = $book['name'];
    $archivedName = archive_lab_book_name($originalName, $bookId);
    $pdo->prepare('UPDATE lab_book SET deleted_at = ?, name = ? WHERE lab_book_id = ?')->execute([
        date('Y-m-d H:i:s'),
        $archivedName,
        $bookId,
    ]);

    if (!empty($_SESSION['lab_book_id']) && (int) $_SESSION['lab_book_id'] === $bookId) {
        close_lab_book();
    }

    $_SESSION['lab_book_undo'] = [
        'id' => $bookId,
        'name' => $originalName,
    ];
    $_SESSION['lab_book_undo_flash'] = true;

    return $originalName;
}

function undo_lab_book_delete(?int $bookId = null): string
{
    $undo = $_SESSION['lab_book_undo'] ?? null;
    if (!$undo) {
        throw new InvalidArgumentException('There is nothing to undo.');
    }
    $id = $bookId ?? (int) $undo['id'];
    if ($id !== (int) $undo['id']) {
        throw new InvalidArgumentException('That undo is no longer available.');
    }

    $pdo = db();
    $stmt = $pdo->prepare('SELECT lab_book_id, name FROM lab_book WHERE lab_book_id = ? AND deleted_at IS NOT NULL');
    $stmt->execute([$id]);
    $book = $stmt->fetch();
    if (!$book) {
        unset($_SESSION['lab_book_undo'], $_SESSION['lab_book_undo_flash']);
        throw new InvalidArgumentException('That lab book can no longer be restored.');
    }

    $restoreName = trim((string) ($undo['name'] ?? ''));
    if ($restoreName === '') {
        $restoreName = preg_replace('/ · removed #\d+$/', '', (string) $book['name']) ?: $book['name'];
    }

    $conflict = $pdo->prepare('
        SELECT lab_book_id FROM lab_book
        WHERE name = ? AND deleted_at IS NULL AND lab_book_id <> ?
        LIMIT 1
    ');
    $conflict->execute([$restoreName, $id]);
    if ($conflict->fetch()) {
        throw new InvalidArgumentException('Another lab book already uses the name "' . $restoreName . '".');
    }

    release_soft_deleted_lab_book_name($restoreName);
    $pdo->prepare('UPDATE lab_book SET deleted_at = NULL, name = ? WHERE lab_book_id = ?')->execute([
        $restoreName,
        $id,
    ]);
    unset($_SESSION['lab_book_undo'], $_SESSION['lab_book_undo_flash']);

    return $restoreName;
}

function take_lab_book_undo_for_flash(): ?array
{
    if (empty($_SESSION['lab_book_undo']) || empty($_SESSION['lab_book_undo_flash'])) {
        return null;
    }
    unset($_SESSION['lab_book_undo_flash']);
    return $_SESSION['lab_book_undo'];
}
