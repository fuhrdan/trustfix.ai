<?php
// Public policy, version 2026-12-29. No session, account data or API required.
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
// Host check is for search indexing only, not access control.
$tfPublicPolicyHost = in_array(strtolower($_SERVER['HTTP_HOST'] ?? ''), ['trustfixhome.com', 'www.trustfixhome.com'], true);
if (!$tfPublicPolicyHost) {
    header('X-Robots-Tag: noindex, nofollow');
}
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="canonical" href="https://trustfixhome.com/privacy.php">
    <meta name="description" content="Learn how TrustFix.ai handles personal and service information.">
    <title>Privacy policy | TrustFix</title>
    <link rel="icon" href="images/7749CCB4-A449-4A1E-961A-6D6A38CE5E12.png" type="image/png">
    <link rel="stylesheet" href="TF-Theme.css?v=m1-010">
    <link rel="stylesheet" href="TF-Landing.css?v=m1-010">
    <link rel="stylesheet" href="TF-Privacy.css?v=m5-052">
</head>
<body class="tf-home">
    <a class="home-skip" href="#privacy-main">Skip to content</a>
    <header class="home-header">
        <div class="home-wrap home-nav">
            <a class="home-brand" href="index.php" aria-label="TrustFix home">
                <img src="images/7749CCB4-A449-4A1E-961A-6D6A38CE5E12.png" width="42" height="42" alt="">
                <span>Trust<span>Fix</span></span>
            </a>
            <a class="home-text-link" href="index.php">Back to home</a>
        </div>
    </header>
    <main id="privacy-main" class="home-wrap tf-privacy">
        <div class="tf-privacy-heading">
            <h1>Privacy policy</h1>
            <p>How TrustFix Technology Corp. (referred to here as TrustFix.ai) handles personal information when you use our home-service platform.</p>
            <p class="tf-policy-version">Version: December 29, 2026 · Effective on publication</p>
        </div>
        <div class="tf-privacy-layout">
            <nav class="tf-privacy-nav" aria-label="On this page">
                <h2>On this page</h2>
                <a href="#information">Information we collect</a>
                <a href="#use">How we use information</a>
                <a href="#sharing">Information sharing</a>
                <a href="#ai">AI-assisted estimates</a>
                <a href="#payments">Payments and calendars</a>
                <a href="#security">Security and retention</a>
                <a href="#choices">Your privacy choices</a>
                <a href="#contact">Contact and changes</a>
            </nav>
            <article class="tf-privacy-copy" aria-label="Privacy policy contents">
                <section id="information">
                    <h2>1. Information we collect</h2>
                    <p>We collect information you provide when you create an account, request services, manage properties or work as a contractor. Depending on how you use the platform, this can include:</p>
                    <ul>
                        <li>Account details such as your name, email address, phone number and authentication information.</li>
                        <li>Property addresses, service requests, descriptions, photographs, estimates, appointments and repair history.</li>
                        <li>Contractor business profiles, service areas, licenses, insurance records, credentials and documents submitted for review.</li>
                        <li>Messages, reviews, support requests, disputes and transaction records.</li>
                        <li>Technical and security information, such as IP addresses, device or browser information, session identifiers and login or audit records.</li>
                    </ul>
                    <p>We also receive information associated with services you choose to connect, such as identity, partner and calendar integrations, when those features are enabled.</p>
                </section>
                <section id="use">
                    <h2>2. How we use information</h2>
                    <p>We use information to provide and administer accounts, coordinate repair requests, estimates and appointments, support customer and contractor communications, review contractor qualifications, process transactions and disputes, improve platform operations, and help protect accounts and prevent fraud or abuse.</p>
                    <p>We use session cookies to maintain authenticated access and help protect account and form interactions. Browser cookie settings may affect access to features that require a session.</p>
                </section>
                <section id="sharing">
                    <h2>3. Information sharing</h2>
                    <p><strong>TrustFix.ai does not sell personal data or share customer data for advertising.</strong></p>
                    <p>Information may be shared as necessary to provide the service: between customers and authorized contractors, with hosting and communications providers, payment processors, enabled integrations, and service providers supporting estimates, security or customer support. Relevant information may also be disclosed when required by law or to address legitimate safety, fraud or security concerns.</p>
                    <p>Contractor verification records and private files are subject to access controls. Information intended to be visible in a contractor profile, review or communication may be shown to other authorized participants in the platform.</p>
                </section>
                <section id="ai">
                    <h2>4. AI-assisted estimates</h2>
                    <p>TrustFix.ai does not use customer job information or photographs to train AI models. Processing information to produce a requested estimate is different from using it to train a model. We may compare estimates with actual job outcomes and costs for internal quality and accuracy assessment, without using this information to train AI models. We may use automated and AI-assisted analysis to generate preliminary estimates, identify potential repair scope or request additional details. When an external AI provider is enabled, relevant job descriptions, answers and selected job images may be transmitted to that provider to generate the requested analysis. The application supports OpenAI and Anthropic as optional providers, as well as a rules-based estimator.</p>
                    <p>Do not include unnecessary personal details, documents or images of people in repair descriptions or photographs. AI-assisted estimates are preliminary and should be reviewed before work is authorized.</p>
                    
                </section>
                <section id="payments">
                    <h2>5. Payments and connected services</h2>
                    <p>Stripe supports payment processing and contractor payout workflows. TrustFix maintains relevant transaction references, amounts, statuses and related records needed to administer jobs, payments and disputes. Information submitted directly to Stripe is also subject to Stripe's privacy practices.</p>
                    <p>If you choose to connect a Google or Microsoft calendar when the integration is available, TrustFix may receive account authorization and handle calendar event information to synchronize repair appointments. Connected identity and partner services may also exchange account or service-request information. You can manage available connections in your account and revoke permissions with the provider.</p>
                    <p>External services have their own privacy notices and permission settings.</p>
                </section>
                <section id="security">
                    <h2>6. Security and retention</h2>
                    <p>TrustFix uses access controls, session protections, private file storage and operational security measures designed to protect information. No online service can guarantee absolute security.</p>
                    <p>We retain information as needed to provide services, manage records and transactions, resolve disputes, meet legal obligations and protect the platform. Relevant records may also remain in backups for a limited period consistent with our retention practices.</p>
                    
                </section>
                <section id="choices">
                    <h2>7. Your privacy choices</h2>
                    <p>You can review or update available account information using your profile settings and manage available connected services. Depending on applicable law, you may have rights to know whether we process your personal information, access it, correct it, delete it, obtain a copy, or object to certain processing, including certain kinds of profiling. To make a request, email the contact below with the subject Privacy request and describe the request. We may need to verify your identity before responding and may retain information where legally necessary. If you disagree with a decision, you can reply to our response with the subject Privacy appeal. We will handle requests and appeals in accordance with applicable law.</p>
                    
                </section>
                <section id="contact">
                    <h2>8. Contact and policy changes</h2>
                    <p>For privacy questions or requests, contact TrustFix.ai at <a href="mailto:t.tyler@trustfixai.com">t.tyler@trustfixai.com</a>. We will post the updated notice and its version date here and notify affected users of material changes as required by applicable law.</p>
                    
                </section>
            </article>
        </div>
    </main>
    <footer class="home-footer">
        <div class="home-wrap home-footer-inner">
            <div><strong>TrustFix Technology Corp.</strong><small>&copy; <?= date('Y') ?> TrustFix</small></div>
            <nav aria-label="Footer navigation"><a href="index.php">Home</a><a href="login.php">Sign in</a><a href="terms.php">Terms of service</a><a href="refund_policy.php">Refunds and cancellations</a></nav>
        </div>
    </footer>
</body>
</html>
