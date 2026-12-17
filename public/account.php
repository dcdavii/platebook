<?php

require __DIR__ . '/../includes/bootstrap.php';
require_login();

$user = current_user();
$me = (int) $user['researcher_id'];
$error = '';
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'transfer_lead') {
            $bookId = (int) ($_POST['lab_book_id'] ?? 0);
            $successorId = (int) ($_POST['successor_id'] ?? 0);
            $successorName = transfer_lab_lead($bookId, $successorId, $me);
            $bookStmt = db()->prepare('SELECT name FROM lab_book WHERE lab_book_id = ?');
            $bookStmt->execute([$bookId]);
            $bookName = (string) ($bookStmt->fetchColumn() ?: 'lab book');
            flash('Lab-lead duties for ' . $bookName . ' transferred to ' . $successorName . '.');
            redirect('account.php');
        }

        if ($action === 'delete_account') {
            $confirm = trim((string) ($_POST['confirm_username'] ?? ''));
            if ($confirm !== (string) $user['username']) {
                throw new InvalidArgumentException('Type your username exactly to confirm account deletion.');
            }
            delete_researcher_account($me);
            flash('Your PlateBook account was deleted.');
            redirect('login.php');
        }

        throw new InvalidArgumentException('Choose an account action.');
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        $error = 'Could not update the account. Try again.';
    }
}

$blockingLeads = researcher_blocking_lead_books($me);
$leadTransfers = [];
foreach ($blockingLeads as $book) {
    $bookId = (int) $book['lab_book_id'];
    $leadTransfers[] = [
        'book' => $book,
        'successors' => researcher_lead_successors($bookId, $me),
    ];
}
$canDelete = $blockingLeads === [];

$membershipStmt = db()->prepare('
    SELECT b.lab_book_id, b.name, b.kind, m.role
    FROM lab_book_member m
    JOIN lab_book b ON b.lab_book_id = m.lab_book_id
    WHERE m.researcher_id = ? AND b.deleted_at IS NULL
    ORDER BY b.name
');
$membershipStmt->execute([$me]);
$memberships = $membershipStmt->fetchAll();

render_header('Account', 'books');
?>
<section class="page-guide">
    <p class="eyebrow">Account</p>
    <h1><?= h($user['name']) ?></h1>
    <p class="guide-lede">Manage your PlateBook sign-in. Lab leads must hand off sole lead duties before the account can be deleted.</p>
</section>

<section class="experiment-stage">
    <?php if ($error): ?>
        <p class="flash error"><?= h($error) ?></p>
    <?php endif; ?>
    <?php if ($notice): ?>
        <p class="flash"><?= h($notice) ?></p>
    <?php endif; ?>

    <div class="stack-form account-panel">
        <div class="guide-facts">
            <div>
                <span>Username</span>
                <strong><?= h($user['username']) ?></strong>
            </div>
            <div>
                <span>Shelf memberships</span>
                <strong><?= count($memberships) ?></strong>
            </div>
        </div>

        <?php if ($memberships): ?>
            <div>
                <h2>Your lab books</h2>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Lab book</th>
                            <th>Kind</th>
                            <th>Your role</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($memberships as $row): ?>
                            <tr>
                                <td><?= h($row['name']) ?></td>
                                <td><?= h(lab_book_kind_label((string) $row['kind'])) ?></td>
                                <td><?= h(role_label((string) $row['role'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <div>
            <h2>Lab-lead handoff</h2>
            <?php if (!$blockingLeads): ?>
                <p class="meta">You are not the sole lab lead on any book. Account deletion is allowed.</p>
            <?php else: ?>
                <p class="meta">Transfer lab-lead duties in each book below. If a book has no other collaborators, invite someone from the shelf cover first (or delete that book).</p>
                <?php foreach ($leadTransfers as $transfer): ?>
                    <?php
                    $book = $transfer['book'];
                    $bookId = (int) $book['lab_book_id'];
                    $successors = $transfer['successors'];
                    ?>
                    <form method="post" action="account.php" class="stack-form account-transfer-card">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="transfer_lead">
                        <input type="hidden" name="lab_book_id" value="<?= $bookId ?>">
                        <div class="form-grid">
                            <div class="field grow">
                                <label>Lab book</label>
                                <p class="lede" style="margin:0"><?= h($book['name']) ?> · <?= h(lab_book_kind_label((string) $book['kind'])) ?></p>
                            </div>
                            <div class="field grow">
                                <label for="successor-<?= $bookId ?>">New lab lead</label>
                                <?php if ($successors): ?>
                                    <select id="successor-<?= $bookId ?>" name="successor_id" required>
                                        <option value="">Choose a collaborator…</option>
                                        <?php foreach ($successors as $successor): ?>
                                            <option value="<?= (int) $successor['researcher_id'] ?>">
                                                <?= h($successor['name']) ?> (<?= h(role_label((string) $successor['role'])) ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <p class="meta">No other members on this book yet. Open it from the shelf, invite a collaborator, then return here.</p>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($successors): ?>
                            <div class="book-card-actions">
                                <button class="button" type="submit">Transfer lab lead</button>
                            </div>
                        <?php else: ?>
                            <div class="book-card-actions">
                                <a class="button ghost" href="books.php?cover=<?= $bookId ?>">Open on shelf</a>
                            </div>
                        <?php endif; ?>
                    </form>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="danger-zone">
            <h2>Delete account</h2>
            <p>This signs you out permanently. Assay history stays in lab books for remaining collaborators, but your memberships are removed and you cannot sign in again.</p>
            <?php if (!$canDelete): ?>
                <p class="flash error">Finish the lab-lead handoffs above before deleting your account.</p>
            <?php endif; ?>
            <form method="post" action="account.php" class="stack-form" onsubmit="return confirm('Delete your PlateBook account permanently?');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_account">
                <div class="field">
                    <label for="confirm_username">Type your username to confirm</label>
                    <input id="confirm_username" name="confirm_username" type="text" autocomplete="username" required <?= $canDelete ? '' : 'disabled' ?>>
                </div>
                <div class="book-card-actions">
                    <button class="button danger" type="submit" <?= $canDelete ? '' : 'disabled' ?>>Delete my account</button>
                    <a class="button ghost" href="books.php">Back to shelf</a>
                </div>
            </form>
        </div>
    </div>
</section>
<?php
render_footer();
