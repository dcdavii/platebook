<?php

require __DIR__ . '/../includes/bootstrap.php';

$token = trim($_GET['t'] ?? $_POST['token'] ?? '');
$invite = $token !== '' ? find_lab_book_invite($token) : null;
$error = '';
$accepted = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    require_login();
    $token = trim($_POST['token'] ?? '');
    try {
        $accepted = accept_lab_book_invite($token, (int) current_user()['researcher_id']);
        flash('Joined ' . $accepted['book_name'] . ' as ' . role_label($accepted['role']) . '.');
        redirect('books.php?cover=' . (int) $accepted['lab_book_id']);
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
        $invite = find_lab_book_invite($token);
    }
}

$user = current_user();
$valid = $invite
    && $invite['deleted_at'] === null
    && $invite['accepted_at'] === null
    && strtotime($invite['expires_at']) >= time();

if ($user) {
    render_header('Invite', 'books');
} else {
    // Minimal guest chrome for invite landing before sign-in.
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Invite · PlateBook</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=IBM+Plex+Mono:wght@400;500&family=IBM+Plex+Sans:ital,wght@0,400;0,500;0,600;1,400&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css?v=188">
</head>
<body class="login-body">
<div class="login-stage" style="grid-template-columns: 1fr; max-width: 560px;">
    <section class="login-console">
<?php
}
?>
<div class="page-head">
    <div>
        <p class="brand-kicker">Lab book invite</p>
        <h1><?= $valid ? h($invite['book_name']) : 'Invite' ?></h1>
        <?php if ($valid): ?>
            <p class="lede">You are invited to join this lab book as <strong><?= h(role_label($invite['role'])) ?></strong>. The link expires <?= h($invite['expires_at']) ?>.</p>
        <?php else: ?>
            <p class="lede">This invite link is missing, expired, or already used.</p>
        <?php endif; ?>
    </div>
</div>

<?php if ($error): ?>
    <p class="flash error"><?= h($error) ?></p>
<?php endif; ?>

<?php if ($valid && $user): ?>
    <form method="post" action="invite.php" class="stack-form">
        <?= csrf_field() ?>
        <input type="hidden" name="token" value="<?= h($token) ?>">
        <button class="button" type="submit">Accept invite</button>
        <a class="button ghost" href="books.php">Back to shelf</a>
    </form>
<?php elseif ($valid): ?>
    <p class="lede">Sign in or register an account to accept this invite.</p>
    <p class="actions">
        <a class="button" href="login.php?mode=signin&next=<?= urlencode('invite.php?t=' . $token) ?>">Sign in</a>
        <a class="button ghost" href="login.php?mode=register&next=<?= urlencode('invite.php?t=' . $token) ?>">Register</a>
    </p>
<?php else: ?>
    <p class="actions"><a class="button ghost" href="<?= $user ? 'books.php' : 'login.php' ?>"><?= $user ? 'Back to shelf' : 'Sign in' ?></a></p>
<?php endif; ?>

<?php
if ($user) {
    render_footer();
} else {
    echo '</section></div></body></html>';
}
