<?php

require __DIR__ . '/../includes/bootstrap.php';
require_login();

$kinds = lab_book_kinds();
$defaultKind = array_key_first($kinds) ?: 'protein_quant';
$error = '';
$kind = $_POST['kind'] ?? $defaultKind;
if (!isset($kinds[$kind])) {
    $kind = $defaultKind;
}
$kindSuggestedNames = [];
foreach ($kinds as $kindKey => $kindMeta) {
    $kindSuggestedNames[$kindKey] = suggest_lab_book_name((string) ($kindMeta['default_name'] ?? $kindMeta['label'] ?? $kindKey));
}
$name = trim($_POST['name'] ?? ($kindSuggestedNames[$kind] ?? $kinds[$kind]['default_name']));
$withSample = array_key_exists('with_sample', $_POST)
    ? !empty($_POST['with_sample'])
    : !empty($kinds[$kind]['has_sample']);
$canCreateBook = can('create_book');
$showBinder = $canCreateBook && ($error !== '' || ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'open') {
        $id = (int) ($_POST['lab_book_id'] ?? 0);
        $stmt = db()->prepare('SELECT lab_book_id FROM lab_book WHERE lab_book_id = ? AND deleted_at IS NULL');
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            flash('That lab book was not found.', 'error');
            redirect('books.php');
        }
        try {
            open_lab_book($id);
        } catch (InvalidArgumentException $exception) {
            flash($exception->getMessage(), 'error');
            redirect('books.php');
        }
        redirect('index.php?opened=1');
    }

    if ($action === 'invite') {
        $id = (int) ($_POST['lab_book_id'] ?? 0);
        require_can('invite', $id);
        $role = $_POST['invite_role'] ?? 'viewer';
        $emails = (string) ($_POST['invite_emails'] ?? '');
        try {
            $result = send_lab_book_invites($id, $role, $emails, (int) current_user()['researcher_id']);
            $sent = $result['sent'];
            $outbox = $result['outbox'];
            $failed = $result['failed'];
            $roleLabel = role_label($role);
            if ($sent !== [] && $outbox === [] && $failed === []) {
                flash('Invite' . (count($sent) === 1 ? '' : 's') . ' sent to ' . implode(', ', $sent) . ' as ' . $roleLabel . '.');
            } elseif ($outbox !== [] && $sent === [] && $failed === []) {
                flash(
                    'Invite' . (count($outbox) === 1 ? '' : 's') . ' for ' . implode(', ', $outbox)
                    . ' as ' . $roleLabel . ' saved to storage/outbox (this server has no outbound mail).'
                );
            } elseif (($sent !== [] || $outbox !== []) && $failed === []) {
                $parts = [];
                if ($sent !== []) {
                    $parts[] = 'emailed ' . implode(', ', $sent);
                }
                if ($outbox !== []) {
                    $parts[] = 'saved to outbox for ' . implode(', ', $outbox);
                }
                flash('Invites as ' . $roleLabel . ': ' . implode('; ', $parts) . '.');
            } else {
                flash(
                    'Could not deliver invites'
                    . ($failed !== [] ? ' to ' . implode(', ', array_column($failed, 'email')) : '')
                    . '. Check PHP mail/SMTP settings.',
                    'error'
                );
            }
        } catch (InvalidArgumentException $exception) {
            flash($exception->getMessage(), 'error');
        }
        redirect('books.php');
    }

    if ($action === 'close') {
        $closingId = (int) ($_POST['lab_book_id'] ?? 0);
        if ($closingId <= 0 && !empty($_SESSION['lab_book_id'])) {
            $closingId = (int) $_SESSION['lab_book_id'];
        }
        close_lab_book();
        redirect($closingId > 0 ? ('books.php?cover=' . $closingId) : 'books.php');
    }

    if ($action === 'rename') {
        $id = (int) ($_POST['lab_book_id'] ?? 0);
        require_can('rename', $id);
        try {
            $renamed = rename_lab_book($id, (string) ($_POST['name'] ?? ''));
            flash('Renamed the lab book to ' . $renamed . '.');
        } catch (InvalidArgumentException $exception) {
            flash($exception->getMessage(), 'error');
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                flash('A lab book with that name already exists on this shelf.', 'error');
            } else {
                flash('Could not rename that lab book.', 'error');
            }
        }
        redirect('books.php');
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['lab_book_id'] ?? 0);
        require_can('delete', $id);
        try {
            $removed = delete_lab_book($id);
            flash($removed . ' was removed from the shelf.');
        } catch (InvalidArgumentException $exception) {
            flash($exception->getMessage(), 'error');
        } catch (PDOException $exception) {
            flash('Could not delete that lab book.', 'error');
        }
        redirect('books.php');
    }

    if ($action === 'undo_delete') {
        require_can('delete');
        try {
            $restored = undo_lab_book_delete((int) ($_POST['lab_book_id'] ?? 0));
            flash($restored . ' is back on the shelf.');
        } catch (InvalidArgumentException $exception) {
            flash($exception->getMessage(), 'error');
        }
        redirect('books.php');
    }

    if ($action === 'create') {
        require_can('create_book');
        $name = trim($_POST['name'] ?? '');
        $kind = $_POST['kind'] ?? $defaultKind;
        $withSample = !empty($_POST['with_sample']);
        $wantsJson = !empty($_POST['ajax'])
            || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        try {
            $meta = lab_book_kind_meta($kind);
            $seeded = $withSample && $meta && !empty($meta['has_sample']);
            $book = create_lab_book($name, $kind, (int) current_user()['researcher_id'], $withSample);
            $bookId = (int) $book['lab_book_id'];
            $user = current_user();
            if ($seeded && lab_book_has_curve_workspace($book)) {
                $counts = db()->prepare('
                    SELECT
                        (SELECT COUNT(*) FROM experiment WHERE lab_book_id = ?) AS experiments,
                        (SELECT COUNT(*) FROM compound WHERE lab_book_id = ?) AS compounds
                ');
                $counts->execute([$bookId, $bookId]);
                $row = $counts->fetch() ?: ['experiments' => 0, 'compounds' => 0];
                $stats = (int) $row['experiments'] . ' experiments · ' . (int) $row['compounds'] . ' compounds';
            } elseif ($seeded && lab_book_has_calib_workspace($book)) {
                $countStmt = db()->prepare('SELECT COUNT(*) FROM calib_run WHERE lab_book_id = ?');
                $countStmt->execute([$bookId]);
                $runLabel = ($meta['ui']['runs_nav'] ?? 'runs');
                $stats = (int) $countStmt->fetchColumn() . ' ' . strtolower($runLabel);
            } elseif ($seeded && lab_book_has_hts_workspace($book)) {
                ensure_hts_support(db());
                $countStmt = db()->prepare('SELECT COUNT(*) FROM hts_plate WHERE lab_book_id = ?');
                $countStmt->execute([$bookId]);
                $stats = (int) $countStmt->fetchColumn() . ' screen plates';
            } else {
                $stats = 'Ready to open';
            }
            $shelfBook = [
                'id' => $bookId,
                'name' => $book['name'],
                'kind' => $book['kind'],
                'kindLabel' => lab_book_kind_label($book['kind']),
                'summary' => $book['summary'],
                'stats' => $stats,
                'created' => $book['created_at'] . ' · ' . ($user['name'] ?? 'You'),
                'memberRole' => 'lab_lead',
                'memberRoleLabel' => role_label('lab_lead'),
                'isCreator' => true,
                'isOpen' => false,
                'message' => $seeded
                    ? 'Created ' . $book['name'] . ' with sample laboratory data.'
                    : 'Created ' . $book['name'] . '. It is ready to store what this laboratory needs.',
            ];
            if ($wantsJson) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => true, 'book' => $shelfBook], JSON_UNESCAPED_SLASHES);
                exit;
            }
            redirect('books.php');
        } catch (InvalidArgumentException $exception) {
            if ($wantsJson) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => $exception->getMessage()], JSON_UNESCAPED_SLASHES);
                exit;
            }
            $error = $exception->getMessage();
            $showBinder = true;
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                $error = 'A lab book with that name already exists on this shelf.';
            } else {
                $error = 'Could not create the lab book. Check the name and try again.';
            }
            if ($wantsJson) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => $error], JSON_UNESCAPED_SLASHES);
                exit;
            }
            $showBinder = true;
        }
    }
}

close_lab_book();
$open = current_lab_book();
$booksStmt = db()->prepare('
    SELECT
        b.lab_book_id,
        b.name,
        b.kind,
        b.summary,
        b.created_at,
        b.created_by,
        r.name AS creator_name,
        m.role AS member_role,
        (SELECT COUNT(*) FROM compound c WHERE c.lab_book_id = b.lab_book_id) AS compounds,
        (SELECT COUNT(*) FROM cell_line cl WHERE cl.lab_book_id = b.lab_book_id) AS cell_cultures,
        (SELECT COUNT(*) FROM experiment e WHERE e.lab_book_id = b.lab_book_id) AS experiments,
        (SELECT COUNT(*) FROM calib_run er WHERE er.lab_book_id = b.lab_book_id) AS calib_runs
    FROM lab_book b
    JOIN researcher r ON r.researcher_id = b.created_by
    JOIN lab_book_member m ON m.lab_book_id = b.lab_book_id AND m.researcher_id = ?
    WHERE b.deleted_at IS NULL
    ORDER BY b.lab_book_id ASC
');
$booksStmt->execute([(int) current_user()['researcher_id']]);
$books = $booksStmt->fetchAll();
ensure_hts_support(db());

$spineShort = [
    'protein_quant' => 'Quant',
    'endpoint_elisa' => 'ELISA',
    'cell_viability' => 'Viability',
    'kinetic_assay' => 'Kinetic',
    'binding_affinity' => 'Binding',
    'microbial_growth' => 'Growth',
    'hts_screen' => 'HTS',
];

$currentResearcherId = (int) current_user()['researcher_id'];
$shelfBooks = [];
foreach ($books as $book) {
    $isCurve = lab_book_has_curve_workspace($book);
    $isCalib = lab_book_has_calib_workspace($book);
    $isHts = lab_book_has_hts_workspace($book);
    $bookUi = lab_book_ui($book);
    if ($isCurve) {
        $stats = (int) $book['experiments'] . ' runs · ' . (int) $book['compounds'] . ' ' . strtolower($bookUi['compounds_nav']);
    } elseif ($isCalib) {
        $stats = (int) $book['calib_runs'] . ' ' . strtolower($bookUi['runs_nav']);
    } elseif ($isHts) {
        $plateCount = db()->prepare('SELECT COUNT(*) FROM hts_plate WHERE lab_book_id = ?');
        $plateCount->execute([(int) $book['lab_book_id']]);
        $stats = (int) $plateCount->fetchColumn() . ' screen plates';
    } else {
        $stats = 'Ready to open';
    }
    $shelfBooks[] = [
        'id' => (int) $book['lab_book_id'],
        'name' => $book['name'],
        'kind' => $book['kind'],
        'kindLabel' => lab_book_kind_label($book['kind']),
        'spine' => $spineShort[$book['kind']] ?? 'Lab',
        'summary' => $book['summary'],
        'stats' => $stats,
        'created' => $book['created_at'] . ' · ' . $book['creator_name'],
        'memberRole' => $book['member_role'],
        'memberRoleLabel' => role_label($book['member_role']),
        'isCreator' => (int) $book['created_by'] === $currentResearcherId,
        'isOpen' => $open && (int) $open['lab_book_id'] === (int) $book['lab_book_id'],
    ];
}

$kindLegend = $spineShort;
$kindsOnShelf = [];
foreach ($kindLegend as $kindKey => $label) {
    foreach ($shelfBooks as $book) {
        if ($book['kind'] === $kindKey) {
            $kindsOnShelf[$kindKey] = $label;
            break;
        }
    }
}

$coverId = isset($_GET['cover']) ? (int) $_GET['cover'] : 0;
if ($coverId > 0) {
    $coverExists = false;
    foreach ($shelfBooks as $shelfBook) {
        if ((int) $shelfBook['id'] === $coverId) {
            $coverExists = true;
            break;
        }
    }
    if (!$coverExists) {
        $coverId = 0;
    }
}
$initialId = $coverId
    ?: ($open ? (int) $open['lab_book_id'] : ($shelfBooks[array_key_last($shelfBooks)]['id'] ?? 0));

render_header('Lab books', 'books');
?>
<section class="bookshelf-stage">
    <div class="bookshelf-intro">
        <p class="brand-kicker">Your shelf</p>
        <h1 class="wordmark wordmark-shelf"><span class="wm-plate">Plate</span><span class="wm-book">Book</span></h1>
        <p class="lede">Choose a book to see its cover, then open it. Use New to create another lab book.</p>
    </div>

    <div class="bookshelf" role="listbox" aria-label="Lab books on the shelf" id="bookshelf">
        <div class="bookshelf-bay" aria-hidden="true">
            <div class="bookshelf-rail"></div>
            <div class="bookshelf-cheek bookshelf-cheek-left"></div>
            <div class="bookshelf-cheek bookshelf-cheek-right"></div>
            <div class="bookshelf-back"></div>
            <div class="bookshelf-plank">
                <span class="plank-grain"></span>
                <span class="plank-lip"></span>
                <span class="plank-face"></span>
            </div>
        </div>
        <div class="bookshelf-row" id="bookshelf-row">
            <?php if (!$shelfBooks): ?>
                <p class="shelf-empty well-grid-motif">The shelf is empty. Create a lab book to begin.</p>
            <?php else: ?>
                <?php foreach ($shelfBooks as $book): ?>
                    <button
                        type="button"
                        class="shelf-book kind-<?= h($book['kind']) ?><?= $book['isOpen'] ? ' is-open' : '' ?>"
                        role="option"
                        aria-selected="<?= $book['id'] === $initialId ? 'true' : 'false' ?>"
                        aria-label="<?= h($book['name']) ?>"
                        title="<?= h($book['name']) ?>"
                        data-book-id="<?= (int) $book['id'] ?>"
                        data-name="<?= h($book['name']) ?>"
                        data-kind="<?= h($book['kindLabel']) ?>"
                        data-kind-key="<?= h($book['kind']) ?>"
                        data-summary="<?= h($book['summary']) ?>"
                        data-stats="<?= h($book['stats']) ?>"
                        data-created="<?= h($book['created']) ?>"
                        data-member-role="<?= h($book['memberRole']) ?>"
                        data-member-role-label="<?= h($book['memberRoleLabel']) ?>"
                        data-is-creator="<?= $book['isCreator'] ? '1' : '0' ?>"
                        data-is-open="<?= $book['isOpen'] ? '1' : '0' ?>"
                    >
                        <span class="shelf-book-title"><?= h($book['name']) ?></span>
                        <span class="shelf-book-edge" aria-hidden="true"></span>
                    </button>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if ($canCreateBook): ?>
                <button type="button" class="shelf-book shelf-book-bind" id="bind-toggle" aria-expanded="false" aria-controls="binder-dialog" aria-label="New lab book">
                    <span class="shelf-book-title">New</span>
                    <span class="shelf-book-kind">+</span>
                </button>
            <?php endif; ?>
        </div>
        <div class="bookshelf-shadow" aria-hidden="true"></div>
    </div>
    <ul class="shelf-legend" id="shelf-legend" aria-label="Book colors by lab type"<?= $kindsOnShelf ? '' : ' hidden' ?>>
        <?php foreach ($kindsOnShelf as $kindKey => $label): ?>
            <li data-kind="<?= h($kindKey) ?>"><i class="legend-swatch kind-<?= h($kindKey) ?>" aria-hidden="true"></i><?= h($label) ?></li>
        <?php endforeach; ?>
    </ul>

    <section class="cover-panel" id="cover-panel" hidden aria-labelledby="pulled-name">
        <div class="cover-shell">
            <button class="button ghost small cover-invite" type="button" id="invite-open" hidden>+ Add author</button>
            <div class="book-stage">
                <div class="book-block">
                    <div class="book-cover kind-kinetic_assay" id="pulled-cover">
                        <div class="book-cover-spine" aria-hidden="true"></div>
                        <div class="book-cover-board">
                            <div class="book-cover-pages-face" aria-hidden="true"></div>
                            <div class="book-cover-front">
                                <div class="book-cover-plate">
                                    <p class="book-cover-kind" id="pulled-kind">—</p>
                                    <h2 id="pulled-name">Select a book</h2>
                                    <form method="post" action="books.php" id="rename-form" hidden>
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="rename">
                                        <input type="hidden" name="lab_book_id" id="rename-book-id" value="">
                                        <input type="hidden" name="name" id="rename_name" value="">
                                    </form>
                                    <span class="book-cover-rule" aria-hidden="true"></span>
                                    <p id="pulled-summary" class="lede"></p>
                                </div>
                                <div class="book-cover-lower">
                                    <dl class="book-facts" id="pulled-facts">
                                        <div>
                                            <dt>Contents</dt>
                                            <dd id="pulled-stats">—</dd>
                                        </div>
                                        <div>
                                            <dt>Your role</dt>
                                            <dd id="pulled-role">—</dd>
                                        </div>
                                    </dl>
                                    <p class="book-cover-meta" id="pulled-created"></p>
                                    <footer class="book-cover-foot" id="pulled-actions">
                                        <div class="book-card-actions">
                                            <form method="post" action="books.php" id="open-form">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="open" id="open-action">
                                                <input type="hidden" name="lab_book_id" id="open-book-id" value="">
                                                <button class="button" type="submit" id="open-button">Open</button>
                                            </form>
                                            <form method="post" action="books.php" id="delete-form" hidden>
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="lab_book_id" id="delete-book-id" value="">
                                                <input type="hidden" id="delete-book-name" value="">
                                                <button class="button danger small" type="submit" id="delete-button">Delete</button>
                                            </form>
                                        </div>
                                    </footer>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="book-block-pages" aria-hidden="true"></div>
                    <div class="book-block-bottom" aria-hidden="true"></div>
                </div>
            </div>
        </div>
    </section>
</section>

<dialog class="invite-dialog" id="invite-dialog">
    <form method="post" action="books.php" class="stack-form" id="invite-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="invite">
        <input type="hidden" name="lab_book_id" id="invite-book-id" value="">
        <header class="invite-dialog-head">
            <h2>Invite collaborators</h2>
            <p class="meta" id="invite-dialog-book">Choose recipients and a role for this lab book.</p>
        </header>
        <div class="field">
            <label for="invite_role">Invite as</label>
            <select id="invite_role" name="invite_role" required>
                <?php foreach (lab_book_roles() as $roleKey => $roleMeta): ?>
                    <option value="<?= h($roleKey) ?>" title="<?= h($roleMeta['summary']) ?>"><?= h($roleMeta['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="invite_emails">Recipient email addresses</label>
            <textarea id="invite_emails" name="invite_emails" rows="4" required placeholder="name@lab.edu&#10;colleague@university.edu"></textarea>
            <p class="meta">One address per line, or separated by commas.</p>
        </div>
        <div class="book-card-actions">
            <button class="button" type="submit">Send invites</button>
            <button class="button ghost" type="button" id="invite-cancel" value="cancel">Cancel</button>
        </div>
    </form>
</dialog>

<?php if ($canCreateBook): ?>
<dialog class="binder-dialog" id="binder-dialog" aria-labelledby="binder-title">
    <form method="post" action="books.php" class="stack-form binder-dialog-form" id="create-book-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <header class="binder-dialog-head">
            <h2 id="binder-title">Create a lab book</h2>
            <button class="button ghost small" type="button" id="binder-cancel" value="cancel">Exit</button>
        </header>
        <p class="lede">Choose a lab type. The book stores what that lab needs from the reader.</p>
        <?php if ($error): ?>
            <p class="flash error"><?= h($error) ?></p>
        <?php endif; ?>
        <div class="form-grid">
            <div class="field grow">
                <label for="name">Lab book name</label>
                <input id="name" name="name" type="text" maxlength="120" value="<?= h($name) ?>" required>
            </div>
            <div class="field grow">
                <label for="kind">Lab type</label>
                <select id="kind" name="kind">
                    <?php foreach ($kinds as $key => $meta): ?>
                        <option value="<?= h($key) ?>"<?= $kind === $key ? ' selected' : '' ?>><?= h($meta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="kind-blurb-block" id="kind-blurb-block">
            <p class="kind-blurb" id="kind-blurb"><?= h($kinds[$kind]['summary']) ?></p>
            <?php if (!empty($kinds[$kind]['purpose'])): ?>
                <p class="kind-purpose" id="kind-purpose"><?= h($kinds[$kind]['purpose']) ?></p>
            <?php else: ?>
                <p class="kind-purpose" id="kind-purpose" hidden></p>
            <?php endif; ?>
            <ul class="kind-store-preview" id="kind-store-preview">
                <?php foreach (($kinds[$kind]['stores'] ?? []) as $storeItem): ?>
                    <li><?= h($storeItem) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <label class="check-row" id="sample-row"<?= empty($kinds[$kind]['has_sample']) ? ' hidden' : '' ?>>
            <input type="checkbox" name="with_sample" value="1" id="with_sample" <?= $withSample && !empty($kinds[$kind]['has_sample']) ? 'checked' : '' ?>>
            <span id="sample-label">Fill with sample data</span>
        </label>
        <div class="book-card-actions">
            <button class="button" type="submit">Create lab book</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<script>
var kindMeta = <?= json_encode((static function () use ($kinds, $kindSuggestedNames) {
    $out = [];
    foreach ($kinds as $kindKey => $meta) {
        $out[$kindKey] = [
            'default_name' => $meta['default_name'],
            'suggested_name' => $kindSuggestedNames[$kindKey] ?? $meta['default_name'],
            'summary' => $meta['summary'],
            'purpose' => $meta['purpose'] ?? '',
            'stores' => array_values($meta['stores'] ?? []),
            'has_sample' => !empty($meta['has_sample']),
        ];
    }
    return $out;
})(), JSON_UNESCAPED_SLASHES) ?>;
var kindLegendLabels = <?= json_encode($spineShort, JSON_UNESCAPED_SLASHES) ?>;
var initialId = <?= (int) $initialId ?>;
var coverOnLoadId = <?= (int) $coverId ?>;
var createForm = document.getElementById('create-book-form');
var shelfRow = document.getElementById('bookshelf-row');
var shelfLegend = document.getElementById('shelf-legend');

var kindSelect = document.getElementById('kind');
var nameInput = document.getElementById('name');
var blurb = document.getElementById('kind-blurb');
var sampleRow = document.getElementById('sample-row');
var sampleBox = document.getElementById('with_sample');
var binderDialog = document.getElementById('binder-dialog');
var bindToggle = document.getElementById('bind-toggle');
var binderCancel = document.getElementById('binder-cancel');
var coverPanel = document.getElementById('cover-panel');
var coverDialog = coverPanel;
var selectedBook = null;
var bindSelected = false;
var lastDefaults = {};
var takenNames = {};
Object.keys(kindMeta).forEach(function (key) {
    lastDefaults[kindMeta[key].default_name] = true;
    lastDefaults[kindMeta[key].suggested_name] = true;
    takenNames[kindMeta[key].suggested_name] = true;
    if (kindMeta[key].suggested_name !== kindMeta[key].default_name) {
        takenNames[kindMeta[key].default_name] = true;
    }
});

function nextAvailableName(base) {
    base = (base || 'Lab Book').trim() || 'Lab Book';
    if (!takenNames[base]) {
        return base;
    }
    var n;
    for (n = 2; n <= 99; n++) {
        var candidate = base + ' ' + n;
        if (!takenNames[candidate]) {
            return candidate;
        }
    }
    return base + ' ' + String(Date.now()).slice(-5);
}

function markNameTaken(name) {
    if (!name) {
        return;
    }
    takenNames[name] = true;
    lastDefaults[name] = true;
    Object.keys(kindMeta).forEach(function (key) {
        var meta = kindMeta[key];
        if (meta.suggested_name === name || takenNames[meta.suggested_name]) {
            meta.suggested_name = nextAvailableName(meta.default_name);
            lastDefaults[meta.suggested_name] = true;
        }
    });
}

var kindPurpose = document.getElementById('kind-purpose');
var kindStorePreview = document.getElementById('kind-store-preview');
if (kindSelect && nameInput && blurb && sampleRow && sampleBox) {
    function syncKind() {
        var meta = kindMeta[kindSelect.value] || kindMeta[Object.keys(kindMeta)[0]];
        if (!nameInput.value.trim() || lastDefaults[nameInput.value.trim()]) {
            nameInput.value = meta.suggested_name || meta.default_name;
        }
        blurb.textContent = meta.summary;
        if (kindPurpose) {
            kindPurpose.textContent = meta.purpose || '';
            kindPurpose.hidden = !meta.purpose;
        }
        if (kindStorePreview) {
            kindStorePreview.innerHTML = '';
            (meta.stores || []).forEach(function (item) {
                var li = document.createElement('li');
                li.textContent = item;
                kindStorePreview.appendChild(li);
            });
        }
        sampleRow.hidden = !meta.has_sample;
        if (!meta.has_sample) {
            sampleBox.checked = false;
        }
    }
    kindSelect.addEventListener('change', syncKind);
}

function openBinder() {
    if (!binderDialog) {
        return;
    }
    bindToggle && bindToggle.setAttribute('aria-expanded', 'true');
    if (typeof binderDialog.showModal === 'function') {
        if (!binderDialog.open) {
            binderDialog.showModal();
        }
    } else {
        binderDialog.setAttribute('open', '');
    }
    if (nameInput) {
        nameInput.focus();
        nameInput.select();
    }
}

function closeBinder() {
    if (!binderDialog) {
        return;
    }
    bindToggle && bindToggle.setAttribute('aria-expanded', 'false');
    if (typeof binderDialog.close === 'function') {
        binderDialog.close();
    } else {
        binderDialog.removeAttribute('open');
    }
}

function selectBind() {
    bindSelected = true;
    selectedBook = null;
    document.querySelectorAll('.shelf-book[data-book-id]').forEach(function (book) {
        book.classList.remove('is-selected');
        book.setAttribute('aria-selected', 'false');
    });
    if (bindToggle) {
        bindToggle.classList.add('is-selected');
    }
}

if (bindToggle && binderDialog) {
    bindToggle.addEventListener('click', function () {
        if (bindSelected) {
            openBinder();
            return;
        }
        selectBind();
    });
}
if (binderCancel) {
    binderCancel.addEventListener('click', closeBinder);
}
if (binderDialog) {
    binderDialog.addEventListener('click', function (event) {
        if (event.target === binderDialog) {
            closeBinder();
        }
    });
    binderDialog.addEventListener('close', function () {
        bindToggle && bindToggle.setAttribute('aria-expanded', 'false');
    });
}

function fillCover(button) {
    if (!button) {
        return;
    }
    document.getElementById('pulled-kind').textContent = button.dataset.kind;
    document.getElementById('pulled-name').textContent = button.dataset.name;
    document.getElementById('pulled-summary').textContent = button.dataset.summary;
    document.getElementById('pulled-stats').textContent = button.dataset.stats;
    document.getElementById('pulled-created').textContent = button.dataset.created;
    var roleEl = document.getElementById('pulled-role');
    if (roleEl) {
        roleEl.textContent = button.dataset.memberRoleLabel || '—';
    }
    var cover = document.getElementById('pulled-cover');
    cover.className = 'book-cover kind-' + (button.dataset.kindKey || 'kinetic_assay');
    cover.classList.remove('is-specimen');
    void cover.offsetWidth;
    cover.classList.add('is-specimen');
    window.setTimeout(function () { cover.classList.remove('is-specimen'); }, 1100);
    document.getElementById('open-book-id').value = button.dataset.bookId;
    var openButton = document.getElementById('open-button');
    var openAction = document.getElementById('open-action');
    var already = button.dataset.isOpen === '1';
    openAction.value = already ? 'close' : 'open';
    openButton.textContent = already ? 'Close book' : 'Open';
    openButton.classList.toggle('ghost', already);
    openButton.disabled = false;
    var isLead = button.dataset.memberRole === 'lab_lead';
    var isCreator = button.dataset.isCreator === '1';
    var renameForm = document.getElementById('rename-form');
    if (renameForm) {
        document.getElementById('rename-book-id').value = button.dataset.bookId;
        document.getElementById('rename_name').value = button.dataset.name || '';
    }
    setTitleEditable(isCreator, button.dataset.name || '');
    var deleteForm = document.getElementById('delete-form');
    if (deleteForm) {
        document.getElementById('delete-book-id').value = button.dataset.bookId;
        document.getElementById('delete-book-name').value = button.dataset.name || 'this lab book';
        deleteForm.hidden = !isLead;
    }
    var inviteOpenBtn = document.getElementById('invite-open');
    if (inviteOpenBtn) {
        document.getElementById('invite-book-id').value = button.dataset.bookId;
        var inviteBook = document.getElementById('invite-dialog-book');
        if (inviteBook) {
            inviteBook.textContent = 'Send access to "' + (button.dataset.name || 'this lab book') + '".';
        }
        inviteOpenBtn.hidden = !isLead;
    }
}

function selectBook(button) {
    selectedBook = button || null;
    bindSelected = false;
    if (bindToggle) {
        bindToggle.classList.remove('is-selected');
    }
    document.querySelectorAll('.shelf-book[data-book-id]').forEach(function (book) {
        book.classList.toggle('is-selected', book === button);
        book.setAttribute('aria-selected', book === button ? 'true' : 'false');
    });
}

function clearSelection() {
    selectedBook = null;
    bindSelected = false;
    document.querySelectorAll('.shelf-book[data-book-id]').forEach(function (book) {
        book.classList.remove('is-selected');
        book.setAttribute('aria-selected', 'false');
    });
    if (bindToggle) {
        bindToggle.classList.remove('is-selected');
    }
}

document.addEventListener('click', function (event) {
    if (event.target.closest('.shelf-book')) {
        return;
    }
    if (event.target.closest('dialog[open]')) {
        return;
    }
    if (event.target.closest('#cover-panel')) {
        return;
    }
    clearSelection();
    closeCover();
});

function openCover(button) {
    if (!button || !coverPanel) {
        return;
    }
    selectBook(button);
    fillCover(button);
    var cover = document.getElementById('pulled-cover');
    if (cover) {
        try {
            sessionStorage.setItem('platebookCoverHtml', cover.outerHTML);
        } catch (err) {}
    }
    coverPanel.hidden = false;
    coverPanel.classList.add('is-visible');
    coverPanel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

function closeCover() {
    if (!coverPanel) {
        return;
    }
    coverPanel.hidden = true;
    coverPanel.classList.remove('is-visible');
}

var titleEl = document.getElementById('pulled-name');
var renameOriginal = '';
var renameSaving = false;
var titleCanRename = false;

function endTitleEditing() {
    if (!titleEl) {
        return;
    }
    titleEl.contentEditable = 'false';
    titleEl.classList.remove('is-editing');
}

function setTitleEditable(isCreator, name) {
    if (!titleEl) {
        return;
    }
    renameOriginal = name || '';
    titleCanRename = !!isCreator;
    endTitleEditing();
    titleEl.classList.toggle('is-editable', titleCanRename);
    titleEl.setAttribute('spellcheck', 'false');
    if (titleCanRename) {
        titleEl.setAttribute('title', 'Click to rename');
        titleEl.setAttribute('aria-label', (name || 'Lab book title') + ' (click to rename)');
    } else {
        titleEl.removeAttribute('title');
        titleEl.removeAttribute('aria-label');
    }
}

function startTitleEditing() {
    if (!titleEl || !titleCanRename || titleEl.classList.contains('is-editing')) {
        return;
    }
    renameOriginal = (titleEl.textContent || '').replace(/\s+/g, ' ').trim();
    titleEl.contentEditable = 'true';
    titleEl.classList.add('is-editing');
    titleEl.focus();
    var range = document.createRange();
    range.selectNodeContents(titleEl);
    var selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
}

function commitTitleRename() {
    if (!titleEl || !titleEl.classList.contains('is-editing') || renameSaving) {
        return;
    }
    var next = (titleEl.textContent || '').replace(/\s+/g, ' ').trim();
    endTitleEditing();
    if (!next) {
        titleEl.textContent = renameOriginal || '';
        return;
    }
    if (next === renameOriginal) {
        titleEl.textContent = renameOriginal;
        return;
    }
    if (next.length > 120) {
        next = next.slice(0, 120);
        titleEl.textContent = next;
    }
    var renameForm = document.getElementById('rename-form');
    var renameNameInput = document.getElementById('rename_name');
    if (!renameForm || !renameNameInput || !document.getElementById('rename-book-id').value) {
        titleEl.textContent = renameOriginal;
        return;
    }
    renameNameInput.value = next;
    renameSaving = true;
    renameForm.submit();
}

if (titleEl) {
    titleEl.addEventListener('click', function (event) {
        if (!titleCanRename) {
            return;
        }
        event.preventDefault();
        startTitleEditing();
    });
    titleEl.addEventListener('keydown', function (event) {
        if (!titleEl.classList.contains('is-editing')) {
            return;
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            titleEl.blur();
        } else if (event.key === 'Escape') {
            event.preventDefault();
            titleEl.textContent = renameOriginal || '';
            endTitleEditing();
        }
    });
    titleEl.addEventListener('blur', function () {
        commitTitleRename();
    });
}


var openForm = document.getElementById('open-form');
var openAction = document.getElementById('open-action');
if (openForm) {
    openForm.addEventListener('submit', function (event) {
        if (!openAction || openAction.value !== 'open') {
            return;
        }
        if (openForm.dataset.opening === '1') {
            return;
        }
        event.preventDefault();
        openForm.dataset.opening = '1';
        var block = document.querySelector('.book-block');
        var cover = document.getElementById('pulled-cover');
        var openButton = document.getElementById('open-button');
        if (openButton) {
            openButton.disabled = true;
        }
        if (cover) {
            try {
                sessionStorage.setItem('platebookCoverHtml', cover.outerHTML);
            } catch (err) {}
        }
        if (block) {
            block.classList.add('is-opening');
        }
        // Hand off quickly to Contents — the cover open + fit plays there.
        var delay = 180;
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            delay = 0;
        }
        window.setTimeout(function () {
            openForm.submit();
        }, delay);
    });
}

var deleteForm = document.getElementById('delete-form');
if (deleteForm) {
    deleteForm.addEventListener('submit', function (event) {
        var name = document.getElementById('delete-book-name').value || 'this lab book';
        if (!confirm('Are you sure you want to delete "' + name + '"?')) {
            event.preventDefault();
        }
    });
}

var inviteDialog = document.getElementById('invite-dialog');
var inviteOpen = document.getElementById('invite-open');
var inviteCancel = document.getElementById('invite-cancel');
var inviteEmails = document.getElementById('invite_emails');
if (inviteDialog && inviteOpen) {
    inviteOpen.addEventListener('click', function () {
        if (typeof inviteDialog.showModal === 'function') {
            inviteDialog.showModal();
        } else {
            inviteDialog.setAttribute('open', '');
        }
        if (inviteEmails) {
            inviteEmails.focus();
        }
    });
}
if (inviteDialog && inviteCancel) {
    inviteCancel.addEventListener('click', function () {
        if (typeof inviteDialog.close === 'function') {
            inviteDialog.close();
        } else {
            inviteDialog.removeAttribute('open');
        }
    });
}

function wireShelfBook(book) {
    book.addEventListener('click', function () {
        closeBinder();
        if (selectedBook === book && coverPanel && !coverPanel.hidden) {
            var openFormEl = document.getElementById('open-form');
            if (openFormEl) {
                if (typeof openFormEl.requestSubmit === 'function') {
                    openFormEl.requestSubmit();
                } else {
                    openFormEl.submit();
                }
            }
            return;
        }
        openCover(book);
    });
    book.addEventListener('dblclick', function (event) {
        event.preventDefault();
        closeBinder();
        fillCover(book);
        selectBook(book);
        var openFormEl = document.getElementById('open-form');
        if (openFormEl) {
            if (typeof openFormEl.requestSubmit === 'function') {
                openFormEl.requestSubmit();
            } else {
                openFormEl.submit();
            }
        }
    });
}

function ensureLegendKind(kindKey) {
    if (!shelfLegend || !kindKey) {
        return;
    }
    if (shelfLegend.querySelector('[data-kind="' + kindKey + '"]')) {
        shelfLegend.hidden = false;
        return;
    }
    var label = kindLegendLabels[kindKey] || kindKey;
    var item = document.createElement('li');
    item.setAttribute('data-kind', kindKey);
    item.innerHTML = '<i class="legend-swatch kind-' + kindKey + '" aria-hidden="true"></i>';
    item.appendChild(document.createTextNode(label));
    shelfLegend.appendChild(item);
    shelfLegend.hidden = false;
}

function addShelfBook(book) {
    if (!shelfRow || !book) {
        return null;
    }
    var empty = shelfRow.querySelector('.shelf-empty');
    if (empty) {
        empty.remove();
    }
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'shelf-book kind-' + (book.kind || 'kinetic_assay');
    button.setAttribute('role', 'option');
    button.setAttribute('aria-selected', 'false');
    button.setAttribute('aria-label', book.name || 'Lab book');
    button.title = book.name || '';
    button.dataset.bookId = String(book.id);
    button.dataset.name = book.name || '';
    button.dataset.kind = book.kindLabel || '';
    button.dataset.kindKey = book.kind || '';
    button.dataset.summary = book.summary || '';
    button.dataset.stats = book.stats || '';
    button.dataset.created = book.created || '';
    button.dataset.memberRole = book.memberRole || '';
    button.dataset.memberRoleLabel = book.memberRoleLabel || '';
    button.dataset.isCreator = book.isCreator ? '1' : '0';
    button.dataset.isOpen = book.isOpen ? '1' : '0';
    button.innerHTML = '<span class="shelf-book-title"></span><span class="shelf-book-edge" aria-hidden="true"></span>';
    button.querySelector('.shelf-book-title').textContent = book.name || '';
    var anchor = document.getElementById('bind-toggle');
    if (anchor) {
        shelfRow.insertBefore(button, anchor);
    } else {
        shelfRow.appendChild(button);
    }
    ensureLegendKind(book.kind);
    wireShelfBook(button);
    return button;
}

function showShelfFlash(message, isError) {
    var main = document.querySelector('.main-inner');
    if (!main || !message) {
        return;
    }
    var existing = main.querySelector('.flash.shelf-ajax-flash');
    if (existing) {
        existing.remove();
    }
    var flash = document.createElement('div');
    flash.className = 'flash shelf-ajax-flash ' + (isError ? 'error' : 'ok');
    flash.textContent = message;
    main.insertBefore(flash, main.firstChild);
}

document.querySelectorAll('.shelf-book[data-book-id]').forEach(wireShelfBook);

if (createForm) {
    createForm.addEventListener('submit', function (event) {
        event.preventDefault();
        var submitBtn = createForm.querySelector('button[type="submit"]');
        if (submitBtn) {
            submitBtn.disabled = true;
        }
        var data = new FormData(createForm);
        data.set('ajax', '1');
        fetch('books.php', {
            method: 'POST',
            headers: {
                'Accept': 'application/json'
            },
            body: data,
            credentials: 'same-origin'
        }).then(function (response) {
            return response.json().then(function (payload) {
                return { ok: response.ok, payload: payload };
            });
        }).then(function (result) {
            if (submitBtn) {
                submitBtn.disabled = false;
            }
            if (!result.payload || !result.payload.ok) {
                var err = (result.payload && result.payload.error) || 'Could not create the lab book.';
                var errorEl = createForm.querySelector('.flash.error');
                if (!errorEl) {
                    errorEl = document.createElement('p');
                    errorEl.className = 'flash error';
                    createForm.insertBefore(errorEl, createForm.querySelector('.form-grid'));
                }
                errorEl.textContent = err;
                return;
            }
            var errorEl = createForm.querySelector('.flash.error');
            if (errorEl) {
                errorEl.remove();
            }
            closeBinder();
            bindSelected = false;
            if (bindToggle) {
                bindToggle.classList.remove('is-selected');
            }
            var button = addShelfBook(result.payload.book);
            if (button) {
                selectBook(button);
            }
            if (nameInput && kindSelect && kindMeta[kindSelect.value]) {
                markNameTaken((result.payload.book && result.payload.book.name) || '');
                nameInput.value = kindMeta[kindSelect.value].suggested_name || kindMeta[kindSelect.value].default_name;
            }
        }).catch(function () {
            if (submitBtn) {
                submitBtn.disabled = false;
            }
            showShelfFlash('Could not create the lab book. Try again.', true);
        });
    });
}

var start = document.querySelector('.shelf-book[data-book-id="' + initialId + '"]') || document.querySelector('.shelf-book[data-book-id]');
if (start) {
    selectBook(start);
}

function playCoverCloseArrival(block) {
    if (!block) {
        return;
    }
    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (reduceMotion) {
        return;
    }
    block.classList.add('is-closing');
    window.requestAnimationFrame(function () {
        window.requestAnimationFrame(function () {
            block.classList.add('is-closing-run');
        });
    });
    window.setTimeout(function () {
        block.classList.remove('is-closing', 'is-closing-run');
    }, 780);
}

if (coverOnLoadId) {
    var coverBook = document.querySelector('.shelf-book[data-book-id="' + coverOnLoadId + '"]');
    if (coverBook) {
        openCover(coverBook);
        playCoverCloseArrival(document.querySelector('#cover-panel .book-block'));
    }
    if (window.history && window.history.replaceState) {
        var coverUrl = new URL(window.location.href);
        coverUrl.searchParams.delete('cover');
        window.history.replaceState({}, '', coverUrl.pathname + (coverUrl.search || '') + coverUrl.hash);
    }
}

<?php if ($showBinder): ?>
selectBind();
openBinder();
<?php endif; ?>
</script>
<?php
render_footer();
