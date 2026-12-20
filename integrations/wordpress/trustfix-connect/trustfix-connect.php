<?php
/**
 * Plugin Name: TrustFix Connect
 * Description: Server-to-server TrustFix v2 service requests, status and hosted scheduling for mapped WordPress members.
 * Version: 0.3.0
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Author: TrustFix
 * License: GPL-2.0-or-later
 */
defined('ABSPATH') || exit;

function tfc_setting($constant) {
    return defined($constant) && is_string(constant($constant)) ? trim(constant($constant)) : '';
}

function tfc_base($value, $api = false) {
    $value = rtrim($value,'/');
    $parts = wp_parse_url($value);
    if (!is_array($parts) || ($parts['scheme']??'')!=='https' || empty($parts['host']) ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
        (isset($parts['port']) && (int)$parts['port']!==443)) {
        return '';
    }
    if ($api && ($parts['path']??'')!=='/api/partner/v2') { return ''; }
    if (!$api && !empty($parts['path'])) { return ''; }
    return $value;
}

function tfc_config() {
    $api = tfc_base(tfc_setting('TRUSTFIX_API_BASE'),true);
    $hosted = tfc_base(tfc_setting('TRUSTFIX_HOSTED_URL'));
    $token = tfc_setting('TRUSTFIX_API_TOKEN');
    if (!$api || !$hosted || !preg_match('/\Atfp_[0-9a-f-]{36}_[A-Za-z0-9_-]{32,128}\z/',$token)) {
        return new WP_Error('tfc_configuration','TrustFix is not configured.');
    }
    return ['api'=>$api,'hosted'=>$hosted,'token'=>$token];
}

/** Only constant configured origin + developer-chosen resource paths. No user-supplied URL. */
function tfc_api($method,$path,$query = [],$payload = null) {
    $config = tfc_config();
    if (is_wp_error($config)) { return $config; }
    if (!in_array($method,['GET','POST'],true) || !preg_match('#\A/(?:capabilities|services|service-requests(?:/[A-Za-z0-9._:%-]+(?:/(?:appointments|appointment-intents|events))?)?)\z#',$path)) {
        return new WP_Error('tfc_resource','Invalid TrustFix resource.');
    }
    $url = $config['api'].$path;
    if ($query) { $url = add_query_arg($query,$url); }
    $args = ['method'=>$method,'timeout'=>15,'redirection'=>0,'sslverify'=>true,
        'limit_response_size'=>1048576,'headers'=>['Authorization'=>'Bearer '.$config['token'],'Accept'=>'application/json']];
    if ($payload!==null) {
        $args['headers']['Content-Type']='application/json';
        $args['body']=wp_json_encode($payload);
    }
    // WordPress validates outbound public URL; no automatic redirects or TLS bypass.
    $r = wp_safe_remote_request($url,$args);
    if (is_wp_error($r)) {
        return new WP_Error('tfc_transport','TrustFix could not be reached. Retry using the same request reference.');
    }
    $code = (int)wp_remote_retrieve_response_code($r);
    $data = json_decode(wp_remote_retrieve_body($r),true);
    if ($code<200 || $code>=300 || !is_array($data)) {
        // Never output raw remote errors, response bodies, credentials, headers or PII.
        $messages = [
            401=>'TrustFix integration credential is invalid or disabled.',
            403=>'TrustFix permission denied. Contact the site administrator.',
            404=>'No authorized matching TrustFix record was found.',
            409=>'That reference already exists with different details, or the request state changed. Check your current jobs.',
            422=>'TrustFix could not accept those details. Check your inputs or ask an administrator to map your account.',
            429=>'Too many requests. Wait and retry.',
            503=>'TrustFix integration is temporarily unavailable.',
        ];
        return new WP_Error('tfc_api',$messages[$code]??'Unexpected TrustFix response. Retry using the same reference.',['http_status'=>$code]);
    }
    return $data;
}

function tfc_input($array,$name) {
    return isset($array[$name]) && is_string($array[$name]) ? wp_unslash($array[$name]) : '';
}
function tfc_uuid($value) {
    return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/',$value) ? $value : '';
}
function tfc_member() { return 'wp:'.get_current_user_id(); }
function tfc_external($uuid) { return 'wp-'.get_current_user_id().'-'.$uuid; }

function tfc_own_reference($reference) {
    $prefix = 'wp-'.get_current_user_id().'-';
    return str_starts_with($reference,$prefix) && tfc_uuid(substr($reference,strlen($prefix)))!== '';
}

function tfc_owned_request($reference) {
    if (!is_user_logged_in() || !tfc_own_reference($reference)) {
        return new WP_Error('tfc_not_found','No authorized matching TrustFix request was found.');
    }
    $r = tfc_api('GET','/service-requests/'.rawurlencode($reference));
    if (is_wp_error($r)) { return $r; }
    if (($r['data']['member_id']??null)!==tfc_member() || ($r['data']['external_request_id']??null)!==$reference) {
        return new WP_Error('tfc_not_found','No authorized matching TrustFix request was found.');
    }
    return $r['data'];
}

function tfc_page_url($id) {
    $page=get_post($id);
    if (!$page || $page->post_type!=='page' || $page->post_status!=='publish' ||
        !has_shortcode($page->post_content,'trustfix_connect')) {
        return home_url('/');
    }
    return get_permalink($page);
}

function tfc_return($page,$params,$notice='') {
    if ($notice!=='') {
        // Session-bound randomized flash reference; no request body or token stored.
        $key = wp_generate_uuid4();
        set_transient('tfc_notice_'.get_current_user_id().'_'.$key,$notice,120);
        $params['tf_notice']=$key;
    }
    wp_safe_redirect(add_query_arg($params,tfc_page_url($page)),303);
    exit;
}

function tfc_can_post() {
    if (!is_user_logged_in() || !current_user_can('read') || ($_SERVER['REQUEST_METHOD']??'')!=='POST') {
        wp_die('Sign in to use TrustFix.', '', ['response'=>403]);
    }
}

function tfc_submit_request() {
    tfc_can_post();
    $page=absint(tfc_input($_POST,'tf_page'));
    $uuid=tfc_uuid(tfc_input($_POST,'tf_operation'));
    if (!$uuid || !wp_verify_nonce(tfc_input($_POST,'_wpnonce'),'tfc_create_'.$uuid.'_'.$page)) {
        wp_die('Invalid or expired request. Reload the TrustFix page.','',['response'=>403]);
    }
    $reference=tfc_external($uuid);
    $body=[
        'external_request_id'=>$reference,'member_id'=>tfc_member(),
        'service_code'=>sanitize_key(tfc_input($_POST,'service_code')),
        'description'=>sanitize_textarea_field(tfc_input($_POST,'description')),
        'address'=>sanitize_text_field(tfc_input($_POST,'address')),
    ];
    if (!isset(tfc_services()[$body['service_code']]) || !$body['description'] || !$body['address'] ||
        strlen($body['description'])>5000 || strlen($body['address'])>500) {
        tfc_return($page,['tf_operation'=>$uuid],'Complete the repair description and service address, then retry.');
    }
    $r=tfc_api('POST','/service-requests',[],$body);
    if (is_wp_error($r)) {
        // Preserve reference across retries. Re-enter identical details to avoid duplicates.
        tfc_return($page,['tf_operation'=>$uuid],$r->get_error_message());
    }
    if (($r['data']['member_id']??null)!==tfc_member() || ($r['data']['external_request_id']??null)!==$reference) {
        tfc_return($page,['tf_operation'=>$uuid],'Unexpected response. Check My TrustFix requests before retrying.');
    }
    tfc_return($page,['tf_request'=>$reference],!empty($r['idempotent_replay'])?'Existing request recovered.':'Request sent to TrustFix.');
}
add_action('admin_post_tfc_submit_request','tfc_submit_request');

function tfc_submit_intent() {
    tfc_can_post();
    $page=absint(tfc_input($_POST,'tf_page'));
    $reference=tfc_input($_POST,'tf_request');
    $uuid=tfc_uuid(tfc_input($_POST,'tf_intent'));
    if (!$uuid || !tfc_own_reference($reference) || !wp_verify_nonce(
        tfc_input($_POST,'_wpnonce'),'tfc_intent_'.$reference.'_'.$uuid.'_'.$page
    )) {
        wp_die('Invalid or expired appointment request.','',['response'=>403]);
    }
    $record=tfc_owned_request($reference);
    if (is_wp_error($record)) { tfc_return($page,[], $record->get_error_message()); }
    $body=[
        'external_intent_id'=>'wp-'.$uuid,'action'=>'request',
        'start_local'=>tfc_input($_POST,'start_local'),'end_local'=>tfc_input($_POST,'end_local'),
        'timezone'=>tfc_input($_POST,'timezone'),
    ];
    if (!isset(tfc_zones()[$body['timezone']]) ||
        !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/',$body['start_local']) ||
        !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/',$body['end_local'])) {
        tfc_return($page,['tf_request'=>$reference,'tf_intent'=>$uuid],'Choose a start, end and time zone.');
    }
    $r=tfc_api('POST','/service-requests/'.rawurlencode($reference).'/appointment-intents',[],$body);
    if (is_wp_error($r)) { tfc_return($page,['tf_request'=>$reference,'tf_intent'=>$uuid],$r->get_error_message()); }
    tfc_return($page,['tf_request'=>$reference],'Preference received. No appointment is reserved until confirmed in TrustFix.');
}
add_action('admin_post_tfc_submit_intent','tfc_submit_intent');

function tfc_services() {
    // Reference catalog follows API v2 service codes; server validates again.
    return ['general'=>'General home repair','plumbing'=>'Plumbing','electrical'=>'Electrical','drywall'=>'Drywall','flooring'=>'Flooring'];
}
function tfc_zones() {
    return ['America/New_York'=>'Eastern','America/Chicago'=>'Central','America/Denver'=>'Mountain','America/Los_Angeles'=>'Pacific'];
}

function tfc_hosted($path) {
    $hosted=tfc_base(tfc_setting('TRUSTFIX_HOSTED_URL'));
    if (!$hosted) { return ''; }
    // Never trust an absolute URL returned by the API.
    if ($path==='/' || $path==='/my_jobs.php' || preg_match('#\A/(?:job_workspace|schedule_job)\.php\?id=[1-9][0-9]*\z#',$path)) {
        return $hosted.$path;
    }
    return '';
}

function tfc_short_cache_control() {
    $page=get_queried_object();
    if ($page instanceof WP_Post && has_shortcode($page->post_content,'trustfix_connect')) {
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE',true); }
        nocache_headers();
        if (!headers_sent()) { header("Cache-Control: private, no-store, max-age=0",true); }
    }
}
add_action('template_redirect','tfc_short_cache_control',0);

function tfc_shortcode() {
    $page=get_queried_object_id();
    $hosted=tfc_hosted('/');
    // Guests use the hosted TrustFix site. No reusable integration token in HTML.
    if (!is_user_logged_in() || !current_user_can('read')) {
        return '<p><a class="button" href="'.esc_url($hosted ?: wp_login_url()).'">Get started with TrustFix</a></p>';
    }
    if (is_wp_error(tfc_config())) { return '<p>TrustFix is not configured. Please contact this site administrator.</p>'; }
    $notice=tfc_uuid(tfc_input($_GET,'tf_notice'));
    $text='';
    if ($notice) {
        $key='tfc_notice_'.get_current_user_id().'_'.$notice;
        $text=(string)get_transient($key);
        delete_transient($key);
    }
    $record=null;
    $selected=tfc_input($_GET,'tf_request');
    $uuid=tfc_uuid(tfc_input($_GET,'tf_operation')) ?: wp_generate_uuid4();
    $intentUuid=tfc_uuid(tfc_input($_GET,'tf_intent')) ?: wp_generate_uuid4();
    $caps=tfc_api('GET','/capabilities');
    $scopes=is_wp_error($caps)?[]:(array)($caps['data']['scopes']??[]);
    $canRead=in_array('integration:read',$scopes,true);
    $canWrite=in_array('integration:write',$scopes,true) && $canRead;
    $canReadAppointments=in_array('integration:appointments:read',$scopes,true);
    $canIntent=$canReadAppointments && in_array('integration:appointments:request',$scopes,true);
    $list=$canRead?tfc_api('GET','/service-requests',['member_id'=>tfc_member(),'per_page'=>20]):null;
    if ($selected && $canRead) { $record=tfc_owned_request($selected); }

    $formId=wp_unique_id('tfc-form-');
    ob_start(); ?>
    <section class="tfc-connect" aria-label="TrustFix repair requests">
        <h2>TrustFix repair requests</h2>
        <?php if ($text!==''): ?><p role="status"><?= esc_html($text) ?></p><?php endif; ?>
        <?php if (is_wp_error($caps)): ?><p role="alert"><?= esc_html($caps->get_error_message()) ?></p><?php endif; ?>
        <?php if ($canWrite): ?>
            <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
                <input type="hidden" name="action" value="tfc_submit_request">
                <input type="hidden" name="tf_page" value="<?= esc_attr($page) ?>">
                <input type="hidden" name="tf_operation" value="<?= esc_attr($uuid) ?>">
                <?php wp_nonce_field('tfc_create_'.$uuid.'_'.$page); ?>
                <label for="<?= esc_attr($formId.'service') ?>">Service</label>
                <select id="<?= esc_attr($formId.'service') ?>" name="service_code" required>
                    <?php foreach (tfc_services() as $code=>$name): ?><option value="<?= esc_attr($code) ?>"><?= esc_html($name) ?></option><?php endforeach; ?>
                </select>
                <label for="<?= esc_attr($formId.'address') ?>">Service address</label>
                <input id="<?= esc_attr($formId.'address') ?>" name="address" type="text" maxlength="500" required autocomplete="street-address">
                <label for="<?= esc_attr($formId.'description') ?>">What needs repair?</label>
                <textarea id="<?= esc_attr($formId.'description') ?>" name="description" maxlength="5000" rows="4" required></textarea>
                <p>Submitting shares your repair details with TrustFix. You must have an authorized linked TrustFix account.</p>
                <?php if (tfc_uuid(tfc_input($_GET,'tf_operation'))): ?><p>Retrying an existing reference. Re-enter the same details.</p><?php endif; ?>
                <button type="submit" class="button">Submit repair request</button>
            </form>
        <?php else: ?><p>Submit a repair directly with TrustFix or ask your site administrator for integration access.</p><?php endif; ?>
        <h3>My TrustFix requests</h3>
        <?php if (is_wp_error($list)): ?><p role="alert"><?= esc_html($list->get_error_message()) ?></p>
        <?php elseif (is_array($list)): ?>
            <?php $listed=0; foreach (($list['data']??[]) as $row):
                $reference=(string)($row['external_request_id']??'');
                if (($row['member_id']??null)!==tfc_member() || !tfc_own_reference($reference)) { continue; }
                $listed++;
                ?><p><a href="<?= esc_url(add_query_arg('tf_request',$reference,tfc_page_url($page))) ?>">Job #<?= (int)($row['trustfix_job_id']??0) ?></a> — <?= esc_html(ucfirst(str_replace('_',' ',(string)($row['status']??'')))) ?></p>
            <?php endforeach; if (!$listed): ?><p>No requests yet.</p><?php endif; ?>
        <?php endif; ?>
        <?php if (is_wp_error($record)): ?><p role="alert"><?= esc_html($record->get_error_message()) ?></p>
        <?php elseif (is_array($record)):
            $jobPath='/job_workspace.php?id='.(int)$record['trustfix_job_id'];
            $schedulePath='/schedule_job.php?id='.(int)$record['trustfix_job_id'];
            ?>
            <h3>Job #<?= (int)$record['trustfix_job_id'] ?></h3>
            <p>Status: <?= esc_html(ucfirst(str_replace('_',' ',(string)$record['status']))) ?></p>
            <p><a class="button" href="<?= esc_url(tfc_hosted($jobPath)) ?>">Open TrustFix job</a> <a class="button" href="<?= esc_url(tfc_hosted($schedulePath)) ?>">Manage visits in TrustFix</a></p>
            <?php if ($canReadAppointments):
                $ap=tfc_api('GET','/service-requests/'.rawurlencode($selected).'/appointments',['per_page'=>10]);
                ?>
                <h4>Recorded visits</h4>
                <?php if (is_wp_error($ap)): ?><p role="alert"><?= esc_html($ap->get_error_message()) ?></p>
                <?php else: foreach (($ap['data']??[]) as $visit): ?>
                    <p><?= esc_html((string)($visit['status']??'')) ?> · <?= esc_html((string)($visit['starts_at']??'')) ?> (UTC)</p>
                <?php endforeach; if (empty($ap['data'])): ?><p>No recorded visits.</p><?php endif; endif; ?>
            <?php endif; ?>
            <?php if ($canIntent && in_array($record['status'],['posted','requested','accepted','in_progress'],true)): ?>
                <h4>Request a preferred visit time</h4>
                <p>This is a preference, not a booking. Confirm actual visits in TrustFix.</p>
                <form method="post" action="<?= esc_url(admin_url('admin-post.php')) ?>">
                    <input type="hidden" name="action" value="tfc_submit_intent">
                    <input type="hidden" name="tf_page" value="<?= esc_attr($page) ?>">
                    <input type="hidden" name="tf_request" value="<?= esc_attr($selected) ?>">
                    <input type="hidden" name="tf_intent" value="<?= esc_attr($intentUuid) ?>">
                    <?php wp_nonce_field('tfc_intent_'.$selected.'_'.$intentUuid.'_'.$page); ?>
                    <label for="<?= esc_attr($formId.'start') ?>">Start</label><input id="<?= esc_attr($formId.'start') ?>" type="datetime-local" name="start_local" required>
                    <label for="<?= esc_attr($formId.'end') ?>">End</label><input id="<?= esc_attr($formId.'end') ?>" type="datetime-local" name="end_local" required>
                    <label for="<?= esc_attr($formId.'zone') ?>">Time zone</label><select id="<?= esc_attr($formId.'zone') ?>" name="timezone">
                    <?php foreach (tfc_zones() as $code=>$name): ?><option value="<?= esc_attr($code) ?>" <?= selected($code,'America/Denver',false) ?>><?= esc_html($name) ?></option><?php endforeach; ?>
                    </select>
                    <button type="submit" class="button">Send preferred time</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        <p><a href="<?= esc_url(tfc_hosted('/my_jobs.php')) ?>">View all jobs directly on TrustFix</a></p>
    </section>
    <?php return ob_get_clean();
}
add_shortcode('trustfix_connect','tfc_shortcode');

function tfc_admin_menu() {
    add_options_page('TrustFix Connect','TrustFix Connect','manage_options','trustfix-connect','tfc_admin_page');
}
add_action('admin_menu','tfc_admin_menu');
function tfc_admin_page() {
    if (!current_user_can('manage_options')) { wp_die('Forbidden','',['response'=>403]); }
    $config=tfc_config();
    $result=null;
    if (($_SERVER['REQUEST_METHOD']??'')==='POST' && isset($_POST['tfc_test'])) {
        check_admin_referer('tfc_test');
        $result=tfc_api('GET','/capabilities');
    }
    ?>
    <div class="wrap">
        <h1>TrustFix Connect</h1>
        <p>Configure TRUSTFIX_API_BASE, TRUSTFIX_HOSTED_URL and TRUSTFIX_API_TOKEN in wp-config.php. The credential stays on this server.</p>
        <p>Configuration: <strong><?= is_wp_error($config)?'Incomplete':'Configured' ?></strong></p>
        <?php if (!is_wp_error($config)): ?><p>API endpoint: <?= esc_html($config['api']) ?></p><?php endif; ?>
        <form method="post">
            <?php wp_nonce_field('tfc_test'); ?><button type="submit" name="tfc_test" value="1" class="button button-primary">Test connection</button>
        </form>
        <?php if (is_wp_error($result)): ?><p role="alert"><?= esc_html($result->get_error_message()) ?></p>
        <?php elseif (is_array($result)): ?><p>Connected to API version <?= esc_html((string)($result['data']['api_version']??'')) ?>.</p><p>Granted scopes: <?= esc_html(implode(', ',(array)($result['data']['scopes']??[]))) ?></p><?php endif; ?>
        <p>Place <code>[trustfix_connect]</code> on a published WordPress page. Exclude that page from page/CDN caching. Map each authorized WordPress user ID as wp:ID in TrustFix partner administration.</p>
    </div>
    <?php
}

add_action('wp_enqueue_scripts', function () {
    $page=get_queried_object();
    if ($page instanceof WP_Post && has_shortcode($page->post_content,'trustfix_connect')) {
        wp_enqueue_style('trustfix-connect',plugins_url('style.css',__FILE__),[],'0.3.0');
    }
});
