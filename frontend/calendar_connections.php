<?php
require 'config.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
requireLogin();

function m4Text($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
function m4Input(array $values,string $name): string
{
    return is_string($values[$name]??null)?$values[$name]:'';
}
function m4Return(string $message): never
{
    $_SESSION['tf_calendar_notice']=$message;
    header('Location: calendar_connections.php',true,303);
    exit;
}
function m4Ok($response): bool
{
    return is_array($response) && (int)($response['_http_code']??0)>=200 && (int)$response['_http_code']<300;
}
function m4TrustedAuthorization(string $provider,string $url): bool
{
    $parsed=parse_url($url);
    if (!is_array($parsed) || ($parsed['scheme']??null)!=='https' ||
        isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['fragment']) ||
        (isset($parsed['port']) && $parsed['port']!==443)) { return false; }
    return $provider==='google'
        ? ($parsed['host']??null)==='accounts.google.com' && ($parsed['path']??null)==='/o/oauth2/v2/auth'
        : ($parsed['host']??null)==='login.microsoftonline.com' && ($parsed['path']??null)==='/common/oauth2/v2.0/authorize';
}

// OAuth callback. Browser session binding plus server-side single-use state
// and PKCE. The authorization code never enters rendered HTML or a query to API.
if (isset($_GET['state']) || isset($_GET['code']) || isset($_GET['error'])) {
    $state=m4Input($_GET,'state');
    $flow=$_SESSION['tf_calendar_oauth']??null;
    // Do not consume an unrelated in-progress session flow on a mismatched callback.
    if (!is_array($flow) || !is_string($flow['state']??null) || !hash_equals($flow['state'],$state)
        || (int)($flow['expires']??0)<time() || !in_array($flow['provider']??null,['google','microsoft'],true)) {
        m4Return('Calendar connection expired or was invalid. Start again.');
    }
    unset($_SESSION['tf_calendar_oauth']);
    if (isset($_GET['error']) || m4Input($_GET,'code')==='') {
        m4Return('Calendar connection was not authorized.');
    }
    $response=apiRequest('POST','/calendar/connections/'.$flow['provider'].'/finish',
        ['state'=>$state,'code'=>m4Input($_GET,'code')],40);
    if (m4Ok($response)) { m4Return('Calendar connected. Confirmed visits will synchronize when the scheduled worker runs.'); }
    if (($response['_http_code']??0)===409) { m4Return('Reconnect the original external calendar account. Contact support to change accounts.'); }
    m4Return('Calendar connection failed. Restart the connection and accept the requested permissions.');
}

if ($_SERVER['REQUEST_METHOD']==='POST') {
    requireValidCsrf();
    $provider=m4Input($_POST,'provider');
    $action=m4Input($_POST,'action');
    if (!in_array($provider,['google','microsoft'],true) || !in_array($action,['start','disconnect','sync'],true)) {
        m4Return('Invalid calendar action.');
    }
    $response=apiRequest('POST','/calendar/connections/'.$provider.'/'.$action,[],40);
    if (!m4Ok($response)) { m4Return('Calendar action unavailable. Check your account or reconnect.'); }
    if ($action==='start') {
        $url=$response['authorize_url']??null;
        $state=$response['state']??null;
        if (!is_string($url) || !m4TrustedAuthorization($provider,$url) || !is_string($state)
            || !preg_match('/\A[0-9a-f]{64}\z/',$state)) { m4Return('Calendar authorization response was invalid.'); }
        $_SESSION['tf_calendar_oauth']=['provider'=>$provider,'state'=>$state,'expires'=>time()+600];
        session_write_close();
        header('Location: '.$url,true,303);
        exit;
    }
    if (($_SESSION['tf_calendar_oauth']['provider']??null)===$provider && $action==='disconnect') {
        unset($_SESSION['tf_calendar_oauth']);
    }
    m4Return($action==='disconnect'
        ? 'Calendar disconnected. Previously exported events remain in your external calendar.'
        : 'Synchronization requested. Check status after the scheduled worker runs.');
}

$response=apiRequest('GET','/calendar/connections',null,15);
$providers=m4Ok($response)&&is_array($response['providers']??null)?$response['providers']:[];
$notice=$_SESSION['tf_calendar_notice']??'';
unset($_SESSION['tf_calendar_notice']);
$pageTitle='Calendar connections';
include 'header.php';
?>
<div class="tf-section-heading">
    <div><h1>Calendar connections</h1><p>Send your confirmed TrustFix repair visits to your own calendar.</p></div>
    <a class="tf-button tf-button-secondary" href="calendar.php">Back to calendar</a>
</div>
<?php if ($notice): ?><p class="tf-card" role="status"><?= m4Text($notice) ?></p><?php endif; ?>
<?php if (!m4Ok($response)): ?>
    <section class="tf-card" role="alert">
        Calendar connections are available to participating homeowner and contractor accounts.
        If you are signed in with an eligible account, try again later.
    </section>
<?php else: ?>
    <div class="tf-card-grid">
        <?php foreach ($providers as $row): ?>
            <?php
            $provider=$row['provider']??'';
            if (!in_array($provider,['google','microsoft'],true)) { continue; }
            $title=$provider==='google'?'Google Calendar':'Microsoft Outlook / Microsoft 365';
            $status=$row['status']??'disconnected';
            $label=match($status) {'connected'=>'Connected','reconnect_required'=>'Reconnect required',default=>'Not connected'};
            $counts=is_array($row['counts']??null)?$row['counts']:[];
            ?>
            <section class="tf-card">
                <h2><?= m4Text($title) ?></h2>
                <p><strong><?= m4Text($label) ?></strong><?= empty($row['available'])?' · Not configured on this environment':'' ?></p>
                <?php if ($status==='connected' || $status==='reconnect_required'): ?>
                    <p>Synced: <?= (int)($counts['synced']??0) ?> · Pending: <?= (int)($counts['pending']??0) ?> · Needs attention: <?= (int)($counts['error']??0) ?></p>
                    <p>Last successful check: <?= m4Text($row['last_sync_at']??'Not yet') ?></p>
                    <?php if (!empty($row['last_error'])): ?><p role="status">Synchronization needs attention. Reconnect if requested or retry later.</p><?php endif; ?>
                <?php endif; ?>
                <div class="tf-actions">
                    <?php if (!empty($row['available'])): ?>
                        <form method="post"><?= csrfField() ?>
                            <input type="hidden" name="provider" value="<?= m4Text($provider) ?>">
                            <input type="hidden" name="action" value="start">
                            <button class="tf-button" type="submit"><?= $status==='disconnected'?'Connect':'Reconnect' ?></button>
                        </form>
                        <?php if ($status==='connected'): ?>
                            <form method="post"><?= csrfField() ?>
                                <input type="hidden" name="provider" value="<?= m4Text($provider) ?>">
                                <input type="hidden" name="action" value="sync">
                                <button class="tf-button tf-button-secondary" type="submit">Request sync</button>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($status!=='disconnected'): ?>
                        <form method="post"><?= csrfField() ?>
                            <input type="hidden" name="provider" value="<?= m4Text($provider) ?>">
                            <input type="hidden" name="action" value="disconnect">
                            <button class="tf-button tf-button-secondary" type="submit">Disconnect</button>
                        </form>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>
    <section class="tf-card">
        <h2>How synchronization works</h2>
        <ul>
            <li>Only your confirmed scheduled repair visits are exported to your default calendar. No customer address, contact details, estimates or payments are sent.</li>
            <li>Change and confirm appointments in TrustFix. External calendar edits do not change TrustFix bookings. Proposed times and immediate work are not exported as reservations.</li>
            <li>Disconnect stops future sync and removes the saved credentials. Existing exported events stay in your calendar; you can remove them there. Revoke TrustFix access in your provider account to remove the external grant.</li>
        </ul>
        <a class="tf-button tf-button-secondary" href="calendar.php">View TrustFix calendar</a>
    </section>
<?php endif; ?>
<?php include 'footer.php'; ?>
