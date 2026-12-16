<?php
/**
 * Profile Page
 * Primelink Management System
 */

require_once __DIR__ . '/includes/auth.php';
requireLogin();

$user = getCurrentUser($pdo);
$pageTitle = "My Profile";
$success = '';
$error = '';
$reopen = '';   // the pop-up to show again when what was entered needs fixing

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'update_profile') {
        $full_name = trim($_POST['full_name'] ?? '');
        $phone     = trim($_POST['phone'] ?? '');
        $email     = trim($_POST['email'] ?? '');

        try {
            $pdo->prepare("UPDATE profiles SET full_name=?, phone=?, email=? WHERE id=?")->execute([$full_name, $phone, $email, $_SESSION['user_id']]);
            $pdo->prepare("UPDATE users SET email=? WHERE id=?")->execute([$email, $_SESSION['user_id']]);
            $success = 'Profile updated successfully!';
            $user = getCurrentUser($pdo);
        } catch (PDOException $e) {
            $error = 'Update failed: ' . $e->getMessage();
            $reopen = 'editProfileModal';
        }
    }

    if ($action === 'change_password') {
        $current  = $_POST['current_password'] ?? '';
        $new      = $_POST['new_password'] ?? '';
        $confirm  = $_POST['confirm_password'] ?? '';

        // The password lives on users, not profiles (getCurrentUser reads profiles)
        $hashQ = $pdo->prepare("SELECT password FROM users WHERE id = ?");
        $hashQ->execute([$_SESSION['user_id']]);
        $currentHash = (string)($hashQ->fetchColumn() ?: '');

        if ($new !== $confirm) {
            $error = 'New passwords do not match.';
            $reopen = 'passwordModal';
        } elseif (strlen($new) < 6) {
            $error = 'Password must be at least 6 characters.';
            $reopen = 'passwordModal';
        } elseif (!password_verify($current, $currentHash)) {
            $error = 'Current password is incorrect.';
            $reopen = 'passwordModal';
        } else {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE users SET password=? WHERE id=?")->execute([$hash, $_SESSION['user_id']]);
            $success = 'Password changed successfully!';
        }
    }
}

include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';

$userName = $user['full_name'] ?? '';
$userEmail = $user['email'] ?? '';
$userPhone = $user['phone'] ?? '';
$userRole  = $_SESSION['role'] ?? 'tenant';
$userInitial = '';
foreach (array_slice(preg_split('/\s+/', trim($userName)) ?: [], 0, 2) as $_w) $userInitial .= mb_strtoupper(mb_substr($_w, 0, 1));
$roleLabel = ['admin' => 'Administrator', 'staff' => 'Staff', 'landlord' => 'Landlord', 'tenant' => 'Tenant'][$userRole] ?? ucfirst($userRole);
$memberSince = !empty($user['created_at']) ? date('F Y', strtotime($user['created_at'])) : '—';
?>

<div class="max-w-4xl mx-auto space-y-6 animate-in">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1>My Profile</h1>
            <p class="text-sm">Your account details and sign-in security.</p>
        </div>
        <div class="flex gap-2">
            <button type="button" class="btn-ghost" onclick="openModal('passwordModal')">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                Change password
            </button>
            <button type="button" class="btn-primary" onclick="openModal('editProfileModal')">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                Edit profile
            </button>
        </div>
    </div>

    <?php if ($success): ?>
    <div class="glass-card px-4 py-3 flex items-center gap-3 text-sm font-medium" style="color:var(--positive);border-color:rgba(5,150,105,.25)">
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
        <?php echo htmlspecialchars($success); ?>
    </div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="glass-card px-4 py-3 flex items-center gap-3 text-sm font-medium" style="color:var(--danger);border-color:rgba(220,38,38,.25)">
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
        <?php echo htmlspecialchars($error); ?>
    </div>
    <?php endif; ?>

    <!-- Identity -->
    <div class="glass-card overflow-hidden">
        <div style="height:92px;background:linear-gradient(120deg,#0b1222 0%,#0f2f2a 55%,#047857 100%)"></div>
        <div class="px-6 pb-6 -mt-10 flex flex-wrap items-start gap-5">
            <div class="avatar" style="width:84px;height:84px;border-radius:22px;font-size:28px;border:4px solid var(--surface);box-shadow:var(--shadow-raised)">
                <?php echo htmlspecialchars($userInitial ?: 'U'); ?>
            </div>
            <div class="min-w-0" style="padding-top:50px">
                <h2 class="text-xl font-semibold truncate"><?php echo htmlspecialchars($userName); ?></h2>
                <div class="flex flex-wrap items-center gap-2 mt-1">
                    <span class="badge badge-green"><?php echo htmlspecialchars($roleLabel); ?></span>
                    <span class="text-sm" style="color:var(--text-muted)"><?php echo htmlspecialchars($userEmail); ?></span>
                </div>
            </div>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Details -->
        <div class="glass-card lg:col-span-2">
            <div class="card-head">
                <h3>Personal information</h3>
                <button type="button" class="btn-ghost text-xs" onclick="openModal('editProfileModal')">Edit</button>
            </div>
            <dl class="grid grid-cols-1 sm:grid-cols-2">
                <?php foreach ([
                    ['Full name', $userName ?: '—'],
                    ['Email address', $userEmail ?: '—'],
                    ['Phone number', $userPhone ?: 'Not added'],
                    ['Role', $roleLabel],
                    ['Member since', $memberSince],
                ] as [$k, $v]): ?>
                <div class="px-5 py-4" style="border-bottom:1px solid var(--border)">
                    <dt class="text-xs" style="color:var(--text-subtle)"><?php echo $k; ?></dt>
                    <dd class="text-sm font-medium mt-0.5" style="color:var(--text)"><?php echo htmlspecialchars($v); ?></dd>
                </div>
                <?php endforeach; ?>
            </dl>
        </div>

        <!-- Security -->
        <div class="glass-card p-5 space-y-4">
            <div class="flex items-center gap-3">
                <div class="modal-icon is-warning" style="width:38px;height:38px">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                </div>
                <div>
                    <h3>Security</h3>
                    <p class="text-xs" style="color:var(--text-muted)">Use at least 6 characters; longer is safer.</p>
                </div>
            </div>
            <button type="button" class="btn-ghost w-full" onclick="openModal('passwordModal')">Change password</button>
            <a href="logout.php" class="btn-ghost w-full" style="color:var(--danger)">Sign out</a>
        </div>
    </div>
</div>

<!-- Edit profile -->
<div class="modal-overlay" id="editProfileModal" style="display:none;">
    <div class="modal-card max-w-lg">
        <button type="button" onclick="closeModal('editProfileModal')" aria-label="Close"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
        <h2>Edit profile</h2>
        <p>How your name and contact details appear across the system.</p>
        <form method="POST" class="space-y-4">
            <input type="hidden" name="action" value="update_profile">
            <div><label class="form-label">Full name</label><input type="text" name="full_name" value="<?php echo htmlspecialchars($userName); ?>" required class="form-input" autocomplete="name"></div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div><label class="form-label">Email address</label><input type="email" name="email" value="<?php echo htmlspecialchars($userEmail); ?>" required class="form-input" autocomplete="email"></div>
                <div><label class="form-label">Phone number</label><input type="tel" name="phone" value="<?php echo htmlspecialchars($userPhone); ?>" placeholder="+254…" class="form-input" autocomplete="tel"></div>
            </div>
            <button type="submit" class="btn-primary">Save changes</button>
        </form>
    </div>
</div>

<!-- Change password -->
<div class="modal-overlay" id="passwordModal" style="display:none;">
    <div class="modal-card max-w-md">
        <button type="button" onclick="closeModal('passwordModal')" aria-label="Close"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
        <h2>Change password</h2>
        <p>You will use the new password the next time you sign in.</p>
        <form method="POST" class="space-y-4">
            <input type="hidden" name="action" value="change_password">
            <div><label class="form-label">Current password</label><input type="password" name="current_password" required class="form-input" autocomplete="current-password"></div>
            <div><label class="form-label">New password</label><input type="password" name="new_password" required minlength="6" class="form-input" autocomplete="new-password"></div>
            <div><label class="form-label">Confirm new password</label><input type="password" name="confirm_password" required minlength="6" class="form-input" autocomplete="new-password"></div>
            <button type="submit" class="btn-primary">Update password</button>
        </form>
    </div>
</div>

<?php if ($reopen !== ''): ?>
<script>document.addEventListener('DOMContentLoaded', function () { openModal(<?php echo json_encode($reopen); ?>); });</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
