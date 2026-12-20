<?php
// Run with a PHP CLI. No webserver, real user, credentials, or API needed.
function userHasRole($user, $role) {
    return in_array($role, $user['roles'] ?? [], true) || ($user['role'] ?? null) === $role;
}
require __DIR__ . '/../../frontend/repair_intent.php';
function check($condition, $label) {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}
$_SESSION = [];
tfRememberRepairIntent('https://example.invalid');
check(!tfHasRepairIntent(), 'arbitrary URLs ignored');
tfRememberRepairIntent(['repair']);
check(!tfHasRepairIntent(), 'array input ignored');
tfRememberRepairIntent('repair');
check(tfAfterSignIn(['roles'=>['customer']]) === 'add_job.php?intent=repair', 'customer resumes repair');
check(!tfHasRepairIntent(), 'continuation consumed');
check(tfAfterSignIn(['role'=>'customer']) === 'dashboard.php', 'normal login untouched');
tfRememberRepairIntent('repair');
check(tfAfterSignIn(['roles'=>['handyman']]) === 'dashboard.php', 'contractor not redirected into homeowner intake');
tfRememberRepairIntent('repair');
$_SESSION['tf_repair_until'] = time() - 1;
check(tfAfterSignIn(['roles'=>['customer']]) === 'dashboard.php', 'expired intent discarded');
tfRememberRepairIntent('repair');
tfClearRepairIntent();
check(!tfHasRepairIntent(), 'clear contractor registration intent');
