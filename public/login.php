<?php

require __DIR__ . '/../includes/bootstrap.php';

if (current_user()) {
    redirect(current_lab_book() ? 'index.php' : 'books.php');
}

function login_safe_next(?string $next): string
{
    if (!is_string($next) || $next === '' || str_contains($next, '://') || str_starts_with($next, '//')) {
        return 'books.php';
    }
    return $next;
}

$error = '';
$mode = ($_POST['mode'] ?? $_GET['mode'] ?? 'signin') === 'register' ? 'register' : 'signin';
$name = trim($_POST['name'] ?? '');
$username = trim($_POST['username'] ?? '');
$next = login_safe_next($_POST['next'] ?? $_GET['next'] ?? '');
if (($next === 'books.php') && !isset($_POST['next']) && !isset($_GET['next'])) {
    $next = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $password = $_POST['password'] ?? '';
    $destination = login_safe_next($_POST['next'] ?? 'books.php');

    if ($mode === 'register') {
        $confirm = $_POST['password_confirm'] ?? '';
        if ($name === '' || strlen($name) > 80) {
            $error = 'Enter your name (up to 80 characters).';
        } elseif (!preg_match('/^[a-zA-Z0-9._-]{3,40}$/', $username)) {
            $error = 'Username must be 3–40 characters: letters, numbers, dot, underscore, or hyphen.';
        } elseif (strlen($password) < 8) {
            $error = 'Choose a password with at least 8 characters.';
        } elseif ($password !== $confirm) {
            $error = 'Password and confirmation do not match.';
        } else {
            $exists = db()->prepare('SELECT 1 FROM researcher WHERE username = ? AND deleted_at IS NULL');
            $exists->execute([$username]);
            if ($exists->fetchColumn()) {
                $error = 'That username is already taken.';
            } else {
                try {
                    // Account role is only a directory default; lab access comes from invites.
                    db()->prepare('
                        INSERT INTO researcher (name, role, username, password_hash)
                        VALUES (?, ?, ?, ?)
                    ')->execute([
                        $name,
                        'viewer',
                        $username,
                        password_hash($password, PASSWORD_DEFAULT),
                    ]);
                    session_regenerate_id(true);
                    $_SESSION['researcher_id'] = (int) db()->lastInsertId();
                    redirect($destination);
                } catch (PDOException $exception) {
                    $error = 'Could not create that account. Try a different username.';
                }
            }
        }
    } else {
        $stmt = db()->prepare('
            SELECT researcher_id, password_hash
            FROM researcher
            WHERE username = ? AND deleted_at IS NULL
        ');
        $stmt->execute([$username]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($password, $row['password_hash'])) {
            $error = 'That username and password do not match a researcher account.';
        } else {
            session_regenerate_id(true);
            $_SESSION['researcher_id'] = (int) $row['researcher_id'];
            redirect($destination);
        }
    }
}

$kindSpines = [
    'protein_quant' => 'Quant',
    'endpoint_elisa' => 'ELISA',
    'cell_viability' => 'Viability',
    'kinetic_assay' => 'Kinetic',
    'binding_affinity' => 'Binding',
    'microbial_growth' => 'Growth',
    'hts_screen' => 'HTS',
];
$foyerKinds = lab_book_kinds();
$nextQuery = $next !== '' ? '&next=' . rawurlencode($next) : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $mode === 'register' ? 'Register' : 'Sign in' ?> · PlateBook</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=IBM+Plex+Mono:wght@400;500&family=Literata:ital,opsz,wght@0,7..72,500;0,7..72,600;0,7..72,700;1,7..72,400&family=Source+Sans+3:ital,wght@0,400;0,500;0,600;1,400&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css?v=188">
</head>
<body class="login-body">
<div class="login-lamp" id="login-lamp" aria-hidden="true"></div>
<div class="login-stage">
    <div class="login-hero">
        <button type="button" class="mark mark-lg mark-interactive" id="mark-pulse" aria-label="PlateBook mark — tap to wake the reader">
        <span class="mark-book" aria-hidden="true">
            <span class="mark-leaf"></span>
            <span class="mark-leaf wells"></span>
        </span>
        </button>
        <p class="brand-kicker">Lab notebook</p>
        <h1 class="wordmark wordmark-hero"><span class="wm-plate">Plate</span><span class="wm-book">Book</span></h1>
        <p class="lede">Sign in to open a lab book linked to your microplate reader.</p>

        <div class="login-foyer" id="login-foyer">
            <p class="section-label">Lab types</p>
            <div class="login-shelf" aria-label="Lab types">
                <span class="login-shelf-rail" aria-hidden="true"></span>
                <span class="login-shelf-cheek login-shelf-cheek-left" aria-hidden="true"></span>
                <span class="login-shelf-cheek login-shelf-cheek-right" aria-hidden="true"></span>
                <?php foreach ($foyerKinds as $kindKey => $meta): ?>
                    <button
                        type="button"
                        class="login-spine kind-<?= h($kindKey) ?>"
                        data-label="<?= h($meta['label']) ?>"
                        data-summary="<?= h($meta['summary']) ?>"
                        aria-label="<?= h($meta['label']) ?>"
                    >
                        <span class="login-spine-title"><?= h($kindSpines[$kindKey] ?? $meta['label']) ?></span>
                    </button>
                <?php endforeach; ?>
                <span class="login-shelf-plank" aria-hidden="true">
                    <span class="login-shelf-plank-face"></span>
                </span>
            </div>
            <p class="login-shelf-caption" id="shelf-caption" aria-live="polite">Hover a book to preview a lab type.</p>
        </div>
    </div>
    <section class="login-console">
        <div class="login-tabs" role="tablist" aria-label="Account">
            <a class="login-tab<?= $mode === 'signin' ? ' is-active' : '' ?>" href="login.php?mode=signin<?= h($nextQuery) ?>">Sign in</a>
            <a class="login-tab<?= $mode === 'register' ? ' is-active' : '' ?>" href="login.php?mode=register<?= h($nextQuery) ?>">Register</a>
        </div>
        <h2><?= $mode === 'register' ? 'Create account' : 'Sign in' ?></h2>
        <?php if ($mode === 'register'): ?>
            <p class="lede">Your shelf stays empty until you create a lab book or accept an invite.</p>
        <?php endif; ?>
        <?php if ($error): ?>
            <p class="flash error"><?= h($error) ?></p>
        <?php endif; ?>
        <form method="post" action="login.php?mode=<?= h($mode) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="mode" value="<?= h($mode) ?>">
            <?php if ($next !== ''): ?>
                <input type="hidden" name="next" value="<?= h($next) ?>">
            <?php endif; ?>
            <div class="form-grid">
                <?php if ($mode === 'register'): ?>
                    <div class="field grow">
                        <label for="name">Name</label>
                        <input id="name" name="name" type="text" maxlength="80" autocomplete="name" value="<?= h($name) ?>" required>
                    </div>
                <?php endif; ?>
                <div class="field grow">
                    <label for="username">Username</label>
                    <input id="username" name="username" type="text" maxlength="40" autocomplete="username" value="<?= h($username) ?>" required>
                </div>
                <div class="field grow">
                    <label for="password">Password</label>
                    <input id="password" name="password" type="password" autocomplete="<?= $mode === 'register' ? 'new-password' : 'current-password' ?>" required>
                </div>
                <?php if ($mode === 'register'): ?>
                    <div class="field grow">
                        <label for="password_confirm">Confirm password</label>
                        <input id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" required>
                    </div>
                <?php endif; ?>
            </div>
            <button class="button" type="submit"><?= $mode === 'register' ? 'Create account' : 'Sign in' ?></button>
        </form>
    </section>
</div>
<script>
(function () {
    var lamp = document.getElementById('login-lamp');
    var caption = document.getElementById('shelf-caption');
    var defaultCaption = caption ? caption.textContent : '';
    var mark = document.getElementById('mark-pulse');
    var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    if (lamp && !reduceMotion) {
        document.addEventListener('pointermove', function (event) {
            lamp.style.setProperty('--lamp-x', event.clientX + 'px');
            lamp.style.setProperty('--lamp-y', event.clientY + 'px');
            lamp.classList.add('is-on');
        });
        document.addEventListener('pointerleave', function () {
            lamp.classList.remove('is-on');
        });
    }

    document.querySelectorAll('.login-spine').forEach(function (spine) {
        function preview() {
            if (!caption) return;
            caption.innerHTML = '<strong>' + spine.dataset.label + '</strong> — ' + spine.dataset.summary;
            document.querySelectorAll('.login-spine').forEach(function (other) {
                other.classList.toggle('is-active', other === spine);
            });
        }
        function clearPreview() {
            if (!caption) return;
            caption.textContent = defaultCaption;
            spine.classList.remove('is-active');
        }
        spine.addEventListener('mouseenter', preview);
        spine.addEventListener('focus', preview);
        spine.addEventListener('mouseleave', function () {
            if (document.activeElement !== spine) clearPreview();
        });
        spine.addEventListener('blur', clearPreview);
        spine.addEventListener('click', preview);
    });

    if (mark) {
        mark.addEventListener('click', function () {
            mark.classList.remove('is-awake');
            void mark.offsetWidth;
            mark.classList.add('is-awake');
        });
    }
})();
</script>
</body>
</html>
