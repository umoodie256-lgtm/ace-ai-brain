<?php
/**
 * NIA Voice — website widget, built-in voice server and lead store for the NIA voice assistant (Ace Promotions Group).
 * Load as a Novamira sandbox file or as a normal plugin file.
 *
 * - Floating "Talk to NIA" widget (voice + text).
 * - Built-in server (default): REST routes under /wp-json/nia/v1/api/* call Alibaba Cloud Model Studio
 *   (US Virginia) for speech-to-text and chat, and optionally Deepgram or Qwen for the voice. No Node server needed.
 * - External server (optional): point the widget at the Node server from the ace-ai-brain repo instead.
 * - REST endpoint POST /wp-json/nia/v1/lead (shared-token protected) for the external server's leads.
 * - Settings: Settings > NIA Voice (mode, keys, models, NIA's brain text, on/off, recent leads).
 *
 * Keys can also be set in wp-config.php: define('NIA_DASHSCOPE_API_KEY', '...'); define('NIA_DEEPGRAM_API_KEY', '...');
 */
if (!defined('ABSPATH')) { exit; }
if (defined('NIA_VOICE_LOADED')) { return; }
define('NIA_VOICE_LOADED', true);

const NIA_DB_VERSION = '1';
const NIA_GREETING   = "Hi, I'm NIA, Ace Promotions' AI assistant. How can I help you today?";
const NIA_SESSION_TTL = 1800;

/* ---------- table ---------- */
add_action('init', function () {
    if (get_option('nia_db_version') === NIA_DB_VERSION) { return; }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $t = $wpdb->prefix . 'nia_leads';
    dbDelta("CREATE TABLE $t (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        created datetime NOT NULL,
        name varchar(80) NOT NULL,
        phone varchar(20) NOT NULL,
        email varchar(120) NOT NULL DEFAULT '',
        interest varchar(200) NOT NULL DEFAULT '',
        notes varchar(400) NOT NULL DEFAULT '',
        session varchar(64) NOT NULL DEFAULT '',
        status varchar(20) NOT NULL DEFAULT 'new',
        PRIMARY KEY  (id),
        KEY created (created)
    ) " . $wpdb->get_charset_collate() . ';');
    update_option('nia_db_version', NIA_DB_VERSION);
});

/* ---------- settings helpers ---------- */
function nia_token() {
    $t = get_option('nia_lead_token');
    if (!$t) { $t = wp_generate_password(40, false, false); update_option('nia_lead_token', $t, false); }
    return $t;
}
function nia_mode() { return get_option('nia_mode', 'builtin') === 'external' ? 'external' : 'builtin'; }
function nia_opt($k, $default = '') { $v = get_option('nia_' . $k, ''); return ($v === '' || $v === false) ? $default : $v; }
function nia_dash_key() { return defined('NIA_DASHSCOPE_API_KEY') ? (string) NIA_DASHSCOPE_API_KEY : (string) get_option('nia_dashscope_key', ''); }
function nia_deepgram_key() { return defined('NIA_DEEPGRAM_API_KEY') ? (string) NIA_DEEPGRAM_API_KEY : (string) get_option('nia_deepgram_key', ''); }
function nia_dash_base() { return rtrim(nia_opt('dashscope_base', 'https://dashscope-us.aliyuncs.com'), '/'); }
function nia_brain() { return (string) get_option('nia_brain', ''); }
function nia_widget_server() { return nia_mode() === 'builtin' ? untrailingslashit(rest_url('nia/v1')) : (string) get_option('nia_server_url', ''); }

/* ---------- lead store (shared by both modes) ---------- */
function nia_store_lead(array $raw) {
    global $wpdb;
    $c = function ($v, $max) { return mb_substr(trim(preg_replace('/[\x00-\x1f]+/', ' ', (string) $v)), 0, $max); };
    $d = [
        'name'     => $c($raw['name'] ?? '', 80),
        'phone'    => $c($raw['phone'] ?? '', 20),
        'email'    => $c($raw['email'] ?? '', 120),
        'interest' => $c($raw['interest'] ?? '', 200),
        'notes'    => $c($raw['notes'] ?? '', 400),
        'session'  => $c($raw['session'] ?? '', 64),
    ];
    if ($d['name'] === '' || strlen(preg_replace('/\D/', '', $d['phone'])) < 7) { return false; }
    if ($d['email'] !== '' && !is_email($d['email'])) { $d['email'] = ''; }
    $wpdb->insert($wpdb->prefix . 'nia_leads', array_merge(['created' => current_time('mysql')], $d));
    $to = apply_filters('nia_lead_recipient', get_option('admin_email'));
    $body = "New lead from NIA (voice assistant)\n\nName: {$d['name']}\nPhone: {$d['phone']}\nEmail: {$d['email']}\nInterest: {$d['interest']}\nNotes: {$d['notes']}\n\nThe visitor agreed to be contacted.";
    wp_mail($to, 'NIA lead: ' . $d['name'], $body);
    do_action('nia_lead_saved', $d);
    return true;
}

/* ---------- pure helpers (ported from server/src/lib.js) ---------- */
function nia_strip_markdown($s) {
    $s = (string) $s;
    $s = preg_replace('/```[\s\S]*?```/', ' ', $s);
    $s = preg_replace('/!\[[^\]]*\]\([^)]*\)/', ' ', $s);
    $s = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $s);
    $s = preg_replace('/[*_`#>~]+/', '', $s);
    $s = preg_replace('/^\s*[-•]\s+/mu', '', $s);
    return trim(preg_replace('/\s+/u', ' ', $s));
}
function nia_clip_for_tts($s, $max = 550) {
    $t = nia_strip_markdown($s);
    if (mb_strlen($t) <= $max) { return $t; }
    $cut = mb_substr($t, 0, $max);
    $end = max((int) mb_strrpos($cut, '. '), (int) mb_strrpos($cut, '? '), (int) mb_strrpos($cut, '! '));
    return trim($end > 200 ? mb_substr($cut, 0, $end + 1) : $cut);
}
function nia_trim_history(array $msgs, $n = 16) {
    if (count($msgs) <= $n) { return $msgs; }
    $tail = array_slice($msgs, -$n);
    while ($tail && $tail[0]['role'] !== 'user') { array_shift($tail); }
    return array_values($tail);
}
function nia_validate_lead($a) {
    $clean = function ($v, $max) { return mb_substr(trim(preg_replace('/[\x00-\x1f]/', ' ', (string) ($v ?? ''))), 0, $max); };
    if (!is_array($a) || ($a['consent'] ?? null) !== true) { return ['ok' => false, 'error' => 'Consent not given. Ask the visitor first.']; }
    $lead = ['name' => $clean($a['name'] ?? '', 80), 'phone' => $clean($a['phone'] ?? '', 20), 'email' => $clean($a['email'] ?? '', 120), 'interest' => $clean($a['interest'] ?? '', 200), 'notes' => $clean($a['notes'] ?? '', 400)];
    if ($lead['name'] === '') { return ['ok' => false, 'error' => 'Name is required.']; }
    if (!preg_match('/^[+()\-.\s\d]{7,20}$/', $lead['phone']) || strlen(preg_replace('/\D/', '', $lead['phone'])) < 7) { return ['ok' => false, 'error' => 'A valid phone number is required.']; }
    if ($lead['email'] !== '' && !preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/', $lead['email'])) { return ['ok' => false, 'error' => 'Email looks invalid; ask again or leave it blank.']; }
    return ['ok' => true, 'lead' => $lead];
}
function nia_base_mime($m) { $m = strtolower(trim(explode(';', (string) ($m ?: 'audio/webm'))[0])); return preg_match('#^audio/[a-z0-9.+-]+$#', $m) ? $m : 'audio/webm'; }

/* ---------- built-in server: sessions, rate limits, upstream calls ---------- */
function nia_session_get($id) {
    $id = preg_replace('/[^a-f0-9-]/', '', strtolower((string) $id));
    $s = $id ? get_transient('nia_s_' . $id) : false;
    if (!is_array($s)) { $s = ['id' => wp_generate_uuid4(), 'msgs' => [], 'leadSaved' => 0]; }
    return $s;
}
function nia_session_put(array $s) { set_transient('nia_s_' . $s['id'], $s, NIA_SESSION_TTL); }
function nia_client_ip() { return (string) ($_SERVER['REMOTE_ADDR'] ?? ''); }
function nia_rate_ok($bucket, $max) {
    $k = 'nia_rl_' . $bucket . '_' . md5(nia_client_ip()) . '_' . floor(time() / 60);
    $n = (int) get_transient($k) + 1;
    set_transient($k, $n, 120);
    return $n <= $max;
}
function nia_origin_ok(WP_REST_Request $r) {
    $o = (string) $r->get_header('origin');
    if ($o === '') { return true; }
    $host = wp_parse_url($o, PHP_URL_HOST);
    $allowed = array_filter(array_map('trim', explode(',', (string) nia_opt('allowed_hosts', ''))));
    $allowed[] = wp_parse_url(home_url(), PHP_URL_HOST);
    $allowed = array_map(function ($h) { return preg_replace('/^www\./', '', strtolower($h)); }, $allowed);
    return $host && in_array(preg_replace('/^www\./', '', strtolower($host)), $allowed, true);
}
function nia_dash($path, array $body) {
    $r = wp_remote_post(nia_dash_base() . $path, [
        'timeout' => 25,
        'headers' => ['Authorization' => 'Bearer ' . nia_dash_key(), 'Content-Type' => 'application/json'],
        'body'    => wp_json_encode($body),
    ]);
    if (is_wp_error($r)) { throw new RuntimeException('DashScope request failed: ' . $r->get_error_message()); }
    $code = wp_remote_retrieve_response_code($r);
    $text = wp_remote_retrieve_body($r);
    $j = json_decode($text, true);
    if ($code < 200 || $code >= 300) {
        $msg = is_array($j) ? ($j['message'] ?? ($j['error']['message'] ?? $text)) : $text;
        throw new RuntimeException('DashScope ' . $code . ': ' . mb_substr((string) $msg, 0, 200));
    }
    return is_array($j) ? $j : [];
}
function nia_transcribe($b64, $mime) {
    $j = nia_dash('/api/v1/services/aigc/multimodal-generation/generation', [
        'model'      => nia_opt('asr_model', 'qwen3-asr-flash'),
        'input'      => ['messages' => [['role' => 'user', 'content' => [['audio' => 'data:' . nia_base_mime($mime) . ';base64,' . $b64]]]]],
        'parameters' => ['asr_options' => ['enable_itn' => false]],
    ]);
    $c = $j['output']['choices'][0]['message']['content'] ?? '';
    if (is_array($c)) { $c = implode(' ', array_map(function ($p) { return is_array($p) ? (string) ($p['text'] ?? '') : ''; }, $c)); }
    return trim((string) $c);
}
function nia_tools() {
    return [[
        'type' => 'function',
        'function' => [
            'name' => 'save_lead',
            'description' => "Save the visitor's contact details so the Ace team can follow up. Call only after the visitor has clearly said yes to sharing their details.",
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string'],
                    'phone' => ['type' => 'string', 'description' => 'Best phone number'],
                    'email' => ['type' => 'string', 'description' => 'Optional'],
                    'interest' => ['type' => 'string', 'description' => 'What they are interested in'],
                    'notes' => ['type' => 'string', 'description' => 'Short note, optional'],
                    'consent' => ['type' => 'boolean', 'description' => 'true only if the visitor agreed to be contacted'],
                ],
                'required' => ['name', 'phone', 'interest', 'consent'],
            ],
        ],
    ]];
}
function nia_reply(array &$s, $user_text) {
    $s['msgs'][] = ['role' => 'user', 'content' => $user_text];
    $s['msgs'] = nia_trim_history($s['msgs']);
    $lead_saved = false;
    for ($i = 0; $i < 4; $i++) {
        $j = nia_dash('/compatible-mode/v1/chat/completions', [
            'model' => nia_opt('chat_model', 'qwen-plus'),
            'messages' => array_merge([['role' => 'system', 'content' => nia_brain()]], $s['msgs']),
            'tools' => nia_tools(),
            'temperature' => 0.4,
            'max_tokens' => 260,
        ]);
        $m = $j['choices'][0]['message'] ?? null;
        if (!is_array($m)) { throw new RuntimeException('Empty model reply'); }
        $entry = ['role' => 'assistant', 'content' => (string) ($m['content'] ?? '')];
        if (!empty($m['tool_calls'])) { $entry['tool_calls'] = $m['tool_calls']; }
        $s['msgs'][] = $entry;
        if (empty($m['tool_calls'])) { return ['text' => nia_strip_markdown($m['content'] ?? ''), 'leadSaved' => $lead_saved]; }
        foreach ($m['tool_calls'] as $tc) {
            $out = ['ok' => false, 'error' => 'Unknown tool'];
            if (($tc['function']['name'] ?? '') === 'save_lead') {
                $args = json_decode((string) ($tc['function']['arguments'] ?? '{}'), true);
                $v = nia_validate_lead($args);
                if (!$v['ok']) { $out = $v; }
                elseif ($s['leadSaved'] >= 2) { $out = ['ok' => false, 'error' => 'Details already saved.']; }
                elseif (nia_store_lead(array_merge($v['lead'], ['session' => $s['id']]))) { $s['leadSaved']++; $lead_saved = true; $out = ['ok' => true]; }
                else { $out = ['ok' => false, 'error' => 'Could not save right now.']; }
            }
            $s['msgs'][] = ['role' => 'tool', 'tool_call_id' => (string) ($tc['id'] ?? ''), 'content' => wp_json_encode($out)];
        }
    }
    return ['text' => 'Sorry, I had trouble with that. Could you say it again?', 'leadSaved' => $lead_saved];
}
function nia_synthesize($text) {
    $p = nia_opt('tts_provider', 'none');
    if ($p === 'deepgram') {
        if (nia_deepgram_key() === '') { throw new RuntimeException('Deepgram key missing'); }
        $r = wp_remote_post('https://api.deepgram.com/v1/speak?model=' . rawurlencode(nia_opt('deepgram_model', 'aura-2-thalia-en')) . '&encoding=mp3', [
            'timeout' => 20, 'headers' => ['Authorization' => 'Token ' . nia_deepgram_key(), 'Content-Type' => 'application/json'], 'body' => wp_json_encode(['text' => $text]),
        ]);
        if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) { throw new RuntimeException('Deepgram ' . (is_wp_error($r) ? $r->get_error_message() : wp_remote_retrieve_response_code($r))); }
        return ['buf' => wp_remote_retrieve_body($r), 'type' => 'audio/mpeg'];
    }
    if ($p === 'dashscope') {
        $j = nia_dash('/api/v1/services/aigc/multimodal-generation/generation', ['model' => nia_opt('tts_model', 'qwen3-tts-flash'), 'input' => ['text' => $text, 'voice' => nia_opt('tts_voice', 'Cherry'), 'language_type' => 'English']]);
        $url = $j['output']['audio']['url'] ?? '';
        if (!$url) { throw new RuntimeException('No audio returned'); }
        $a = wp_remote_get($url, ['timeout' => 20]);
        if (is_wp_error($a) || wp_remote_retrieve_response_code($a) !== 200) { throw new RuntimeException('Audio fetch failed'); }
        return ['buf' => wp_remote_retrieve_body($a), 'type' => wp_remote_retrieve_header($a, 'content-type') ?: 'audio/wav'];
    }
    return null;
}

/* ---------- REST routes ---------- */
add_action('rest_api_init', function () {
    register_rest_route('nia/v1', '/lead', [
        'methods'             => 'POST',
        'permission_callback' => function (WP_REST_Request $r) {
            $given = (string) $r->get_header('x-nia-token');
            return $given !== '' && hash_equals(nia_token(), $given);
        },
        'callback'            => function (WP_REST_Request $r) {
            $ok = nia_store_lead((array) $r->get_json_params() + (array) $r->get_body_params());
            return new WP_REST_Response($ok ? ['ok' => true] : ['ok' => false, 'error' => 'invalid'], $ok ? 200 : 400);
        },
    ]);
    // Built-in voice server. Live only when NIA is enabled in built-in mode; admins can always test.
    $perm = function (WP_REST_Request $r) {
        if (nia_mode() !== 'builtin') { return new WP_Error('nia_off', 'Not available.', ['status' => 404]); }
        if (!(int) get_option('nia_enabled', 0) && !current_user_can('manage_options')) { return new WP_Error('nia_off', 'NIA is switched off.', ['status' => 503]); }
        if (!nia_origin_ok($r)) { return new WP_Error('nia_origin', 'Origin not allowed', ['status' => 403]); }
        return true;
    };
    register_rest_route('nia/v1', '/api/start', ['methods' => 'POST', 'permission_callback' => $perm, 'callback' => 'nia_rest_start']);
    register_rest_route('nia/v1', '/api/turn', ['methods' => 'POST', 'permission_callback' => $perm, 'callback' => 'nia_rest_turn']);
    register_rest_route('nia/v1', '/api/tts', ['methods' => 'POST', 'permission_callback' => $perm, 'callback' => 'nia_rest_tts']);
});

function nia_json($data, $code = 200) { $r = new WP_REST_Response($data, $code); $r->header('Cache-Control', 'no-store'); return $r; }

function nia_rest_start(WP_REST_Request $r) {
    if (!nia_rate_ok('start', 10)) { return nia_json(['error' => 'Too many requests. Please wait a moment.'], 429); }
    $s = nia_session_get('');
    $s['msgs'][] = ['role' => 'assistant', 'content' => NIA_GREETING];
    nia_session_put($s);
    return nia_json(['session' => $s['id'], 'reply' => NIA_GREETING]);
}

function nia_rest_turn(WP_REST_Request $r) {
    if (!nia_rate_ok('turn', (int) nia_opt('rate_turns', 20))) { return nia_json(['error' => 'Too many requests. Please wait a moment.'], 429); }
    if (nia_dash_key() === '' || nia_brain() === '') { return nia_json(['error' => 'Voice service not configured.'], 503); }
    if (function_exists('set_time_limit')) { @set_time_limit(60); }
    $b = (array) $r->get_json_params();
    $s = nia_session_get($b['session'] ?? '');
    $text = trim(mb_substr((string) ($b['text'] ?? ''), 0, 800));
    $transcript = null;
    try {
        if ($text === '' && !empty($b['audio'])) {
            $audio = (string) $b['audio'];
            if (strlen($audio) > 8 * 1024 * 1024) { return nia_json(['error' => 'Recording too long. Please keep it under a minute.'], 413); }
            if (!preg_match('#^[A-Za-z0-9+/=]+$#', $audio)) { return nia_json(['error' => 'Sorry, that recording could not be read. Please try again or type.'], 400); }
            $transcript = mb_substr(nia_transcribe($audio, $b['mime'] ?? ''), 0, 800);
            $text = $transcript;
        }
        if ($text === '') { nia_session_put($s); return nia_json(['session' => $s['id'], 'transcript' => '', 'reply' => "Sorry, I didn't catch that. Could you say it again?", 'leadSaved' => false]); }
        $out = nia_reply($s, $text);
        nia_session_put($s);
        return nia_json(['session' => $s['id'], 'transcript' => $transcript, 'reply' => $out['text'], 'leadSaved' => $out['leadSaved']]);
    } catch (Throwable $e) {
        error_log('NIA turn error: ' . $e->getMessage());
        update_option('nia_last_error', gmdate('c') . ' ' . mb_substr($e->getMessage(), 0, 300), false);
        return nia_json(['error' => 'The assistant is unavailable right now.'], 502);
    }
}

function nia_rest_tts(WP_REST_Request $r) {
    if (!nia_rate_ok('tts', (int) nia_opt('rate_tts', 30))) { return nia_json(['error' => 'Too many requests.'], 429); }
    $text = nia_clip_for_tts(((array) $r->get_json_params())['text'] ?? '');
    if ($text === '') { return nia_json(['error' => 'No text'], 400); }
    try {
        $out = nia_synthesize($text);
    } catch (Throwable $e) {
        update_option('nia_last_error', gmdate('c') . ' TTS ' . mb_substr($e->getMessage(), 0, 300), false);
        return nia_json(['error' => 'Voice unavailable; use browser voice.'], 502);
    }
    if (!$out) { return nia_json(['error' => 'Server voice not configured; use browser voice.'], 501); }
    nocache_headers();
    header('Content-Type: ' . $out['type']);
    header('Content-Length: ' . strlen($out['buf']));
    echo $out['buf'];
    exit;
}

/* ---------- admin settings ---------- */
add_action('admin_menu', function () {
    add_options_page('NIA Voice', 'NIA Voice', 'manage_options', 'nia-voice', 'nia_settings_page');
});

function nia_settings_page() {
    if (!current_user_can('manage_options')) { return; }
    global $wpdb;
    $test = null;
    if (isset($_POST['nia_save']) && check_admin_referer('nia_save')) {
        $p = wp_unslash($_POST);
        update_option('nia_mode', ($p['nia_mode'] ?? '') === 'external' ? 'external' : 'builtin', false);
        $u = esc_url_raw(trim((string) ($p['nia_server_url'] ?? '')));
        update_option('nia_server_url', rtrim($u, '/'), false);
        update_option('nia_enabled', !empty($p['nia_enabled']) ? 1 : 0, false);
        foreach (['dashscope_base', 'chat_model', 'asr_model', 'deepgram_model', 'allowed_hosts'] as $k) {
            update_option('nia_' . $k, sanitize_text_field((string) ($p['nia_' . $k] ?? '')), false);
        }
        update_option('nia_tts_provider', in_array($p['nia_tts_provider'] ?? '', ['none', 'deepgram', 'dashscope'], true) ? $p['nia_tts_provider'] : 'none', false);
        foreach (['dashscope_key', 'deepgram_key'] as $k) {
            $v = trim((string) ($p['nia_' . $k] ?? ''));
            if (!empty($p['nia_' . $k . '_clear'])) { delete_option('nia_' . $k); }
            elseif ($v !== '') { update_option('nia_' . $k, sanitize_text_field($v), false); }
        }
        if (isset($p['nia_brain'])) { update_option('nia_brain', trim((string) $p['nia_brain']), false); }
        if (!empty($p['nia_regen'])) { delete_option('nia_lead_token'); }
        echo '<div class="notice notice-success"><p>Saved.</p></div>';
    }
    if (isset($_POST['nia_test']) && check_admin_referer('nia_save')) {
        try {
            if (nia_dash_key() === '') { throw new RuntimeException('No Alibaba Cloud key saved yet.'); }
            $j = nia_dash('/compatible-mode/v1/chat/completions', ['model' => nia_opt('chat_model', 'qwen-plus'), 'messages' => [['role' => 'user', 'content' => 'Reply with the single word: ready']], 'max_tokens' => 5]);
            $test = ['ok', 'Alibaba Cloud answered: ' . esc_html((string) ($j['choices'][0]['message']['content'] ?? '(empty)'))];
        } catch (Throwable $e) { $test = ['error', 'Test failed: ' . esc_html($e->getMessage())]; }
        if (nia_opt('tts_provider', 'none') !== 'none') {
            try { $a = nia_synthesize('Hi, I am NIA.'); $test[1] .= ' | Voice: ' . ($a ? 'OK (' . strlen($a['buf']) . ' bytes)' : 'browser voice'); }
            catch (Throwable $e) { $test[0] = 'error'; $test[1] .= ' | Voice failed: ' . esc_html($e->getMessage()); }
        }
        printf('<div class="notice notice-%s"><p>%s</p></div>', $test[0] === 'ok' ? 'success' : 'error', $test[1]);
    }
    $leads = $wpdb->get_results('SELECT * FROM ' . $wpdb->prefix . 'nia_leads ORDER BY id DESC LIMIT 50');
    $mode = nia_mode();
    $dk = nia_dash_key(); $gk = nia_deepgram_key();
    $mask = function ($k) { return $k === '' ? 'not set' : 'saved (ends in ' . esc_html(substr($k, -4)) . ')'; };
    $tts = nia_opt('tts_provider', 'none');
    $err = get_option('nia_last_error', '');
    ?>
    <div class="wrap"><h1>NIA Voice</h1>
    <form method="post"><?php wp_nonce_field('nia_save'); ?>
    <table class="form-table">
      <tr><th>Show widget on the site</th><td><label><input type="checkbox" name="nia_enabled" value="1" <?php checked((int) get_option('nia_enabled', 0), 1); ?>> Enabled</label><p class="description">Leave this off until the test below passes. Admins can test the widget's server routes while it is off.</p></td></tr>
      <tr><th>Where NIA runs</th><td>
        <label><input type="radio" name="nia_mode" value="builtin" <?php checked($mode, 'builtin'); ?>> On this website (built in, no extra server)</label><br>
        <label><input type="radio" name="nia_mode" value="external" <?php checked($mode, 'external'); ?>> On a separate NIA server (Node, from the ace-ai-brain repo)</label>
      </td></tr>
    </table>
    <h2>Built-in server</h2>
    <table class="form-table">
      <tr><th>Alibaba Cloud API key</th><td><input type="password" name="nia_dashscope_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo defined('NIA_DASHSCOPE_API_KEY') ? 'Set in wp-config.php' : 'Paste a new key to replace'; ?>" <?php disabled(defined('NIA_DASHSCOPE_API_KEY')); ?>> <span class="description"><?php echo $mask($dk); ?></span>
        <p class="description">Model Studio, US (Virginia) region. Keys only work in the region they were created in.</p>
        <label><input type="checkbox" name="nia_dashscope_key_clear" value="1"> Remove saved key</label></td></tr>
      <tr><th>Alibaba endpoint</th><td><input type="url" name="nia_dashscope_base" class="regular-text code" value="<?php echo esc_attr(nia_dash_base()); ?>"><p class="description">Default <code>https://dashscope-us.aliyuncs.com</code>. A workspace host such as <code>https://&lt;WorkspaceId&gt;.us-east-1.maas.aliyuncs.com</code> also works.</p></td></tr>
      <tr><th>Chat model</th><td><input type="text" name="nia_chat_model" class="regular-text code" value="<?php echo esc_attr(nia_opt('chat_model', 'qwen-plus')); ?>"></td></tr>
      <tr><th>Speech-to-text model</th><td><input type="text" name="nia_asr_model" class="regular-text code" value="<?php echo esc_attr(nia_opt('asr_model', 'qwen3-asr-flash')); ?>"><p class="description">If voice input fails, try the name with <code>-us</code> on the end.</p></td></tr>
      <tr><th>NIA's voice</th><td><select name="nia_tts_provider">
        <option value="none" <?php selected($tts, 'none'); ?>>Visitor's browser voice (free)</option>
        <option value="deepgram" <?php selected($tts, 'deepgram'); ?>>Deepgram</option>
        <option value="dashscope" <?php selected($tts, 'dashscope'); ?>>Alibaba Qwen voice (only if your US console lists it)</option>
      </select></td></tr>
      <tr><th>Deepgram API key</th><td><input type="password" name="nia_deepgram_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo defined('NIA_DEEPGRAM_API_KEY') ? 'Set in wp-config.php' : 'Paste a new key to replace'; ?>" <?php disabled(defined('NIA_DEEPGRAM_API_KEY')); ?>> <span class="description"><?php echo $mask($gk); ?></span><br><label><input type="checkbox" name="nia_deepgram_key_clear" value="1"> Remove saved key</label></td></tr>
      <tr><th>Deepgram voice</th><td><input type="text" name="nia_deepgram_model" class="regular-text code" value="<?php echo esc_attr(nia_opt('deepgram_model', 'aura-2-thalia-en')); ?>"></td></tr>
      <tr><th>Other allowed sites</th><td><input type="text" name="nia_allowed_hosts" class="regular-text code" value="<?php echo esc_attr(nia_opt('allowed_hosts', '')); ?>" placeholder="example.com, other.com"><p class="description">Only needed if the widget will be used on other domains. This site is always allowed.</p></td></tr>
      <tr><th>NIA's brain</th><td><textarea name="nia_brain" rows="14" class="large-text code"><?php echo esc_textarea(nia_brain()); ?></textarea><p class="description">Persona, call flow, guardrails and the only facts NIA may state (<?php echo number_format_i18n(mb_strlen(nia_brain())); ?> characters).</p></td></tr>
      <?php if ($err) { ?><tr><th>Last error</th><td><code><?php echo esc_html($err); ?></code></td></tr><?php } ?>
    </table>
    <h2>Separate server</h2>
    <table class="form-table">
      <tr><th>Voice server URL</th><td><input type="url" name="nia_server_url" class="regular-text" value="<?php echo esc_attr(get_option('nia_server_url', '')); ?>" placeholder="https://nia.example.com"><p class="description">Only used when NIA runs on a separate server.</p></td></tr>
      <tr><th>Lead token</th><td><input type="text" readonly class="regular-text code" value="<?php echo esc_attr(nia_token()); ?>" onfocus="this.select()"><p class="description">Put this in the separate server's <code>WP_LEAD_TOKEN</code>. Leads post to <code><?php echo esc_html(rest_url('nia/v1/lead')); ?></code>.</p><label><input type="checkbox" name="nia_regen" value="1"> Generate a new token on save</label></td></tr>
    </table>
    <p><button class="button button-primary" name="nia_save" value="1">Save</button> <button class="button" name="nia_test" value="1">Test Alibaba connection</button></p></form>
    <h2>Recent leads</h2>
    <table class="widefat striped"><thead><tr><th>Date</th><th>Name</th><th>Phone</th><th>Email</th><th>Interest</th><th>Notes</th></tr></thead><tbody>
    <?php if (!$leads) { echo '<tr><td colspan="6">None yet.</td></tr>'; }
    foreach ($leads as $l) {
        printf('<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>', esc_html($l->created), esc_html($l->name), esc_html($l->phone), esc_html($l->email), esc_html($l->interest), esc_html($l->notes));
    } ?>
    </tbody></table></div>
    <?php
}

/* ---------- front end widget ---------- */
add_action('wp_footer', function () {
    $url = nia_widget_server();
    $preview = !empty($_GET['nia_preview']) && current_user_can('manage_options');
    if (!$url || (!(int) get_option('nia_enabled', 0) && !$preview) || is_admin() || is_feed()) { return; }
    $cfg = ['server' => $url];
    if (nia_mode() === 'builtin' && is_user_logged_in()) { $cfg['nonce'] = wp_create_nonce('wp_rest'); }
    $cfg = wp_json_encode($cfg);
    ?>
<style id="nia-css">
#nia-btn{position:fixed;right:20px;bottom:20px;z-index:99998;background:#e11d2e;color:#fff;border:0;border-radius:999px;padding:13px 20px;font:600 15px/1 system-ui,sans-serif;cursor:pointer;box-shadow:0 6px 20px rgba(0,0,0,.35)}
#nia-btn:focus-visible,#nia-panel button:focus-visible,#nia-panel input:focus-visible{outline:3px solid #fbbf24;outline-offset:2px}
#nia-panel{position:fixed;right:20px;bottom:80px;z-index:99999;width:min(360px,calc(100vw - 24px));max-height:min(560px,calc(100vh - 110px));display:none;flex-direction:column;background:#111827;color:#f3f4f6;border:1px solid #374151;border-radius:16px;box-shadow:0 12px 40px rgba(0,0,0,.5);font:15px/1.4 system-ui,sans-serif;overflow:hidden}
#nia-panel.open{display:flex}
#nia-head{display:flex;justify-content:space-between;align-items:center;padding:12px 14px;background:#1f2937;font-weight:700}
#nia-head small{display:block;font-weight:400;color:#9ca3af;font-size:12px}
#nia-x{background:none;border:0;color:#9ca3af;font-size:22px;cursor:pointer}
#nia-log{flex:1;overflow:auto;padding:12px;display:flex;flex-direction:column;gap:8px;min-height:140px}
.nia-m{max-width:88%;padding:8px 11px;border-radius:12px;white-space:pre-wrap;word-wrap:break-word}
.nia-b{background:#1f2937;align-self:flex-start}.nia-u{background:#e11d2e;color:#fff;align-self:flex-end}.nia-s{color:#9ca3af;font-size:12px;align-self:center}
#nia-bar{display:flex;gap:6px;padding:10px;border-top:1px solid #374151;align-items:center}
#nia-in{flex:1;min-width:0;background:#0b1220;color:#f3f4f6;border:1px solid #374151;border-radius:10px;padding:9px 10px;font:inherit}
#nia-mic,#nia-send{border:0;border-radius:10px;padding:9px 12px;cursor:pointer;font:600 14px system-ui}
#nia-mic{background:#e11d2e;color:#fff}#nia-mic.rec{background:#16a34a;animation:nia-p 1s infinite}#nia-send{background:#374151;color:#fff}
#nia-note{padding:0 12px 10px;color:#9ca3af;font-size:11px}
@keyframes nia-p{50%{opacity:.6}}
@media (prefers-reduced-motion:reduce){#nia-mic.rec{animation:none}}
</style>
<button id="nia-btn" type="button" aria-haspopup="dialog" aria-controls="nia-panel">Talk to NIA</button>
<div id="nia-panel" role="dialog" aria-label="NIA, Ace Promotions AI assistant">
  <div id="nia-head"><div>NIA<small>AI assistant for Ace Promotions</small></div><button id="nia-x" type="button" aria-label="Close">&times;</button></div>
  <div id="nia-log" aria-live="polite"></div>
  <div id="nia-bar"><button id="nia-mic" type="button" aria-label="Start talking">Talk</button><input id="nia-in" type="text" maxlength="400" placeholder="Or type here" aria-label="Type a message"><button id="nia-send" type="button">Send</button></div>
  <div id="nia-note">NIA is an AI. Your voice or text is sent to an AI service to reply. Share contact details only if you want the team to call you.</div>
</div>
<script>
(function(){
var C=<?php echo $cfg; ?>,$=function(i){return document.getElementById(i)};
var btn=$('nia-btn'),panel=$('nia-panel'),log=$('nia-log'),mic=$('nia-mic'),inp=$('nia-in'),send=$('nia-send');
var session=null,started=false,busy=false,audio=null,rec=null,stream=null,ctx=null;
function add(t,c){var d=document.createElement('div');d.className='nia-m '+c;d.textContent=t;log.appendChild(d);log.scrollTop=log.scrollHeight;return d}
function api(p,b){var h={'Content-Type':'application/json'};if(C.nonce)h['X-WP-Nonce']=C.nonce;return fetch(C.server+p,{method:'POST',headers:h,credentials:C.nonce?'same-origin':'omit',body:JSON.stringify(b||{})})}
function stopAudio(){if(audio){try{audio.pause()}catch(e){}audio=null}try{if(window.speechSynthesis)speechSynthesis.cancel()}catch(e){}}
function say(text){
  try{if(!window.speechSynthesis)return;speechSynthesis.cancel();var u=new SpeechSynthesisUtterance(text);u.lang='en-US';u.rate=1;speechSynthesis.speak(u)}catch(e){}
}
function speak(text){
  stopAudio();try{if(window.speechSynthesis)speechSynthesis.cancel()}catch(e){}
  return api('/api/tts',{text:text}).then(function(r){if(!r.ok)throw 0;return r.blob()}).then(function(b){
    audio=new Audio(URL.createObjectURL(b));return audio.play()}).catch(function(){say(text)});
}
function setBusy(v){busy=v;mic.disabled=v;send.disabled=v}
function turn(payload){
  setBusy(true);var wait=add('…','nia-s');
  payload.session=session;
  return api('/api/turn',payload).then(function(r){return r.json().then(function(j){if(!r.ok)throw new Error(j.error||'error');return j})}).then(function(j){
    wait.remove();session=j.session||session;
    if(j.transcript)add(j.transcript,'nia-u');
    add(j.reply,'nia-b');if(j.leadSaved)add('Details sent to the Ace team.','nia-s');
    return speak(j.reply);
  }).catch(function(e){wait.remove();add(e&&e.message&&e.message!=='error'?e.message:'Sorry, NIA is unavailable right now. You can email info@acepromotionsgroup.com.','nia-s')}).then(function(){setBusy(false)});
}
function open(){
  panel.classList.add('open');btn.style.display='none';
  if(!started){started=true;api('/api/start').then(function(r){return r.json()}).then(function(j){session=j.session;add(j.reply,'nia-b');speak(j.reply)}).catch(function(){add('NIA is unavailable right now. Email info@acepromotionsgroup.com.','nia-s')})}
  inp.focus();
}
function close(){panel.classList.remove('open');btn.style.display='';stopAudio();stopRec(true);btn.focus()}
btn.onclick=open;$('nia-x').onclick=close;
document.addEventListener('keydown',function(e){if(e.key==='Escape'&&panel.classList.contains('open'))close()});
function sendText(){var t=inp.value.trim();if(!t||busy)return;inp.value='';add(t,'nia-u');stopAudio();turn({text:t})}
send.onclick=sendText;inp.addEventListener('keydown',function(e){if(e.key==='Enter')sendText()});
/* voice capture with simple silence detection */
function stopRec(discard){if(rec&&rec.state!=='inactive'){rec._discard=!!discard;rec.stop()}}
function pickMime(){var l=['audio/webm;codecs=opus','audio/webm','audio/mp4','audio/ogg;codecs=opus'];for(var i=0;i<l.length;i++){if(window.MediaRecorder&&MediaRecorder.isTypeSupported(l[i]))return l[i]}return ''}
mic.onclick=function(){
  if(rec&&rec.state==='recording'){stopRec(false);return}
  if(!navigator.mediaDevices||!window.MediaRecorder){add('Voice is not supported in this browser. Please type instead.','nia-s');return}
  stopAudio();
  navigator.mediaDevices.getUserMedia({audio:true}).then(function(s){
    stream=s;var mime=pickMime(),chunks=[];rec=new MediaRecorder(s,mime?{mimeType:mime}:undefined);
    rec.ondataavailable=function(e){if(e.data&&e.data.size)chunks.push(e.data)};
    rec.onstop=function(){
      mic.classList.remove('rec');mic.textContent='Talk';mic.setAttribute('aria-label','Start talking');
      s.getTracks().forEach(function(t){t.stop()});if(ctx){try{ctx.close()}catch(e){}ctx=null}
      if(rec._discard||!chunks.length)return;
      var blob=new Blob(chunks,{type:rec.mimeType||mime||'audio/webm'});
      if(blob.size<2000){add("I didn't hear anything. Try again.",'nia-s');return}
      var fr=new FileReader();fr.onload=function(){turn({audio:String(fr.result).split(',')[1],mime:blob.type})};fr.readAsDataURL(blob);
    };
    rec.start();mic.classList.add('rec');mic.textContent='Stop';mic.setAttribute('aria-label','Stop and send');
    try{ /* auto-stop after about 1.4s of silence once speech was heard, or 20s */
      ctx=new (window.AudioContext||window.webkitAudioContext)();var an=ctx.createAnalyser();an.fftSize=1024;ctx.createMediaStreamSource(s).connect(an);
      var buf=new Uint8Array(an.fftSize),heard=false,quiet=0,t0=Date.now();
      (function tick(){if(!rec||rec.state!=='recording')return;an.getByteTimeDomainData(buf);var m=0;for(var i=0;i<buf.length;i++){m=Math.max(m,Math.abs(buf[i]-128))}
        if(m>14){heard=true;quiet=0}else if(heard){quiet+=1}
        if((heard&&quiet>85)||Date.now()-t0>20000){stopRec(false);return}
        requestAnimationFrame(tick)})();
    }catch(e){}
  }).catch(function(){add('Microphone access was blocked. You can type instead.','nia-s')});
};
})();
</script>
    <?php
}, 99);
