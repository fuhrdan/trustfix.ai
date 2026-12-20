<?php
require 'config.php';
requireLogin();
require 'scheduling_ui.php';

$jobId = filter_var(scInput($_GET, 'id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if (!$jobId) {
    renderFrontendError(400, 'Missing Job', 'Choose a job to schedule a visit.');
}
$base = '/jobs/'.$jobId.'/appointments';
$redirect = 'schedule_job.php?id='.$jobId;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = scInput($_POST, 'action');
    $id = filter_var(scInput($_POST, 'appointment_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $revision = filter_var(scInput($_POST, 'revision'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $details = [];
    if (in_array($action, ['propose', 'reschedule'], true)) {
        $timezone = scInput($_POST, 'timezone');
        if (!isset(scUsZones()[$timezone])) {
            $_SESSION['flash_error'] = 'Choose Eastern, Central, Mountain or Pacific time.';
            header('Location: '.$redirect);
            exit;
        }
        $details = ['start_local'=>scInput($_POST, 'start_local'), 'end_local'=>scInput($_POST, 'end_local'), 'timezone'=>$timezone];
        $_SESSION['tf_calendar_timezone'] = $timezone;
    }
    if ($action === 'propose') {
        $result = apiRequest('POST', $base, $details);
    } elseif ($action === 'start_job') {
        $result = apiRequest('POST', '/jobs/'.$jobId.'/start');
    } elseif ($action === 'start_next') {
        $result = apiRequest('POST', $base.'/start-next');
    } elseif ($id && $revision && in_array($action, ['confirm','reschedule','cancel','finish'], true)) {
        $result = apiRequest('POST', $base.'/'.$id.'/'.$action, $details + ['revision'=>$revision]);
    } else {
        $result = ['message'=>'Invalid scheduling action.'];
    }
    $_SESSION[scSuccess($result) ? 'flash_success' : 'flash_error'] = scSuccess($result)
        ? 'Visit updated.' : scError($result);
    if (scSuccess($result)) { forgetMessageNotificationSummary(); }
    header('Location: '.$redirect);
    exit;
}

$page = max(1, min(10000, (int)scInput($_GET, 'page', '1')));
$data = apiRequest('GET', $base.'?page='.$page);
if (!scSuccess($data)) {
    $status = (int)($data['_http_code'] ?? 503);
    renderFrontendError(in_array($status,[401,403,404],true) ? $status : 503, 'Schedule unavailable', scError($data));
}
$active = $data['active'] ?? null;
$history = $data['appointments']['data'] ?? [];
if (isset($_GET['export'])) {
    // Export a confirmed scheduled visit only. No address, contact or token.
    $exportId = filter_var(scInput($_GET, 'export'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!$active || (int)$active['id'] !== $exportId || $active['status'] !== 'confirmed' || !$active['ends_at']) {
        renderFrontendError(404, 'Calendar export unavailable', 'Only a current confirmed visit can be exported.');
    }
    $host = parse_url($apiBase, PHP_URL_HOST) ?: 'trustfix.local';
    $host = preg_replace('/[^A-Za-z0-9.-]/','', $host);
    $icsDate = static fn($value) => (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: attachment; filename="trustfix-visit-'.$exportId.'.ics"');
    header('Cache-Control: private, no-store');
    echo implode("\r\n", [
        'BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//TrustFix//Scheduling M2//EN','CALSCALE:GREGORIAN',
        'BEGIN:VEVENT','UID:trustfix-visit-'.$exportId.'@'.$host,'DTSTAMP:'.gmdate('Ymd\THis\Z'),
        'DTSTART:'.$icsDate($active['starts_at']),'DTEND:'.$icsDate($active['ends_at']),
        'SEQUENCE:'.(int)$active['revision'],'SUMMARY:TrustFix visit - Job '.$jobId,
        'STATUS:CONFIRMED','END:VEVENT','END:VCALENDAR','',
    ]);
    exit;
}
$preferredZone = scUiZone($_SESSION['tf_calendar_timezone'] ?? 'America/Denver');
$zone = scUiZone($active['timezone'] ?? $preferredZone, $preferredZone);
$canSchedule = !empty($data['can_schedule']);
$participant = !empty($data['participant']);
$pending = $active && in_array($active['status'], ['proposed','confirmed'], true);
$isProposer = $active && (int)$active['proposed_by'] === (int)$data['actor_id'];
$pageTitle = 'Schedule a Visit';
include 'header.php';
?>
<div class="sc-page">
    <nav class="sc-breadcrumb" aria-label="Visit navigation"><a href="job_workspace.php?id=<?= $jobId ?>">Job workspace</a> / <a href="calendar.php">My calendar</a></nav>
    <div class="sc-heading">
        <div><h1>Schedule a visit</h1><p>Job #<?= $jobId ?> · <?= scEscape(scLabel($data['job_status'])) ?></p></div>
    </div>
    <?php if (!$canSchedule && !$active): ?>
        <div class="sc-card"><p>New visits can be scheduled once this job is accepted and a contractor is assigned. Closed or held jobs cannot receive new bookings.</p></div>
    <?php endif; ?>
    <?php if ($active): ?>
        <section class="sc-card">
            <h2>Current visit</h2>
            <span class="sc-status sc-<?= scEscape($active['status']) ?>"><?= scEscape(scLabel($active['status'])) ?></span>
            <dl class="sc-details">
                <dt>Planned start</dt><dd><?= scEscape(scLocal($active['starts_at'], $active['timezone'])) ?></dd>
                <dt>Planned end</dt><dd><?= scEscape(scLocal($active['ends_at'], $active['timezone'])) ?></dd>
                <dt>Actual start</dt><dd><?= scEscape(scLocal($active['actual_started_at'], $active['timezone'])) ?></dd>
                <dt>Time zone</dt><dd><?= scEscape($active['timezone']) ?></dd>
            </dl>
            <?php if (!$canSchedule && $participant): ?><p>This job is on hold or closed. No new time can be confirmed.</p><?php endif; ?>
            <div class="sc-actions">
            <?php if ($canSchedule && $active['status'] === 'proposed'): ?>
                <?php if (!$isProposer): ?>
                    <form method="post"><?= csrfField() ?><input type="hidden" name="appointment_id" value="<?= (int)$active['id'] ?>"><input type="hidden" name="revision" value="<?= (int)$active['revision'] ?>"><button name="action" value="confirm" class="sc-button">Confirm time</button></form>
                <?php else: ?><p>Waiting for the other participant to confirm.</p><?php endif; ?>
            <?php endif; ?>
            <?php if ($active['status'] === 'confirmed'): ?><a class="sc-button sc-secondary" href="<?= scEscape($redirect.'&export='.(int)$active['id']) ?>">Download calendar event (.ics)</a><?php endif; ?>
            <?php if ($participant && $pending): ?>
                <form method="post" onsubmit="return confirm('Cancel this visit? The job itself will remain open.');"><?= csrfField() ?><input type="hidden" name="appointment_id" value="<?= (int)$active['id'] ?>"><input type="hidden" name="revision" value="<?= (int)$active['revision'] ?>"><button class="sc-button sc-secondary" name="action" value="cancel">Cancel visit</button></form>
            <?php endif; ?>
            <?php if ($active['status'] === 'in_progress' && !empty($data['can_finish'])): ?>
                <form method="post"><?= csrfField() ?><input type="hidden" name="appointment_id" value="<?= (int)$active['id'] ?>"><input type="hidden" name="revision" value="<?= (int)$active['revision'] ?>"><button class="sc-button" name="action" value="finish">Finish this visit</button></form>
                <p>Finishing this visit does not complete the job or release payment.</p>
            <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
    <?php if ($canSchedule && (!$active || $pending)): ?>
        <section class="sc-card">
            <h2><?= $active ? 'Propose a new time' : 'Propose a visit' ?></h2>
            <p><?= $active ? 'Rescheduling replaces the current booking. The other participant must confirm the new time.' : 'Choose a time that works for both participants. The appointment is reserved only after confirmation.' ?></p>
            <form method="post" class="sc-form">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="<?= $active ? 'reschedule' : 'propose' ?>">
                <?php if ($active): ?><input type="hidden" name="appointment_id" value="<?= (int)$active['id'] ?>"><input type="hidden" name="revision" value="<?= (int)$active['revision'] ?>"><?php endif; ?>
                <div class="sc-timegrid">
                    <div><label for="start_local">Start</label><input required type="datetime-local" id="start_local" name="start_local" value="<?= $active ? scEscape(scLocal($active['starts_at'],$zone,'Y-m-d\TH:i')) : '' ?>"></div>
                    <div><label for="end_local">End</label><input required type="datetime-local" id="end_local" name="end_local" value="<?= $active ? scEscape(scLocal($active['ends_at'],$zone,'Y-m-d\TH:i')) : '' ?>"></div>
                </div>
                <?php scSelectZone($zone, 'visit_zone'); ?>
                <div><button class="sc-button" type="submit"><?= $active ? 'Send new proposal' : 'Send proposal' ?></button></div>
            </form>
        </section>
    <?php endif; ?>
    <?php if (!empty($data['can_start']) && (!$active || $pending)): ?>
        <section class="sc-card">
            <h2><?= $active && $active['status'] === 'confirmed' ? 'Start confirmed visit' : 'Ready to work now?' ?></h2>
            <p><?= $active && $active['status'] === 'confirmed' ? 'You can start within 30 minutes of the booked time or later.' : 'No advance booking is required. TrustFix records the actual start. An unconfirmed proposal will be cancelled.' ?></p>
            <form method="post" onsubmit="return confirm('Record that you are starting work now?');">
                <?= csrfField() ?><button name="action" value="<?= $data['job_status'] === 'accepted' ? 'start_job' : 'start_next' ?>" class="sc-button">Start work now</button>
            </form>
            <p class="sc-muted">The existing job and payment eligibility checks still apply.</p>
        </section>
    <?php endif; ?>
    <section class="sc-card">
        <h2>Visit history</h2>
        <?php if (!$history): ?><p>No visits recorded yet.</p><?php endif; ?>
        <div class="sc-history">
        <?php foreach ($history as $visit): ?>
            <article><div class="sc-history-head"><strong>Visit #<?= (int)$visit['id'] ?> · <?= $visit['kind'] === 'immediate' ? 'Immediate' : 'Scheduled' ?></strong><span class="sc-status sc-<?= scEscape($visit['status']) ?>"><?= scEscape(scLabel($visit['status'])) ?></span></div>
                <p><?= scEscape(scLocal($visit['starts_at'],$visit['timezone'])) ?> – <?= scEscape(scLocal($visit['ends_at'],$visit['timezone'])) ?></p>
                <?php if ($visit['actual_started_at']): ?><p>Actual: <?= scEscape(scLocal($visit['actual_started_at'],$visit['timezone'])) ?> – <?= scEscape(scLocal($visit['actual_ended_at'],$visit['timezone'])) ?></p><?php endif; ?>
            </article>
        <?php endforeach; ?>
        </div>
        <nav class="sc-actions" aria-label="History pages">
            <?php if ($page > 1): ?><a href="<?= scEscape($redirect.'&page='.($page-1)) ?>">Previous history page</a><?php endif; ?>
            <?php if ($page < (int)($data['appointments']['last_page'] ?? 1)): ?><a href="<?= scEscape($redirect.'&page='.($page+1)) ?>">Next history page</a><?php endif; ?>
        </nav>
    </section>
</div>
<?php scZoneScript(); include 'footer.php'; ?>
