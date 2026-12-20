<?php
require 'config.php';
requireLogin();
require 'scheduling_ui.php';
$previousZone = scUiZone($_SESSION['tf_calendar_timezone'] ?? 'America/Denver');
$zone = scUiZone(scInput($_GET, 'timezone', $previousZone), $previousZone);
$_SESSION['tf_calendar_timezone'] = $zone;
$tz = new DateTimeZone($zone);
$today = new DateTimeImmutable('today', $tz);
$raw = scInput($_GET, 'week', $today->format('Y-m-d'));
$chosen = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);
if (!$chosen || $chosen->format('Y-m-d') !== $raw) { $chosen = $today; }
$week = $chosen->modify('monday this week');
$next = $week->modify('+7 days');
$query = http_build_query(['from'=>$week->format('Y-m-d'),'to'=>$next->format('Y-m-d'),'timezone'=>$zone]);
$response = apiRequest('GET', '/calendar/appointments?'.$query);
$visits = scSuccess($response) ? ($response['appointments'] ?? []) : [];
$days = [];
for ($i = 0; $i < 7; $i++) {
    $date = $week->modify("+$i days");
    $days[$date->format('Y-m-d')] = [];
}
foreach ($visits as $visit) {
    // A late start and an older planned window are separate intervals.
    $plannedStart = new DateTimeImmutable($visit['starts_at']);
    $plannedEnd = $visit['ends_at'] ? new DateTimeImmutable($visit['ends_at']) : $plannedStart;
    $intervals = [[$plannedStart, $plannedEnd]];
    if ($visit['actual_started_at']) {
        $actualStart = new DateTimeImmutable($visit['actual_started_at']);
        $actualEnd = $visit['actual_ended_at'] ? new DateTimeImmutable($visit['actual_ended_at']) : new DateTimeImmutable('now');
        $intervals[] = [$actualStart, $actualEnd];
    }
    foreach ($days as $day => &$items) {
        $midnight = new DateTimeImmutable($day, $tz);
        $dayEnd = $midnight->modify('+1 day');
        foreach ($intervals as [$start,$end]) {
            if ($start < $dayEnd && ($end > $midnight || $start >= $midnight)) {
                $items[] = $visit;
                break;
            }
        }
    }
    unset($items);
}
$calendarLink = static fn($date) => 'calendar.php?'.http_build_query(['week'=>$date->format('Y-m-d'),'timezone'=>$zone]);
$pageTitle = 'My Calendar';
include 'header.php';
?>
<div class="sc-page">
    <div class="sc-heading"><div><h1>My calendar</h1><p>Repair appointments and recorded visits.</p></div><div class="tf-actions"><a class="sc-button sc-secondary" href="calendar_connections.php">Calendar connections</a><a class="sc-button" href="my_jobs.php">My jobs</a></div></div>
    <section class="sc-card">
        <form class="sc-toolbar" method="get">
            <div class="sc-form"><label for="week">Jump to week</label><input id="week" name="week" type="date" value="<?= scEscape($week->format('Y-m-d')) ?>"></div>
            <div class="sc-form"><?php scSelectZone($zone,'calendar_zone'); ?></div>
            <button class="sc-button" type="submit">Show week</button>
        </form>
    </section>
    <nav class="sc-weeknav" aria-label="Calendar navigation">
        <a class="sc-button sc-secondary" href="<?= scEscape($calendarLink($week->modify('-7 days'))) ?>">‹ Previous</a>
        <h2><?= scEscape($week->format('M j').' – '.$week->modify('+6 days')->format('M j, Y')) ?></h2>
        <a class="sc-button sc-secondary" href="<?= scEscape($calendarLink($next)) ?>">Next ›</a>
        <a href="<?= scEscape($calendarLink($today)) ?>">Today</a>
    </nav>
    <?php if (!scSuccess($response)): ?><div class="sc-card" role="alert"><?= scEscape(scError($response)) ?></div>
    <?php else: ?>
        <div class="sc-week">
            <?php foreach ($days as $day => $items): $date = new DateTimeImmutable($day,$tz); ?>
                <section class="sc-day<?= $day === $today->format('Y-m-d') ? ' sc-today' : '' ?>">
                    <h3><?= scEscape($date->format('D, M j')) ?></h3>
                    <?php if (!$items): ?><p class="sc-muted">No visits</p><?php endif; ?>
                    <?php foreach ($items as $visit): ?>
                        <a class="sc-event sc-<?= scEscape($visit['status']) ?>" href="schedule_job.php?id=<?= (int)$visit['job_id'] ?>">
                            <strong>Job #<?= (int)$visit['job_id'] ?></strong>
                            <span><?= scEscape(scLocal($visit['starts_at'],$zone,'M j, g:i A')) ?></span>
                            <?php if ($visit['ends_at']): ?><span>End <?= scEscape(scLocal($visit['ends_at'],$zone,'M j, g:i A')) ?></span><?php endif; ?>
                            <?php if ($visit['actual_started_at']): ?><span>Actual <?= scEscape(scLocal($visit['actual_started_at'],$zone,'M j, g:i A')) ?></span><?php endif; ?>
                            <span><?= scEscape(scLabel($visit['status'])) ?></span>
                            <?php if (in_array($visit['job_status'],['change_requested','disputed'],true)): ?><span>Job on hold</span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <p class="sc-muted">Times displayed in <?= scEscape($zone) ?>. Proposed times do not reserve availability until confirmed. Connected calendars receive confirmed scheduled visits automatically after synchronization. Downloaded calendar files remain manual snapshots.</p>
</div>
<?php scZoneScript(); include 'footer.php'; ?>
