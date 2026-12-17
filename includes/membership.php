<?php

function book_role_enum_sql(): string
{
    return "'viewer','student','technician','facility_operator','analyst','lab_lead'";
}

function ensure_researcher_account_support(PDO $pdo): void
{
    $col = $pdo->query("SHOW COLUMNS FROM researcher LIKE 'deleted_at'")->fetch();
    if (!$col) {
        $pdo->exec('ALTER TABLE researcher ADD COLUMN deleted_at DATETIME NULL');
    }
}

function ensure_lab_book_membership(PDO $pdo): void
{
    ensure_researcher_account_support($pdo);

    $hasMember = (bool) $pdo->query("SHOW TABLES LIKE 'lab_book_member'")->fetchColumn();
    $createdMemberTable = false;
    if (!$hasMember) {
        $pdo->exec("
            CREATE TABLE lab_book_member (
                lab_book_id INT NOT NULL,
                researcher_id INT NOT NULL,
                role ENUM(" . book_role_enum_sql() . ") NOT NULL,
                added_by INT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (lab_book_id, researcher_id),
                CONSTRAINT lab_book_member_book FOREIGN KEY (lab_book_id) REFERENCES lab_book (lab_book_id) ON DELETE CASCADE,
                CONSTRAINT lab_book_member_researcher FOREIGN KEY (researcher_id) REFERENCES researcher (researcher_id),
                CONSTRAINT lab_book_member_added_by FOREIGN KEY (added_by) REFERENCES researcher (researcher_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $createdMemberTable = true;
    }

    $hasInvite = (bool) $pdo->query("SHOW TABLES LIKE 'lab_book_invite'")->fetchColumn();
    if (!$hasInvite) {
        $pdo->exec("
            CREATE TABLE lab_book_invite (
                invite_id INT NOT NULL AUTO_INCREMENT,
                lab_book_id INT NOT NULL,
                role ENUM(" . book_role_enum_sql() . ") NOT NULL,
                token CHAR(64) NOT NULL,
                created_by INT NOT NULL,
                created_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                accepted_by INT NULL,
                accepted_at DATETIME NULL,
                PRIMARY KEY (invite_id),
                UNIQUE KEY lab_book_invite_token (token),
                CONSTRAINT lab_book_invite_book FOREIGN KEY (lab_book_id) REFERENCES lab_book (lab_book_id) ON DELETE CASCADE,
                CONSTRAINT lab_book_invite_creator FOREIGN KEY (created_by) REFERENCES researcher (researcher_id),
                CONSTRAINT lab_book_invite_accepted FOREIGN KEY (accepted_by) REFERENCES researcher (researcher_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    // Always keep creators on the roster (insert-only). Demo seed roles run once
    // when the member table is first created — never overwrite live edits.
    backfill_lab_book_memberships($pdo, $createdMemberTable);
}

function backfill_lab_book_memberships(PDO $pdo, bool $seedDemoRoster = false): void
{
    $books = $pdo->query('SELECT lab_book_id, kind, created_by FROM lab_book WHERE deleted_at IS NULL')->fetchAll();
    if (!$books) {
        return;
    }

    // INSERT IGNORE: never clobber roles/removals from the Researchers UI.
    $insert = $pdo->prepare('
        INSERT IGNORE INTO lab_book_member (lab_book_id, researcher_id, role, added_by, created_at)
        VALUES (?, ?, ?, ?, ?)
    ');
    $now = date('Y-m-d H:i:s');
    $find = $pdo->prepare('SELECT researcher_id FROM researcher WHERE username = ?');

    foreach ($books as $book) {
        $bookId = (int) $book['lab_book_id'];
        $creatorId = (int) $book['created_by'];
        if ($creatorId > 0) {
            $insert->execute([$bookId, $creatorId, 'lab_lead', $creatorId, $now]);
        }

        if (!$seedDemoRoster) {
            continue;
        }

        // Prefer the shared per-kind demo roster (rotating lab leads) when available.
        $roster = function_exists('demo_roster_for_kind')
            ? demo_roster_for_kind((string) $book['kind'])
            : [
                'hpark' => 'lab_lead',
                'jadler' => 'analyst',
                'mchen' => 'technician',
                'cnguyen' => 'facility_operator',
                'akim' => 'student',
                'srivera' => 'viewer',
            ];

        foreach ($roster as $username => $role) {
            $find->execute([$username]);
            $researcherId = (int) $find->fetchColumn();
            if ($researcherId > 0) {
                $insert->execute([$bookId, $researcherId, $role, $creatorId, $now]);
            }
        }
    }
}

/** One-shot demo roster fill used by seed / fresh installs. Safe to call repeatedly (insert-only). */
function seed_demo_lab_book_memberships(PDO $pdo): void
{
    backfill_lab_book_memberships($pdo, true);
}

function add_lab_book_member(int $bookId, int $researcherId, string $role, ?int $addedBy = null): void
{
    $allowed = ['viewer', 'student', 'technician', 'facility_operator', 'analyst', 'lab_lead'];
    if (!in_array($role, $allowed, true)) {
        throw new InvalidArgumentException('Choose a valid collaborator role.');
    }

    db()->prepare('
        INSERT INTO lab_book_member (lab_book_id, researcher_id, role, added_by, created_at)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE role = VALUES(role), added_by = VALUES(added_by)
    ')->execute([
        $bookId,
        $researcherId,
        $role,
        $addedBy,
        date('Y-m-d H:i:s'),
    ]);
}

function count_lab_book_leads(int $bookId): int
{
    $stmt = db()->prepare("
        SELECT COUNT(*)
        FROM lab_book_member m
        JOIN researcher r ON r.researcher_id = m.researcher_id
        WHERE m.lab_book_id = ?
          AND m.role = 'lab_lead'
          AND r.deleted_at IS NULL
    ");
    $stmt->execute([$bookId]);
    return (int) $stmt->fetchColumn();
}

function require_lab_book_lead(int $bookId): void
{
    if (current_book_role($bookId) !== 'lab_lead') {
        throw new InvalidArgumentException('Only a lab lead for this book can manage collaborators.');
    }
}

function update_lab_book_member_role(int $bookId, int $researcherId, string $role): string
{
    $allowed = ['viewer', 'student', 'technician', 'facility_operator', 'analyst', 'lab_lead'];
    if (!in_array($role, $allowed, true)) {
        throw new InvalidArgumentException('Choose a valid collaborator role.');
    }
    require_lab_book_lead($bookId);

    $member = lab_book_membership($bookId, $researcherId);
    if (!$member) {
        throw new InvalidArgumentException('That researcher is not on this lab book.');
    }

    if ($member['role'] === $role) {
        return role_label($role);
    }

    if ($member['role'] === 'lab_lead' && $role !== 'lab_lead' && count_lab_book_leads($bookId) <= 1) {
        throw new InvalidArgumentException('Keep at least one lab lead on this lab book.');
    }

    db()->prepare('
        UPDATE lab_book_member
        SET role = ?
        WHERE lab_book_id = ? AND researcher_id = ?
    ')->execute([$role, $bookId, $researcherId]);

    return role_label($role);
}

function remove_lab_book_member(int $bookId, int $researcherId): string
{
    require_lab_book_lead($bookId);

    $member = lab_book_membership($bookId, $researcherId);
    if (!$member) {
        throw new InvalidArgumentException('That researcher is not on this lab book.');
    }

    if ($member['role'] === 'lab_lead' && count_lab_book_leads($bookId) <= 1) {
        throw new InvalidArgumentException('Keep at least one lab lead on this lab book.');
    }

    $nameStmt = db()->prepare('SELECT name FROM researcher WHERE researcher_id = ?');
    $nameStmt->execute([$researcherId]);
    $name = (string) ($nameStmt->fetchColumn() ?: 'Collaborator');

    db()->prepare('
        DELETE FROM lab_book_member
        WHERE lab_book_id = ? AND researcher_id = ?
    ')->execute([$bookId, $researcherId]);

    $me = (int) (current_user()['researcher_id'] ?? 0);
    if ($me === $researcherId) {
        $open = current_lab_book();
        if ($open && (int) $open['lab_book_id'] === $bookId) {
            close_lab_book();
        }
    }

    return $name;
}

function lab_book_membership(int $bookId, ?int $researcherId = null): ?array
{
    $researcherId = $researcherId ?? (int) (current_user()['researcher_id'] ?? 0);
    if ($researcherId < 1) {
        return null;
    }
    $stmt = db()->prepare('
        SELECT lab_book_id, researcher_id, role, added_by, created_at
        FROM lab_book_member
        WHERE lab_book_id = ? AND researcher_id = ?
    ');
    $stmt->execute([$bookId, $researcherId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function current_book_role(?int $bookId = null): ?string
{
    if ($bookId === null) {
        $book = current_lab_book();
        $bookId = $book ? (int) $book['lab_book_id'] : null;
    }
    if (!$bookId) {
        return null;
    }
    $membership = lab_book_membership($bookId);
    return $membership['role'] ?? null;
}

function user_lab_book_ids(?int $researcherId = null): array
{
    $researcherId = $researcherId ?? (int) (current_user()['researcher_id'] ?? 0);
    if ($researcherId < 1) {
        return [];
    }
    $stmt = db()->prepare('SELECT lab_book_id FROM lab_book_member WHERE researcher_id = ?');
    $stmt->execute([$researcherId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function create_lab_book_invite(int $bookId, string $role, int $createdBy, int $daysValid = 14): array
{
    $allowed = ['viewer', 'student', 'technician', 'facility_operator', 'analyst', 'lab_lead'];
    if (!in_array($role, $allowed, true)) {
        throw new InvalidArgumentException('Choose a role for the invite.');
    }
    if (current_book_role($bookId) !== 'lab_lead') {
        throw new InvalidArgumentException('Only a lab lead for this book can send invites.');
    }

    $token = bin2hex(random_bytes(32));
    $createdAt = date('Y-m-d H:i:s');
    $expiresAt = date('Y-m-d H:i:s', time() + ($daysValid * 86400));

    db()->prepare('
        INSERT INTO lab_book_invite (lab_book_id, role, token, created_by, created_at, expires_at)
        VALUES (?, ?, ?, ?, ?, ?)
    ')->execute([$bookId, $role, $token, $createdBy, $createdAt, $expiresAt]);

    $path = 'invite.php?t=' . urlencode($token);

    return [
        'invite_id' => (int) db()->lastInsertId(),
        'token' => $token,
        'role' => $role,
        'expires_at' => $expiresAt,
        'url' => $path,
        'absolute_url' => absolute_url($path),
    ];
}

function parse_invite_emails(string $raw): array
{
    $parts = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $emails = [];
    foreach ($parts as $part) {
        $email = strtolower(trim($part, " \t\n\r\0\x0B<>"));
        if ($email === '') {
            continue;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid email address: ' . $email);
        }
        $emails[$email] = true;
    }
    $list = array_keys($emails);
    if ($list === []) {
        throw new InvalidArgumentException('Enter at least one recipient email address.');
    }
    if (count($list) > 20) {
        throw new InvalidArgumentException('Send at most 20 invites at a time.');
    }
    return $list;
}

function invite_mail_body(array $invite, string $bookName, array $sender): array
{
    $url = $invite['absolute_url'] ?? absolute_url($invite['url'] ?? '');
    $role = role_label($invite['role'] ?? 'viewer');
    $subject = 'PlateBook invite: ' . $bookName;
    $body = ($sender['name'] ?? 'A collaborator') . ' invited you to the PlateBook lab book "'
        . $bookName . '" as ' . $role . ".\n\n"
        . 'Open this link to join (expires ' . ($invite['expires_at'] ?? 'soon') . "):\n"
        . $url . "\n\n"
        . "If you do not have an account yet, you can register from the invite page.\n";
    return ['subject' => $subject, 'body' => $body, 'url' => $url];
}

/** @return 'mail'|'outbox'|false */
function send_lab_book_invite_mail(string $to, array $invite, string $bookName, array $sender)
{
    $mail = invite_mail_body($invite, $bookName, $sender);
    $host = preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
    $headers = implode("\r\n", [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'From: PlateBook <noreply@' . $host . '>',
    ]);
    if (@mail($to, '=?UTF-8?B?' . base64_encode($mail['subject']) . '?=', $mail['body'], $headers)) {
        return 'mail';
    }

    // Local/XAMPP fallback so invites are still deliverable without SMTP.
    $outbox = dirname(__DIR__) . '/storage/outbox';
    if (!is_dir($outbox) && !@mkdir($outbox, 0775, true) && !is_dir($outbox)) {
        return false;
    }
    $safe = preg_replace('/[^a-z0-9._+-]+/i', '_', $to) ?: 'recipient';
    $path = $outbox . '/' . date('Ymd-His') . '-' . $safe . '.txt';
    $contents = "To: {$to}\nSubject: {$mail['subject']}\n\n{$mail['body']}";
    return @file_put_contents($path, $contents) !== false ? 'outbox' : false;
}

function send_lab_book_invites(int $bookId, string $role, string $emailRaw, int $createdBy): array
{
    $emails = parse_invite_emails($emailRaw);
    $stmt = db()->prepare('SELECT name FROM lab_book WHERE lab_book_id = ? AND deleted_at IS NULL');
    $stmt->execute([$bookId]);
    $bookName = $stmt->fetchColumn();
    if (!$bookName) {
        throw new InvalidArgumentException('That lab book was not found.');
    }

    $sender = current_user() ?? ['name' => 'A collaborator'];
    $sent = [];
    $outbox = [];
    $failed = [];

    foreach ($emails as $email) {
        $invite = create_lab_book_invite($bookId, $role, $createdBy);
        $delivery = send_lab_book_invite_mail($email, $invite, (string) $bookName, $sender);
        if ($delivery === 'mail') {
            $sent[] = $email;
        } elseif ($delivery === 'outbox') {
            $outbox[] = $email;
        } else {
            $failed[] = [
                'email' => $email,
                'url' => $invite['absolute_url'],
            ];
        }
    }

    return [
        'book_name' => (string) $bookName,
        'role' => $role,
        'sent' => $sent,
        'outbox' => $outbox,
        'failed' => $failed,
    ];
}

function find_lab_book_invite(string $token): ?array
{
    $stmt = db()->prepare('
        SELECT i.*, b.name AS book_name, b.kind, b.deleted_at
        FROM lab_book_invite i
        JOIN lab_book b ON b.lab_book_id = i.lab_book_id
        WHERE i.token = ?
    ');
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function accept_lab_book_invite(string $token, int $researcherId): array
{
    $invite = find_lab_book_invite($token);
    if (!$invite || $invite['deleted_at'] !== null) {
        throw new InvalidArgumentException('That invite link is not valid.');
    }
    if ($invite['accepted_at'] !== null) {
        throw new InvalidArgumentException('That invite has already been used.');
    }
    if (strtotime($invite['expires_at']) < time()) {
        throw new InvalidArgumentException('That invite has expired.');
    }

    $bookId = (int) $invite['lab_book_id'];
    add_lab_book_member($bookId, $researcherId, $invite['role'], (int) $invite['created_by']);
    db()->prepare('
        UPDATE lab_book_invite
        SET accepted_by = ?, accepted_at = ?
        WHERE invite_id = ? AND accepted_at IS NULL
    ')->execute([$researcherId, date('Y-m-d H:i:s'), (int) $invite['invite_id']]);

    return [
        'lab_book_id' => $bookId,
        'book_name' => $invite['book_name'],
        'role' => $invite['role'],
    ];
}

function lab_book_members(int $bookId): array
{
    $stmt = db()->prepare('
        SELECT m.researcher_id, m.role, m.created_at, r.name, r.username
        FROM lab_book_member m
        JOIN researcher r ON r.researcher_id = m.researcher_id
        WHERE m.lab_book_id = ?
          AND r.deleted_at IS NULL
        ORDER BY ' . role_sort_sql('m') . ', r.name
    ');
    $stmt->execute([$bookId]);
    return $stmt->fetchAll();
}

/** Lab books where this researcher is the only lab lead (blocks account deletion). */
function researcher_blocking_lead_books(int $researcherId): array
{
    if ($researcherId < 1) {
        return [];
    }
    $stmt = db()->prepare("
        SELECT b.lab_book_id, b.name, b.kind
        FROM lab_book b
        JOIN lab_book_member me
            ON me.lab_book_id = b.lab_book_id
           AND me.researcher_id = ?
           AND me.role = 'lab_lead'
        WHERE b.deleted_at IS NULL
          AND (
              SELECT COUNT(*)
              FROM lab_book_member leads
              JOIN researcher lr ON lr.researcher_id = leads.researcher_id
              WHERE leads.lab_book_id = b.lab_book_id
                AND leads.role = 'lab_lead'
                AND lr.deleted_at IS NULL
          ) = 1
        ORDER BY b.name
    ");
    $stmt->execute([$researcherId]);
    return $stmt->fetchAll();
}

/** Other active members who can receive lab-lead duties. */
function researcher_lead_successors(int $bookId, int $exceptResearcherId): array
{
    $stmt = db()->prepare("
        SELECT r.researcher_id, r.name, r.username, m.role
        FROM lab_book_member m
        JOIN researcher r ON r.researcher_id = m.researcher_id
        WHERE m.lab_book_id = ?
          AND m.researcher_id <> ?
          AND r.deleted_at IS NULL
        ORDER BY " . role_sort_sql('m') . ', r.name
    ');
    $stmt->execute([$bookId, $exceptResearcherId]);
    return $stmt->fetchAll();
}

/**
 * Promote another member to lab lead and step down from sole-lead duty.
 * Caller must already be a lab lead on the book.
 */
function transfer_lab_lead(int $bookId, int $successorId, ?int $fromResearcherId = null): string
{
    $fromResearcherId = $fromResearcherId ?? (int) (current_user()['researcher_id'] ?? 0);
    if ($fromResearcherId < 1) {
        throw new InvalidArgumentException('Sign in to transfer lab-lead duties.');
    }
    if ($successorId === $fromResearcherId) {
        throw new InvalidArgumentException('Choose another collaborator to receive lab-lead duties.');
    }

    $from = lab_book_membership($bookId, $fromResearcherId);
    if (!$from || $from['role'] !== 'lab_lead') {
        throw new InvalidArgumentException('Only a lab lead for this book can transfer that role.');
    }

    $successor = lab_book_membership($bookId, $successorId);
    if (!$successor) {
        throw new InvalidArgumentException('That researcher is not on this lab book. Invite them first.');
    }

    $nameStmt = db()->prepare('SELECT name FROM researcher WHERE researcher_id = ? AND deleted_at IS NULL');
    $nameStmt->execute([$successorId]);
    $successorName = (string) ($nameStmt->fetchColumn() ?: '');
    if ($successorName === '') {
        throw new InvalidArgumentException('That researcher account is not available.');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            UPDATE lab_book_member
            SET role = 'lab_lead'
            WHERE lab_book_id = ? AND researcher_id = ?
        ")->execute([$bookId, $successorId]);

        $pdo->prepare("
            UPDATE lab_book_member
            SET role = 'analyst'
            WHERE lab_book_id = ? AND researcher_id = ?
        ")->execute([$bookId, $fromResearcherId]);

        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    return $successorName;
}

/**
 * Soft-delete the researcher account. Historical assay records keep their IDs;
 * memberships and unused invites are removed. Blocked while the user is sole lab lead.
 */
function delete_researcher_account(int $researcherId): void
{
    if ($researcherId < 1) {
        throw new InvalidArgumentException('That account was not found.');
    }

    $blocking = researcher_blocking_lead_books($researcherId);
    if ($blocking !== []) {
        $names = array_map(static fn(array $row): string => (string) $row['name'], $blocking);
        throw new InvalidArgumentException(
            'Transfer lab-lead duties in every book you solely lead before deleting your account: '
            . implode(', ', $names) . '.'
        );
    }

    $pdo = db();
    $stmt = $pdo->prepare('SELECT researcher_id, username FROM researcher WHERE researcher_id = ? AND deleted_at IS NULL');
    $stmt->execute([$researcherId]);
    $row = $stmt->fetch();
    if (!$row) {
        throw new InvalidArgumentException('That account was not found.');
    }

    $tombstoneUser = 'deleted_' . $researcherId;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM lab_book_member WHERE researcher_id = ?')->execute([$researcherId]);
        $pdo->prepare('DELETE FROM lab_book_invite WHERE created_by = ? AND accepted_at IS NULL')->execute([$researcherId]);
        $pdo->prepare('UPDATE lab_book_invite SET accepted_by = NULL WHERE accepted_by = ?')->execute([$researcherId]);
        $pdo->prepare("
            UPDATE researcher
            SET deleted_at = ?, username = ?, password_hash = ?, name = ?
            WHERE researcher_id = ?
        ")->execute([
            date('Y-m-d H:i:s'),
            $tombstoneUser,
            '!',
            'Deleted account',
            $researcherId,
        ]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    if ((int) ($_SESSION['researcher_id'] ?? 0) === $researcherId) {
        close_lab_book();
        unset($_SESSION['researcher_id']);
    }
}
