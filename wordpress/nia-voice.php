<?php
/**
 * NIA Voice — website widget and lead endpoint for the NIA voice assistant (Ace Promotions Group).
 * Load as a Novamira sandbox file or as a normal plugin file.
 *
 * - Floating "Talk to NIA" widget (voice + text) that talks to the NIA voice server.
 * - REST endpoint POST /wp-json/nia/v1/lead (shared-token protected) that stores leads and emails them.
 * - Settings: Settings > NIA Voice (server URL, on/off, token, recent leads).
 */
if (!defined('ABSPATH')) { exit; }
if (defined('NIA_VOICE_LOADED')) { return; }
define('NIA_VOICE_LOADED', true);

const NIA_DB_VERSION = '1';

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

/* ---------- token ---------- */
function nia_token() {
    $t = get_option('nia_lead_token');
    if (!$t) { $t = wp_generate_password(40, false, false); update_option('nia_lead_token', $t, false); }
    return $t;
}

/* ---------- REST: lead intake ---------- */
add_action('rest_api_init', function () {
    register_rest_route('nia/v1', '/lead', [
        'methods'             => 'POST',
        'permission_callback' => function (WP_REST_Request $r) {
            $given = (string) $r->get_header('x-nia-token');
            return $given !== '' && hash_equals(nia_token(), $given);
        },
        'callback'            => 'nia_rest_lead',
    ]);
});

function nia_rest_lead(WP_REST_Request $r) {
    global $wpdb;
    $c = function ($v, $max) { return mb_substr(trim(preg_replace('/[\x00-\x1f]+/', ' ', (string) $v)), 0, $max); };
    $d = [
        'name'     => $c($r->get_param('name'), 80),
        'phone'    => $c($r->get_param('phone'), 20),
        'email'    => $c($r->get_param('email'), 120),
        'interest' => $c($r->get_param('interest'), 200),
        'notes'    => $c($r->get_param('notes'), 400),
        'session'  => $c($r->get_param('session'), 64),
    ];
    if ($d['name'] === '' || strlen(preg_replace('/\D/', '', $d['phone'])) < 7) {
        return new WP_REST_Response(['ok' => false, 'error' => 'invalid'], 400);
    }
    if ($d['email'] !== '' && !is_email($d['email'])) { $d['email'] = ''; }
    $wpdb->insert($wpdb->prefix . 'nia_leads', array_merge(['created' => current_time('mysql')], $d));
    $to = apply_filters('nia_lead_recipient', get_option('admin_email'));
    $body = "New lead from NIA (voice assistant)\n\nName: {$d['name']}\nPhone: {$d['phone']}\nEmail: {$d['email']}\nInterest: {$d['interest']}\nNotes: {$d['notes']}\n\nThe visitor agreed to be contacted.";
    wp_mail($to, 'NIA lead: ' . $d['name'], $body);
    return new WP_REST_Response(['ok' => true], 200);
}

/* ---------- admin settings ---------- */
add_action('admin_menu', function () {
    add_options_page('NIA Voice', 'NIA Voice', 'manage_options', 'nia-voice', 'nia_settings_page');
});

function nia_settings_page() {
    if (!current_user_can('manage_options')) { return; }
    global $wpdb;
    if (isset($_POST['nia_save']) && check_admin_referer('nia_save')) {
        $u = esc_url_raw(trim((string) wp_unslash($_POST['nia_server_url'] ?? '')));
        update_option('nia_server_url', rtrim($u, '/'), false);
        update_option('nia_enabled', !empty($_POST['nia_enabled']) ? 1 : 0, false);
        if (!empty($_POST['nia_regen'])) { delete_option('nia_lead_token'); }
        echo '<div class="notice notice-success"><p>Saved.</p></div>';
    }
    $leads = $wpdb->get_results('SELECT * FROM ' . $wpdb->prefix . 'nia_leads ORDER BY id DESC LIMIT 50');
    ?>
    <div class="wrap"><h1>NIA Voice</h1>
    <form method="post"><?php wp_nonce_field('nia_save'); ?>
    <table class="form-table">
      <tr><th>Voice server URL</th><td><input type="url" name="nia_server_url" class="regular-text" value="<?php echo esc_attr(get_option('nia_server_url', '')); ?>" placeholder="https://nia.example.com"><p class="description">The NIA voice server (from the ace-ai-brain repo). The widget stays hidden until this is set.</p></td></tr>
      <tr><th>Show widget on the site</th><td><label><input type="checkbox" name="nia_enabled" value="1" <?php checked((int) get_option('nia_enabled', 0), 1); ?>> Enabled</label></td></tr>
      <tr><th>Lead token</th><td><input type="text" readonly class="regular-text code" value="<?php echo esc_attr(nia_token()); ?>" onfocus="this.select()"><p class="description">Put this in the voice server's <code>WP_LEAD_TOKEN</code>. Leads post to <code><?php echo esc_html(rest_url('nia/v1/lead')); ?></code>.</p><label><input type="checkbox" name="nia_regen" value="1"> Generate a new token on save</label></td></tr>
    </table>
    <p><button class="button button-primary" name="nia_save" value="1">Save</button></p></form>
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
    $url = get_option('nia_server_url', '');
    if (!$url || !(int) get_option('nia_enabled', 0) || is_admin() || is_feed()) { return; }
    $cfg = wp_json_encode(['server' => $url]);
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
function api(p,b){return fetch(C.server+p,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(b||{})})}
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
