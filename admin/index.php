<?php

declare(strict_types=1);

require dirname(__DIR__).'/lib/waitlist.php';
require dirname(__DIR__).'/lib/waitlist-pdf.php';

$config = require dirname(__DIR__).'/config.php';
$httpsFlag = strtolower(trim((string) ($_SERVER['HTTPS'] ?? '')));
$isHttps = in_array($httpsFlag, ['on', '1', 'https'], true)
    || (string) ($_SERVER['REQUEST_SCHEME'] ?? '') === 'https'
    || ((bool) ($config['admin_trust_proxy_https'] ?? false)
        && strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https');
$requestHost = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
$requestHost = preg_replace('/:\\d+$/', '', $requestHost) ?? $requestHost;
$requestHost = trim($requestHost, '[]');
$remoteAddress = strtolower(trim((string) ($_SERVER['REMOTE_ADDR'] ?? '')));
$isLocalHost = in_array($requestHost, ['localhost', '127.0.0.1', '::1'], true)
    && in_array($remoteAddress, ['127.0.0.1', '::1'], true);
if ((bool) ($config['admin_require_https'] ?? true) && ! $isHttps && ! $isLocalHost) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo "Admin sign-in requires HTTPS.\n";
    exit;
}
session_name('clikessence_waitlist_admin');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Lax',
    'path' => '/',
]);
session_start();
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

function admin_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_csrf_token(): string
{
    if (! isset($_SESSION['admin_csrf']) || ! is_string($_SESSION['admin_csrf'])) {
        $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['admin_csrf'];
}

function admin_csrf_valid(): bool
{
    $submitted = (string) ($_POST['_token'] ?? '');

    return $submitted !== '' && hash_equals(admin_csrf_token(), $submitted);
}

function admin_role_label(string $role): string
{
    return match ($role) {
        'creator' => 'Creators',
        'business' => 'Businesses',
        default => 'All signups',
    };
}

function admin_display_date(string $value): string
{
    $timestamp = strtotime($value);

    return $timestamp === false ? $value : gmdate('Y-m-d H:i', $timestamp);
}

function admin_rows(PDO $pdo, string $role, string $search): array
{
    $where = [];
    $values = [];
    if (in_array($role, ['creator', 'business'], true)) {
        $where[] = 'role = ?';
        $values[] = $role;
    }
    if ($search !== '') {
        $where[] = '(email LIKE ? OR phone LIKE ?)';
        $values[] = '%'.$search.'%';
        $values[] = '%'.$search.'%';
    }
    $sql = 'SELECT id, role, email, phone, created_at FROM waitlist';
    if ($where !== []) {
        $sql .= ' WHERE '.implode(' AND ', $where);
    }
    $sql .= ' ORDER BY created_at DESC, id DESC';
    $statement = $pdo->prepare($sql);
    $statement->execute($values);

    return $statement->fetchAll();
}

function admin_csv_cell(string $value): string
{
    if (preg_match('/^[\x00-\x20]*[=+\-@]/', $value) === 1) {
        return "'".$value;
    }

    return $value;
}

$error = '';
$notice = '';
$isAuthenticated = isset($_SESSION['waitlist_admin_at'], $_SESSION['waitlist_admin_id'], $_SESSION['waitlist_admin_version'])
    && is_int($_SESSION['waitlist_admin_at'])
    && is_int($_SESSION['waitlist_admin_id'])
    && is_int($_SESSION['waitlist_admin_version'])
    && (time() - $_SESSION['waitlist_admin_at']) <= 14400;

if (! $isAuthenticated && isset($_SESSION['waitlist_admin_at'])) {
    $_SESSION = [];
    session_regenerate_id(true);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (! admin_csrf_valid()) {
        $error = 'This form expired. Refresh the page and try again.';
    } elseif ((string) ($_POST['action'] ?? '') === 'login') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        try {
            $loginStore = waitlist_open($config);
            $loginIpHash = hash('sha256', 'admin-login|'.(string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
            if (waitlist_admin_login_blocked($loginStore, $loginIpHash, time())) {
                $error = 'Too many sign-in attempts. Wait 15 minutes and try again.';
            } else {
                $admin = strlen($email) <= 160 && strlen($password) <= 4096
                    ? waitlist_admin_by_email($loginStore, $email)
                    : null;
                if (is_array($admin) && password_verify($password, (string) $admin['password_hash'])) {
                    waitlist_admin_login_succeeded($loginStore, $loginIpHash);
                    waitlist_admin_mark_login($loginStore, (int) $admin['id']);
                    session_regenerate_id(true);
                    $_SESSION['waitlist_admin_at'] = time();
                    $_SESSION['waitlist_admin_id'] = (int) $admin['id'];
                    $_SESSION['waitlist_admin_version'] = (int) $admin['credential_version'];
                    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
                    header('Location: /admin/');
                    exit;
                }
                waitlist_admin_login_failed($loginStore, $loginIpHash, time());
                $error = 'The email or password is incorrect.';
            }
        } catch (Throwable) {
            $error = 'The MySQL database is unavailable. Check the database settings in config.php.';
        }
    } elseif ((string) ($_POST['action'] ?? '') === 'update_profile' && $isAuthenticated) {
        try {
            $profileStore = waitlist_open($config);
            waitlist_run_pending_migrations($profileStore->pdo);
            $profileAdmin = waitlist_admin_by_id($profileStore, (int) $_SESSION['waitlist_admin_id']);
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $currentPassword = (string) ($_POST['current_password'] ?? '');
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $newPasswordConfirmation = (string) ($_POST['new_password_confirmation'] ?? '');

            if (! is_array($profileAdmin)) {
                $error = 'The admin account could not be found. Sign in again.';
                $_SESSION = [];
                session_regenerate_id(true);
            } elseif (! password_verify($currentPassword, (string) $profileAdmin['password_hash'])) {
                $error = 'Enter your current password to save profile changes.';
            } elseif (strlen($email) > 160 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $error = 'Enter a valid email address no longer than 160 characters.';
            } elseif ($newPassword !== '' && (strlen($newPassword) < 12 || strlen($newPassword) > 4096)) {
                $error = 'A new password must be between 12 and 4096 bytes.';
            } elseif ($newPassword !== '' && ! hash_equals($newPassword, $newPasswordConfirmation)) {
                $error = 'The new passwords did not match.';
            } elseif ($newPassword === '' && $newPasswordConfirmation !== '') {
                $error = 'Leave password confirmation blank when you are not changing the password.';
            } elseif ((int) ($profileAdmin['must_change_password'] ?? 0) === 1 && $newPassword === '') {
                $error = 'Set a new password before using the admin panel.';
            } else {
                $passwordHash = $newPassword === ''
                    ? (string) $profileAdmin['password_hash']
                    : password_hash($newPassword, PASSWORD_DEFAULT);
                if (! is_string($passwordHash)) {
                    throw new RuntimeException('Could not hash the new admin password.');
                }
                try {
                    $update = $profileStore->pdo->prepare(
                        'UPDATE waitlist_admins
                         SET email = ?, password_hash = ?, must_change_password = 0,
                             credential_version = credential_version + 1, updated_at = UTC_TIMESTAMP()
                         WHERE id = ?'
                    );
                    $update->execute([$email, $passwordHash, (int) $profileAdmin['id']]);
                    $updatedAdmin = waitlist_admin_by_id($profileStore, (int) $profileAdmin['id']);
                    if (! is_array($updatedAdmin)) {
                        throw new RuntimeException('The updated admin account could not be loaded.');
                    }
                    session_regenerate_id(true);
                    $_SESSION['waitlist_admin_at'] = time();
                    $_SESSION['waitlist_admin_id'] = (int) $updatedAdmin['id'];
                    $_SESSION['waitlist_admin_version'] = (int) $updatedAdmin['credential_version'];
                    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
                    $notice = 'Admin profile updated.';
                } catch (PDOException $error) {
                    if ($error->getCode() === '23000') {
                        $error = 'That email address is already assigned to an admin account.';
                    } else {
                        throw $error;
                    }
                }
            }
        } catch (WaitlistMigrationException $migrationError) {
            $error = 'A database update failed ('.$migrationError->migrationId.'). Check the server error log.';
        } catch (Throwable) {
            $error = 'The profile could not be saved. Check the MySQL connection and try again.';
        }
    } elseif ((string) ($_POST['action'] ?? '') === 'logout' && $isAuthenticated) {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: /admin/');
        exit;
    }
}

$isAuthenticated = isset($_SESSION['waitlist_admin_at'], $_SESSION['waitlist_admin_id'], $_SESSION['waitlist_admin_version'])
    && is_int($_SESSION['waitlist_admin_at'])
    && is_int($_SESSION['waitlist_admin_id'])
    && is_int($_SESSION['waitlist_admin_version'])
    && (time() - $_SESSION['waitlist_admin_at']) <= 14400;
$role = (string) ($_GET['role'] ?? 'all');
if (! in_array($role, ['all', 'creator', 'business'], true)) {
    $role = 'all';
}
$search = trim((string) ($_GET['q'] ?? ''));
$search = function_exists('mb_substr') ? mb_substr($search, 0, 160) : substr($search, 0, 160);
$rows = [];
$counts = ['all' => 0, 'creator' => 0, 'business' => 0];
$total = 0;
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 50;
$pages = 1;
$adminProfile = null;
$isProfilePage = (string) ($_GET['page'] ?? '') === 'profile';

if ($isAuthenticated) {
    try {
        $store = waitlist_open($config);
        waitlist_run_pending_migrations($store->pdo);
        $adminProfile = waitlist_admin_by_id($store, (int) $_SESSION['waitlist_admin_id']);
        if (! is_array($adminProfile)
            || (int) $adminProfile['credential_version'] !== (int) $_SESSION['waitlist_admin_version']) {
            $_SESSION = [];
            session_regenerate_id(true);
            $isAuthenticated = false;
            $adminProfile = null;
        } else {
            if ((int) ($adminProfile['must_change_password'] ?? 0) === 1 && ! $isProfilePage) {
                header('Location: /admin/?page=profile&first_login=1');
                exit;
            }
            $countStatement = $store->pdo->query("SELECT role, COUNT(*) AS total FROM waitlist GROUP BY role");
            foreach ($countStatement->fetchAll() as $countRow) {
                $countRole = (string) ($countRow['role'] ?? '');
                if (isset($counts[$countRole])) {
                    $counts[$countRole] = (int) $countRow['total'];
                }
            }
            $counts['all'] = $counts['creator'] + $counts['business'];
            if (! $isProfilePage && isset($_GET['export']) && in_array((string) $_GET['export'], ['csv', 'pdf'], true)) {
                $exportRows = admin_rows($store->pdo, $role, $search);
                $roleSlug = $role === 'all' ? 'all' : $role.'s';
                if ((string) $_GET['export'] === 'csv') {
                    header('Content-Type: text/csv; charset=utf-8');
                    header('Content-Disposition: attachment; filename="clikessence-waitlist-'.$roleSlug.'-'.gmdate('Y-m-d').'.csv"');
                    header('Cache-Control: no-store');
                    echo "\xEF\xBB\xBF";
                    $output = fopen('php://output', 'wb');
                    fputcsv($output, ['Type', 'Email', 'Phone', 'Joined (UTC)'], ',', '"', '');
                    foreach ($exportRows as $rowData) {
                        fputcsv($output, [
                            admin_csv_cell(ucfirst((string) $rowData['role'])),
                            admin_csv_cell((string) $rowData['email']),
                            admin_csv_cell((string) $rowData['phone']),
                            admin_csv_cell((string) $rowData['created_at']),
                        ], ',', '"', '');
                    }
                    fclose($output);
                    exit;
                }
                $pdf = waitlist_pdf_document($exportRows, admin_role_label($role), gmdate('Y-m-d H:i'));
                header('Content-Type: application/pdf');
                header('Content-Disposition: attachment; filename="clikessence-waitlist-'.$roleSlug.'-'.gmdate('Y-m-d').'.pdf"');
                header('Content-Length: '.strlen($pdf));
                header('Cache-Control: no-store');
                echo $pdf;
                exit;
            }

            if (! $isProfilePage) {
                $where = [];
                $values = [];
                if (in_array($role, ['creator', 'business'], true)) {
                    $where[] = 'role = ?';
                    $values[] = $role;
                }
                if ($search !== '') {
                    $where[] = '(email LIKE ? OR phone LIKE ?)';
                    $values[] = '%'.$search.'%';
                    $values[] = '%'.$search.'%';
                }
                $countSql = 'SELECT COUNT(*) FROM waitlist'.($where === [] ? '' : ' WHERE '.implode(' AND ', $where));
                $countQuery = $store->pdo->prepare($countSql);
                $countQuery->execute($values);
                $total = (int) $countQuery->fetchColumn();
                $pages = max(1, (int) ceil($total / $perPage));
                $page = min($page, $pages);
                $offset = ($page - 1) * $perPage;
                $listSql = 'SELECT id, role, email, phone, created_at FROM waitlist'.($where === [] ? '' : ' WHERE '.implode(' AND ', $where)).' ORDER BY created_at DESC, id DESC LIMIT '.$perPage.' OFFSET '.$offset;
                $listQuery = $store->pdo->prepare($listSql);
                $listQuery->execute($values);
                $rows = $listQuery->fetchAll();
            }
        }
    } catch (WaitlistMigrationException $migrationError) {
        $error = 'A database update failed ('.$migrationError->migrationId.'). Check the server error log before using the waitlist.';
        $rows = [];
    } catch (Throwable) {
        $error = 'The MySQL database is unavailable. Check the database settings in config.php.';
    }
}

$token = admin_csrf_token();
$baseQuery = ['role' => $role];
if ($search !== '') {
    $baseQuery['q'] = $search;
}
$exportQuery = http_build_query($baseQuery);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <meta name="theme-color" content="#061431">
  <title>Waitlist admin | ClikEssence</title>
  <style>
    :root{--ink:#061431;--navy:#0c2860;--blue:#16379e;--sky:#209bf9;--orange:#ef751f;--pale:#eaf5ff;--line:#dce6f1;--muted:#71819a;--surface:#fff;--shadow:0 18px 48px rgba(6,20,49,.09)}
    *{box-sizing:border-box}body{margin:0;background:#f5f8fc;color:var(--ink);font:14px/1.55 "Open Sans",Arial,sans-serif}a{color:inherit}.shell{max-width:1320px;margin:auto;padding:26px 30px 50px}.topbar{display:flex;align-items:center;justify-content:space-between;gap:18px;margin-bottom:28px}.brand{display:flex;align-items:center;gap:12px;text-decoration:none}.brand img{width:174px;height:auto}.brand span{border-left:1px solid var(--line);padding-left:12px;color:var(--muted);font-size:12px}.logout{border:1px solid var(--line);border-radius:10px;background:#fff;color:var(--navy);padding:9px 14px;font-weight:700;cursor:pointer}.hero{display:flex;align-items:flex-end;justify-content:space-between;gap:24px;margin-bottom:24px}.eyebrow{display:flex;align-items:center;gap:8px;color:var(--blue);font-size:11px;font-weight:800;letter-spacing:.12em;text-transform:uppercase}.eyebrow:before{width:18px;height:3px;border-radius:3px;background:var(--orange);content:""}.hero h1{margin:8px 0 3px;font-size:clamp(27px,4vw,38px);line-height:1.13;letter-spacing:-.04em}.hero p{margin:0;color:var(--muted)}.counts{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin:0 0 22px}.count{padding:17px 19px;border:1px solid var(--line);border-radius:15px;background:#fff;box-shadow:0 8px 22px rgba(6,20,49,.035)}.count small{display:block;color:var(--muted);font-weight:700}.count strong{display:block;margin-top:3px;font-size:25px;line-height:1.2}.panel{overflow:hidden;border:1px solid var(--line);border-radius:17px;background:var(--surface);box-shadow:var(--shadow)}.tabs{display:flex;gap:7px;padding:13px 17px;border-bottom:1px solid var(--line);background:linear-gradient(90deg,#f9fcff,#fff)}.tab{display:inline-flex;align-items:center;gap:8px;padding:9px 12px;border-radius:10px;color:#5b6c84;text-decoration:none;font-size:12px;font-weight:800}.tab.active{background:var(--pale);color:var(--blue)}.tab b{display:inline-grid;min-width:22px;height:22px;place-items:center;border-radius:999px;background:rgba(6,20,49,.06);font-size:10px}.tools{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:15px 17px;border-bottom:1px solid var(--line)}.search{display:flex;gap:8px;flex:1;max-width:490px}.search input{width:100%;min-width:0;border:1px solid var(--line);border-radius:10px;padding:10px 12px;font:inherit;outline:none}.search input:focus{border-color:#79bdf7;box-shadow:0 0 0 3px rgba(32,155,249,.12)}.button{display:inline-flex;align-items:center;justify-content:center;min-height:39px;padding:0 13px;border:0;border-radius:10px;background:var(--blue);color:#fff;text-decoration:none;font:inherit;font-size:12px;font-weight:700;cursor:pointer}.button.secondary{border:1px solid var(--line);background:#fff;color:var(--navy)}.exports{display:flex;gap:8px;flex-wrap:wrap}.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th,td{padding:13px 17px;border-bottom:1px solid #edf1f6;vertical-align:middle}th{background:#fbfcfe;color:#728197;font-size:10px;letter-spacing:.07em;text-transform:uppercase}td{font-size:12px}td.email{font-weight:700;overflow-wrap:anywhere}.type{display:inline-flex;padding:4px 8px;border-radius:999px;background:#eef5ff;color:var(--blue);font-size:10px;font-weight:800}.type.business{background:#fff3e9;color:#aa4a0a}.phone{white-space:nowrap}.date{color:#61728a;white-space:nowrap}.empty{padding:46px 20px;text-align:center;color:var(--muted)}.empty strong{display:block;margin-bottom:4px;color:var(--ink)}.pagination{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:14px 17px;color:var(--muted);font-size:12px}.pager{display:flex;gap:7px}.alert{margin:0 0 18px;padding:12px 14px;border:1px solid #f0c3bb;border-radius:11px;background:#fff5f2;color:#8d2f20;font-size:13px}.login-wrap{min-height:100vh;display:grid;place-items:center;padding:24px}.login-card{width:min(100%,430px);padding:34px;border:1px solid var(--line);border-radius:20px;background:#fff;box-shadow:var(--shadow)}.login-card img{width:190px;height:auto}.login-card h1{margin:27px 0 5px;font-size:28px;letter-spacing:-.03em}.login-card p{margin:0 0 22px;color:var(--muted)}.field{display:grid;gap:6px;margin:0 0 15px}.field label{font-size:12px;font-weight:800}.field input{width:100%;border:1px solid var(--line);border-radius:10px;padding:12px;font:inherit}.login-card .button{width:100%;min-height:45px;margin-top:3px}.login-card .setup{padding:12px;border-radius:10px;background:#fff7e8;color:#77551b;font-size:12px}.muted{color:var(--muted)}
    .top-actions{display:flex;align-items:center;gap:8px}.profile-panel{max-width:760px;padding:24px}.profile-panel h2{margin:0 0 6px;font-size:20px}.profile-panel p{margin:0 0 20px;color:var(--muted)}.profile-form{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}.profile-form .field{margin-bottom:16px}.profile-form .wide{grid-column:1/-1}.profile-form input{min-height:44px}.profile-hint{grid-column:1/-1;margin:0 0 18px!important;padding:11px 13px;border-radius:10px;background:var(--pale);font-size:12px}.notice{margin:0 0 18px;padding:12px 14px;border:1px solid #bfe3ca;border-radius:11px;background:#f0fff4;color:#24643b;font-size:13px}
    @media(max-width:700px){.shell{padding:18px 13px 35px}.topbar{margin-bottom:24px}.brand img{width:145px}.brand span{font-size:11px}.hero{display:block}.hero p{font-size:12px}.counts{gap:8px}.count{padding:12px 11px;border-radius:12px}.count strong{font-size:21px}.count small{font-size:10px}.tools{align-items:stretch;flex-direction:column}.search{max-width:none}.exports .button{flex:1}.tabs{overflow-x:auto}.tab{white-space:nowrap;padding:8px 10px}th,td{padding:11px 12px}.pagination{align-items:flex-start;flex-direction:column}.login-card{padding:25px 20px}.top-actions{gap:6px}.profile-panel{padding:18px}.profile-form{display:block}}
  </style>
</head>
<body>
<?php if (! $isAuthenticated): ?>
  <main class="login-wrap">
    <section class="login-card" aria-labelledby="login-title">
      <a href="/" aria-label="ClikEssence homepage"><img src="/assets/clikessence-logo-color.png" alt="ClikEssence"></a>
      <h1 id="login-title">Waitlist admin</h1>
      <p>Sign in to view creator and business signups.</p>
      <?php if ($error !== ''): ?><div class="alert" role="alert"><?= admin_escape($error) ?></div><?php endif; ?>
      <form method="post" action="/admin/">
        <input type="hidden" name="_token" value="<?= admin_escape($token) ?>">
        <input type="hidden" name="action" value="login">
        <div class="field"><label for="email">Admin email</label><input id="email" name="email" type="email" autocomplete="username" maxlength="160" required></div>
        <div class="field"><label for="password">Password</label><input id="password" name="password" type="password" autocomplete="current-password" required></div>
        <button class="button" type="submit">Sign in</button>
      </form>
      <p class="muted" style="margin:16px 0 0;font-size:12px">The first schema import creates a temporary admin account. Its first sign-in must change the password before the signup list opens.</p>
    </section>
  </main>
<?php else: ?>
  <main class="shell">
    <header class="topbar">
      <a class="brand" href="/admin/"><img src="/assets/clikessence-logo-color.png" alt="ClikEssence"><span>Waitlist</span></a>
      <div class="top-actions">
        <a class="logout" href="/admin/?page=profile">Admin profile</a>
        <form method="post" action="/admin/">
          <input type="hidden" name="_token" value="<?= admin_escape($token) ?>">
          <input type="hidden" name="action" value="logout">
          <button class="logout" type="submit">Sign out</button>
        </form>
      </div>
    </header>
    <?php if ($error !== ''): ?><div class="alert" role="alert"><?= admin_escape($error) ?></div><?php endif; ?>
    <?php if ($notice !== ''): ?><div class="notice" role="status"><?= admin_escape($notice) ?></div><?php endif; ?>
    <?php if ($isProfilePage): ?>
      <section class="hero">
        <div><div class="eyebrow">Account settings</div><h1>Admin profile</h1><p>Update the email and password used to sign in.</p></div>
        <?php if ((int) ($adminProfile['must_change_password'] ?? 0) !== 1): ?><a class="button secondary" href="/admin/">Back to signups</a><?php endif; ?>
      </section>
      <section class="panel profile-panel" aria-labelledby="profile-title">
        <h2 id="profile-title">Sign-in details</h2>
        <p><?= (int) ($adminProfile['must_change_password'] ?? 0) === 1 ? 'Set a new password to activate this admin account.' : 'Your current password is required before either detail can be changed.' ?></p>
        <form class="profile-form" method="post" action="/admin/?page=profile">
          <input type="hidden" name="_token" value="<?= admin_escape($token) ?>">
          <input type="hidden" name="action" value="update_profile">
          <div class="field wide"><label for="profile-email">Admin email</label><input id="profile-email" name="email" type="email" maxlength="160" autocomplete="email" value="<?= admin_escape((string) ($adminProfile['email'] ?? '')) ?>" required></div>
          <div class="field wide"><label for="current-password">Current password</label><input id="current-password" name="current_password" type="password" autocomplete="current-password" required></div>
          <div class="field"><label for="new-password">New password<?= (int) ($adminProfile['must_change_password'] ?? 0) === 1 ? '' : ' <span class="muted">(optional)</span>' ?></label><input id="new-password" name="new_password" type="password" minlength="12" autocomplete="new-password"<?= (int) ($adminProfile['must_change_password'] ?? 0) === 1 ? ' required' : '' ?>></div>
          <div class="field"><label for="new-password-confirmation">Confirm new password</label><input id="new-password-confirmation" name="new_password_confirmation" type="password" minlength="12" autocomplete="new-password"<?= (int) ($adminProfile['must_change_password'] ?? 0) === 1 ? ' required' : '' ?>></div>
          <p class="profile-hint">Use at least 12 characters. Saving changes signs out other admin sessions.</p>
          <div class="wide"><button class="button" type="submit">Save profile</button></div>
        </form>
      </section>
    <?php else: ?>
    <section class="hero">
      <div><div class="eyebrow">Launch list</div><h1>Waitlist signups</h1><p>Review and export people who joined as creators and businesses.</p></div>
      <div class="muted">Showing <?= number_format($total) ?> matching <?= $total === 1 ? 'signup' : 'signups' ?></div>
    </section>
    <section class="counts" aria-label="Waitlist totals">
      <div class="count"><small>All signups</small><strong><?= number_format($counts['all']) ?></strong></div>
      <div class="count"><small>Creators</small><strong><?= number_format($counts['creator']) ?></strong></div>
      <div class="count"><small>Businesses</small><strong><?= number_format($counts['business']) ?></strong></div>
    </section>
    <section class="panel" aria-label="Waitlist records">
      <nav class="tabs" aria-label="Filter by signup type">
        <?php foreach (['all', 'creator', 'business'] as $tabRole): ?>
          <?php $tabHref = '/admin/?'.http_build_query(['role' => $tabRole]); ?>
          <a class="tab<?= $role === $tabRole ? ' active' : '' ?>" href="<?= admin_escape($tabHref) ?>"<?= $role === $tabRole ? ' aria-current="page"' : '' ?>><?= admin_escape(admin_role_label($tabRole)) ?><b><?= number_format($counts[$tabRole]) ?></b></a>
        <?php endforeach; ?>
      </nav>
      <div class="tools">
        <form class="search" method="get" action="/admin/">
          <input type="hidden" name="role" value="<?= admin_escape($role) ?>">
          <input type="search" name="q" value="<?= admin_escape($search) ?>" placeholder="Search email or phone" aria-label="Search email or phone">
          <button class="button" type="submit">Search</button>
        </form>
        <div class="exports">
          <a class="button secondary" href="/admin/?<?= admin_escape($exportQuery) ?>&amp;export=csv">Export CSV</a>
          <a class="button secondary" href="/admin/?<?= admin_escape($exportQuery) ?>&amp;export=pdf">Export PDF</a>
        </div>
      </div>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Type</th><th>Email</th><th>Phone</th><th>Joined</th></tr></thead>
          <tbody>
          <?php if ($rows === []): ?>
            <tr><td colspan="4"><div class="empty"><strong>No signups found</strong>Try another tab or search term.</div></td></tr>
          <?php else: foreach ($rows as $row): ?>
            <tr>
              <td><span class="type<?= $row['role'] === 'business' ? ' business' : '' ?>"><?= admin_escape(ucfirst((string) $row['role'])) ?></span></td>
              <td class="email"><?= admin_escape((string) $row['email']) ?></td>
              <td class="phone"><?= admin_escape((string) $row['phone']) ?></td>
              <td class="date"><?= admin_escape(admin_display_date((string) $row['created_at'])) ?> UTC</td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
      <?php if ($pages > 1): ?>
        <div class="pagination"><span>Page <?= number_format($page) ?> of <?= number_format($pages) ?></span><nav class="pager" aria-label="Pagination">
          <?php if ($page > 1): $previousQuery = $baseQuery + ['page' => $page - 1]; ?><a class="button secondary" href="/admin/?<?= admin_escape(http_build_query($previousQuery)) ?>">Previous</a><?php endif; ?>
          <?php if ($page < $pages): $nextQuery = $baseQuery + ['page' => $page + 1]; ?><a class="button secondary" href="/admin/?<?= admin_escape(http_build_query($nextQuery)) ?>">Next</a><?php endif; ?>
        </nav></div>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </main>
<?php endif; ?>
</body>
</html>
