<?php
/**
 * Plugin Name: VAEP Funnel
 * Description: Lead pipeline for the Live Sunday Mix funnel (lead captured, quote generated, call booked, converted) with Sendblue first texts.
 * Version: 1.0.0
 * Author: Stream Sounds
 */

if (!defined('ABSPATH')) exit;

define('VAEP_VER', '1.0.0');
define('VAEP_DB', '1');

final class VAEP_Funnel {
	const STAGES = ['lead' => 'Lead captured', 'quote' => 'Quote generated', 'booked' => 'Call booked', 'converted' => 'Converted'];
	const RANK = ['lead' => 1, 'quote' => 2, 'booked' => 3, 'converted' => 4];
	const OPT = 'vaep_settings';

	static function table() { global $wpdb; return $wpdb->prefix . 'ss_vaep_leads'; }

	static function init() {
		register_activation_hook(__FILE__, [__CLASS__, 'install']);
		register_deactivation_hook(__FILE__, function () { wp_clear_scheduled_hook('vaep_tick'); });
		add_action('plugins_loaded', [__CLASS__, 'maybe_upgrade']);
		add_action('vaep_send_plan', function ($id, $plan) { self::send_plan((int) $id, $plan); }, 10, 2);
		add_action('rest_api_init', [__CLASS__, 'routes']);
		add_action('template_redirect', [__CLASS__, 'rec_page']);
		add_filter('rest_post_dispatch', [__CLASS__, 'watch_booking'], 10, 3);
		add_action('admin_menu', [__CLASS__, 'menu'], 999);
		add_action('admin_post_vaep_pdf', [__CLASS__, 'download_pdf']);
		add_filter('cron_schedules', function ($s) { $s['vaep_minute'] = ['interval' => 60, 'display' => 'Every minute (VAEP)']; return $s; });
		add_action('vaep_tick', [__CLASS__, 'process_texts']);
		add_action('vaep_lead_alert', [__CLASS__, 'lead_alert_due']);
		add_action('init', function () { if (!wp_next_scheduled('vaep_tick')) wp_schedule_event(time() + 60, 'vaep_minute', 'vaep_tick'); });
	}

	static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		$c = $wpdb->get_charset_collate();
		dbDelta("CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(190) NOT NULL,
			first_name varchar(100) NOT NULL DEFAULT '',
			last_name varchar(100) NOT NULL DEFAULT '',
			phone varchar(40) NOT NULL DEFAULT '',
			church varchar(190) NOT NULL DEFAULT '',
			role varchar(80) NOT NULL DEFAULT '',
			stage varchar(20) NOT NULL DEFAULT 'lead',
			lost tinyint(1) NOT NULL DEFAULT 0,
			estimate_total int(11) NOT NULL DEFAULT 0,
			estimate longtext NULL,
			quote longtext NULL,
			booking longtext NULL,
			tracking longtext NULL,
			notes longtext NULL,
			texts longtext NULL,
			consent_at datetime NULL,
			consent_page varchar(255) NOT NULL DEFAULT '',
			text_due_at datetime NULL,
			texted_stage varchar(20) NOT NULL DEFAULT '',
			opted_out tinyint(1) NOT NULL DEFAULT 0,
			stage_at datetime NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email (email),
			KEY stage (stage),
			KEY created_at (created_at),
			KEY text_due_at (text_due_at)
		) $c;");
		update_option('vaep_db', VAEP_DB);
		if (!get_option(self::OPT)) update_option(self::OPT, self::defaults(), false);
	}

	static function maybe_upgrade() { if (get_option('vaep_db') !== VAEP_DB) self::install(); }

	static function defaults() {
		return [
			'enabled' => 0,
			'emails' => 1,
			'notify' => '',
			'exclude' => '',
			'alerts' => 1,
			'alert_to' => '',
			'key_id' => '',
			'secret' => '',
			'from' => '',
			'delay' => 5,
			'tz' => 'America/Chicago',
			'start' => 8,
			'end' => 21,
			'hook_token' => wp_generate_password(24, false),
			'msg_lead' => "Hey {first}, it's Clayton with Stream Sounds. Thanks for sending us your info! We're audio engineers who mix church livestreams remotely every Sunday. Could you text me a link to one of your recent livestreams? I'd love to give it a listen.",
			'msg_quote' => "Hey {first}, it's Clayton with Stream Sounds. Thanks for putting together a proposal for {church}! We mix church livestreams remotely every Sunday. Could you text me a link to one of your recent livestreams? I'd love to give it a listen.",
			'msg_booked' => "Hey {first}, Clayton with Stream Sounds. Thanks for booking a call. You're set for {when}. On the call we'll listen to a recent stream with you, talk through your mixer and team, and answer any questions about price and getting started. If you can, have a link to a recent stream handy.",
		];
	}
	static function opt($k = null) {
		$saved = get_option(self::OPT, []);
		if (!is_array($saved)) $saved = [];
		$o = wp_parse_args($saved, self::defaults());
		if (empty($saved['hook_token'])) { $saved['hook_token'] = $o['hook_token']; update_option(self::OPT, $saved, false); }
		return $k ? $o[$k] : $o;
	}

	/* ---------------- REST ---------------- */
	static function routes() {
		$pub = ['methods' => 'POST', 'permission_callback' => '__return_true'];
		register_rest_route('vaep/v1', '/lead', $pub + ['callback' => function ($r) { return self::ingest($r, 'lead'); }]);
		register_rest_route('vaep/v1', '/quote', $pub + ['callback' => function ($r) { return self::ingest($r, 'quote'); }]);
		register_rest_route('vaep/v1', '/rec/(?P<id>\\d+)', $pub + ['callback' => [__CLASS__, 'rec_chunk']]);
		register_rest_route('vaep/v1', '/sendblue', $pub + ['callback' => [__CLASS__, 'inbound']]);
		$adm = ['permission_callback' => function () { return current_user_can('manage_options'); }];
		/* Keep: the staff portal (remote.streamsounds.io:8444/vaep) and the text-to-book bot read and update leads with a key.
		   Only the key's sha256 is stored here. Removing this breaks both. */
		$staff = ['permission_callback' => [__CLASS__, 'staff_can']];
		register_rest_route('vaep/v1', '/pdf/(?P<id>\d+)', $staff + ['methods' => 'GET', 'callback' => [__CLASS__, 'rest_pdf']]);
		register_rest_route('vaep/v1', '/leads', $staff + ['methods' => 'GET', 'callback' => [__CLASS__, 'list_leads']]);
		register_rest_route('vaep/v1', '/leads/(?P<id>\d+)', $staff + ['methods' => 'POST', 'callback' => [__CLASS__, 'update_lead']]);
		register_rest_route('vaep/v1', '/contactsync', $adm + ['methods' => 'POST', 'callback' => [__CLASS__, 'contact_sync']]);
		register_rest_route('vaep/v1', '/sbhook', $adm + ['methods' => 'POST', 'callback' => [__CLASS__, 'sb_hook']]);
		register_rest_route('vaep/v1', '/sbbot', $adm + ['methods' => 'POST', 'callback' => [__CLASS__, 'sb_bot']]);
		register_rest_route('vaep/v1', '/adnames', $adm + ['methods' => 'GET, POST', 'callback' => [__CLASS__, 'adnames']]);
		register_rest_route('vaep/v1', '/textcheck', $adm + ['methods' => 'GET', 'callback' => [__CLASS__, 'text_check']]);
		register_rest_route('vaep/v1', '/settings', $staff + ['methods' => 'GET, POST', 'callback' => [__CLASS__, 'settings_api']]);
	}

	static function staff_can($r) {
		if (current_user_can('manage_options')) return true;
		if (!hash_equals('0ec985e4e07bcc9a2bbb9a7aa671e865639c5d3490335db522d4e4972860c12a', hash('sha256', (string) $r->get_header('x-ss-key')))) return false;
		nocache_headers();
		return true;
	}
	static function rest_pdf($r) {
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id=%d', (int) $r['id']), ARRAY_A);
		if (!$row) return new WP_Error('nf', 'Not found', ['status' => 404]);
		$f = VAEP_Proposal_PDF::file(self::decode($row));
		if (!$f) return new WP_Error('pdf', 'Could not build the PDF', ['status' => 500]);
		nocache_headers();
		header('Content-Type: application/pdf');
		readfile($f); @unlink($f); @rmdir(dirname($f)); exit;
	}

	static function settings_api($r) {
		$o = self::opt();
		$admin = current_user_can('manage_options'); /* the portal never sees or changes the Sendblue keys, number or webhook */
		if ($r->get_method() === 'POST') {
			$b = self::body($r);
			if (!$admin) unset($b['key_id'], $b['secret'], $b['from']);
			foreach (['key_id', 'from', 'tz', 'notify', 'alert_to'] as $k) if (isset($b[$k])) $o[$k] = sanitize_text_field((string) $b[$k]);
			if (!empty($b['secret'])) $o['secret'] = sanitize_text_field((string) $b['secret']);
			foreach (['delay', 'start', 'end', 'enabled', 'emails', 'alerts'] as $k) if (isset($b[$k])) $o[$k] = (int) $b[$k];
			foreach (['msg_lead', 'msg_quote', 'msg_booked', 'exclude'] as $k) if (isset($b[$k])) $o[$k] = sanitize_textarea_field((string) $b[$k]);
			update_option(self::OPT, $o, false);
		}
		$out = $o;
		$out['secret'] = $o['secret'] === '' ? '' : 'saved';
		unset($out['hook_token']);
		if (!$admin) { unset($out['key_id'], $out['secret'], $out['from']); return $out; }
		$out['webhook_url'] = add_query_arg('t', $o['hook_token'], rest_url('vaep/v1/sendblue'));
		return $out;
	}

	static function body($r) {
		$b = json_decode($r->get_body(), true);
		if (!is_array($b)) $b = $r->get_params();
		return is_array($b) ? $b : [];
	}
	static function ip() { return sanitize_text_field($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? ''); }
	static function limited() {
		$k = 'vaep_rl_' . md5(self::ip());
		$n = (int) get_transient($k);
		if ($n >= 30) return true;
		set_transient($k, $n + 1, HOUR_IN_SECONDS);
		return false;
	}
	static function now() { return current_time('mysql', true); }
	static function clean_tracking($t) {
		if (!is_array($t)) return [];
		$out = [];
		foreach ($t as $k => $v) if (is_scalar($v) && count($out) < 30) $out[sanitize_key($k)] = substr(sanitize_text_field((string) $v), 0, 300);
		return $out;
	}
	static function clean_arr($a, $depth = 0) {
		if (!is_array($a) || $depth > 2) return [];
		$o = [];
		foreach ($a as $k => $v) {
			if (count($o) >= 40) break;
			$o[sanitize_key($k)] = is_array($v) ? self::clean_arr($v, $depth + 1) : substr(sanitize_text_field((string) $v), 0, 500);
		}
		return $o;
	}

	static function ingest($r, $stage) {
		if (self::limited()) return new WP_REST_Response(['ok' => false, 'error' => 'rate'], 429);
		$b = self::body($r);
		$email = strtolower(sanitize_email($b['email'] ?? ''));
		if (!is_email($email)) return new WP_REST_Response(['ok' => false, 'error' => 'email'], 400);
		$f = [
			'first_name' => substr(sanitize_text_field($b['first'] ?? ''), 0, 100),
			'last_name' => substr(sanitize_text_field($b['last'] ?? ''), 0, 100),
			'phone' => substr(preg_replace('/[^0-9+]/', '', (string) ($b['phone'] ?? '')), 0, 40),
			'church' => substr(sanitize_text_field($b['church'] ?? ''), 0, 190),
			'role' => substr(sanitize_text_field($b['role'] ?? ''), 0, 80),
		];
		$extra = [];
		if (isset($b['estimate_total'])) $extra['estimate_total'] = (int) $b['estimate_total'];
		if ($stage === 'lead') $extra['estimate'] = wp_json_encode(self::clean_arr(array_intersect_key($b, array_flip(['services', 'length_blocks', 'term_months', 'estimate_total', 'mixer', 'stream']))));
		if ($stage === 'quote') {
			$q = self::clean_arr($b['quote'] ?? []);
			if (!empty($b['summary'])) $q['summary'] = substr(sanitize_text_field($b['summary']), 0, 500);
			$extra['quote'] = wp_json_encode($q);
			if (!empty($q['total'])) $extra['estimate_total'] = (int) $q['total'];
		}
		$trk = self::clean_tracking($b['tracking'] ?? []);
		$page = esc_url_raw(substr((string) ($b['page'] ?? ''), 0, 255));
		$before = self::get_by_email($email);
		$id = self::upsert($email, $f, $extra, $stage, $trk, $page);
		self::emails($stage, $email, $before);
		self::stream_sent($email, $before, (string) ($b['stream'] ?? ''));
		return ['ok' => true, 'id' => $id];
	}

	/* ---------------- Review recordings: a private drop-off page per lead ---------------- */
	static function rec_key($id) { return substr(hash_hmac('sha256', 'vaep-rec-' . (int) $id, wp_salt('auth')), 0, 24); }
	static function rec_url($id) { return add_query_arg(['vaep_rec' => (int) $id, 'k' => self::rec_key($id)], home_url('/')); }
	static function rec_ok($id, $k) { return $id > 0 && is_string($k) && hash_equals(self::rec_key($id), $k); }
	static function lead_by_id($id) {
		global $wpdb;
		return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id=%d', (int) $id), ARRAY_A);
	}
	static function rec_page() {
		if (empty($_GET['vaep_rec'])) return;
		$id = (int) $_GET['vaep_rec'];
		$row = self::rec_ok($id, $_GET['k'] ?? '') ? self::lead_by_id($id) : null;
		nocache_headers();
		header('X-Robots-Tag: noindex, nofollow');
		if (!$row) { status_header(404); exit('Link not found.'); }
		$L = self::decode($row);
		$who = esc_html(self::who($L));
		$stream = esc_url($L['estimate']['stream'] ?? '');
		$prev = '';
		foreach ($L['notes'] as $n) if (($n['sys'] ?? '') === 'rec') $prev = $n['url'] ?? '';
		$api = esc_url_raw(rest_url('vaep/v1/rec/' . $id));
		$k = esc_attr(self::rec_key($id));
		header('Content-Type: text/html; charset=utf-8');
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Review recording</title><style>body{font-family:-apple-system,system-ui,sans-serif;background:#000;color:#f5f5f7;margin:0;padding:28px 20px}main{max-width:520px;margin:0 auto}h1{font-size:26px;margin:0 0 6px}p{color:#a1a1a6;line-height:1.5}a{color:#2997ff}.box{background:#1c1c1e;border-radius:16px;padding:18px;margin:18px 0}label.b{display:block;background:#0071e3;color:#fff;text-align:center;font-weight:600;font-size:18px;padding:17px;border-radius:999px;cursor:pointer}input[type=file]{display:none}.bar{height:10px;background:#333;border-radius:9px;overflow:hidden;margin-top:14px;display:none}.bar i{display:block;height:100%;width:0;background:#30d158;transition:width .2s}#st{margin-top:10px;font-weight:600;color:#f5f5f7}input[type=url]{width:100%;box-sizing:border-box;font-size:16px;padding:14px;border-radius:12px;border:1px solid #3a3a3c;background:#000;color:#fff;margin:6px 0 10px}button{background:#3a3a3c;color:#fff;border:0;border-radius:999px;font-size:16px;font-weight:600;padding:12px 20px}</style></head><body><main>';
		echo '<h1>Review recording</h1><p>For <b style="color:#fff">' . $who . '</b>' . ($stream ? '<br>Their livestream: <a href="' . $stream . '" target="_blank" rel="noopener">' . esc_html($stream) . '</a>' : '') . '</p>';
		if ($prev) echo '<p style="color:#30d158">Already uploaded: <a href="' . esc_url($prev) . '" target="_blank">view recording</a>. Uploading again replaces it.</p>';
		echo '<div class="box"><label class="b">Choose screen recording<input type="file" id="f" accept="video/*"></label><div class="bar" id="bar"><i id="bi"></i></div><div id="st"></div></div>';
		echo '<div class="box"><p style="margin-top:0">Or paste a link (Loom, YouTube unlisted, Dropbox):</p><input type="url" id="u" placeholder="https://"><button id="ub">Save link</button></div>';
		echo '<script>(function(){var API=' . wp_json_encode($api) . ',K=' . wp_json_encode($k) . ',CH=4*1024*1024,st=document.getElementById("st");';
		echo 'function send(q,body){return fetch(API+"?k="+K+"&"+q,{method:"POST",headers:{"Content-Type":"application/octet-stream"},body:body}).then(function(r){return r.json()})}';
		echo 'document.getElementById("f").onchange=function(){var f=this.files[0];if(!f)return;var n=Math.ceil(f.size/CH),i=0;document.getElementById("bar").style.display="block";st.textContent="Making thumbnail…";';
		echo self::thumb_js() . 'var TT=' . wp_json_encode($L['church'] ?: $L['first_name']) . ';';
		echo 'vaepThumb(f,TT).then(function(b){return b?send("poster=1",b):null}).catch(function(){}).then(function(){st.textContent="Uploading…";next()});';
		echo 'function next(){var last=i===n-1?1:0;send("n="+i+"&last="+last+"&name="+encodeURIComponent(f.name),f.slice(i*CH,(i+1)*CH)).then(function(d){if(!d.ok)throw new Error(d.error||"failed");i++;document.getElementById("bi").style.width=Math.round(i/n*100)+"%";if(i<n)next();else st.textContent="Done! Clayton has been texted."}).catch(function(e){st.textContent="Upload stopped ("+e.message+"). Choose the file again to retry."})}};';
		echo 'document.getElementById("ub").onclick=function(){var u=document.getElementById("u").value.trim();if(!/^https?:\/\//.test(u)){st.textContent="Paste a full link starting with https://";return}send("link="+encodeURIComponent(u),"").then(function(d){st.textContent=d.ok?"Saved! Clayton has been texted.":"Could not save."})};';
		echo '})();</script></main></body></html>';
		exit;
	}
	static function rec_chunk($r) {
		$id = (int) $r['id'];
		if (!self::rec_ok($id, (string) $r->get_param('k'))) return new WP_REST_Response(['ok' => false, 'error' => 'key'], 403);
		$row = self::lead_by_id($id);
		if (!$row) return new WP_REST_Response(['ok' => false, 'error' => 'lead'], 404);
		if ($r->get_param('poster')) return self::rec_poster($row, $r->get_body());
		$link = esc_url_raw((string) $r->get_param('link'));
		if ($link) { self::rec_done($row, $link); return ['ok' => true]; }
		$name = sanitize_file_name((string) $r->get_param('name'));
		$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		if (!in_array($ext, ['mp4', 'mov', 'm4v', 'webm'], true)) return new WP_REST_Response(['ok' => false, 'error' => 'type'], 400);
		$n = (int) $r->get_param('n');
		$up = wp_upload_dir();
		$dir = trailingslashit($up['basedir']) . 'vaep-rec';
		wp_mkdir_p($dir);
		if (!file_exists($dir . '/index.php')) @file_put_contents($dir . '/index.php', '<?php // Silence');
		$base = $id . '-' . substr(self::rec_key($id), 0, 10) . '.' . $ext;
		$path = $dir . '/' . $base;
		$body = $r->get_body();
		if ($n === 0) @unlink($path);
		elseif (!file_exists($path)) return new WP_REST_Response(['ok' => false, 'error' => 'order'], 400);
		if (filesize($path) + strlen($body) > 3 * 1024 * 1024 * 1024) return new WP_REST_Response(['ok' => false, 'error' => 'size'], 400);
		file_put_contents($path, $body, FILE_APPEND | LOCK_EX);
		clearstatcache();
		if ($r->get_param('last')) self::rec_done($row, trailingslashit($up['baseurl']) . 'vaep-rec/' . $base);
		return ['ok' => true];
	}
	/* Thumbnail (JPEG) for the review video, made in the uploader's browser. Saved next to the recording. */
	static function rec_poster($row, $body) {
		if (strlen($body) < 2000 || strlen($body) > 3 * 1024 * 1024 || substr($body, 0, 3) !== "\xFF\xD8\xFF") return new WP_REST_Response(['ok' => false, 'error' => 'image'], 400);
		$id = (int) $row['id'];
		$up = wp_upload_dir();
		$dir = trailingslashit($up['basedir']) . 'vaep-rec';
		wp_mkdir_p($dir);
		$base = $id . '-' . substr(self::rec_key($id), 0, 10) . '-' . time() . '.jpg';
		foreach ((array) glob($dir . '/' . $id . '-' . substr(self::rec_key($id), 0, 10) . '-*.jpg') as $old) @unlink($old);
		file_put_contents($dir . '/' . $base, $body, LOCK_EX);
		$url = trailingslashit($up['baseurl']) . 'vaep-rec/' . $base;
		update_option('vaep_poster_' . $id, $url, false);
		$L = self::decode($row);
		foreach ($L['notes'] as $n) if (($n['sys'] ?? '') === 'plan' && !empty($n['page'])) self::set_plan_poster((int) $n['page'], $url);
		return ['ok' => true, 'url' => $url];
	}
	static function set_plan_poster($pid, $url) {
		$old = get_post_field('post_content', $pid);
		if (!$old || !preg_match('/id="ssp-data">(.*?)<\/script>/s', $old, $m)) return;
		$d = json_decode($m[1], true);
		if (!is_array($d) || empty($d['review'])) return;
		$d['review']['poster'] = $url;
		$new = str_replace($m[1], wp_json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG), $old);
		kses_remove_filters();
		wp_update_post(['ID' => $pid, 'post_content' => wp_slash($new)]);
		kses_init_filters();
	}
	/* Browser code: grabs a frame from the video file and draws the review thumbnail on it. */
	static function thumb_js() {
		return 'function vaepThumb(f,title){return new Promise(function(ok){var v=document.createElement("video"),u=URL.createObjectURL(f),done=0;v.muted=true;v.playsInline=true;v.preload="auto";function fin(b){if(done)return;done=1;URL.revokeObjectURL(u);ok(b)}setTimeout(function(){fin(null)},20000);v.onerror=function(){fin(null)};v.onloadedmetadata=function(){var d=v.duration||0;v.currentTime=d?Math.min(d*0.3,25):1};v.onseeked=function(){try{var W=1280,H=720,c=document.createElement("canvas");c.width=W;c.height=H;var x=c.getContext("2d"),vw=v.videoWidth,vh=v.videoHeight;if(!vw){fin(null);return}var s=Math.max(W/vw,H/vh);x.fillStyle="#000";x.fillRect(0,0,W,H);x.drawImage(v,(W-vw*s)/2,(H-vh*s)/2,vw*s,vh*s);var g=x.createLinearGradient(0,H*0.35,0,H);g.addColorStop(0,"rgba(0,0,0,0)");g.addColorStop(1,"rgba(0,0,0,.85)");x.fillStyle=g;x.fillRect(0,0,W,H);x.fillStyle="rgba(0,0,0,.25)";x.fillRect(0,0,W,H);x.beginPath();x.arc(W/2,H/2-30,62,0,7);x.fillStyle="rgba(255,255,255,.95)";x.fill();x.beginPath();x.moveTo(W/2-18,H/2-62);x.lineTo(W/2-18,H/2+2);x.lineTo(W/2+34,H/2-30);x.closePath();x.fillStyle="#0071e3";x.fill();x.font="700 26px -apple-system,Inter,Helvetica,Arial,sans-serif";var lb="YOUR LIVESTREAM REVIEW",lw=x.measureText(lb).width+40;x.fillStyle="#0071e3";x.beginPath();x.roundRect?x.roundRect(56,H-178,lw,48,24):x.rect(56,H-178,lw,48);x.fill();x.fillStyle="#fff";x.fillText(lb,76,H-145);var t=String(title||""),fs=60;x.font="800 "+fs+"px -apple-system,Inter,Helvetica,Arial,sans-serif";while(fs>30&&x.measureText(t).width>W-112){fs-=4;x.font="800 "+fs+"px -apple-system,Inter,Helvetica,Arial,sans-serif"}x.fillText(t,56,H-62);c.toBlob(function(b){fin(b)},"image/jpeg",0.85)}catch(e){fin(null)}};v.src=u})}';
	}
	static function rec_done($row, $url) {
		$L = self::decode($row);
		$notes = $L['notes'];
		$notes[] = ['at' => self::now(), 'by' => 'system', 'sys' => 'rec', 'url' => $url, 'text' => 'Review recording: ' . $url];
		global $wpdb;
		$wpdb->update(self::table(), ['notes' => wp_json_encode($notes)], ['id' => $L['id']]);
		$plan = self::make_review_plan($L, $url);
		$sent = $plan ? self::send_plan((int) $L['id'], $plan) : 'no plan page';
		self::alert_text("VAEP: review plan ready for " . self::who($L) . "\n" . ($plan ?: $url) . "\n\n" . ($sent === 'sent' ? 'Emailed and texted the link to them.' : ($sent === 'asked' ? 'Emailed them the link. Texted that it is ready (Sendblue blocks links until they reply); the link texts automatically when they reply.' : ($sent === 'later' ? 'Emailed them the link. Texting at ' . (int) self::opt('start') . ' AM (quiet hours).' : 'Text: ' . $sent . '.'))) . ($L['phone'] ? "\n" . $L['phone'] : ''));
	}
	/* Sends the church its review plan, once per lead: the link by email, and by text. Sendblue blocks links
	   until the person has replied, so a lead who never replied gets "want the link?" and the link follows their reply. */
	static function send_plan($id, $plan) {
		global $wpdb;
		$row = self::lead_by_id($id);
		if (!$row) return 'lead not found';
		$L = self::decode($row);
		self::email_plan($L, $plan);
		$replied = false; $asked = false;
		foreach ($L['texts'] as $t) {
			if (($t['stage'] ?? '') === 'plan' && !empty($t['ok'])) return 'already sent';
			if (($t['stage'] ?? '') === 'plan_ask' && !empty($t['ok'])) $asked = true;
			if (($t['dir'] ?? '') === 'in') $replied = true;
		}
		if ((int) $row['opted_out']) return 'opted out (emailed)';
		if (!$replied && $asked) return 'asked, waiting for reply (emailed)';
		$o = self::opt();
		if (!$o['key_id'] || !$o['secret'] || !$o['from'] || !$row['phone']) return 'no phone or texting off (emailed)';
		$tz = new DateTimeZone($o['tz'] ?: 'America/Chicago');
		$now = new DateTime('now', $tz);
		$h = (int) $now->format('G');
		if ($h < (int) $o['start'] || $h >= (int) $o['end']) {
			$at = clone $now;
			if ($h >= (int) $o['end']) $at->modify('+1 day');
			$at->setTime((int) $o['start'], 5);
			if (!wp_next_scheduled('vaep_send_plan', [$id, $plan])) wp_schedule_single_event($at->getTimestamp(), 'vaep_send_plan', [$id, $plan]);
			return 'later';
		}
		$first = $L['first_name'] ?: 'there';
		$whose = $L['church'] ? $L['church'] . "'s" : 'your';
		$link = "Hey $first, it's Clayton with Stream Sounds. Your livestream review is ready! I listened to $whose stream and recorded a short video on what I heard and how we'd fix it: " . $plan;
		$ask = "Hey $first, it's Clayton with Stream Sounds. Your livestream review is ready! I listened to $whose stream and recorded a short video on what I heard and how we'd fix it. I also emailed it to you. Want me to text you the link?";
		$out = function ($msg, $stage) use (&$L, $row, $o, $id, $wpdb) {
			$res = self::send($row['phone'], $msg, $o);
			$L['texts'][] = ['at' => self::now(), 'dir' => 'out', 'stage' => $stage, 'text' => $msg, 'ok' => $res['ok'], 'info' => $res['info'], 'handle' => $res['handle'] ?? '', 'status' => $res['status'] ?? ''];
			$wpdb->update(self::table(), ['texts' => wp_json_encode($L['texts']), 'updated_at' => self::now()], ['id' => $id]);
			return $res;
		};
		if ($replied) {
			$res = $out($link, 'plan');
			if ($res['ok']) return 'sent';
			if (strpos((string) $res['info'], 'PRE_REPLY') === false) return 'send failed: ' . $res['info'];
		}
		$res = $out($ask, 'plan_ask');
		return $res['ok'] ? 'asked' : ('send failed: ' . $res['info']);
	}
	static function email_plan($L, $plan) {
		foreach ($L['notes'] as $n) if (($n['sys'] ?? '') === 'emailed_plan') return;
		if (!is_email($L['email'] ?? '')) return;
		$first = $L['first_name'] ?: 'there';
		$body = "Hi $first,\n\nI watched " . ($L['church'] ? $L['church'] . "'s" : 'your') . " livestream and recorded a short video review for you: what I heard, what's holding the mix back, and how we'd fix it.\n\nWatch it here:\n$plan\n\nAny questions, just reply to this email or text me.\n\nClayton Gregory\nStream Sounds";
		$ok = wp_mail($L['email'], 'Your livestream review is ready', $body, ['Content-Type: text/plain; charset=UTF-8', 'Reply-To: Clayton Gregory <' . (self::opt('notify') ?: get_option('admin_email')) . '>']);
		if (!$ok) return;
		global $wpdb;
		$row = self::lead_by_id($L['id']);
		$notes = json_decode($row['notes'] ?: '[]', true) ?: [];
		$notes[] = ['at' => self::now(), 'by' => 'system', 'sys' => 'emailed_plan', 'text' => 'Review plan emailed to lead.'];
		$wpdb->update(self::table(), ['notes' => wp_json_encode($notes)], ['id' => $L['id']]);
	}
	static function make_review_plan($L, $video) {
		$e = $L['estimate'];
		$d = array_filter([
			'first' => $L['first_name'] ?: 'there',
			'church' => $L['church'] ?: '',
			'console' => $e['mixer'] ?? '',
			'date' => wp_date('M j, Y'),
			'rep' => 'Clayton',
			'review' => array_filter(['video' => $video, 'poster' => get_option('vaep_poster_' . $L['id'], '')]),
			'stream' => !empty($e['stream']) ? ['url' => $e['stream']] : null,
		]);
		$content = '<!-- wp:html --><script type="application/json" id="ssp-data">' . wp_json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script><!-- /wp:html -->' . "\n" . '<!-- wp:block {"ref":' . self::REVIEW_TPL . '} /-->';
		$pid = 0;
		foreach ($L['notes'] as $n) if (($n['sys'] ?? '') === 'plan') $pid = (int) ($n['page'] ?? 0);
		if ($pid && get_post($pid)) {
			$old = get_post_field('post_content', $pid);
			if (preg_match('/id="ssp-data">(.*?)<\/script>/s', $old, $m)) { $prev = json_decode($m[1], true); if (is_array($prev)) { $prev['review'] = array_filter(['video' => $video, 'poster' => get_option('vaep_poster_' . $L['id'], '')]); $d = $prev; $content = '<!-- wp:html --><script type="application/json" id="ssp-data">' . wp_json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script><!-- /wp:html -->' . "\n" . '<!-- wp:block {"ref":' . self::REVIEW_TPL . '} /-->'; } }
			kses_remove_filters();
			wp_update_post(['ID' => $pid, 'post_content' => wp_slash($content)]);
			kses_init_filters();
		} else {
			$base = sanitize_title($L['church'] ?: ($L['first_name'] . ' ' . $L['last_name'])) ?: 'church';
			kses_remove_filters();
			$pid = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Livestream review: ' . ($L['church'] ?: $L['first_name']),
				'post_name' => 'plan-' . substr($base, 0, 60) . '-' . wp_rand(1000, 9999), 'post_content' => wp_slash($content)]);
			kses_init_filters();
			if (!$pid || is_wp_error($pid)) return '';
			update_post_meta($pid, '_wp_page_template', 'elementor_canvas');
			global $wpdb;
			$row = self::lead_by_id($L['id']);
			$notes = json_decode($row['notes'] ?: '[]', true) ?: [];
			$notes[] = ['at' => self::now(), 'by' => 'system', 'sys' => 'plan', 'page' => $pid, 'text' => 'Review plan: ' . get_permalink($pid)];
			$wpdb->update(self::table(), ['notes' => wp_json_encode($notes)], ['id' => $L['id']]);
		}
		return get_permalink($pid);
	}

	/* A quiz lead pasted a livestream link after the contact step: note it and text the team. */
	static function stream_sent($email, $before, $url) {
		$url = esc_url_raw(substr(trim($url), 0, 500));
		if (!$before || !$url) return;
		$old = json_decode($before['estimate'] ?? '', true);
		if (is_array($old) && ($old['stream'] ?? '') === $url) return;
		$row = self::get_by_email($email);
		if (!$row) return;
		$L = self::decode($row);
		$notes = $L['notes'];
		$notes[] = ['at' => self::now(), 'by' => 'system', 'text' => 'Livestream to review: ' . $url];
		global $wpdb;
		$wpdb->update(self::table(), ['notes' => wp_json_encode($notes)], ['id' => $L['id']]);
		if (self::is_test($row)) return;
		$L['notes'] = $notes;
		if (!self::alert_sent($L)) { self::quiz_lead_alert($L); return; }
		self::alert_text("VAEP: " . self::who($L) . " sent a livestream to review\n" . $url . "\n\nDrop your screen recording here:\n" . self::rec_url($L['id']));
	}

	static function get_by_email($email) {
		global $wpdb;
		return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE email=%s', $email), ARRAY_A);
	}

	static function upsert($email, $fields, $extra, $stage, $tracking = [], $page = '') {
		global $wpdb;
		$t = self::table();
		$now = self::now();
		$row = self::get_by_email($email);
		$fields = array_filter($fields, function ($v) { return $v !== '' && $v !== null; });
		$delay = max(0, (int) self::opt('delay'));
		if (!$row) {
			$data = array_merge(['email' => $email, 'stage' => $stage, 'stage_at' => $now, 'created_at' => $now, 'updated_at' => $now,
				'tracking' => wp_json_encode($tracking), 'consent_at' => $now, 'consent_page' => $page,
				'text_due_at' => gmdate('Y-m-d H:i:s', time() + $delay * 60), 'notes' => '[]', 'texts' => '[]'], $fields, $extra);
			$wpdb->insert($t, $data);
			return (int) $wpdb->insert_id;
		}
		$data = array_merge($fields, $extra, ['updated_at' => $now]);
		if (self::RANK[$stage] > (self::RANK[$row['stage']] ?? 0)) {
			$data['stage'] = $stage;
			$data['stage_at'] = $now;
			$data['lost'] = 0;
		}
		if (!$row['texted_stage'] && empty($row['text_due_at'])) $data['text_due_at'] = gmdate('Y-m-d H:i:s', time() + $delay * 60);
		if ($tracking && $row['tracking'] === '[]') $data['tracking'] = wp_json_encode($tracking);
		if (!$row['consent_at']) { $data['consent_at'] = $now; $data['consent_page'] = $page; }
		$wpdb->update($t, $data, ['id' => $row['id']]);
		return (int) $row['id'];
	}

	/* Booked calls: watch the scheduler's confirm endpoint and move the lead. */
	static function watch_booking($res, $server, $req) {
		$route = $req->get_route();
		$isLead = strpos($route, '/ss/v1/book-lead') === 0;
		if (!$isLead && strpos($route, '/ss/v1/book-confirm') !== 0 && strpos($route, '/ss/v1/agent-book') !== 0) return $res;
		if (!($res instanceof WP_REST_Response) || $res->get_status() >= 300) return $res;
		$data = $res->get_data();
		if (is_array($data) && isset($data['ok']) && !$data['ok']) return $res;
		$p = json_decode($req->get_body(), true);
		if (!is_array($p)) $p = $req->get_params();
		/* The booking page sends the person's details to book-lead, then confirms with only a
		   lead reference. Remember the details by that reference so the confirm can be matched. */
		if ($isLead) {
			$ref = is_array($data) ? (string) ($data['lead'] ?? '') : '';
			if ($ref !== '') set_transient('vaep_bl_' . md5($ref), self::flatten($p), 6 * HOUR_IN_SECONDS);
			return $res;
		}
		$flat = self::flatten($p);
		if (!empty($p['lead']) && is_array($saved = get_transient('vaep_bl_' . md5((string) $p['lead'])))) $flat = array_merge($saved, $flat);
		if (is_array($data)) $flat = array_merge(self::flatten($data, 'res_'), $flat);
		$email = '';
		foreach ($flat as $k => $v) if (stripos($k, 'email') !== false && is_email($v)) { $email = strtolower($v); break; }
		/* Fallback: read the email off the booking record itself. */
		if (!$email && is_array($data) && !empty($data['booking']) && ($bid = (int) $data['booking'])) {
			$meta = self::flatten(array_map(function ($v) { return maybe_unserialize(is_array($v) ? reset($v) : $v); }, get_post_meta($bid) ?: []), 'bk_');
			foreach ($meta as $k => $v) if (is_string($v) && is_email($v) && stripos($v, '@claytonmixes.com') === false) { $email = strtolower($v); break; }
			$flat = array_merge($meta, $flat);
		}
		if (!$email) return $res;
		$pick = function ($needles) use ($flat) { foreach ($flat as $k => $v) foreach ($needles as $n) if (stripos($k, $n) !== false && $v !== '') return $v; return ''; };
		$f = ['first_name' => $pick(['first']), 'last_name' => $pick(['last']), 'phone' => preg_replace('/[^0-9+]/', '', $pick(['phone', 'mobile'])), 'church' => $pick(['church'])];
		$booking = array_intersect_key($flat, array_flip(array_filter(array_keys($flat), function ($k) { return !preg_match('/token|nonce|secret|password/i', $k); })));
		$booking['_when_utc'] = self::now();
		foreach (['start', 'slot', 'time', 'when', 'iso'] as $n) if ($v = $pick([$n])) { $booking['_slot'] = $v; break; }
		$trk = [];
		foreach ($flat as $k => $v) if (strpos($k, 'tracking_') === 0 && preg_match('/^tracking_(utm_[a-z]+|fbclid)$/', $k, $m)) $trk[$m[1]] = sanitize_text_field($v);
		self::upsert($email, array_map('sanitize_text_field', $f), ['booking' => wp_json_encode(self::clean_arr($booking))], 'booked', $trk);
		self::notify_team('booked', self::get_by_email($email));
		return $res;
	}
	static function flatten($a, $pre = '') {
		$o = [];
		if (!is_array($a)) return $o;
		foreach ($a as $k => $v) {
			if (is_array($v)) {
				$isList = array_keys($v) === range(0, count($v) - 1);
				if ($isList && $v && !is_array(reset($v))) $o[$pre . $k] = implode(', ', array_map('strval', $v));
				else $o += self::flatten($v, $pre . $k . '_');
			} elseif (is_scalar($v)) $o[$pre . $k] = (string) $v;
		}
		return $o;
	}

	/* ---------------- Admin API ---------------- */
	static function decode($row) {
		foreach (['estimate', 'quote', 'booking', 'tracking', 'notes', 'texts'] as $k) $row[$k] = json_decode($row[$k] ?: 'null', true) ?: [];
		$row['id'] = (int) $row['id'];
		$row['estimate_total'] = (int) $row['estimate_total'];
		return $row;
	}
	/* Test submissions: example/test addresses, "test" names, site admins' own emails, and the exclude list in settings. */
	static function test_list() {
		static $list = null;
		if ($list !== null) return $list;
		$o = self::opt();
		$list = preg_split('/[\s,;]+/', strtolower($o['exclude'] . ' ' . $o['notify'] . ' ' . get_option('admin_email')), -1, PREG_SPLIT_NO_EMPTY);
		foreach (get_users(['role__in' => ['administrator'], 'fields' => ['user_email']]) as $u) $list[] = strtolower($u->user_email);
		return $list;
	}
	static function is_test($L) {
		$email = strtolower($L['email'] ?? '');
		$domain = substr(strrchr($email, '@') ?: '', 1);
		if (in_array($domain, ['example.com', 'example.org', 'test.com', 'mailinator.com'], true)) return true;
		if (preg_match('/(^|[^a-z])test([^a-z]|$)/i', ($L['first_name'] ?? '') . ' ' . ($L['last_name'] ?? '') . ' ' . ($L['church'] ?? '') . ' ' . strtok($email, '@'))) return true;
		$phone = preg_replace('/\D/', '', $L['phone'] ?? '');
		if ($phone && preg_match('/^1?555/', $phone)) return true;
		foreach (self::test_list() as $x) {
			if ($x === $email || ($x[0] === '@' && $domain === substr($x, 1)) || ($x === $domain)) return true;
			$xd = preg_replace('/\D/', '', $x);
			if ($phone && strlen($xd) >= 10 && substr($phone, -10) === substr($xd, -10)) return true;
		}
		return false;
	}
	static function list_leads($r) {
		global $wpdb;
		$days = max(1, min(3650, (int) ($r['days'] ?: 30)));
		$since = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
		$rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE created_at >= %s OR updated_at >= %s ORDER BY updated_at DESC LIMIT 2000', $since, $since), ARRAY_A);
		$rows = array_values(array_filter($rows ?: [], function ($L) { return !self::is_test($L); }));
		return array_map(function ($L) { $L = self::decode($L); $L['rec_url'] = self::rec_url($L['id']); return $L; }, $rows);
	}
	static function update_lead($r) {
		global $wpdb;
		$id = (int) $r['id'];
		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id=%d', $id), ARRAY_A);
		if (!$row) return new WP_Error('nf', 'Not found', ['status' => 404]);
		$b = self::body($r);
		$data = ['updated_at' => self::now()];
		if (!empty($b['stage']) && isset(self::STAGES[$b['stage']])) { $data['stage'] = $b['stage']; $data['stage_at'] = self::now(); $data['lost'] = 0; }
		if (isset($b['lost'])) $data['lost'] = $b['lost'] ? 1 : 0;
		if (isset($b['opted_out'])) $data['opted_out'] = $b['opted_out'] ? 1 : 0;
		if (!empty($b['resend_text'])) { $data['texted_stage'] = ''; $data['text_due_at'] = self::now(); }
		/* Admin: text this lead its review plan link now (same message as the automatic one). */
		if (!empty($b['send_plan']) && current_user_can('manage_options')) {
			$L0 = self::decode($row); $pid = 0;
			foreach ($L0['notes'] as $n) if (($n['sys'] ?? '') === 'plan') $pid = (int) ($n['page'] ?? 0);
			$res = $pid ? self::send_plan($id, get_permalink($pid)) : 'no plan page';
			return ['send_plan' => $res];
		}
		/* Admin: send one custom text to this lead now (never to an opted-out lead). */
		if (!empty($b['send_text']) && current_user_can('manage_options')) {
			$o = self::opt();
			if ((int) $row['opted_out']) return new WP_Error('opted_out', 'This lead opted out of texts.', ['status' => 409]);
			if (!$o['key_id'] || !$o['secret'] || !$o['from'] || !$row['phone']) return new WP_Error('no_sms', 'Texting is not set up or the lead has no phone.', ['status' => 400]);
			$msg = trim(sanitize_textarea_field((string) $b['send_text']));
			$res = self::send($row['phone'], $msg, $o);
			$texts = json_decode($row['texts'] ?: '[]', true) ?: [];
			$texts[] = ['at' => self::now(), 'dir' => 'out', 'stage' => 'manual', 'text' => $msg, 'ok' => $res['ok'], 'info' => $res['info'], 'handle' => $res['handle'] ?? '', 'status' => $res['status'] ?? ''];
			$data['texts'] = wp_json_encode($texts);
		}
		if (!empty($b['note'])) {
			$n = json_decode($row['notes'] ?: '[]', true) ?: [];
			$u = wp_get_current_user();
			$n[] = ['at' => self::now(), 'by' => $u->display_name ?: (substr(sanitize_text_field((string) ($b['by'] ?? '')), 0, 60) ?: 'portal'), 'text' => substr(sanitize_textarea_field($b['note']), 0, 2000)];
			$data['notes'] = wp_json_encode($n);
		}
		$wpdb->update(self::table(), $data, ['id' => $id]);
		return self::decode($wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id=%d', $id), ARRAY_A));
	}

	/* ---------------- Sendblue ---------------- */
	static function process_texts() {
		$o = self::opt();
		if (!$o['enabled'] || !$o['key_id'] || !$o['secret'] || !$o['from']) return;
		$tz = new DateTimeZone($o['tz'] ?: 'America/Chicago');
		$h = (int) (new DateTime('now', $tz))->format('G');
		if ($h < (int) $o['start'] || $h >= (int) $o['end']) return;
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM " . self::table() . " WHERE texted_stage='' AND opted_out=0 AND lost=0 AND phone<>'' AND text_due_at IS NOT NULL AND text_due_at <= %s ORDER BY text_due_at ASC LIMIT 10", self::now()), ARRAY_A);
		foreach ($rows ?: [] as $row) {
			$L = self::decode($row);
			if (self::is_test($L)) { $wpdb->update(self::table(), ['texted_stage' => 'skip'], ['id' => $L['id']]); continue; }
			if ($L['stage'] === 'converted') { $wpdb->update(self::table(), ['texted_stage' => 'skip'], ['id' => $L['id']]); continue; }
			/* Same person, different form fill: never text one phone number twice, and respect an opt-out on any of their leads. */
			$last10 = substr(preg_replace('/\D/', '', $L['phone']), -10);
			if (strlen($last10) === 10) {
				$dupe = $wpdb->get_row($wpdb->prepare('SELECT id, texted_stage, opted_out FROM ' . self::table() . " WHERE id<>%d AND phone LIKE %s AND (opted_out=1 OR texted_stage NOT IN ('','skip','dupe')) LIMIT 1", $L['id'], '%' . $wpdb->esc_like($last10)), ARRAY_A);
				if ($dupe) {
					$notes = $L['notes'];
					$notes[] = ['at' => self::now(), 'by' => 'system', 'sys' => 'dupe_phone', 'text' => 'Not texted: this phone number ' . ($dupe['opted_out'] ? 'opted out' : 'was already texted') . ' on lead #' . $dupe['id'] . '.'];
					$wpdb->update(self::table(), ['texted_stage' => 'dupe', 'notes' => wp_json_encode($notes)], ['id' => $L['id']]);
					continue;
				}
			}
			$tpl = $o['msg_' . $L['stage']] ?? '';
			if ($L['stage'] === 'lead' && !empty($L['estimate']['stream'])) $tpl = "Hey {first}, it's Clayton with Stream Sounds. Thanks for sending your livestream! I'll give it a listen and put together your personal livestream plan. I'll text you as soon as it's ready.";
			$msg = self::render($tpl, $L);
			if (!$msg) continue;
			self::sb_contact($L, $o);
			$L = self::decode($wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id=%d', $L['id']), ARRAY_A));
			$res = self::send($L['phone'], $msg, $o);
			$texts = $L['texts'];
			$texts[] = ['at' => self::now(), 'dir' => 'out', 'stage' => $L['stage'], 'text' => $msg, 'ok' => $res['ok'], 'info' => $res['info'], 'handle' => $res['handle'] ?? '', 'status' => $res['status'] ?? ''];
			$upd = ['texts' => wp_json_encode($texts)];
			if ($res['ok']) $upd['texted_stage'] = $L['stage'];
			else $upd['text_due_at'] = gmdate('Y-m-d H:i:s', time() + 15 * 60);
			$wpdb->update(self::table(), $upd, ['id' => $L['id']]);
		}
	}
	static function e164($p) {
		$d = preg_replace('/\D/', '', $p);
		if (strlen($d) === 10) return '+1' . $d;
		if (strlen($d) === 11 && $d[0] === '1') return '+' . $d;
		return '+' . $d;
	}
	static function render($tpl, $L) {
		$e = $L['estimate']; $q = $L['quote']; $bk = $L['booking'];
		$lens = ['', '30 minutes', '1 hour', '1.5 hours', '2 hours'];
		$len = $q['length'] ?? ($lens[(int) ($e['length_blocks'] ?? 0)] ?? '');
		$term = $q['term'] ?? (!empty($e['term_months']) ? ((int) $e['term_months'] === 3 ? '90-day' : (int) $e['term_months'] . '-month') : '');
		$when = $bk['_slot'] ?? '';
		if ($when && strtotime($when)) {
			$dt = new DateTime($when);
			$dt->setTimezone(new DateTimeZone(self::opt('tz') ?: 'America/Chicago'));
			$when = $dt->format('l, F j \a\t g:i A T');
		}
		/* Sendblue blocks a first text that has an email, link or phone number in it, so never let a form field put one there. */
		$bad = '/@|https?:|www\.|\.(com|org|net|church|io)\b|\d{7,}/i';
		$church = trim((string) $L['church']); if ($church === '' || preg_match($bad, $church)) $church = 'your church';
		$first = trim((string) $L['first_name']); if ($first === '' || preg_match($bad, $first)) $first = 'there';
		$map = ['{first}' => $first, '{church}' => $church, '{services}' => $q['services'] ?? ($e['services'] ?? ''),
			'{length}' => $len, '{term}' => $term, '{when}' => $when ?: 'the time you picked'];
		return trim(strtr($tpl, $map));
	}
	static function send($phone, $msg, $o) {
		$r = wp_remote_post('https://api.sendblue.co/api/send-message', [
			'timeout' => 15,
			'headers' => ['sb-api-key-id' => $o['key_id'], 'sb-api-secret-key' => $o['secret'], 'Content-Type' => 'application/json'],
			'body' => wp_json_encode(['number' => self::e164($phone), 'from_number' => self::e164($o['from']), 'content' => $msg, 'status_callback' => self::hook_url()]),
		]);
		if (is_wp_error($r)) return ['ok' => false, 'info' => $r->get_error_message()];
		$code = wp_remote_retrieve_response_code($r);
		$j = json_decode(wp_remote_retrieve_body($r), true) ?: [];
		$st = strtoupper((string) ($j['status'] ?? ''));
		$err = trim((string) ($j['error_message'] ?? '') . ' ' . (string) ($j['error_code'] ?? ''));
		$ok = $code >= 200 && $code < 300 && !in_array($st, ['ERROR', 'FAILED', 'DECLINED'], true);
		return ['ok' => $ok, 'handle' => (string) ($j['message_handle'] ?? ''), 'status' => $st, 'info' => 'HTTP ' . $code . ($st ? ' ' . $st : '') . ($err ? ' · ' . $err : '') . ($j ? '' : ' ' . substr(wp_remote_retrieve_body($r), 0, 300))];
	}
	/* Add the lead to Sendblue contacts once (notes key sb_contact). Returns true when done or already there. */
	static function sb_contact($L, $o, $force = false) {
		if (!$force) foreach ($L['notes'] as $n) if (($n['sys'] ?? '') === 'sb_contact') return true;
		if (!$o['key_id'] || !$o['secret'] || !$L['phone']) return false;
		$body = ['number' => self::e164($L['phone']), 'first_name' => (string) $L['first_name'], 'last_name' => (string) ($L['last_name'] ?? ''),
			'sendblue_number' => self::e164($o['from']), 'tags' => ['VAEP', 'VAEP ' . ucfirst($L['stage'])], 'update_if_exists' => true,
			'custom_variables' => array_filter(['Church' => (string) ($L['church'] ?? ''), 'Email' => (string) ($L['email'] ?? ''), 'Role' => (string) ($L['role'] ?? ''), 'Lead Source' => 'VAEP Funnel'])];
		$r = wp_remote_post('https://api.sendblue.com/api/v2/contacts', ['timeout' => 15, 'headers' => ['sb-api-key-id' => $o['key_id'], 'sb-api-secret-key' => $o['secret'], 'Content-Type' => 'application/json'], 'body' => wp_json_encode($body)]);
		$code = is_wp_error($r) ? 0 : wp_remote_retrieve_response_code($r);
		$resp = is_wp_error($r) ? $r->get_error_message() : substr(wp_remote_retrieve_body($r), 0, 300);
		$ok = ($code >= 200 && $code < 300) || ($code === 409) || stripos($resp, 'already exist') !== false;
		global $wpdb;
		$notes = $L['notes'];
		$notes[] = ['at' => self::now(), 'by' => 'system', 'sys' => $ok ? 'sb_contact' : 'sb_contact_err', 'text' => ($ok ? 'Added to Sendblue contacts.' : 'Sendblue contact failed: HTTP ' . $code . ' ' . $resp)];
		$wpdb->update(self::table(), ['notes' => wp_json_encode($notes)], ['id' => $L['id']]);
		return $ok;
	}
	/* Admin: add every real lead with a phone to Sendblue contacts. */
	static function contact_sync($r = null) {
		$o = self::opt(); global $wpdb; $out = []; $force = $r && $r->get_param('force');
		foreach ($wpdb->get_results('SELECT * FROM ' . self::table() . " WHERE phone<>''", ARRAY_A) ?: [] as $row) {
			$L = self::decode($row);
			if (self::is_test($L)) continue;
			$ok = self::sb_contact($L, $o, (bool) $force);
			$L2 = self::decode($wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id=%d', $L['id']), ARRAY_A));
			$last = end($L2['notes']);
			$out[] = ['id' => $L['id'], 'ok' => $ok, 'note' => $last['text'] ?? ''];
		}
		return $out;
	}
	/* Admin: point the VAEP receive webhook at the 615 line plus the current sending line. */
	static function sb_hook() {
		$o = self::opt(); $url = self::hook_url();
		$nums = array_values(array_unique(['+16154577001', '+15614665991', self::e164($o['from'])]));
		$h = ['sb-api-key-id' => $o['key_id'], 'sb-api-secret-key' => $o['secret'], 'Content-Type' => 'application/json'];
		$api = 'https://api.sendblue.com/api/account/webhooks';
		$d = wp_remote_request($api, ['method' => 'DELETE', 'timeout' => 15, 'headers' => $h, 'body' => wp_json_encode(['webhooks' => [$url], 'type' => 'receive'])]);
		$a = wp_remote_post($api, ['timeout' => 15, 'headers' => $h, 'body' => wp_json_encode(['webhooks' => [['url' => $url, 'sendblue_numbers' => $nums]], 'type' => 'receive'])]);
		$g = wp_remote_get($api, ['timeout' => 15, 'headers' => $h]);
		$hide = function ($x) { return preg_replace('/t=[A-Za-z0-9]+/', 't=***', is_wp_error($x) ? $x->get_error_message() : wp_remote_retrieve_response_code($x) . ' ' . wp_remote_retrieve_body($x)); };
		return ['delete' => $hide($d), 'add' => $hide($a), 'now' => $hide($g)];
	}
	/* Admin: let the server chatbot's receive webhook (port 8447) hear both Sendblue lines. */
	static function sb_bot() {
		$o = self::opt(); $url = 'https://remote.streamsounds.io:8447/sendblue/webhook';
		$h = ['sb-api-key-id' => $o['key_id'], 'sb-api-secret-key' => $o['secret'], 'Content-Type' => 'application/json'];
		$api = 'https://api.sendblue.com/api/account/webhooks';
		$entry = [['url' => $url, 'sendblue_numbers' => ['+16154577001', '+15614665991']]];
		$d = wp_remote_request($api, ['method' => 'DELETE', 'timeout' => 15, 'headers' => $h, 'body' => wp_json_encode(['webhooks' => [$url], 'type' => 'receive'])]);
		$a = null;
		for ($i = 0; $i < 3; $i++) {
			$a = wp_remote_post($api, ['timeout' => 15, 'headers' => $h, 'body' => wp_json_encode(['webhooks' => $entry, 'type' => 'receive'])]);
			if (!is_wp_error($a) && wp_remote_retrieve_response_code($a) < 300) break;
			sleep(2);
		}
		$g = wp_remote_get($api, ['timeout' => 15, 'headers' => $h]);
		$hide = function ($x) { return preg_replace('/(t|k)=[A-Za-z0-9]+/', '$1=***', is_wp_error($x) ? $x->get_error_message() : wp_remote_retrieve_response_code($x) . ' ' . wp_remote_retrieve_body($x)); };
		return ['delete' => $hide($d), 'add' => $hide($a), 'now' => $hide($g)];
	}
	static function hook_url() { return add_query_arg('t', self::opt('hook_token'), rest_url('vaep/v1/sendblue')); }
	/* Delivery status from Sendblue: update the matching outbound text. */
	static function status_update($b) {
		$h = (string) ($b['message_handle'] ?? '');
		if ($h === '') return;
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE texts LIKE %s LIMIT 1', '%' . $wpdb->esc_like($h) . '%'), ARRAY_A);
		if (!$row) return;
		$L = self::decode($row);
		$st = strtoupper((string) ($b['status'] ?? ''));
		$err = trim((string) ($b['error_message'] ?? '') . ' ' . (string) ($b['error_code'] ?? ''));
		foreach ($L['texts'] as &$t) if (($t['handle'] ?? '') === $h) {
			$t['status'] = $st; if ($err) $t['error'] = $err;
			$t['info'] = 'Sendblue: ' . $st . ($err ? ' · ' . $err : '') . (!empty($b['service']) ? ' · ' . $b['service'] : '');
			if (in_array($st, ['ERROR', 'FAILED', 'DECLINED'], true)) $t['ok'] = false;
		}
		unset($t);
		$wpdb->update(self::table(), ['texts' => wp_json_encode($L['texts'])], ['id' => $L['id']]);
		if (in_array($st, ['ERROR', 'FAILED', 'DECLINED'], true) && !self::is_test($L)) self::alert_text('VAEP: text to ' . self::who($L) . ' failed: ' . ($err ?: $st));
	}
	/* Admin: ask Sendblue for the current status of every outbound text. */
	static function text_check() {
		$o = self::opt(); global $wpdb; $out = [];
		$rows = $wpdb->get_results('SELECT * FROM ' . self::table() . " WHERE texts<>'' AND texts<>'[]' ORDER BY id DESC LIMIT 30", ARRAY_A);
		$list = wp_remote_get('https://api.sendblue.co/api/v2/messages?limit=50&is_outbound=true', ['timeout' => 15, 'headers' => ['sb-api-key-id' => $o['key_id'], 'sb-api-secret-key' => $o['secret']]]);
		$raw = is_wp_error($list) ? $list->get_error_message() : wp_remote_retrieve_response_code($list) . ' ' . wp_remote_retrieve_body($list);
		$jj = is_wp_error($list) ? null : json_decode(wp_remote_retrieve_body($list), true);
		if (is_array($jj)) { array_walk_recursive($jj, function (&$v, $k) { if ($k === 'content') $v = mb_substr((string) $v, 0, 30); }); $out['sendblue_messages'] = $jj; } else $out['sendblue_messages'] = substr($raw, 0, 3000);
		foreach (['webhooks' => 'https://api.sendblue.com/api/account/webhooks'] as $k => $u) {
			$x = wp_remote_get($u, ['timeout' => 15, 'headers' => ['sb-api-key-id' => $o['key_id'], 'sb-api-secret-key' => $o['secret']]]);
			$out[$k] = is_wp_error($x) ? $x->get_error_message() : wp_remote_retrieve_response_code($x) . ' ' . substr(wp_remote_retrieve_body($x), 0, 3000);
		}
		$out['leads'] = array_map(function ($r) { $L = self::decode($r); return ['id' => $L['id'], 'phone' => self::e164($L['phone']), 'texts' => array_map(function ($t) { unset($t['text']); return $t; }, $L['texts'])]; }, $rows ?: []);
		return $out;
	}
	/* Sendblue webhook: replies and STOP. Point Sendblue's "receive" webhook at /wp-json/vaep/v1/sendblue?t=<token>. */
	static function inbound($r) {
		if (!hash_equals((string) self::opt('hook_token'), (string) $r->get_param('t'))) return new WP_REST_Response(['ok' => false], 403);
		$b = self::body($r);
		if (!empty($b['is_outbound']) || (isset($b['status']) && !isset($b['content']))) { self::status_update($b); return ['ok' => true]; }
		$from = preg_replace('/\D/', '', (string) ($b['from_number'] ?? $b['number'] ?? ''));
		$text = substr(sanitize_textarea_field((string) ($b['content'] ?? '')), 0, 2000);
		if (!$from || $text === '') return ['ok' => true];
		global $wpdb;
		$last10 = substr($from, -10);
		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE phone LIKE %s ORDER BY updated_at DESC LIMIT 1', '%' . $wpdb->esc_like($last10)), ARRAY_A);
		if (!$row) return ['ok' => true];
		$L = self::decode($row);
		$L['texts'][] = ['at' => self::now(), 'dir' => 'in', 'text' => $text];
		$upd = ['texts' => wp_json_encode($L['texts']), 'updated_at' => self::now()];
		if (preg_match('/^\s*(stop|unsubscribe|cancel|end|quit|stopall)\s*$/i', $text)) $upd['opted_out'] = 1;
		$wpdb->update(self::table(), $upd, ['id' => $L['id']]);
		if (empty($upd['opted_out'])) {
			$asked = false; $sent = false; $pid = 0;
			foreach ($L['texts'] as $t) { if (($t['stage'] ?? '') === 'plan_ask' && !empty($t['ok'])) $asked = true; if (($t['stage'] ?? '') === 'plan' && !empty($t['ok'])) $sent = true; }
			foreach ($L['notes'] as $n) if (($n['sys'] ?? '') === 'plan') $pid = (int) ($n['page'] ?? 0);
			if ($asked && !$sent && $pid) self::send_plan((int) $L['id'], get_permalink($pid));
		}
		if (!self::is_test($L)) self::alert_text(!empty($upd['opted_out']) ? 'VAEP: ' . self::who($L) . ' opted out of texts.' : 'VAEP: ' . self::who($L) . " replied:\n\"" . substr($text, 0, 300) . "\"\nReply from your Sendblue line " . self::opt('from') . ': ' . $L['phone']);
		return ['ok' => true];
	}


	/* ---------------- Emails ---------------- */
	static function emails($stage, $email, $before) {
		$row = self::get_by_email($email);
		if (!$row) return;
		$L = self::decode($row);
		$sentKey = 'emailed_' . $stage;
		$notes = $L['notes'];
		foreach ($notes as $n) if (($n['sys'] ?? '') === $sentKey) return; /* one email per stage per lead */
		if (self::opt('emails')) {
			$m = $stage === 'lead' ? self::estimate_email($L) : self::proposal_email($L);
			$att = [];
			if ($m && $stage === 'quote') { $pdf = VAEP_Proposal_PDF::file($L); if ($pdf) $att[] = $pdf; }
			if ($m) wp_mail($L['email'], $m[0], $att ? self::proposal_email_with_pdf($L) : $m[1], ['Content-Type: text/plain; charset=UTF-8', 'Reply-To: Clayton Gregory <' . (self::opt('notify') ?: get_option('admin_email')) . '>'], $att);
			foreach ($att as $f) { @unlink($f); @rmdir(dirname($f)); }
		}
		self::notify_team($stage, $row);
		$notes = self::decode(self::get_by_email($email))['notes'];
		$notes[] = ['at' => self::now(), 'by' => 'system', 'sys' => $sentKey, 'text' => ($stage === 'lead' ? 'Estimate' : 'Proposal') . ' email sent to lead.'];
		global $wpdb;
		$wpdb->update(self::table(), ['notes' => wp_json_encode($notes)], ['id' => $L['id']]);
	}
	static function lines($L) {
		$e = $L['estimate']; $q = $L['quote'];
		$lens = ['', '30 minutes', '1 hour', '1.5 hours', '2 hours'];
		$out = [];
		$svc = $q['services'] ?? ($e['services'] ?? '');
		if ($svc) $out[] = 'Services each week: ' . $svc;
		$len = $q['length'] ?? ($lens[(int) ($e['length_blocks'] ?? 0)] ?? '');
		if ($len) $out[] = 'Length of each service: ' . $len;
		$tm = $q['term'] ?? (!empty($e['term_months']) ? ((int) $e['term_months'] === 3 ? '90 days' : (int) $e['term_months'] . ' months') : '');
		if ($tm) $out[] = 'Term: ' . $tm;
		if (!empty($e['mixer'])) $out[] = 'Mixer: ' . $e['mixer'];
		if (!empty($e['stream'])) $out[] = 'Stream to review: ' . $e['stream'];
		if (!empty($q['upfront'])) $out[] = 'Up front: ' . $q['upfront'];
		if (!empty($q['monthly'])) $out[] = 'Monthly: $' . number_format((int) $q['monthly']);
		if (!empty($q['plugin_bundle']) && $q['plugin_bundle'] !== 'no') $out[] = 'Pro plugin bundle: yes';
		return implode("\n", $out);
	}
	static function estimate_email($L) {
		$first = $L['first_name'] ?: 'there';
		if (strpos((string) ($L['consent_page'] ?? ''), 'livestream-quiz') !== false) {
			$got = !empty($L['estimate']['stream']);
			$body = "Hi $first,\n\nThanks for asking for a free livestream review" . ($L['church'] ? ' for ' . $L['church'] : '') . ".\n\n" .
				($got ? "I've got your livestream link. " : "Just reply to this email or our text with a link to one of your recent livestreams. ") .
				"I'll personally watch it and send you your livestream plan: a screen recording of me going through your stream, what's wrong, what to fix, and how our service would work for your church.\n\nI'll text and email you as soon as it's ready.\n\nClayton\nStream Sounds";
			return ['Your free livestream review', $body];
		}
		$body = "Hi $first,\n\nHere's the livestream mixing estimate you just built with Stream Sounds:\n\n" . self::lines($L) .
			"\n\nYou can change your answers and see the price update any time here:\n" . home_url('/livestream-mix-cost-calculator/') .
			"\n\nWhen you're ready, book a quick call and we'll listen to a recent stream with you and answer any questions:\n" . home_url('/talk-about-your-livestream/') .
			"\n\nJust reply to this email if you have questions.\n\nClayton\nStream Sounds";
		return ['Your Live Sunday Mix estimate', $body];
	}
	static function proposal_email($L) {
		$first = $L['first_name'] ?: 'there';
		$church = $L['church'] ? ' for ' . $L['church'] : '';
		$body = "Hi $first,\n\nThanks for asking for a proposal$church. Here's what you put together:\n\n" . self::lines($L) .
			"\n\nThe next step is a 15-minute phone call. We'll listen to a recent stream with you, talk through your mixer and team, and finalize your proposal together. Pick a time here:\n" . home_url('/talk-about-your-livestream/') .
			"\n\nJust reply to this email if you have questions.\n\nClayton\nStream Sounds";
		return ['Your Live Sunday Mix proposal', $body];
	}
	/* Text alerts to the owner's phone(s), sent from the Sendblue line at any hour. */
	/* Which ad a lead came from: Campaign > Ad set > Ad, using the names saved by /adnames, else the raw link tags. */
	static function ad_line($L) {
		$t = is_array($L['tracking'] ?? null) ? $L['tracking'] : [];
		if (empty($t['utm_content']) && empty($t['utm_term']) && empty($t['utm_campaign'])) return '';
		$map = get_option('vaep_adnames', []);
		$set = $map['sets'][$t['utm_term'] ?? ''] ?? [];
		$parts = array_filter([
			$set['c'] ?? ($t['utm_campaign'] ?? ''),
			$set['n'] ?? ($t['utm_term'] ?? ''),
			$map['ads'][$t['utm_content'] ?? ''] ?? ($t['utm_content'] ?? ''),
		]);
		return $parts ? 'Ad: ' . implode(' > ', $parts) : '';
	}
	static function when_text($slot) {
		if (!$slot) return '';
		try { $d = new DateTime($slot); $d->setTimezone(new DateTimeZone(self::opt('tz') ?: 'America/Chicago')); return $d->format('D M j, g:i A T'); } catch (Exception $e) { return $slot; }
	}
	static function adnames($r) {
		$b = self::body($r);
		$clean = function ($a) { $o = []; foreach ((array) $a as $k => $v) { $k = sanitize_text_field((string) $k); if ($k === '') continue; $o[$k] = is_array($v) ? array_map(function ($x) { return sanitize_text_field((string) $x); }, $v) : sanitize_text_field((string) $v); } return $o; };
		if (isset($b['sets']) || isset($b['ads'])) {
			$cur = get_option('vaep_adnames', ['sets' => [], 'ads' => []]);
			$cur['sets'] = array_merge($cur['sets'] ?? [], $clean($b['sets'] ?? []));
			$cur['ads'] = array_merge($cur['ads'] ?? [], $clean($b['ads'] ?? []));
			$cur['at'] = self::now();
			update_option('vaep_adnames', $cur, false);
		}
		$cur = get_option('vaep_adnames', []);
		return ['sets' => count($cur['sets'] ?? []), 'ads' => count($cur['ads'] ?? []), 'at' => $cur['at'] ?? ''];
	}
	static function alert_text($msg) {
		$o = self::opt();
		if (empty($o['alerts']) || !$o['alert_to'] || !$o['key_id'] || !$o['secret'] || !$o['from']) return;
		foreach (preg_split('/[\s,;]+/', $o['alert_to'], -1, PREG_SPLIT_NO_EMPTY) as $to) {
			if (strlen(preg_replace('/\D/', '', $to)) >= 10) self::send($to, $msg, $o);
		}
	}
	static function who($L) {
		$name = trim(($L['first_name'] ?? '') . ' ' . ($L['last_name'] ?? '')) ?: ($L['email'] ?? 'Someone');
		return $name . (!empty($L['church']) ? " ({$L['church']})" : '');
	}
	static function proposal_email_with_pdf($L) {
		$first = $L['first_name'] ?: 'there';
		$church = $L['church'] ? ' for ' . $L['church'] : '';
		return "Hi $first,\n\nThanks for asking for a proposal$church. It's attached as a PDF. It has everything you picked, what's included, how setup works, your first 30 days with us and your pricing:\n\n" . self::lines($L) .
			"\n\nThe next step is a 15-minute phone call. We'll listen to a recent stream with you, talk through your mixer and team, and finalize your proposal together. Pick a time here:\n" . home_url('/talk-about-your-livestream/') .
			"\n\nJust reply to this email if you have questions.\n\nClayton\nStream Sounds";
	}
	/* Admin: download the proposal PDF for one lead. */
	static function download_pdf() {
		if (!current_user_can('manage_options')) wp_die('Not allowed', 403);
		check_admin_referer('vaep_pdf');
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id=%d', (int) ($_GET['id'] ?? 0)), ARRAY_A);
		if (!$row) wp_die('Lead not found', 404);
		$L = self::decode($row);
		$f = VAEP_Proposal_PDF::file($L);
		if (!$f) wp_die('Could not build the PDF. Check the PHP error log.');
		nocache_headers();
		header('Content-Type: application/pdf');
		header('Content-Disposition: inline; filename="' . sanitize_file_name(($L['church'] ?: 'Church') . ' Live Sunday Mix Proposal') . '.pdf"');
		readfile($f); @unlink($f); @rmdir(dirname($f)); exit;
	}
	static function is_quiz($L) { return strpos((string) ($L['consent_page'] ?? ''), 'livestream-quiz') !== false; }
	static function alert_sent($L) { foreach ($L['notes'] as $n) if (($n['sys'] ?? '') === 'team_alert_lead') return true; return false; }
	/* One text to the owner for a quiz lead: who they are, their livestream link (if sent) and the recording drop-off page. */
	static function quiz_lead_alert($L) {
		if (self::alert_sent($L)) return false;
		$notes = $L['notes'];
		$notes[] = ['at' => self::now(), 'by' => 'system', 'sys' => 'team_alert_lead', 'text' => 'Lead alert texted to the team.'];
		global $wpdb;
		$wpdb->update(self::table(), ['notes' => wp_json_encode($notes)], ['id' => $L['id']]);
		wp_clear_scheduled_hook('vaep_lead_alert', [(int) $L['id']]);
		$stream = $L['estimate']['stream'] ?? '';
		self::alert_text("VAEP: " . self::who($L) . " asked for a free livestream review\n" . ($L['phone'] ? $L['phone'] . ' · ' : '') . $L['email'] .
			"\n\nLivestream: " . ($stream ?: 'no link yet (they left before sending it)') .
			"\n\nDrop your screen recording here:\n" . self::rec_url($L['id']) . "\n\n" . admin_url('admin.php?page=vaep-funnel'));
		return true;
	}
	static function lead_alert_due($id) {
		$row = self::lead_by_id($id);
		if (!$row || self::is_test($row)) return;
		self::quiz_lead_alert(self::decode($row));
	}
	static function notify_team($stage, $row) {
		if (!$row || self::is_test($row)) return;
		$L = self::decode($row);
		$what = ['lead' => 'sent their info', 'quote' => 'requested a proposal', 'booked' => 'booked a call'][$stage] ?? $stage;
		$extra = $L['estimate_total'] ? ' · $' . number_format($L['estimate_total']) . ' total' : '';
		if ($stage === 'booked') { $when = self::when_text($L['booking']['_slot'] ?? ''); $extra = $when ? ' · ' . $when : ''; }
		if ($stage === 'lead' && self::is_quiz($L)) {
			/* Quiz leads paste their livestream link a moment after the contact step: hold the alert so it goes out as one text with the link. */
			if (!empty($L['estimate']['stream'])) self::quiz_lead_alert($L);
			elseif (!wp_next_scheduled('vaep_lead_alert', [(int) $L['id']])) wp_schedule_single_event(time() + 300, 'vaep_lead_alert', [(int) $L['id']]);
		} else {
			$ad = $stage === 'booked' ? self::ad_line($L) : '';
			self::alert_text("VAEP: " . self::who($L) . " $what$extra\n" . ($ad ? $ad . "\n" : '') . ($L['phone'] ? $L['phone'] . ' · ' : '') . $L['email'] . "\n" . admin_url('admin.php?page=vaep-funnel'));
		}
		$to = self::opt('notify') ?: get_option('admin_email');
		if (!$to) return;
		$label = self::STAGES[$stage] ?? $stage;
		$name = trim($L['first_name'] . ' ' . $L['last_name']) ?: $L['email'];
		$body = "$label: $name" . ($L['church'] ? " ({$L['church']})" : '') . "\n\nEmail: {$L['email']}\nPhone: {$L['phone']}\nRole: {$L['role']}\n\n" . self::lines($L) .
			"\n\nPipeline: " . admin_url('admin.php?page=vaep-funnel');
		wp_mail($to, "[VAEP] $label: $name", $body, ['Content-Type: text/plain; charset=UTF-8']);
	}

	/* ---------------- Admin screen ---------------- */
	static function menu() {
		global $menu;
		$parent = '';
		foreach ((array) $menu as $m) {
			$title = wp_strip_all_tags($m[0] ?? '');
			if (stripos($title, 'stream sounds') !== false || stripos($title, 'remote ss') !== false) { $parent = $m[2]; break; }
		}
		// Always show a top-level sidebar item so the page is easy to find.
		add_menu_page('VAEP Funnel', 'VAEP Funnel', 'manage_options', 'vaep-funnel', [__CLASS__, 'page'], 'dashicons-filter', 3);
		// Also list it under the Remote Stream Sounds menu when that menu exists.
		if ($parent && $parent !== 'vaep-funnel') add_submenu_page($parent, 'VAEP Funnel', 'VAEP Funnel', 'manage_options', 'admin.php?page=vaep-funnel');
	}

	static function page() {
		if (!current_user_can('manage_options')) return;
		if (isset($_POST['vaep_save']) && check_admin_referer('vaep_settings')) {
			$o = self::opt();
			foreach (['key_id', 'from', 'tz'] as $k) $o[$k] = sanitize_text_field(wp_unslash($_POST[$k] ?? ''));
			if (!empty($_POST['secret'])) $o['secret'] = sanitize_text_field(wp_unslash($_POST['secret']));
			foreach (['delay', 'start', 'end'] as $k) $o[$k] = (int) ($_POST[$k] ?? $o[$k]);
			foreach (['msg_lead', 'msg_quote', 'msg_booked'] as $k) $o[$k] = sanitize_textarea_field(wp_unslash($_POST[$k] ?? ''));
			$o['enabled'] = empty($_POST['enabled']) ? 0 : 1;
			$o['emails'] = empty($_POST['emails']) ? 0 : 1;
			$o['notify'] = sanitize_text_field(wp_unslash($_POST['notify'] ?? ''));
			$o['exclude'] = sanitize_textarea_field(wp_unslash($_POST['exclude'] ?? ''));
			$o['alerts'] = empty($_POST['alerts']) ? 0 : 1;
			$o['alert_to'] = sanitize_text_field(wp_unslash($_POST['alert_to'] ?? ''));
			update_option(self::OPT, $o, false);
			echo '<div class="notice notice-success"><p>Saved.</p></div>';
		}
		$o = self::opt();
		$cfg = ['pdf' => wp_nonce_url(admin_url('admin-post.php?action=vaep_pdf'), 'vaep_pdf'), 'root' => esc_url_raw(rest_url('vaep/v1/')), 'nonce' => wp_create_nonce('wp_rest'), 'stages' => self::STAGES];
		include __DIR__ . '/admin-page.php';
	}
}
VAEP_Funnel::init();
require_once __DIR__ . '/proposal-pdf.php';

