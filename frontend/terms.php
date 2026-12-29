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
    <link rel="canonical" href="https://trustfixhome.com/terms.php">
    <meta name="description" content="Account, repair and platform terms for TrustFix.ai.">
    <title>Terms of service | TrustFix</title>
    <link rel="icon" href="images/7749CCB4-A449-4A1E-961A-6D6A38CE5E12.png" type="image/png">
    <link rel="stylesheet" href="TF-Theme.css?v=m1-010">
    <link rel="stylesheet" href="TF-Landing.css?v=m1-010">
    <link rel="stylesheet" href="TF-Privacy.css?v=m5-052">
</head>
<body class="tf-home">
    <a class="home-skip" href="#legal-main">Skip to content</a>
    <header class="home-header">
        <div class="home-wrap home-nav">
            <a class="home-brand" href="index.php" aria-label="TrustFix home">
                <img src="images/7749CCB4-A449-4A1E-961A-6D6A38CE5E12.png" width="42" height="42" alt="">
                <span>Trust<span>Fix</span></span>
            </a>
            <a class="home-text-link" href="index.php">Back to home</a>
        </div>
    </header>
    <main id="legal-main" class="home-wrap tf-privacy">
        <div class="tf-privacy-heading">
            <h1>Terms of service</h1>
            <p>Account, repair and platform terms for TrustFix.ai, operated by TrustFix Technology Corp.</p>
            <p class="tf-policy-version">Version: December 29, 2026 · Effective on publication</p>
        </div>
        <div class="tf-privacy-layout">
            <nav class="tf-privacy-nav" aria-label="On this page">
                <h2>On this page</h2>
                <a href="#scope">Platform and eligibility</a>
                <a href="#requests">Jobs, estimates and scheduling</a>
                <a href="#contractors">Service providers and responsibilities</a>
                <a href="#payments">Pricing, payments and disputes</a>
                <a href="#conduct">Acceptable use and submitted information</a>
                <a href="#support">Support and changes</a>
            </nav>
            <article class="tf-privacy-copy" aria-label="Policy contents">
                <section id="scope">
                    <h2>1. Platform and eligibility</h2>
                    <p>TrustFix.ai provides tools to request home repairs, coordinate service providers, communicate, estimate work, schedule visits and manage related transactions. Use an account only if you can lawfully enter into contracts and have authority to request work at the property. Provide accurate information and keep your credentials secure.</p>
                </section>
                <section id="requests">
                    <h2>2. Jobs, estimates and scheduling</h2>
                    <p>Describe the issue, property and access conditions accurately. Preliminary estimates, including AI-assisted estimates, are not a final price or a guarantee of diagnosis, availability or completion. Review the actual work scope, price and schedule with the service provider before authorizing work. Changes to scope or cost should be documented and agreed before additional work is undertaken.</p><p>Appointments may need to be rescheduled. Use the platform to communicate changes and report problems. Do not rely on TrustFix for emergency response; contact the relevant emergency or utility service when there is immediate danger.</p>
                </section>
                <section id="contractors">
                    <h2>3. Service providers and responsibilities</h2>
                    <p>Contractors are responsible for providing accurate business and qualification information, maintaining applicable licenses and insurance, working safely, and complying with laws and the agreed scope of work. TrustFix may review submitted credentials, but review does not guarantee future performance or replace appropriate checks by the customer.</p>
                </section>
                <section id="payments">
                    <h2>4. Pricing, payments and disputes</h2>
                    <p>Review the price, currency, fees and specific payment agreement shown for the job before authorizing payment. Stripe processes supported card payments and contractor payout workflows. Do not send card details through job messages or support requests. These platform terms are separate from any job-specific payment authorization.</p><p>For cancellation, refund or service concerns, see the <a href="refund_policy.php">refund and cancellation policy</a>. Use in-platform job records and the support channel to report disputes. Applicable consumer rights are not waived.</p>
                </section>
                <section id="conduct">
                    <h2>5. Acceptable use and submitted information</h2>
                    <p>Do not impersonate others, submit fraudulent credentials, use another person’s account without authorization, interfere with the service, upload unlawful material or misuse private job information. Only submit photos and documents you are authorized to share. Information is handled as described in the <a href="privacy.php">privacy policy</a>.</p><p>TrustFix may investigate suspected abuse and restrict access where necessary for safety, fraud prevention or compliance. Contact support if you believe a restriction is in error.</p>
                </section>
                <section id="support">
                    <h2>6. Support and changes</h2>
                    <p>Contact TrustFix.ai at <a href="mailto:t.tyler@trustfixai.com">t.tyler@trustfixai.com</a> or through the signed-in Support Center for questions about your account or job. Keep a copy of agreed job terms and related communications. We may update these terms and will communicate material changes as required by law. Changes do not retroactively modify previously agreed job terms without a valid basis. Nothing in these terms removes rights that cannot lawfully be waived.</p>
                </section>
            </article>
        </div>
    </main>
    <footer class="home-footer">
        <div class="home-wrap home-footer-inner">
            <div><strong>TrustFix Technology Corp.</strong><small>&copy; <?= date('Y') ?> TrustFix</small></div>
            <nav aria-label="Footer navigation"><a href="index.php">Home</a><a href="privacy.php">Privacy policy</a><a href="terms.php">Terms of service</a><a href="refund_policy.php">Refunds and cancellations</a></nav>
        </div>
    </footer>
</body>
</html>
