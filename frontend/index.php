<?php
require __DIR__ . '/config.php';

header('Cache-Control: private, no-store');
$isSignedIn = !empty($_SESSION['jwt_token']);
// Use only the cached role for navigation. The actual API enforces access;
// avoid making an API call to render the public landing page.
$landingUser = $isSignedIn ? ($_SESSION['user'] ?? []) : [];
$canRequest = $isSignedIn && userHasRole($landingUser, 'customer');
$isPro = $isSignedIn && userHasAnyRole($landingUser, ['handyman', 'company']);
$repairHref = !$isSignedIn ? 'login.php?intent=repair' : ($canRequest ? 'add_job.php?intent=repair' : 'dashboard.php');
$repairLabel = !$isSignedIn || $canRequest ? 'Request a repair' : 'Open your workspace';
$proHref = !$isSignedIn ? 'register.php?account=contractor' : ($isPro ? 'edit_profile.php' : 'dashboard.php');
$proLabel = !$isSignedIn ? 'Join as a pro' : ($isPro ? 'Your contractor profile' : 'Open your account');
$accountHref = $isSignedIn ? 'dashboard.php' : 'login.php';
$accountLabel = $isSignedIn ? 'Dashboard' : 'Sign in';
function tfLandingEsc($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Organize home repairs, request a Smart Estimate and manage your repair work through TrustFix.">
    <title>TrustFix | Home repair, made simpler</title>
    <link rel="icon" href="images/7749CCB4-A449-4A1E-961A-6D6A38CE5E12.png" type="image/png">
    <link rel="stylesheet" href="TF-Theme.css?v=m1-010">
    <link rel="stylesheet" href="TF-Landing.css?v=m1-010">
</head>
<body class="tf-home">
    <a class="home-skip" href="#home-main">Skip to content</a>
    <header class="home-header">
        <div class="home-wrap home-nav">
            <a class="home-brand" href="index.php" aria-label="TrustFix home">
                <img src="images/7749CCB4-A449-4A1E-961A-6D6A38CE5E12.png" width="42" height="42" alt="">
                <span>Trust<span>Fix</span></span>
            </a>
            <nav aria-label="Main navigation" class="home-nav-links">
                <a href="#how-it-works">How it works</a>
                <a href="#for-pros">For professionals</a>
            </nav>
            <div class="home-account">
                <a class="home-text-link" href="<?= tfLandingEsc($accountHref) ?>"><?= tfLandingEsc($accountLabel) ?></a>
                <a class="home-button home-button-primary home-nav-cta" href="<?= tfLandingEsc($repairHref) ?>"><?= tfLandingEsc($repairLabel) ?></a>
            </div>
        </div>
    </header>
    <main id="home-main">
        <section class="home-hero home-wrap">
            <div class="home-hero-copy">
                <h1>Home repair,<br><span>made simpler.</span></h1>
                <p>From the first repair request to the finished job, keep estimates, communication and your home repair records in one place.</p>
                <div class="home-actions">
                    <a class="home-button home-button-primary" href="<?= tfLandingEsc($repairHref) ?>"><?= tfLandingEsc($repairLabel) ?> <span aria-hidden="true">&rarr;</span></a>
                    <a class="home-button home-button-outline" href="#how-it-works">See how it works</a>
                </div>
                <p class="home-hero-note">Describe your project first. Review the details before agreeing to work.</p>
            </div>
            <div class="home-hero-visual">
                <img src="images/tf-home-repair-hero.webp" width="1200" height="900" alt="A home repair professional inspecting a kitchen cabinet while speaking with a homeowner." fetchpriority="high">
                <div class="home-hero-caption">
                    <div class="home-caption-mark" aria-hidden="true">✓</div>
                    <div><strong>Your repair, in one place</strong><small>Requests · estimates · job updates</small></div>
                </div>
            </div>
        </section>

        <section class="home-strip" aria-label="Platform features">
            <div class="home-wrap home-feature-strip">
                <div><strong>Smart Estimates</strong><span>Understand the potential scope and cost.</span></div>
                <div><strong>Project communication</strong><span>Keep messages alongside your repair.</span></div>
                <div><strong>Property history</strong><span>Organize records for your home.</span></div>
            </div>
        </section>
        <section class="home-wrap home-section" id="how-it-works">
            <div class="home-section-heading">
                <h2>Start with what needs fixing.</h2>
                <p>A straightforward way to request, review and manage your repair.</p>
            </div>
            <div class="home-steps">
                <article class="home-step">
                    <span class="home-step-number">1</span>
                    <h3>Describe the repair</h3>
                    <p>Choose your property, explain what needs work and add helpful photos.</p>
                </article>
                <article class="home-step">
                    <span class="home-step-number">2</span>
                    <h3>Understand the work</h3>
                    <p>Generate a preliminary Smart Estimate and review the scope and any contractor quote.</p>
                </article>
                <article class="home-step">
                    <span class="home-step-number">3</span>
                    <h3>Manage your project</h3>
                    <p>Stay in touch and follow job updates from your TrustFix workspace.</p>
                </article>
            </div>
            <div class="home-center"><a class="home-button home-button-primary" href="<?= tfLandingEsc($repairHref) ?>"><?= tfLandingEsc($repairLabel) ?> <span aria-hidden="true">&rarr;</span></a></div>
        </section>
        <section class="home-pro-wrap" id="for-pros">
            <div class="home-wrap home-pro">
                <div>
                    <h2>Built for repair professionals, too.</h2>
                    <p>Bring your business profile, job opportunities, quotes and customer communication together. Create a contractor account to begin TrustFix's profile and approval process.</p>
                </div>
                <a class="home-button home-button-light" href="<?= tfLandingEsc($proHref) ?>"><?= tfLandingEsc($proLabel) ?> <span aria-hidden="true">&rarr;</span></a>
            </div>
        </section>
        <section class="home-section home-wrap home-faq">
            <h2>Common questions</h2>
            <div>
                <details><summary>Does a repair request book a visit immediately?</summary><p>No. A request starts a job record. The details, estimate, agreement and any work arrangements are handled through your TrustFix workspace.</p></details>
                <details><summary>Is a preliminary estimate a final quote?</summary><p>No. A preliminary estimate helps explain possible scope and cost. Review the contractor's quote and agree to the details before work proceeds.</p></details>
                <details><summary>How can I become a TrustFix professional?</summary><p>Create a contractor account and complete your profile for review. Job access remains subject to contractor approval.</p></details>
            </div>
        </section>
    </main>
    <footer class="home-footer">
        <div class="home-wrap home-footer-inner">
            <a class="home-brand" href="index.php" aria-label="TrustFix home">
                <img src="images/7749CCB4-A449-4A1E-961A-6D6A38CE5E12.png" width="36" height="36" alt="">
                <span>Trust<span>Fix</span></span>
            </a>
            <div><strong>TrustFix Technology Corp</strong><small>&copy; <?= date('Y') ?> TrustFix</small></div>
            <nav aria-label="Footer navigation">
                <a href="<?= tfLandingEsc($accountHref) ?>"><?= tfLandingEsc($accountLabel) ?></a>
                <a href="<?= tfLandingEsc($proHref) ?>"><?= tfLandingEsc($proLabel) ?></a>
                <a href="privacy.php">Privacy policy</a>
                <a href="terms.php">Terms of service</a>
                <a href="refund_policy.php">Refunds and cancellations</a>
                <a href="mailto:<?= tfLandingEsc(supportEmail()) ?>">Contact</a>
            </nav>
        </div>
    </footer>
</body>
</html>
