<?php
/**
 * Local Ember — static landing page lead endpoint.
 *
 * Ships BESIDE index.html on the same host, so the page posts same-origin and the
 * GoHighLevel webhook URL never appears in page source. Plan + rationale:
 * tools/deploy/LEAD-HANDLING-PLAN.md
 *
 * Order is the design, and it does not change:
 *   1. verify reCAPTCHA server-side   (the only check a script cannot skip)
 *   2. write the lead to disk         (the second copy, before anything can fail)
 *   3. forward to GoHighLevel         (GHL notifies the client — NOT this file)
 *   4. return a real result           (no optimistic success)
 *
 * If step 3 fails, and ONLY then, this file alerts support@localember.com so a lead
 * sitting on disk is not silent. That path also carries clients who are not on GHL.
 *
 * This file is IDENTICAL on every deployment. Everything site-specific lives in
 * lead-config.php next to it.
 */

declare(strict_types=1);

/**
 * This endpoint's contract is JSON, so NOTHING may print before we do. A single PHP
 * notice ahead of the body makes the page's JSON.parse() throw, and the patient sees a
 * failure on a lead we actually captured. Caught in test on PHP 8.5, where a deprecated
 * curl_close() emitted a warning straight into the response body.
 * Errors go to the log, never to the client.
 */
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

/**
 * 🔴 AND THE LOG FILE ITSELF MUST NOT LAND IN THE DOCROOT.
 *
 * With no destination set, PHP-FPM writes errors to a file literally named `error_log`
 * in the SCRIPT'S OWN DIRECTORY. On a static site that directory IS the public docroot,
 * so the file is served at /error_log with HTTP 200 to anyone who asks for it. Found
 * live on three sites on 2026-08-18 (Stull, pmaxjax, prprelief).
 *
 * ⚠️ AN .htaccess DENY DOES NOT FIX THIS. SPanel does not read .htaccess at all, and the
 * one LiteSpeed box where it was tried returned 200 through a `Require all denied`. The
 * only fix that holds is to stop writing the file inside the docroot.
 *
 * The parent of the docroot is where lead-config.php already lives and is not served, so
 * it is the default here. Re-pointed after the config loads, in case log_dir differs.
 */
$leLogDir = dirname(__DIR__) . '/lead-logs';
if (!is_dir($leLogDir)) { @mkdir($leLogDir, 0700, true); }
if (is_dir($leLogDir) && is_writable($leLogDir)) {
    ini_set('error_log', $leLogDir . '/php-errors.log');
} else {
    // Still never the docroot. A shared temp dir is imperfect, but nothing written here
    // carries personal data (every error_log() call in this file was audited 2026-08-18).
    ini_set('error_log', rtrim(sys_get_temp_dir(), '/') . '/le-lead-php-errors.log');
}

const MAX_BODY_BYTES = 16384;   // a real submit is ~1KB; this is an abuse ceiling
const RATE_MAX       = 5;       // submissions per IP...
const RATE_WINDOW    = 600;     // ...per 10 minutes

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

/** Always answer JSON, never an HTML error page the page's JS cannot parse. */
function respond(bool $ok, string $message, int $status = 200, array $extra = []): never {
    http_response_code($status);
    echo json_encode(['ok' => $ok, 'message' => $message] + $extra, JSON_UNESCAPED_SLASHES);
    exit;
}

/* ---------------------------------------------------------------- config --- */

/**
 * 🔴 THE CONFIG LIVES OUTSIDE THE DOCROOT, and that is the point — it carries the GHL
 * webhook and the reCAPTCHA secret.
 *
 * Inside the docroot it is only safe for as long as PHP keeps executing it. A `return
 * [...]` file emits nothing when it runs, so it LOOKS fine (measured 2026-08-13:
 * HTTP 200, zero bytes, nothing leaked) — but that is one handler misconfiguration
 * away from serving the secret as plain text. An `.htaccess` deny was tried first and
 * did NOT take on this LiteSpeed box (`Require all denied` inside `<Files>` still
 * returned 200), which is exactly why this does not rely on one.
 *
 * Parent directory first (a sibling of public_html, not served), then alongside — the
 * fallback is for local testing only. Never ship it in the docroot.
 */
$cfgPath = null;
foreach ([dirname(__DIR__) . '/lead-config.php', __DIR__ . '/lead-config.php'] as $candidate) {
    if (is_file($candidate)) { $cfgPath = $candidate; break; }
}
if ($cfgPath === null) {
    error_log('lead.php: lead-config.php not found in ' . dirname(__DIR__) . ' or ' . __DIR__);
    respond(false, 'This form is not configured yet.', 500);
}
/** @var array $CFG */
$CFG = require $cfgPath;

$required = ['ghl_webhook', 'log_dir', 'form_name'];
foreach ($required as $k) {
    if (empty($CFG[$k])) {
        error_log("lead.php: config key '$k' missing");
        respond(false, 'This form is not configured yet.', 500);
    }
}

/* ----------------------------------------------------------------- guards --- */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(false, 'Method not allowed.', 405);
}
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_BODY_BYTES) {
    respond(false, 'That submission was too large.', 413);
}

$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

/**
 * Honeypot.
 *
 * 🔴 Deliberately STRICTER than Breakdance's, and this is the whole reason the file
 * exists. BD's checkHoneypot() trips only when the field is PRESENT AND NON-EMPTY, so
 * a script posting a fixed body — which never parsed the page and never learned the
 * field exists — sails straight through. Measured on the Kirshner campaign 2026-08-10.
 * Here an ABSENT field is a rejection, because a real browser always sends it.
 */
if (!array_key_exists('website_url', $_POST)) {
    respond(true, 'Thanks. We will be in touch shortly.');   // lie to the bot, as BD does
}
if (trim((string)$_POST['website_url']) !== '') {
    respond(true, 'Thanks. We will be in touch shortly.');
}

/** Crude per-IP throttle. Not security — it just stops one host hammering us. */
$rateDir = rtrim($CFG['log_dir'], '/') . '/.rate';
@mkdir($rateDir, 0700, true);
$rateFile = $rateDir . '/' . hash('sha256', $ip);
$hits = [];
if (is_file($rateFile)) {
    $hits = array_filter(
        (array)json_decode((string)@file_get_contents($rateFile), true),
        static fn($t) => is_int($t) && $t > time() - RATE_WINDOW
    );
}
if (count($hits) >= RATE_MAX) {
    respond(false, 'Too many submissions from this connection. Please call us instead.', 429);
}
$hits[] = time();
@file_put_contents($rateFile, json_encode(array_values($hits)), LOCK_EX);

/* -------------------------------------------------------- 1. the captcha --- */

$captchaNote = 'not configured';
if (!empty($CFG['recaptcha_secret'])) {
    $token = (string)($_POST['recaptcha_token'] ?? '');
    if ($token === '') {
        respond(false, 'Could not verify your browser. Please reload and try again.', 400);
    }
    $verify = http_post_form('https://www.google.com/recaptcha/api/siteverify', [
        'secret'   => $CFG['recaptcha_secret'],
        'response' => $token,
        'remoteip' => $ip,
    ], 10);

    if ($verify['ok'] !== true) {
        // ⚠️ FAIL OPEN. Google being unreachable must never cost a patient. Logged so
        // "could not measure" is distinguishable from "measured and passed".
        $captchaNote = 'unverified (google unreachable: ' . $verify['error'] . ')';
        error_log('lead.php: recaptcha unreachable - ' . $verify['error']);
    } else {
        $res   = (array)json_decode($verify['body'], true);
        $score = isset($res['score']) ? (float)$res['score'] : 0.0;
        $min   = isset($CFG['recaptcha_min_score']) ? (float)$CFG['recaptcha_min_score'] : 0.5;

        /**
         * 🔴 SCORE ENFORCEMENT IS OFF BY DEFAULT, AND THAT IS DELIBERATE (John, 2026-08-11).
         *
         * We roll this out proactively rather than to clients with a measured spam problem, so
         * the risk flips: a false positive turns a real patient away and NOBODY finds out — not
         * them, not the practice, not us. That is a worse outcome than the spam it prevents.
         *
         * Worst on the ED page specifically: someone researching erectile dysfunction is
         * disproportionately likely to be in private browsing or on a VPN, which is exactly what
         * depresses a v3 score. Enforcing a default 0.5 there filters hardest against the most
         * privacy-conscious visitors on the page where privacy is the whole point.
         *
         * So: record the score on every submission, reject nothing on it, and let
         * lead_form_attempt vs lead_form_success show whether we would have been turning real
         * people away. Set recaptcha_enforce => true per page once that evidence exists.
         *
         * A HARD FAILURE (success:false) is different and is still rejected below: it means the
         * token was absent, malformed, replayed or from the wrong origin, not merely low-scoring.
         */
        $enforce = !empty($CFG['recaptcha_enforce']);

        /**
         * 🔴 HOSTNAME CHECK — LOAD-BEARING, AND NOT OPTIONAL ONCE DOMAIN VALIDATION IS OFF.
         *
         * The fleet uses ONE key with "Verify the origin of reCAPTCHA solutions" UNCHECKED, so
         * that a new landing page never needs a key registered or a domain added. Google is
         * explicit about the trade: with origin checking off, "your key could be taken and used
         * by anyone", and you are REQUIRED to check the hostname yourself and reject unexpected
         * sources. This is that check. Without it the captcha is decorative — an attacker mints
         * a real token on their own page using our public site key and posts it here.
         *
         * A mismatch is a HARD failure, refused even when score enforcement is off: it is origin
         * forgery, not a low score.
         *
         * ⚠️ It compares against a CONFIGURED hostname, never $_SERVER['HTTP_HOST']. The Host
         * header is attacker-controlled, so checking Google's hostname against it would let a
         * forger satisfy both sides of the comparison at once — a check derived from the same
         * expression as the thing it is checking cannot fail.
         */
        $expected = trim((string)($CFG['expected_hostname'] ?? ''));
        if ($expected === '') {
            error_log('lead.php: CONFIG GAP - recaptcha_secret is set but expected_hostname is empty. '
                    . 'With domain validation off on the shared key, the captcha proves nothing.');
        } elseif (!empty($res['hostname']) && strcasecmp((string)$res['hostname'], $expected) !== 0) {
            error_log(sprintf('lead.php: HOSTNAME MISMATCH - token solved on "%s", expected "%s". Refused.',
                              (string)$res['hostname'], $expected));
            respond(false, 'Could not verify your browser. Please reload and try again, or call us.', 400);
        }

        if (empty($res['success'])) {
            $codes = implode(',', (array)($res['error-codes'] ?? []));
            error_log('lead.php: recaptcha rejected - ' . $codes);
            respond(false, 'Could not verify your browser. Please reload and try again, or call us.', 400);
        }
        if ($score < $min) {
            error_log(sprintf('lead.php: recaptcha low score %.2f < %.2f (enforce=%s)',
                              $score, $min, $enforce ? 'yes' : 'NO - observing only'));
            if ($enforce) {
                respond(false, 'Could not verify your browser. Please reload and try again, or call us.', 400);
            }
            $captchaNote = sprintf('LOW score %.2f < %.2f, allowed (enforcement off)', $score, $min);
        } else {
            $captchaNote = sprintf('passed (score %.2f)', $score);
        }
    }
}

/* --------------------------------------------------------- the payload --- */

$fname = trim((string)($_POST['fname'] ?? ''));
$lname = trim((string)($_POST['lname'] ?? ''));
$phone = trim((string)($_POST['phone'] ?? ''));
$email = trim((string)($_POST['email'] ?? ''));

if ($fname === '' || $lname === '' || $phone === '' || $email === '') {
    respond(false, 'Please fill in your name, phone and email so we can call you back.', 422);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(false, 'That email address does not look right. Please check it.', 422);
}
if (strlen(preg_replace('/\D/', '', $phone) ?? '') < 10) {
    respond(false, 'Please enter a full phone number including area code.', 422);
}

/** Forward everything the page sent, minus our own plumbing. */
$payload = $_POST;
unset($payload['website_url'], $payload['recaptcha_token']);
$payload['form_name']  = $CFG['form_name'];
$payload['submitted_at'] = gmdate('c');
/**
 * lead_source and page_url, added 2026-09-08 after a pre-launch submit test landed a
 * real lead in GHL with BOTH fields empty.
 *
 * lead_source is the CLOSED vocabulary the CRM branches on to tag a lead
 * (New Patient Special | Contact Us | Google Ads | Facebook Ads). A dedicated ad
 * landing page carries the CHANNEL, so it comes from the CONFIG, not the page — a
 * page-supplied value could be edited by anyone who can post to this endpoint.
 * ⚠️ It was in the config and being silently DROPPED: this file forwards $_POST plus
 * form_name, and nothing else from $CFG. Setting a config key nothing reads looks
 * exactly like a working feature.
 *
 * page_url is taken from the Referer, which is the only thing that knows which page
 * the visitor was actually on; the POST goes to lead.php, so a self-reported URL
 * would be the endpoint, not the landing page.
 */
if (!empty($CFG['lead_source'])) {
    $payload['lead_source'] = $CFG['lead_source'];
}
if (empty($payload['page_url']) && !empty($_SERVER['HTTP_REFERER'])) {
    $ref = (string)$_SERVER['HTTP_REFERER'];
    $host = parse_url($ref, PHP_URL_HOST);
    $expected = trim((string)($CFG['expected_hostname'] ?? ''));
    // Only trust a Referer on our OWN host — otherwise an off-site POST writes an
    // arbitrary URL into the client's CRM.
    if ($host && ($expected === '' || strcasecmp($host, $expected) === 0)) {
        $payload['page_url'] = $ref;
    }
}

/* ----------------------------------------------- 2. disk, before anything --- */

$logDir = rtrim($CFG['log_dir'], '/');
@mkdir($logDir, 0700, true);
$logFile = $logDir . '/leads-' . gmdate('Y-m') . '.jsonl';

$record = [
    'at'       => gmdate('c'),
    'form'     => $CFG['form_name'],
    'ip'       => $ip,
    'ua'       => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300),
    'captcha'  => $captchaNote,
    'payload'  => $payload,
];
$wrote = @file_put_contents(
    $logFile,
    json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
    FILE_APPEND | LOCK_EX
);
if ($wrote === false) {
    // The second copy failed. Keep going — GHL is still the primary — but make noise.
    error_log('lead.php: COULD NOT WRITE ' . $logFile);
}

/* --------------------------------------------------- 3. forward to GHL --- */

$fwd = http_post_form($CFG['ghl_webhook'], $payload, 15);

/* Report to Meta AFTER the CRM (that is the primary path and gets the full 15s)
   but BEFORE we answer, and regardless of what GHL did. The person filled the
   form either way, so the ad account needs the signal either way. Inert unless
   configured; never throws. */
meta_capi_lead($CFG, $payload, $ip);

if ($fwd['ok'] === true && $fwd['status'] >= 200 && $fwd['status'] < 300) {
    // GoHighLevel notifies the client from here. This file sends nothing.
    respond(true, 'Thanks. Someone from the office will call you shortly.');
}

/* ------------------------------------- the exception path: tell a human --- */
/* Only runs when GHL did not accept the lead, or the client is not on GHL at all.
   Alerts US, never the client — a practice should not receive a raw payload email. */

$why = $fwd['ok'] === true ? ('HTTP ' . $fwd['status']) : $fwd['error'];
error_log('lead.php: GHL forward FAILED (' . $why . ') for ' . $CFG['form_name']);

$alertTo = $CFG['alert_email'] ?? 'support@localember.com';
$subject = 'LEAD NOT DELIVERED — ' . $CFG['form_name'];
$lines = [
    'A lead was captured but GoHighLevel did not accept it.',
    '',
    'Form:    ' . $CFG['form_name'],
    'Reason:  ' . $why,
    'On disk: ' . $logFile,
    'Captcha: ' . $captchaNote,
    '',
    'Name:  ' . $fname . ' ' . $lname,
    'Phone: ' . $phone,
    'Email: ' . $email,
    '',
    'Full payload:',
    json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
];
send_alert($alertTo, $subject, implode("\n", $lines), $CFG);

// The patient did nothing wrong and we DO have their details. Never show them an error.
respond(true, 'Thanks. Someone from the office will call you shortly.');

/* ================================================================ helpers === */

/**
 * POST form-urlencoded. Returns ok=false only for TRANSPORT failure; an HTTP error
 * status is ok=true with that status, so the caller can tell "never reached it" from
 * "reached it and it said no".
 *
 * ⚠️ GHL parses form-urlencoded, not JSON (measured 2026-07-13). The sample payload we
 * teach the workflow with must be sent the same way, or GHL learns one shape and
 * receives another.
 */
/**
 * Meta Conversions API: report the Lead from the SERVER as well as the browser.
 *
 * WHY. The browser pixel is the only signal most of our pages send, and it is the
 * one Safari/ITP, iOS and every ad blocker drop. Meta then bids on a fraction of
 * the real conversions and CPL reads high. This path leaves from our server, so it
 * survives all of that. Measured 2026-08-17: dataset 1410646071000043 had a
 * server_last_fired_time of epoch zero, i.e. CAPI had never fired for AMC at all.
 *
 * 🔴 DEDUPLICATION IS THE WHOLE GAME. The page fires `Lead` with an eventID and
 * posts that same id here as le_event_id. Matching ids mean Meta counts ONE
 * conversion. Omit it and every lead is counted twice, which halves apparent CPL
 * and quietly corrupts the number the client is judging us on.
 *
 * Inert unless meta_dataset_id AND meta_access_token are both configured, so this
 * changes nothing for a deployment that has not opted in.
 *
 * NEVER throws and never changes what the visitor sees. A conversion we failed to
 * report is a reporting problem; a form that errors is a lost patient.
 */
function meta_capi_lead(array $CFG, array $payload, string $ip): void {
    $ds  = trim((string)($CFG['meta_dataset_id'] ?? ''));
    $tok = trim((string)($CFG['meta_access_token'] ?? ''));
    if ($ds === '' || $tok === '') return;

    $ver = trim((string)($CFG['meta_api_version'] ?? 'v21.0'));

    /** Meta requires SHA-256 of the normalised (trimmed, lowercased) value. */
    $hash = static function (string $v): array {
        $v = strtolower(trim($v));
        return $v === '' ? [] : [hash('sha256', $v)];
    };

    /* Phone must be digits only and country-coded before hashing, or it never
       matches a Meta profile and the event lands with no attribution. */
    $digits = (string)preg_replace('/\D/', '', (string)($payload['phone'] ?? ''));
    if (strlen($digits) === 10) $digits = '1' . $digits;

    $user = [
        'em' => $hash((string)($payload['email'] ?? '')),
        'ph' => $digits === '' ? [] : [hash('sha256', $digits)],
        'fn' => $hash((string)($payload['fname'] ?? '')),
        'ln' => $hash((string)($payload['lname'] ?? '')),
        /* fbc/fbp are the click and browser ids. They are NOT hashed, and they are
           the strongest match signal we can send. */
        'fbc' => trim((string)($payload['le_fbc'] ?? '')),
        'fbp' => trim((string)($payload['le_fbp'] ?? '')),
        'client_ip_address' => $ip,
        'client_user_agent' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
    ];
    $user = array_filter($user, static fn($v) => $v !== '' && $v !== []);

    $event = [
        'event_name'    => 'Lead',
        'event_time'    => time(),
        'action_source' => 'website',
        'user_data'     => $user,
    ];
    if (!empty($payload['le_event_id']))       $event['event_id']         = (string)$payload['le_event_id'];
    if (!empty($CFG['meta_event_source_url'])) $event['event_source_url'] = (string)$CFG['meta_event_source_url'];

    $fields = ['access_token' => $tok, 'data' => json_encode([$event])];
    /* Set meta_test_event_code while proving the wiring: events land in Events
       Manager's Test Events tab and do NOT feed optimisation. Remove it to go live. */
    if (!empty($CFG['meta_test_event_code'])) $fields['test_event_code'] = (string)$CFG['meta_test_event_code'];

    $res = http_post_form("https://graph.facebook.com/{$ver}/{$ds}/events", $fields, 6);
    $okHttp = $res['ok'] === true && $res['status'] >= 200 && $res['status'] < 300;

    /**
     * 🔴 ALWAYS LOG THE OUTCOME, NOT JUST FAILURES.
     *
     * This path is otherwise completely invisible: the visitor is answered from the
     * GHL result, so a CAPI call that silently stops working looks exactly like one
     * that works. Meta's own dashboard is no help either — `server_last_fired_time`
     * did not move for HOURS after a call Meta had already acknowledged with
     * events_received=1 (measured 2026-08-17), so it cannot be used to confirm a
     * send. This file is the only timely evidence that exists.
     *
     * `events_received` in the body is Meta acknowledging receipt. It is NOT proof
     * the event was attributed or deduplicated; only Events Manager shows that.
     */
    $logDir = rtrim((string)($CFG['log_dir'] ?? ''), '/');
    if ($logDir !== '') {
        @file_put_contents(
            $logDir . '/capi-' . gmdate('Y-m') . '.jsonl',
            json_encode([
                'at'       => gmdate('c'),
                'form'     => (string)($CFG['form_name'] ?? ''),
                'event_id' => (string)($payload['le_event_id'] ?? ''),
                'ok'       => $okHttp,
                'status'   => $res['status'],
                'body'     => substr((string)$res['body'], 0, 300),
                'error'    => (string)$res['error'],
                'matched'  => array_values(array_intersect(
                    ['em','ph','fn','ln','fbc','fbp'], array_keys($user))),
            ], JSON_UNESCAPED_SLASHES) . "\n",
            FILE_APPEND | LOCK_EX
        );
    }
    if (!$okHttp) {
        error_log('lead.php: Meta CAPI FAILED for ' . (string)($CFG['form_name'] ?? '?') . ' :: ' .
            ($res['ok'] === true
                ? 'HTTP ' . $res['status'] . ' ' . substr((string)$res['body'], 0, 200)
                : (string)$res['error']));
    }
}

function http_post_form(string $url, array $fields, int $timeout): array {
    $body = http_build_query($fields);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $out    = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err    = curl_error($ch);
        // No curl_close(): deprecated from PHP 8.5 and a no-op since 8.0 (the handle is
        // freed when it goes out of scope). Calling it emitted a warning into the body.
        if ($out === false) return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $err ?: 'curl failed'];
        return ['ok' => true, 'status' => $status, 'body' => (string)$out, 'error' => ''];
    }

    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content'       => $body,
        'timeout'       => $timeout,
        'ignore_errors' => true,
    ]]);
    $out = @file_get_contents($url, false, $ctx);
    if ($out === false) return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'stream post failed'];
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $status = (int)$m[1];
    }
    return ['ok' => true, 'status' => $status, 'body' => (string)$out, 'error' => ''];
}

/**
 * Alert us. Brevo's HTTPS API first, because a box MTA is the least reliable thing on
 * the server and this path only ever runs when something is already broken. mail() is
 * the last ditch, not the plan.
 */
function send_alert(string $to, string $subject, string $body, array $CFG): void {
    if (!empty($CFG['brevo_api_key'])) {
        $json = json_encode([
            'sender'      => ['name' => 'Local Ember', 'email' => 'noreply@localember.com'],
            'to'          => [['email' => $to]],
            'subject'     => $subject,
            'textContent' => $body,
        ]);
        if (function_exists('curl_init')) {
            $ch = curl_init('https://api.brevo.com/v3/smtp/email');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $json,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 12,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'accept: application/json',
                    'api-key: ' . $CFG['brevo_api_key'],
                ],
            ]);
            $out    = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($out !== false && $status >= 200 && $status < 300) return;
            error_log('lead.php: brevo alert failed, status ' . $status);
        }
    }
    @mail($to, $subject, $body, "From: noreply@localember.com\r\nContent-Type: text/plain; charset=utf-8");
}
