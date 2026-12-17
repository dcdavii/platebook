<?php

ini_set('display_errors', '1');
error_reporting(E_ALL);

session_start();

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lab_book.php';
require_once __DIR__ . '/membership.php';
require_once __DIR__ . '/calib.php';
require_once __DIR__ . '/hts.php';
require_once __DIR__ . '/layout.php';

// Shared kinetic_assay DB: ensure one sample volume per laboratory kind when missing.
seed_demo_shelf(db());


function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function redirect(string $path): void
{
    header('Location: ' . $path);
    exit;
}

function absolute_url(string $path): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443');
    $scheme = $https ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($dir === '/' || $dir === '.' || $dir === '\\') {
        $dir = '';
    }
    return $scheme . '://' . $host . $dir . '/' . ltrim($path, '/');
}

function flash(string $message, string $type = 'ok'): void
{
    // Quiet by design: the updated page state is the confirmation.
}

function take_flash(): ?array
{
    unset($_SESSION['flash']);
    return null;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = $_POST['csrf'] ?? '';
    $stored = $_SESSION['csrf'] ?? '';
    if ($stored === '' || !hash_equals($stored, $sent)) {
        http_response_code(400);
        exit('The form token did not match. Go back and submit the form again.');
    }
}

function current_user(): ?array
{
    if (empty($_SESSION['researcher_id'])) {
        return null;
    }

    static $user = false;
    if ($user !== false) {
        return $user;
    }

    $stmt = db()->prepare('
        SELECT researcher_id, name, role, username
        FROM researcher
        WHERE researcher_id = ? AND deleted_at IS NULL
    ');
    $stmt->execute([$_SESSION['researcher_id']]);
    $user = $stmt->fetch() ?: null;
    if (!$user) {
        unset($_SESSION['researcher_id']);
    }
    return $user;
}

function require_login(): void
{
    if (!current_user()) {
        redirect('login.php');
    }
}

function can(string $action, ?int $bookId = null): bool
{
    // Permissions are per lab book. When a book is open (or $bookId is passed),
    // use that membership role. Creating a book only requires a signed-in account.
    if ($action === 'create_book') {
        return current_user() !== null;
    }

    $role = current_book_role($bookId);
    if ($role === null) {
        return false;
    }

    if ($action === 'insert') {
        return in_array($role, ['student', 'technician', 'facility_operator', 'lab_lead'], true);
    }
    if ($action === 'fit') {
        return $role === 'analyst' || $role === 'lab_lead';
    }
    if ($action === 'delete') {
        return $role === 'lab_lead';
    }
    if ($action === 'invite' || $action === 'manage_members') {
        return $role === 'lab_lead';
    }
    if ($action === 'rename') {
        return $bookId !== null && is_lab_book_creator($bookId);
    }
    return false;
}

function recording_role_sql(): string
{
    return "'student','technician','facility_operator','lab_lead'";
}

/**
 * Library row edits (compound / culture): lab lead, or the researcher who added the row.
 */
function can_edit_library_row(?int $createdBy, ?int $bookId = null): bool
{
    if (can('delete', $bookId)) {
        return true;
    }
    $user = current_user();
    if (!$user || $createdBy === null || (int) $createdBy < 1) {
        return false;
    }
    return (int) $user['researcher_id'] === (int) $createdBy && can('insert', $bookId);
}

function require_can_edit_library_row(?int $createdBy, ?int $bookId = null): void
{
    require_login();
    if (!can_edit_library_row($createdBy, $bookId)) {
        http_response_code(403);
        render_header('Not allowed', '');
        echo '<p class="lede">Only a lab lead or the person who added this entry can change it.</p>';
        render_footer();
        exit;
    }
}

function require_can(string $action, ?int $bookId = null): void
{
    require_login();
    if (!can($action, $bookId)) {
        http_response_code(403);
        render_header('Not allowed', '');
        echo '<p class="lede">Your role does not include this action.</p>';
        render_footer();
        exit;
    }
}

function lab_book_roles(): array
{
    return [
        'viewer' => [
            'label' => 'Viewer',
            'summary' => 'Reads that lab book’s runs and reports.',
        ],
        'student' => [
            'label' => 'Student',
            'summary' => 'Records into that lab book. Cannot fit, invite, or delete.',
        ],
        'technician' => [
            'label' => 'Technician',
            'summary' => 'Records runs and materials for that lab book.',
        ],
        'facility_operator' => [
            'label' => 'Facility operator',
            'summary' => 'Records plates from the shared reader into that lab book.',
        ],
        'analyst' => [
            'label' => 'Analyst',
            'summary' => 'Stores or replaces fits for that lab book.',
        ],
        'lab_lead' => [
            'label' => 'Lab lead',
            'summary' => 'Full access on that lab book, including invites, member roles, and delete.',
        ],
    ];
}

function role_label(string $role): string
{
    return lab_book_roles()[$role]['label'] ?? $role;
}

function role_sort_sql(string $alias = 'r'): string
{
    $col = $alias === '' ? 'role' : $alias . '.role';
    return "CASE {$col}"
        . " WHEN 'lab_lead' THEN 0"
        . " WHEN 'analyst' THEN 1"
        . " WHEN 'technician' THEN 2"
        . " WHEN 'facility_operator' THEN 3"
        . " WHEN 'student' THEN 4"
        . " WHEN 'viewer' THEN 5"
        . " ELSE 6 END";
}

function assay_label(string $assay): string
{
    $labels = [
        'dose-response' => 'Dose-response',
        'enzyme kinetics' => 'Enzyme kinetics',
        'time course' => 'Time course',
    ];
    return $labels[$assay] ?? $assay;
}

function model_label(string $name): string
{
    return $name === 'Michaelis-Menten' ? 'Michaelis–Menten' : $name;
}

function format_num($value): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    $formatted = rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    return $formatted === '' ? '0' : $formatted;
}

function format_date(?string $iso): string
{
    if ($iso === null || $iso === '') {
        return '—';
    }
    $timestamp = strtotime($iso);
    return $timestamp ? date('j M Y', $timestamp) : $iso;
}

function x_label(string $assay, ?array $book = null): string
{
    $ui = lab_book_ui($book);
    if ($assay === 'time course') {
        return (string) ($ui['x_time_course'] ?? 'Hours');
    }
    if ($assay === 'enzyme kinetics') {
        return 'Substrate (µM)';
    }
    return 'Dose (µM)';
}

function y_label(string $assay, ?array $book = null): string
{
    $ui = lab_book_ui($book);
    if ($assay === 'enzyme kinetics') {
        return 'Velocity (nmol/min/mg)';
    }
    if ($assay === 'time course') {
        return (string) ($ui['y_time_course'] ?? 'Signal');
    }
    return (string) ($ui['y_dose_response'] ?? '% inhibition');
}

function midpoint_label(?array $book = null): string
{
    return (string) (lab_book_ui($book)['midpoint_label'] ?? 'EC50');
}

function param_labels(string $model, ?array $book = null): array
{
    if ($model === 'Michaelis-Menten') {
        return ['Km (µM)', 'Vmax (nmol/min/mg)'];
    }
    $mid = midpoint_label($book);
    return [$mid . ' (µM)', 'Hill coefficient'];
}

function predict_response(string $model, float $x, float $mid, float $slopeOrVmax, ?float $low, ?float $high): float
{
    if ($model === 'Michaelis-Menten') {
        return $slopeOrVmax * $x / ($mid + $x);
    }
    if ($x <= 0) {
        return (float) $low;
    }
    return $low + ($high - $low) / (1 + ($mid / $x) ** $slopeOrVmax);
}

function simulate_plate(string $assay): array
{
    $scatter = function (float $scale): float {
        return random_int(-1000, 1000) / 1000 * $scale;
    };
    $logUniform = function (float $min, float $max): float {
        $unit = random_int(0, 1000000) / 1000000;
        return exp(log($min) + (log($max) - log($min)) * $unit);
    };
    $text = function (float $number): string {
        $rendered = number_format($number, 2, '.', '');
        $rendered = rtrim(rtrim($rendered, '0'), '.');
        return $rendered === '' ? '0' : $rendered;
    };

    if ($assay === 'enzyme kinetics') {
        $km = $logUniform(2000, 20000);
        $vmax = random_int(20, 80);
        $doses = [1000, 2000, 4000, 8000, 16000, 32000];
        $xs = [];
        $ys = [];
        foreach ($doses as $dose) {
            $velocity = predict_response('Michaelis-Menten', (float) $dose, $km, (float) $vmax, null, null);
            $xs[] = $text((float) $dose);
            $ys[] = $text(max(0, $velocity + $scatter(1.5)));
        }
        $meta = reader_ingest_meta(reader_channel_for_assay($assay));
        return [
            'x' => $xs,
            'y' => $ys,
            'plate_id' => $meta['plate_id'],
            'reader_channel' => $meta['reader_channel'],
            'read_at' => $meta['read_at'],
            'note' => 'Read from the microplate reader on plate ' . $meta['plate_id'] . ' (' . $meta['reader_channel'] . ') at ' . $meta['read_at'] . '. The true Km is not shown. It can be stored as a fit after the experiment is saved.',
        ];
    }

    if ($assay === 'time course') {
        $rate = $logUniform(0.08, 0.35);
        $hours = [0, 2, 4, 8, 12, 24];
        $xs = [];
        $ys = [];
        foreach ($hours as $hour) {
            $signal = 4 + 88 * (1 - exp(-$rate * $hour));
            $xs[] = $text((float) $hour);
            $ys[] = $text(max(0, $signal + $scatter(3)));
        }
        $meta = reader_ingest_meta(reader_channel_for_assay($assay));
        return [
            'x' => $xs,
            'y' => $ys,
            'plate_id' => $meta['plate_id'],
            'reader_channel' => $meta['reader_channel'],
            'read_at' => $meta['read_at'],
            'note' => 'Read from the microplate reader on plate ' . $meta['plate_id'] . ' (' . $meta['reader_channel'] . ') at ' . $meta['read_at'] . '. A time course stores measurements and has no EC50.',
        ];
    }

    $ec50 = $logUniform(0.05, 300);
    $hill = random_int(80, 220) / 100;
    $doses = [0.01, 0.1, 1, 10, 100, 1000];
    $xs = [];
    $ys = [];
    foreach ($doses as $dose) {
        $response = predict_response('Hill', (float) $dose, $ec50, $hill, 8, 100);
        $xs[] = $text((float) $dose);
        $ys[] = $text(max(0, min(110, $response + $scatter(4))));
    }
    $meta = reader_ingest_meta(reader_channel_for_assay($assay));
    return [
        'x' => $xs,
        'y' => $ys,
        'plate_id' => $meta['plate_id'],
        'reader_channel' => $meta['reader_channel'],
        'read_at' => $meta['read_at'],
        'note' => 'Read from the microplate reader on plate ' . $meta['plate_id'] . ' (' . $meta['reader_channel'] . ') at ' . $meta['read_at'] . '. The true EC50 is not shown. An analyst can estimate it after the experiment is saved.',
    ];
}

function coefficient_of_determination(array $points, string $model, float $mid, float $slopeOrVmax, ?float $low, ?float $high): float
{
    $pairs = [];
    foreach ($points as $point) {
        if (is_array($point) && array_key_exists('x_value', $point)) {
            $pairs[] = [(float) $point['x_value'], (float) $point['response']];
        } else {
            $pairs[] = [(float) $point[0], (float) $point[1]];
        }
    }
    $count = count($pairs);
    if ($count === 0) {
        return 0.0;
    }
    $mean = 0.0;
    foreach ($pairs as $pair) {
        $mean += $pair[1];
    }
    $mean /= $count;
    $total = 0.0;
    $residual = 0.0;
    foreach ($pairs as $pair) {
        $predicted = predict_response($model, $pair[0], $mid, $slopeOrVmax, $low, $high);
        $total += ($pair[1] - $mean) ** 2;
        $residual += ($pair[1] - $predicted) ** 2;
    }
    if ($total == 0.0) {
        return $residual == 0.0 ? 1.0 : 0.0;
    }
    return 1 - $residual / $total;
}

function round_estimate(float $value): float
{
    if ($value == 0.0) {
        return 0.0;
    }
    $decimals = max(0, 3 - (int) floor(log10(abs($value))));
    return round($value, $decimals);
}

function estimate_hill(array $points): ?array
{
    $pairs = [];
    foreach ($points as $point) {
        $x = (float) $point['x_value'];
        if ($x <= 0) {
            continue;
        }
        $pairs[] = ['x_value' => $x, 'response' => (float) $point['response']];
    }
    if (count($pairs) < 4) {
        return null;
    }

    $responses = array_map(fn($point) => $point['response'], $pairs);
    $doses = array_map(fn($point) => $point['x_value'], $pairs);
    $lowCandidates = array_values(array_unique([min($responses), 8.0]));
    $highCandidates = array_values(array_unique([max($responses), 100.0]));
    $hillCandidates = [0.5, 0.7, 0.8, 0.9, 1.0, 1.1, 1.2, 1.3, 1.4, 1.5, 1.6, 1.8, 2.0, 2.5, 3.0];
    $logMin = log10(min($doses));
    $logMax = log10(max($doses));
    $best = null;
    $bestScore = -INF;

    $score = function (float $low, float $high, float $ec50, float $hill) use ($pairs, &$best, &$bestScore) {
        if ($high <= $low || $ec50 <= 0 || $hill <= 0) {
            return;
        }
        $r2 = coefficient_of_determination($pairs, 'Hill', $ec50, $hill, $low, $high);
        if ($r2 > $bestScore) {
            $bestScore = $r2;
            $best = ['low' => $low, 'high' => $high, 'ec50' => $ec50, 'hill' => $hill, 'r_squared' => $r2];
        }
    };

    foreach ($lowCandidates as $low) {
        foreach ($highCandidates as $high) {
            for ($i = 0; $i < 40; $i++) {
                $ec50 = 10 ** ($logMin + ($logMax - $logMin) * $i / 39);
                foreach ($hillCandidates as $hill) {
                    $score($low, $high, $ec50, $hill);
                }
            }
        }
    }
    if (!$best) {
        return null;
    }

    for ($i = -12; $i <= 12; $i++) {
        $ec50 = $best['ec50'] * (10 ** ($i / 80));
        for ($step = -6; $step <= 6; $step++) {
            $score($best['low'], $best['high'], $ec50, $best['hill'] + $step * 0.05);
        }
    }

    return [
        'ec50' => round_estimate($best['ec50']),
        'hill' => round($best['hill'], 2),
        'low' => round($best['low'], 2),
        'high' => round($best['high'], 2),
        'r_squared' => min(1, round($best['r_squared'], 4)),
    ];
}

function bar_chart(string $title, string $caption, array $rows, string $tone = 'teal'): string
{
    $clean = [];
    $max = 0.0;
    foreach ($rows as $row) {
        if (!isset($row['value']) || $row['value'] === null || $row['value'] === '') {
            continue;
        }
        $value = (float) $row['value'];
        $clean[] = [
            'label' => (string) $row['label'],
            'value' => $value,
            'display' => $row['display'] ?? format_num($value),
        ];
        $max = max($max, $value);
    }
    if (!$clean || $max <= 0) {
        return '';
    }

    $toneClass = $tone === 'copper' ? ' copper' : '';
    $html = '<section class="chart"><h2>' . h($title) . '</h2><div class="bars">';
    foreach ($clean as $row) {
        $width = max(4, (int) round(($row['value'] / $max) * 100));
        $html .= '<div class="bar-row"><span>' . h($row['label']) . '</span>';
        $html .= '<div class="bar-track"><div class="bar-fill' . $toneClass . '" style="width: ' . $width . '%"></div></div>';
        $html .= '<span>' . h((string) $row['display']) . '</span></div>';
    }
    $html .= '</div><p class="caption">' . h($caption) . '</p></section>';
    return $html;
}

function chart_pair(string $first, string $second): string
{
    if ($first === '' && $second === '') {
        return '';
    }
    return '<div class="chart-pair">' . $first . $second . '</div>';
}

/**
 * One chart block with three columns: label, metric A, metric B.
 *
 * @param list<array{label: string, a: float|int|string, b: float|int|string, a_display?: string, b_display?: string}> $rows
 */
function dual_metric_chart(
    string $title,
    string $caption,
    array $rows,
    string $aHeading,
    string $bHeading,
    bool $showBarA = true,
    bool $showBarB = true
): string {
    $clean = [];
    $maxA = 0.0;
    $maxB = 0.0;
    foreach ($rows as $row) {
        if (!isset($row['label'], $row['a'], $row['b'])) {
            continue;
        }
        $a = (float) $row['a'];
        $b = (float) $row['b'];
        $clean[] = [
            'label' => (string) $row['label'],
            'a' => $a,
            'b' => $b,
            'a_display' => (string) ($row['a_display'] ?? format_num($a)),
            'b_display' => (string) ($row['b_display'] ?? format_num($b)),
        ];
        $maxA = max($maxA, $a);
        $maxB = max($maxB, $b);
    }
    if (!$clean || ($maxA <= 0 && $maxB <= 0)) {
        return '';
    }

    $metricHtml = static function (float $value, float $max, string $display, bool $showBar, string $tone) {
        $html = '<div class="tri-metric' . ($showBar ? '' : ' is-value-only') . '">';
        if ($showBar) {
            $width = $max > 0 ? max(4, (int) round(($value / $max) * 100)) : 0;
            $html .= '<div class="bar-track"><div class="bar-fill' . ($tone === 'copper' ? ' copper' : '') . '" style="width: ' . $width . '%"></div></div>';
        }
        $html .= '<em>' . h($display) . '</em></div>';
        return $html;
    };

    $html = '<section class="chart chart-tri">';
    $html .= '<h2>' . h($title) . '</h2>';
    $html .= '<div class="bars bars-tri">';
    $html .= '<div class="bar-row-tri is-head"><span></span><span>' . h($aHeading) . '</span><span>' . h($bHeading) . '</span></div>';
    foreach ($clean as $row) {
        $html .= '<div class="bar-row-tri">';
        $html .= '<span class="tri-label">' . h($row['label']) . '</span>';
        $html .= $metricHtml($row['a'], $maxA, $row['a_display'], $showBarA, 'teal');
        $html .= $metricHtml($row['b'], $maxB, $row['b_display'], $showBarB, 'copper');
        $html .= '</div>';
    }
    $html .= '</div><p class="caption">' . h($caption) . '</p></section>';
    return $html;
}

/**
 * Compact experiment list: No. / Date / Compound, with hover details.
 *
 * @param list<array<string, mixed>> $rows
 */
function experiment_fit_short_label(?string $modelName, bool $hasFit): string
{
    if (!$hasFit) {
        return 'N/A';
    }
    if ($modelName === 'Michaelis-Menten') {
        return 'MM';
    }
    if ($modelName === 'Hill') {
        return 'Hill';
    }
    return model_label((string) $modelName);
}

function render_experiments_list(array $rows, string $emptyMessage = 'No experiments match these filters.', array $options = []): void
{
    $allowRemove = !empty($options['allow_remove']);
    $return = $options['return'] ?? [];
    $turn = (string) ($options['turn'] ?? '');
    $turnAttr = ($turn === 'back' || $turn === 'forward' || $turn === 'none')
        ? ' data-turn="' . h($turn) . '"'
        : '';
    $role = current_book_role();
    $me = (int) (current_user()['researcher_id'] ?? 0);
    $showRemoveCol = false;
    if ($allowRemove) {
        if ($role === 'lab_lead') {
            $showRemoveCol = $rows !== [];
        } else {
            foreach ($rows as $row) {
                if ((int) ($row['technician_id'] ?? 0) === $me) {
                    $showRemoveCol = true;
                    break;
                }
            }
        }
    }
    $colspan = $showRemoveCol ? 5 : 4;

    echo '<div class="table-wrap experiments-list' . ($showRemoveCol ? ' has-remove' : '') . '"><table class="data"><thead><tr>';
    echo '<th>No.</th><th>Date</th><th>Compound</th><th>Fit</th>';
    if ($showRemoveCol) {
        echo '<th class="researchers-actions-col"><span class="sr-only">Remove</span></th>';
    }
    echo '</tr></thead><tbody>';
    if (!$rows) {
        echo '<tr><td colspan="' . $colspan . '">' . h($emptyMessage) . '</td></tr>';
        echo '</tbody></table></div>';
        return;
    }
    foreach ($rows as $row) {
        $hasFit = !empty($row['fit_id'])
            || (!empty($row['model_name']) && array_key_exists('r_squared', $row) && $row['r_squared'] !== null);
        $assay = (string) ($row['assay_type'] ?? '');
        $paramLabel = $assay === 'enzyme kinetics' ? 'Km' : midpoint_label();
        $compound = (string) ($row['compound_name'] ?? '—');
        $id = (int) ($row['experiment_id'] ?? 0);
        $fitLabel = experiment_fit_short_label(isset($row['model_name']) ? (string) $row['model_name'] : null, $hasFit);
        $fitFull = $hasFit ? model_label((string) $row['model_name']) : 'N/A';
        $canRemoveRow = $allowRemove && (
            $role === 'lab_lead'
            || ((int) ($row['technician_id'] ?? 0) === $me)
        );
        $peekUi = lab_book_ui();
        echo '<tr class="exp-row is-click-row' . ($hasFit ? '' : ' is-missing-fit') . '" data-href="experiment.php?id=' . $id . '">';
        echo '<td class="exp-no">';
        echo '<a class="exp-row-link row-stretch-link" href="experiment.php?id=' . $id . '"' . $turnAttr . '>' . $id . '</a>';
        echo '<div class="exp-card" role="tooltip">';
        echo '<p class="exp-card-title">#' . $id . ' · ' . h($compound) . '</p>';
        echo '<dl class="exp-card-meta">';
        echo '<div><dt>Date</dt><dd>' . h(format_date($row['experiment_date'] ?? null)) . '</dd></div>';
        if (!empty($row['cell_line_name'])) {
            echo '<div><dt>' . h(ucfirst($peekUi['culture_singular'])) . '</dt><dd>' . h((string) $row['cell_line_name']) . '</dd></div>';
        }
        if ($assay !== '') {
            echo '<div><dt>Assay</dt><dd>' . h(assay_label($assay)) . '</dd></div>';
        }
        if (!empty($row['plate_id'])) {
            echo '<div><dt>Plate</dt><dd>' . h((string) $row['plate_id']) . '</dd></div>';
        }
        if (!empty($row['reader_channel'])) {
            echo '<div><dt>Channel</dt><dd>' . h((string) $row['reader_channel']) . '</dd></div>';
        }
        if (!empty($row['technician_name'])) {
            echo '<div><dt>Technician</dt><dd>' . h((string) $row['technician_name']) . '</dd></div>';
        }
        if (!empty($row['enzyme_name'])) {
            echo '<div><dt>Enzyme</dt><dd>' . h((string) $row['enzyme_name']) . '</dd></div>';
        }
        if (isset($row['temperature']) && $row['temperature'] !== null && $row['temperature'] !== '') {
            echo '<div><dt>Temp</dt><dd>' . h(format_num($row['temperature'])) . ' °C</dd></div>';
        }
        if (array_key_exists('point_count', $row)) {
            echo '<div><dt>Points</dt><dd>' . (int) $row['point_count'] . '</dd></div>';
        }
        echo '<div><dt>Fit</dt><dd>' . h($fitFull) . '</dd></div>';
        if ($hasFit) {
            if (array_key_exists('ec50_or_km', $row) && $row['ec50_or_km'] !== null && $row['ec50_or_km'] !== '') {
                echo '<div><dt>' . h($paramLabel) . '</dt><dd>' . h(format_num($row['ec50_or_km'])) . '</dd></div>';
            }
            if (array_key_exists('r_squared', $row) && $row['r_squared'] !== null && $row['r_squared'] !== '') {
                echo '<div><dt>R²</dt><dd>' . h(format_num($row['r_squared'])) . '</dd></div>';
            }
            if (!empty($row['modeler_name'])) {
                echo '<div><dt>Analyst</dt><dd>' . h((string) $row['modeler_name']) . '</dd></div>';
            }
        }
        echo '</dl></div></td>';
        echo '<td>' . h(format_date($row['experiment_date'] ?? null)) . '</td>';
        echo '<td>' . h($compound) . '</td>';
        echo '<td class="exp-fit">' . h($fitLabel) . '</td>';
        if ($showRemoveCol) {
            echo '<td class="researchers-actions-col">';
            if ($canRemoveRow) {
                echo '<form method="post" action="experiments.php" class="inline-form" onsubmit="return confirm(\'Delete experiment ' . $id . ', including its measurements and fit?\');">';
                echo csrf_field();
                echo '<input type="hidden" name="experiment_id" value="' . $id . '">';
                echo '<input type="hidden" name="return_assay_type" value="' . h((string) ($return['assay_type'] ?? '')) . '">';
                echo '<input type="hidden" name="return_fit_status" value="' . h((string) ($return['fit_status'] ?? '')) . '">';
                echo '<input type="hidden" name="return_sort" value="' . h((string) ($return['sort'] ?? '')) . '">';
                echo '<button class="button danger small" type="submit" name="delete_experiment" value="1">Remove</button>';
                echo '</form>';
            }
            echo '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

/**
 * @param array{kind?:string,meter?:float|null,meter_label?:string,scan?:bool}|null $opts
 */
function reader_strip_html(?string $plateId, ?string $channel, ?string $extra = null, ?array $opts = null): string
{
    $parts = [];
    if (is_string($plateId) && $plateId !== '') {
        $parts[] = 'Plate ' . h($plateId);
    }
    if (is_string($channel) && $channel !== '') {
        $parts[] = 'Channel ' . h($channel);
    }
    if (is_string($extra) && $extra !== '') {
        $parts[] = h($extra);
    }
    if (!$parts) {
        return '';
    }
    $kind = preg_replace('/[^a-z0-9_]/', '', (string) ($opts['kind'] ?? (current_lab_book()['kind'] ?? 'kinetic_assay'))) ?: 'kinetic_assay';
    $meter = $opts['meter'] ?? null;
    $meterLabel = (string) ($opts['meter_label'] ?? 'Signal');
    $scan = !array_key_exists('scan', $opts ?? []) || !empty($opts['scan']);
    $html = '<div class="reader-bezel kind-' . h($kind) . ($scan ? ' is-scanning' : '') . '" data-reader-bezel>';
    $html .= '<p class="reader-strip">' . implode(' · ', $parts) . '</p>';
    if ($meter !== null && is_numeric($meter)) {
        $pct = max(0, min(100, (float) $meter * 100));
        $html .= '<div class="phosphor-meter" style="--meter:' . h((string) round($pct, 1)) . '%" title="' . h($meterLabel) . '">';
        $html .= '<span class="phosphor-meter-label">' . h($meterLabel) . '</span>';
        $html .= '<span class="phosphor-meter-track" aria-hidden="true"><i style="width:' . h((string) round($pct, 1)) . '%"></i></span>';
        $html .= '<span class="phosphor-meter-value">' . h(format_num((float) $meter)) . '</span>';
        $html .= '</div>';
    }
    if ($scan) {
        $html .= '<span class="reader-scan" aria-hidden="true"></span>';
    }
    $html .= '</div>';
    return $html;
}

function render_calib_plate_map(array $wells): void
{
    if (!$wells) {
        return;
    }
    echo '<div class="plate-map" data-plate-map>';
    echo '<div class="plate-map-grid">';
    foreach ($wells as $i => $well) {
        $role = (string) ($well['well_role'] ?? 'sample');
        if ($role !== 'standard' && $role !== 'sample') {
            $role = 'sample';
        }
        $label = (string) ($well['label'] ?? '');
        $od = array_key_exists('od_corrected', $well) && $well['od_corrected'] !== null
            ? format_num($well['od_corrected'])
            : '—';
        $raw = array_key_exists('od_raw', $well) && $well['od_raw'] !== null
            ? format_num($well['od_raw'])
            : '—';
        $conc = array_key_exists('concentration', $well) && $well['concentration'] !== null
            ? format_num($well['concentration'])
            : '—';
        $title = trim(($label !== '' ? $label . ' · ' : '') . $role . ' · OD ' . $od);
        $short = $label !== '' ? $label : strtoupper(substr($role, 0, 1));
        echo '<button type="button" class="plate-well role-' . h($role) . '"';
        echo ' data-role="' . h($role) . '"';
        echo ' data-label="' . h($label !== '' ? $label : $role) . '"';
        echo ' data-od="' . h($od) . '"';
        echo ' data-raw="' . h($raw) . '"';
        echo ' data-conc="' . h($conc) . '"';
        echo ' data-index="' . (int) $i . '"';
        echo ' title="' . h($title) . '"';
        echo ' aria-label="' . h($title) . '">';
        echo '<em>' . h($short) . '</em>';
        echo '</button>';
    }
    echo '</div>';
    echo '<aside class="well-focus" data-well-focus hidden>';
    echo '<p class="well-focus-title">Well focus</p>';
    echo '<dl class="well-focus-meta">';
    echo '<div><dt>Label</dt><dd data-f="label">—</dd></div>';
    echo '<div><dt>Role</dt><dd data-f="role">—</dd></div>';
    echo '<div><dt>Conc.</dt><dd data-f="conc">—</dd></div>';
    echo '<div><dt>OD raw</dt><dd data-f="raw">—</dd></div>';
    echo '<div><dt>OD corr.</dt><dd data-f="od">—</dd></div>';
    echo '</dl></aside>';
    echo '<ul class="plate-map-key">';
    echo '<li><i class="plate-swatch role-standard" aria-hidden="true"></i> Standard</li>';
    echo '<li><i class="plate-swatch role-sample" aria-hidden="true"></i> Sample</li>';
    echo '</ul></div>';
}

function render_hts_plate_map(array $wells): void
{
    if (!$wells) {
        return;
    }
    echo '<div class="plate-map plate-map-hts" data-plate-map>';
    echo '<div class="plate-map-grid">';
    foreach ($wells as $i => $well) {
        $role = (string) ($well['well_role'] ?? 'compound');
        $coord = (string) ($well['well_coord'] ?? '');
        $label = (string) ($well['compound_label'] ?? '');
        $raw = $well['raw_value'] !== null ? format_num($well['raw_value']) : '—';
        $norm = $well['norm_value'] !== null ? format_num($well['norm_value']) : '—';
        $hit = (int) ($well['is_hit'] ?? 0) === 1 ? '1' : '0';
        $roleClass = $role === 'pos' || $role === 'neg' ? $role : ($hit === '1' ? 'hit' : 'compound');
        $title = trim($coord . ' · ' . $role . ($label !== '' ? ' · ' . $label : '') . ' · raw ' . $raw);
        echo '<button type="button" class="plate-well role-' . h($roleClass) . ($hit === '1' ? ' is-hit' : '') . '"';
        echo ' data-role="' . h($role) . '"';
        echo ' data-label="' . h($label !== '' ? $label : $coord) . '"';
        echo ' data-coord="' . h($coord) . '"';
        echo ' data-raw="' . h($raw) . '"';
        echo ' data-norm="' . h($norm) . '"';
        echo ' data-hit="' . $hit . '"';
        echo ' data-index="' . (int) $i . '"';
        echo ' title="' . h($title) . '"';
        echo ' aria-label="' . h($title) . '">';
        echo '<em>' . h($coord !== '' ? $coord : strtoupper(substr($role, 0, 1))) . '</em>';
        echo '</button>';
    }
    echo '</div>';
    echo '<aside class="well-focus" data-well-focus hidden>';
    echo '<p class="well-focus-title">Well focus</p>';
    echo '<dl class="well-focus-meta">';
    echo '<div><dt>Well</dt><dd data-f="coord">—</dd></div>';
    echo '<div><dt>Role</dt><dd data-f="role">—</dd></div>';
    echo '<div><dt>Label</dt><dd data-f="label">—</dd></div>';
    echo '<div><dt>Raw</dt><dd data-f="raw">—</dd></div>';
    echo '<div><dt>Norm</dt><dd data-f="norm">—</dd></div>';
    echo '<div><dt>Hit</dt><dd data-f="hit">—</dd></div>';
    echo '</dl></aside>';
    echo '<ul class="plate-map-key">';
    echo '<li><i class="plate-swatch role-pos" aria-hidden="true"></i> Positive</li>';
    echo '<li><i class="plate-swatch role-neg" aria-hidden="true"></i> Negative</li>';
    echo '<li><i class="plate-swatch role-compound" aria-hidden="true"></i> Compound</li>';
    echo '<li><i class="plate-swatch role-hit" aria-hidden="true"></i> Hit</li>';
    echo '</ul></div>';
}

function curve_svg(array $points, string $xTitle, string $yTitle, ?array $fit = null): string
{
    if (count($points) < 2) {
        return '';
    }

    usort($points, function ($a, $b) {
        return $a['x_value'] <=> $b['x_value'];
    });

    $rawX = array_map(fn($point) => (float) $point['x_value'], $points);
    $rawY = array_map(fn($point) => (float) $point['response'], $points);
    $useLog = count(array_filter($rawX, fn($x) => $x > 0)) === count($rawX);
    $project = function ($x) use ($useLog) {
        return $useLog ? log10($x) : $x;
    };

    $model = [];
    if ($fit && in_array($fit['model_name'], ['Hill', 'Michaelis-Menten'], true)) {
        $low = $fit['response_low'] === null ? null : (float) $fit['response_low'];
        $high = $fit['response_high'] === null ? null : (float) $fit['response_high'];
        $xStart = min($rawX);
        $xEnd = max($rawX);
        for ($i = 0; $i < 80; $i++) {
            $t = $i / 79;
            if ($useLog) {
                $x = 10 ** (log10($xStart) + (log10($xEnd) - log10($xStart)) * $t);
            } else {
                $x = $xStart + ($xEnd - $xStart) * $t;
            }
            $model[] = [$x, predict_response($fit['model_name'], $x, (float) $fit['ec50_or_km'], (float) $fit['hill_or_vmax'], $low, $high)];
        }
    }

    $xs = array_map($project, $rawX);
    $minX = min($xs);
    $maxX = max($xs);
    $ys = $rawY;
    foreach ($model as $sample) {
        $ys[] = $sample[1];
    }
    $minY = min($ys);
    $maxY = max($ys);
    if ($maxX === $minX) {
        $maxX += 1;
    }
    if ($maxY === $minY) {
        $minY -= 1;
        $maxY += 1;
    }

    $width = 640;
    $height = 210;
    $left = 48;
    $right = 14;
    $top = 14;
    $bottom = 36;
    $innerW = $width - $left - $right;
    $innerH = $height - $top - $bottom;
    $paper = '#f7f0e4';
    $hair = '#d7c8b4';
    $ink = '#1a1410';
    $muted = '#6b5a48';
    $point = '#3a5470';
    $fitStroke = '#8a7348';
    $mark = '#a06038';

    $place = function ($x, $y) use ($project, $minX, $maxX, $minY, $maxY, $left, $top, $innerW, $innerH) {
        return [
            round($left + (($project($x) - $minX) / ($maxX - $minX)) * $innerW, 1),
            round($top + (1 - (($y - $minY) / ($maxY - $minY))) * $innerH, 1),
        ];
    };

    $coords = [];
    foreach ($rawX as $i => $x) {
        $coords[] = $place($x, $rawY[$i]);
    }

    $svg = '<svg class="curve" viewBox="0 0 ' . $width . ' ' . $height . '" role="img">';
    $svg .= '<title>' . h($yTitle) . ' against ' . h($xTitle) . '</title>';
    $svg .= '<rect x="0" y="0" width="' . $width . '" height="' . $height . '" fill="' . $paper . '"></rect>';

    for ($step = 0; $step <= 4; $step++) {
        $y = round($top + ($innerH * $step / 4), 1);
        $svg .= '<line x1="' . $left . '" y1="' . $y . '" x2="' . ($width - $right) . '" y2="' . $y . '" stroke="' . $hair . '"></line>';
    }
    $svg .= '<line x1="' . $left . '" y1="' . $top . '" x2="' . $left . '" y2="' . ($top + $innerH) . '" stroke="' . $hair . '"></line>';
    $svg .= '<line x1="' . $left . '" y1="' . ($top + $innerH) . '" x2="' . ($width - $right) . '" y2="' . ($top + $innerH) . '" stroke="' . $hair . '"></line>';

    if ($model) {
        $fitLine = implode(' ', array_map(fn($sample) => implode(',', $place($sample[0], $sample[1])), $model));
        $svg .= '<polyline class="fit-line" points="' . $fitLine . '" fill="none" stroke="' . $fitStroke . '" stroke-width="2.2"></polyline>';
    } else {
        $pointLine = implode(' ', array_map(fn($pair) => implode(',', $place($pair[0], $pair[1])), array_map(null, $rawX, $rawY)));
        $svg .= '<polyline class="fit-line" points="' . $pointLine . '" fill="none" stroke="' . $point . '" stroke-width="1.8"></polyline>';
    }
    foreach ($coords as $pair) {
        $svg .= '<circle cx="' . $pair[0] . '" cy="' . $pair[1] . '" r="3.8" fill="' . $point . '" stroke="' . $paper . '" stroke-width="1.2"></circle>';
    }

    if ($fit && $model) {
        $mid = (float) $fit['ec50_or_km'];
        if ($fit['model_name'] === 'Hill' && $fit['response_low'] !== null && $fit['response_high'] !== null) {
            $halfY = ((float) $fit['response_low'] + (float) $fit['response_high']) / 2;
            $halfLabel = midpoint_label();
        } elseif ($fit['model_name'] === 'Michaelis-Menten') {
            $halfY = (float) $fit['hill_or_vmax'] / 2;
            $halfLabel = 'Km';
        } else {
            $halfY = null;
        }
        if ($halfY !== null && $mid >= min($rawX) && $mid <= max($rawX)) {
            $at = $place($mid, $halfY);
            $svg .= '<line class="guide" x1="' . $left . '" y1="' . $at[1] . '" x2="' . $at[0] . '" y2="' . $at[1] . '" stroke="' . $mark . '" stroke-dasharray="3 3"></line>';
            $svg .= '<line class="guide" x1="' . $at[0] . '" y1="' . ($top + $innerH) . '" x2="' . $at[0] . '" y2="' . $at[1] . '" stroke="' . $mark . '" stroke-dasharray="3 3"></line>';
            $svg .= '<circle class="halfway-mark" cx="' . $at[0] . '" cy="' . $at[1] . '" r="4.5" fill="' . $paper . '" stroke="' . $fitStroke . '" stroke-width="1.8"></circle>';
            $labelX = $at[0] + 8;
            $anchor = 'start';
            if ($at[0] > $left + $innerW * 0.62) {
                $labelX = $at[0] - 8;
                $anchor = 'end';
            }
            $labelY = $at[1] - 8;
            if ($labelY < $top + 12) {
                $labelY = $at[1] + 14;
            }
            $svg .= '<text x="' . $labelX . '" y="' . $labelY . '" fill="' . $fitStroke . '" font-size="11" font-family="IBM Plex Mono, monospace" text-anchor="' . $anchor . '">' . h($halfLabel) . '</text>';
        }
    }

    $svg .= '<text x="' . ($left - 8) . '" y="' . ($top + 4) . '" fill="' . $muted . '" font-size="10" font-family="IBM Plex Mono, monospace" text-anchor="end">' . h(format_num($maxY)) . '</text>';
    $svg .= '<text x="' . ($left - 8) . '" y="' . ($top + $innerH + 4) . '" fill="' . $muted . '" font-size="10" font-family="IBM Plex Mono, monospace" text-anchor="end">' . h(format_num($minY)) . '</text>';
    $svg .= '<text x="' . $left . '" y="' . ($height - 8) . '" fill="' . $muted . '" font-size="10" font-family="IBM Plex Mono, monospace">' . h(format_num($rawX[0])) . '</text>';
    $svg .= '<text x="' . ($width - $right) . '" y="' . ($height - 8) . '" fill="' . $muted . '" font-size="10" font-family="IBM Plex Mono, monospace" text-anchor="end">' . h(format_num($rawX[count($rawX) - 1])) . '</text>';
    $svg .= '<text x="' . ($width / 2) . '" y="' . ($height - 8) . '" fill="' . $muted . '" font-size="11" font-family="IBM Plex Mono, monospace" text-anchor="middle">' . h($xTitle) . '</text>';
    $svg .= '<g class="curve-scrub" pointer-events="none" style="display:none">';
    $svg .= '<line class="scrub-vline" x1="0" y1="' . $top . '" x2="0" y2="' . ($top + $innerH) . '" stroke="' . $mark . '" stroke-width="1" stroke-dasharray="2 3"></line>';
    $svg .= '<circle class="scrub-dot" cx="0" cy="0" r="4" fill="' . $paper . '" stroke="' . $mark . '" stroke-width="1.6"></circle>';
    $svg .= '</g>';
    $svg .= '</svg>';

    $fitPayload = null;
    if ($fit && in_array($fit['model_name'], ['Hill', 'Michaelis-Menten'], true)) {
        $fitPayload = [
            'model_name' => (string) $fit['model_name'],
            'ec50_or_km' => (float) $fit['ec50_or_km'],
            'hill_or_vmax' => (float) $fit['hill_or_vmax'],
            'response_low' => $fit['response_low'] === null ? null : (float) $fit['response_low'],
            'response_high' => $fit['response_high'] === null ? null : (float) $fit['response_high'],
        ];
    }
    $config = [
        'useLog' => $useLog,
        'xTitle' => $xTitle,
        'yTitle' => $yTitle,
        'points' => array_map(static fn ($p) => [(float) $p['x_value'], (float) $p['response']], $points),
        'fit' => $fitPayload,
        'geom' => [
            'width' => $width,
            'height' => $height,
            'left' => $left,
            'right' => $right,
            'top' => $top,
            'bottom' => $bottom,
            'minX' => $minX,
            'maxX' => $maxX,
            'minY' => $minY,
            'maxY' => $maxY,
        ],
    ];
    $json = htmlspecialchars(json_encode($config, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');

    return '<div class="curve-instrument is-scanning" data-curve-instrument data-curve="' . $json . '">'
        . $svg
        . '<div class="curve-readout" data-curve-readout hidden>'
        . '<span data-rx></span>'
        . '<span data-ry></span>'
        . '</div>'
        . '<span class="curve-scan" aria-hidden="true"></span>'
        . '</div>';
}

function median(array $values): ?float
{
    if (!$values) {
        return null;
    }
    sort($values, SORT_NUMERIC);
    $count = count($values);
    $mid = intdiv($count, 2);
    if ($count % 2 === 1) {
        return (float) $values[$mid];
    }
    return ((float) $values[$mid - 1] + (float) $values[$mid]) / 2;
}
