<?php
// Fixed, short-lived browser-session continuation. No user-provided URL is
// ever used in a Location header. This is navigation, not authorization.

function tfRememberRepairIntent($intent): void
{
    if ($intent === 'repair') {
        $_SESSION['tf_repair_until'] = time() + 7200;
    }
}

function tfHasRepairIntent(): bool
{
    $until = $_SESSION['tf_repair_until'] ?? 0;
    if (!is_int($until) || $until < time()) {
        unset($_SESSION['tf_repair_until']);
        return false;
    }
    return true;
}

function tfClearRepairIntent(): void
{
    unset($_SESSION['tf_repair_until']);
}

function tfAfterSignIn($user): string
{
    $repair = tfHasRepairIntent();
    tfClearRepairIntent();
    return $repair && userHasRole($user, 'customer')
        ? 'add_job.php?intent=repair'
        : 'dashboard.php';
}
