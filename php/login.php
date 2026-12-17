<?php
/**
 * Login Page
 * Primelink Management System
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/settings.php';

if (isLoggedIn()) {
    header("Location: dashboard.php");
    exit();
}

$error = null;
$identifierValue = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim($_POST['identifier'] ?? '');
    $password   = $_POST['password'] ?? '';
    $identifierValue = $identifier;

    if (!empty($identifier) && !empty($password)) {
        $user = null;

        // 1. Try email lookup (all roles)
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$identifier]);
        $user = $stmt->fetch() ?: null;

        // 2. If not found by email, try ID number lookup via tenants table
        if (!$user) {
            $stmt = $pdo->prepare(
                "SELECT u.* FROM users u
                 JOIN tenants t ON t.user_id = u.id
                 WHERE t.id_no = ? LIMIT 1"
            );
            $stmt->execute([$identifier]);
            $user = $stmt->fetch() ?: null;
        }

        if ($user && password_verify($password, $user['password'])) {
            session_regenerate_id(true);   // a fresh session id for the signed-in user
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['role']    = $user['role'];
            // Who is signed in, for the audit log and every "recorded by"
            $nm = $pdo->prepare("SELECT full_name FROM profiles WHERE id = ?");
            $nm->execute([$user['id']]);
            $_SESSION['full_name'] = trim((string)$nm->fetchColumn()) ?: (string)$user['email'];
            $_SESSION['email']     = (string)$user['email'];
            header("Location: dashboard.php");
            exit();
        } else {
            $error = "Those details don't match an account. Tenants can sign in with their ID number or email.";
        }
    } else {
        $error = "Enter your email (or ID number) and your password.";
    }
}

$companyName  = trim(getSetting($pdo, 'company_name', '')) ?: 'Primelink Properties';
$companyPhone = trim(getSetting($pdo, 'company_phone', ''));
$companyEmail = trim(getSetting($pdo, 'company_email', ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0b1222">
    <title>Sign in | <?php echo htmlspecialchars($companyName); ?></title>
    <script>try { if (localStorage.getItem('theme') === 'dark') document.documentElement.classList.add('dark'); } catch (e) {}</script>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: { extend: { fontFamily: { sans: ['Inter', 'system-ui', 'sans-serif'] }, colors: { 'accent-green': '#059669' } } }
        };
    </script>
    <link rel="stylesheet" href="css/style.css?v=4.0">
    <style>
        .auth-brand {
            background:
                radial-gradient(1200px 600px at -10% 110%, rgba(16, 185, 129, .28), transparent 60%),
                radial-gradient(900px 500px at 110% -10%, rgba(37, 99, 235, .18), transparent 55%),
                linear-gradient(160deg, #0b1222 0%, #0d1830 55%, #0b1222 100%);
        }
        .auth-grid {
            background-image: linear-gradient(rgba(255,255,255,.04) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,.04) 1px, transparent 1px);
            background-size: 44px 44px;
            mask-image: radial-gradient(ellipse at 30% 40%, #000 20%, transparent 75%);
            -webkit-mask-image: radial-gradient(ellipse at 30% 40%, #000 20%, transparent 75%);
        }
        .auth-field { position: relative; }
        .auth-field .icon { position: absolute; left: 13px; top: 50%; transform: translateY(-50%); color: var(--text-subtle); pointer-events: none; transition: color .15s; }
        .auth-field:focus-within .icon { color: var(--accent-green); }
        .auth-field input.form-input { padding-left: 40px; min-height: 44px; font-size: 14px; }
        .auth-feature { display: flex; gap: 14px; align-items: flex-start; }
        .auth-feature .dot { width: 36px; height: 36px; border-radius: 11px; flex-shrink: 0; display: flex; align-items: center; justify-content: center;
                             background: rgba(255,255,255,.06); border: 1px solid rgba(255,255,255,.08); color: #6ee7b7; }
    </style>
</head>
<body class="min-h-screen antialiased" style="background:var(--surface)">
<div class="min-h-screen grid grid-cols-1 lg:grid-cols-2">

    <!-- Brand -->
    <aside class="auth-brand relative hidden lg:flex flex-col justify-between p-12 xl:p-16 overflow-hidden text-white">
        <div class="auth-grid absolute inset-0"></div>

        <div class="relative flex items-center gap-3">
            <div class="brand-mark" style="width:42px;height:42px;border-radius:12px">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
            </div>
            <div class="leading-tight">
                <p class="text-[17px] font-semibold tracking-tight"><?php echo htmlspecialchars($companyName); ?></p>
                <p class="text-[12px]" style="color:#8fa0b8">Property Management System</p>
            </div>
        </div>

        <div class="relative max-w-lg">
            <h2 class="text-[40px] xl:text-[46px] leading-[1.08] font-semibold tracking-tight" style="letter-spacing:-0.035em">
                Every property, tenant and shilling — in one place.
            </h2>
            <p class="mt-5 text-[15px] leading-relaxed" style="color:#a9b6c9">
                Billing and receipts, landlord statements, payroll and reconciliations, all on the books the moment they happen.
            </p>
            <div class="mt-10 space-y-5">
                <?php foreach ([
                    ['Rent, utilities and deposits', 'Invoices, receipts and M-Pesa in one ledger', '<rect width="20" height="12" x="2" y="6" rx="2"/><circle cx="12" cy="12" r="2"/>'],
                    ['Landlord statements',          'Monthly, quarterly or annual — PDF and Excel', '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>'],
                    ['Books that balance',           'Automatic posting and reconciliations', '<path d="M20 6 9 17l-5-5"/>'],
                ] as [$t, $s, $i]): ?>
                <div class="auth-feature">
                    <span class="dot"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><?php echo $i; ?></svg></span>
                    <div>
                        <p class="text-[14px] font-medium"><?php echo $t; ?></p>
                        <p class="text-[13px]" style="color:#8fa0b8"><?php echo $s; ?></p>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <p class="relative text-[12px]" style="color:#6b7a91">&copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars($companyName); ?></p>
    </aside>

    <!-- Sign in -->
    <main class="flex items-center justify-center px-6 py-12 sm:px-12">
        <div class="w-full max-w-[400px] animate-in">
            <div class="lg:hidden flex items-center gap-3 mb-10">
                <div class="brand-mark"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg></div>
                <p class="text-[16px] font-semibold tracking-tight" style="color:var(--text)"><?php echo htmlspecialchars($companyName); ?></p>
            </div>

            <h1 style="font-size:26px;font-weight:650;letter-spacing:-0.03em;color:var(--text)">Sign in</h1>
            <p class="mt-1.5 text-[14px]" style="color:var(--text-muted)">Welcome back. Enter your details to continue.</p>

            <?php if ($error): ?>
            <div class="mt-6 flex items-start gap-3 rounded-xl px-4 py-3 text-[13px]" role="alert"
                 style="background:rgba(220,38,38,.07);border:1px solid rgba(220,38,38,.2);color:var(--danger)">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="shrink-0 mt-px"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
                <span><?php echo htmlspecialchars($error); ?></span>
            </div>
            <?php endif; ?>

            <form action="login.php" method="POST" class="mt-7 space-y-5">
                <div>
                    <label class="form-label" for="identifier">Email or ID number</label>
                    <div class="auth-field">
                        <span class="icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></span>
                        <input type="text" name="identifier" id="identifier" required autocomplete="username" autofocus
                               value="<?php echo htmlspecialchars($identifierValue); ?>"
                               placeholder="you@example.com" class="form-input">
                    </div>
                </div>
                <div>
                    <div class="flex items-center justify-between">
                        <label class="form-label" for="passwordField">Password</label>
                        <button type="button" onclick="document.getElementById('forgotNote').classList.toggle('hidden')"
                                class="text-[12.5px] font-medium mb-1.5" style="color:var(--accent-green)">Forgot password?</button>
                    </div>
                    <div class="auth-field">
                        <span class="icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></span>
                        <input type="password" name="password" id="passwordField" required autocomplete="current-password"
                               placeholder="Your password" class="form-input" style="padding-right:44px">
                        <button type="button" onclick="togglePasswordVisibility()" aria-label="Show or hide the password"
                                class="absolute right-2 top-1/2 -translate-y-1/2 w-8 h-8 flex items-center justify-center rounded-lg"
                                style="color:var(--text-subtle)">
                            <svg id="eyeIcon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                            <svg id="eyeOffIcon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="hidden"><path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" x2="22" y1="2" y2="22"/></svg>
                        </button>
                    </div>
                    <div id="forgotNote" class="hidden mt-3 rounded-xl px-4 py-3 text-[13px] leading-relaxed"
                         style="background:var(--surface-sunk);border:1px solid var(--border);color:var(--text-muted)">
                        For your security, passwords are reset by the office.
                        <?php if ($companyPhone || $companyEmail): ?>
                        Contact us<?php echo $companyPhone ? ' on <strong style="color:var(--text)">' . htmlspecialchars($companyPhone) . '</strong>' : ''; ?><?php echo $companyPhone && $companyEmail ? ' or' : ''; ?><?php echo $companyEmail ? ' at <strong style="color:var(--text)">' . htmlspecialchars($companyEmail) . '</strong>' : ''; ?>
                        and we will set a new one for you.
                        <?php else: ?>
                        Contact the property office and they will set a new one for you.
                        <?php endif; ?>
                    </div>
                </div>

                <button type="submit" class="btn-primary w-full" style="height:46px;font-size:14px">
                    Sign in
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
                </button>
            </form>

            <p class="mt-8 text-center text-[13.5px]" style="color:var(--text-muted)">
                New tenant? <a href="register.php" class="font-medium" style="color:var(--accent-green)">Create your account</a>
            </p>
        </div>
    </main>
</div>
<script>
function togglePasswordVisibility() {
    var field = document.getElementById('passwordField');
    var show = field.type === 'password';
    field.type = show ? 'text' : 'password';
    document.getElementById('eyeIcon').classList.toggle('hidden', show);
    document.getElementById('eyeOffIcon').classList.toggle('hidden', !show);
}
// One click on Sign in is enough
document.querySelector('form').addEventListener('submit', function (e) {
    var b = e.target.querySelector('button[type=submit]');
    setTimeout(function () { b.disabled = true; b.style.opacity = '.8'; b.firstChild.textContent = 'Signing in… '; }, 0);
});
</script>
</body>
</html>
