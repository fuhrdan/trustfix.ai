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
    <link rel="canonical" href="https://trustfixhome.com/refund_policy.php">
    <meta name="description" content="How to request cancellation, rescheduling or a payment review.">
    <title>Refund and cancellation policy | TrustFix</title>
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
            <h1>Refund and cancellation policy</h1>
            <p>How to request cancellation, rescheduling or a payment review from TrustFix Technology Corp.</p>
            <p class="tf-policy-version">Version: December 29, 2026 · Effective on publication</p>
        </div>
        <div class="tf-privacy-layout">
            <nav class="tf-privacy-nav" aria-label="On this page">
                <h2>On this page</h2>
                <a href="#requests">Request a cancellation</a>
                <a href="#before">Before or after work begins</a>
                <a href="#refunds">Refund review and processing</a>
                <a href="#disputes">Service concerns and consumer rights</a>
                <a href="#contact">Contact</a>
            </nav>
            <article class="tf-privacy-copy" aria-label="Policy contents">
                <section id="requests">
                    <h2>1. Request a cancellation</h2>
                    <p>If you need to cancel or reschedule, contact the contractor through the job and notify TrustFix using the signed-in Support Center or <a href="mailto:t.tyler@trustfixai.com">t.tyler@trustfixai.com</a>. Provide the job reference and explain the reason. A request is not a confirmation that the visit or authorized payment has been cancelled.</p>
                </section>
                <section id="before">
                    <h2>2. Before or after work begins</h2>
                    <p>Cancellation and refund requests will be considered case by case. Relevant circumstances include whether work has started, the agreed scope and price, the provider’s availability, costs already incurred, any failure to deliver agreed work, and the applicable job agreement and legal requirements.</p><p>TrustFix does not impose a general fixed cancellation fee or refund-request deadline under this policy. Any charge or retention of payment must be supported by the applicable agreement and law. Request cancellation promptly and before work begins where possible. No automatic charge is created by this policy.</p>
                </section>
                <section id="refunds">
                    <h2>3. Refund review and processing</h2>
                    <p>If you believe you have been charged incorrectly or that a refund is appropriate, contact support with the job reference, reason and relevant evidence. TrustFix will review the job and payment records, consult the parties as appropriate and communicate the outcome. Refund eligibility is not automatic and is subject to applicable law and the job agreement.</p><p>When a refund is authorized, supported payments are processed through Stripe to the original payment method where available. Timing may depend on the payment processor and financial institution. Processing time depends on the payment provider and your financial institution. Contact support if you have not received an authorized refund.</p>
                </section>
                <section id="disputes">
                    <h2>4. Service concerns and consumer rights</h2>
                    <p>Report incomplete work, damage, nonattendance or unexpected charges through the job and Support Center. Retain relevant records. TrustFix may request information from both parties to review a dispute. Do not send full card numbers or passwords.</p><p>Nothing in this policy limits rights or remedies provided by applicable consumer law or your payment provider.</p>
                </section>
                <section id="contact">
                    <h2>5. Contact</h2>
                    <p>Questions about a cancellation or refund can be directed to <a href="mailto:t.tyler@trustfixai.com">t.tyler@trustfixai.com</a>. Review the <a href="terms.php">terms of service</a> and the individual job agreement as well.</p>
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
