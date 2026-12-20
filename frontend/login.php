<?php

require 'config.php';
require 'login_security_client.php';
require_once __DIR__ . '/repair_intent.php';
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    tfRememberRepairIntent($_GET['intent'] ?? null);
}

if (!empty($_SESSION['jwt_token'])) {

    header('Location: ' . tfAfterSignIn($_SESSION['user'] ?? []));
    exit;
}

$error = '';
$incomingLinkToken = (string)($_GET['oidc_link_token'] ?? '');
if ($incomingLinkToken !== '') {
    if (preg_match('/^[A-Za-z0-9_-]{32,128}$/', $incomingLinkToken)) {
        $_SESSION['oidc_link_token'] = $incomingLinkToken;
        header('Location: login.php?oidc_link=1');
        exit;
    }

    $error = 'The account-linking request is invalid or has expired.';
}

$success = !empty($_GET['verified'])
    ? 'Your email is verified. You can now sign in.'
    : '';

if (!empty($_GET['oidc_error'])) {
    $error = substr(trim((string)$_GET['oidc_error']), 0, 500);
}


if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    requireValidCsrf();

    $payload = array_merge([
        'email' => $_POST['email'],
        'password' => $_POST['password']
    ], trustFixLoginSecurityClientContext());

    $result = apiRequest(
        'POST',
        '/login',
        $payload
    );

    if (!empty($result['token'])) {

        session_regenerate_id(true);

        $_SESSION['jwt_token'] = $result['token'];
        // apiRequest uses this request's global JWT; refresh it before the existing OIDC link call.
        $jwtToken = $result['token'];

        $_SESSION['user'] = $result['user'] ?? [];

        $linkToken = (string)($_SESSION['oidc_link_token'] ?? '');
        if ($linkToken !== '') {
            unset($_SESSION['oidc_link_token']);
            $linkResult = apiRequest('POST', '/auth/oidc/link', [
                'link_token' => $linkToken,
            ]);

            if (!empty($linkResult['linked'])) {
                $_SESSION['flash_success'] = 'Your Crane identity is now linked to this TrustFix account.';
            } else {
                $_SESSION['flash_error'] = 'You signed in, but TrustFix could not link the external identity. Start the Crane sign-in process again if you still need to link it.';
            }
        }

        header('Location: ' . tfAfterSignIn($_SESSION['user'] ?? []));
        exit;
    }

    $error = apiMessage($result, 'Login failed');
}

include 'header.php';
?>

<h1>Sign in to TrustFix</h1>
<p class="tf-page-intro"><?= tfHasRepairIntent()
    ? 'Sign in to continue your repair request. No visit is booked yet.'
    : 'Access your properties, repair requests and job updates.' ?></p>

<?php if (!empty($error)) { ?>
    <div class="tf-alert tf-alert-error" role="alert">
        <?= htmlspecialchars($error) ?>
    </div>
<?php } ?>

<?php if (!empty($success)) { ?>
    <div class="tf-alert tf-alert-success">
        <?= htmlspecialchars($success) ?>
    </div>
<?php } ?>

<form method="POST">
    <?= csrfField() ?>

    <label for="login_email">Email Address</label>
    <input
        id="login_email"
        type="email"
        name="email"
        placeholder="Email"
        autocomplete="username"
        required
    >

    <label for="login_password">Password</label>
    <input
        id="login_password"
        type="password"
        name="password"
        placeholder="Password"
        autocomplete="current-password"
        required
    >

    <button type="submit">
        Sign in
    </button>

</form>

<?php if (craneOidcEnabled()): ?>
    <div style="display:flex;align-items:center;gap:12px;margin:24px 0;color:#667085;">
        <span style="height:1px;background:#d0d5dd;flex:1;"></span>
        <span>or</span>
        <span style="height:1px;background:#d0d5dd;flex:1;"></span>
    </div>
    <p>
        <a class="tf-button tf-button-secondary" href="<?= htmlspecialchars(oidcStartUrl('crane'), ENT_QUOTES, 'UTF-8') ?>">Sign in with Crane</a>
    </p>
<?php endif; ?>

<p>
    Need an account?
    <a href="<?= tfHasRepairIntent() ? 'register.php?account=customer&amp;intent=repair' : 'register.php' ?>">Create an account</a>
</p>

<p>
    <a href="forgot_password.php">
        Forgot Password?
    </a>
</p>

<?php include 'footer.php'; ?>
