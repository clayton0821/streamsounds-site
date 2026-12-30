<?php if (!defined('ABSPATH')) exit; ?>
<div class="wrap" id="vaep">
<h1>VAEP Funnel</h1>
<div class="vaep-bar">
	<label>Show <select id="vaep-days"><option value="7">Last 7 days</option><option value="30" selected>Last 30 days</option><option value="90">Last 90 days</option><option value="3650">All time</option></select></label>
	<input type="search" id="vaep-q" placeholder="Search name, church, email, phone">
	<label><input type="checkbox" id="vaep-lost"> Show lost</label>
	<button class="button" id="vaep-reload">Refresh</button>
</div>
<div id="vaep-stats"></div>
<div id="vaep-board"></div>
<div id="vaep-drawer" hidden><div class="vd-in"><button class="vd-x" type="button" aria-label="Close">×</button><div id="vd-body"></div></div></div>

<details class="vaep-settings"><summary>Email and texting settings</summary>
<form method="post">
<?php wp_nonce_field('vaep_settings'); ?>
<table class="form-table">
<tr><th>Emails</th><td><label><input type="checkbox" name="emails" value="1" <?php checked($o['emails'], 1); ?>> Email each lead their estimate, then their proposal</label><p class="description">Team alert for every new lead, proposal and booked call goes to: <input class="regular-text" name="notify" value="<?php echo esc_attr($o['notify']); ?>" placeholder="<?php echo esc_attr(get_option('admin_email')); ?>"></p></td></tr>
<tr><th>Text alerts to me</th><td><label><input type="checkbox" name="alerts" value="1" <?php checked($o['alerts'], 1); ?>> On</label> &nbsp; <input class="regular-text" name="alert_to" value="<?php echo esc_attr($o['alert_to']); ?>" placeholder="Your cell, e.g. 615-555-0123 (add more with commas)"><p class="description">Texted from the Sendblue line whenever a lead saves an estimate, requests a proposal, books a call, replies to a text or opts out. Sent at any hour. Test submissions are skipped.</p></td></tr>
<tr><th>Test submissions</th><td><textarea name="exclude" rows="2" class="large-text" placeholder="you@yourdomain.com, @yourdomain.com, 6155550123"><?php echo esc_textarea($o['exclude']); ?></textarea><p class="description">Leads from these emails, domains or phone numbers are hidden here and get no texts or team alerts. Site admins' emails, the alert address, example.com addresses, 555 numbers and names with "test" are always treated as tests.</p></td></tr>
<tr><th>Send first texts</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked($o['enabled'], 1); ?>> On</label><p class="description">One text per lead, for the furthest stage they reached, after the delay below.</p></td></tr>
<tr><th>Sendblue API key ID</th><td><input class="regular-text" name="key_id" value="<?php echo esc_attr($o['key_id']); ?>"></td></tr>
<tr><th>Sendblue API secret</th><td><input class="regular-text" type="password" name="secret" value="" placeholder="<?php echo $o['secret'] ? 'Saved (leave blank to keep)' : ''; ?>"></td></tr>
<tr><th>From number</th><td><input class="regular-text" name="from" value="<?php echo esc_attr($o['from']); ?>" placeholder="+1615…"></td></tr>
<tr><th>Wait before texting</th><td><input type="number" min="0" max="120" name="delay" value="<?php echo (int) $o['delay']; ?>"> minutes</td></tr>
<tr><th>Texting hours</th><td><input type="number" min="0" max="23" name="start" value="<?php echo (int) $o['start']; ?>"> to <input type="number" min="1" max="24" name="end" value="<?php echo (int) $o['end']; ?>"> in <input name="tz" value="<?php echo esc_attr($o['tz']); ?>"></td></tr>
<tr><th>Lead captured text</th><td><textarea name="msg_lead" rows="3" class="large-text"><?php echo esc_textarea($o['msg_lead']); ?></textarea></td></tr>
<tr><th>Quote generated text</th><td><textarea name="msg_quote" rows="3" class="large-text"><?php echo esc_textarea($o['msg_quote']); ?></textarea></td></tr>
<tr><th>Call booked text</th><td><textarea name="msg_booked" rows="3" class="large-text"><?php echo esc_textarea($o['msg_booked']); ?></textarea><p class="description">Fields: {first} {church} {services} {length} {term} {when}</p></td></tr>
<tr><th>Sendblue reply webhook</th><td><code><?php echo esc_html(add_query_arg('t', $o['hook_token'], rest_url('vaep/v1/sendblue'))); ?></code><p class="description">Paste this into Sendblue as the "receive" webhook so replies and STOPs show on the lead's card.</p></td></tr>
</table>
<p><button class="button button-primary" name="vaep_save" value="1">Save settings</button></p>
</form></details>
</div>
<style>
#vaep .vaep-bar{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin:12px 0}
#vaep-q{min-width:260px}
#vaep-stats{display:flex;gap:10px;flex-wrap:wrap;margin:8px 0 16px}
#vaep .st{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:10px 14px;min-width:150px}
#vaep .st b{display:block;font-size:22px;line-height:1.2}
#vaep .st small{color:#646970}
#vaep-board{display:grid;grid-template-columns:repeat(4,minmax(220px,1fr));gap:12px;align-items:start}
#vaep .col{background:#e4e4e7;border-radius:10px;padding:10px;min-height:120px}
#vaep .col h2{font-size:14px;margin:2px 4px 10px;display:flex;justify-content:space-between}
#vaep .card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:10px;margin-bottom:8px;cursor:pointer}
#vaep .card:hover{border-color:#2271b1}
#vaep .card .nm{font-weight:600}
#vaep .card .sub{color:#646970;font-size:12px;margin-top:2px}
#vaep .card .tot{float:right;font-weight:600}
#vaep .card.lost{opacity:.55}
#vaep .pill{display:inline-block;font-size:11px;border-radius:9px;padding:1px 7px;background:#f0f6fc;color:#2271b1;margin:4px 4px 0 0}
#vaep .pill.warn{background:#fcf0f1;color:#b32d2e}
#vaep-drawer{position:fixed;inset:0;background:rgba(0,0,0,.35);z-index:100000}
#vaep-drawer .vd-in{position:absolute;right:0;top:0;bottom:0;width:min(520px,100%);background:#fff;overflow:auto;padding:24px;box-shadow:-10px 0 30px rgba(0,0,0,.2)}
#vaep .vd-x{position:absolute;right:14px;top:10px;font-size:26px;border:0;background:none;cursor:pointer}
#vaep .kv{display:grid;grid-template-columns:130px 1fr;gap:4px 10px;margin:8px 0 16px}
#vaep .kv div:nth-child(odd){color:#646970}
#vaep .msg{border-radius:10px;padding:8px 10px;margin:6px 0;max-width:90%}
#vaep .msg.out{background:#e7f1fb;margin-left:auto}
#vaep .msg.in{background:#f0f0f1}
#vaep .acts{display:flex;gap:6px;flex-wrap:wrap;margin:10px 0}
#vaep .vaep-settings{margin-top:28px;background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:10px 16px}
#vaep .vaep-settings summary{cursor:pointer;font-weight:600}
@media(max-width:1100px){#vaep-board{grid-template-columns:repeat(2,1fr)}}
</style>
<script>
(function(){
var C=<?php echo wp_json_encode($cfg); ?>,S=C.stages,ORDER=['lead','quote','booked','converted'],ALL=[];
function $(s){return document.querySelector(s)}
function h(t,c,x){var e=document.createElement(t);if(c)e.className=c;if(x!=null)e.textContent=x;return e}
function api(p,o){o=o||{};o.headers={'X-WP-Nonce':C.nonce,'Content-Type':'application/json'};var u=C.root+p;if(C.root.indexOf('?')>-1)u=u.replace(/\?(?=[^?]*$)/,function(m,i){return u.indexOf('?')===i?'?':'&'});return fetch(u,o).then(function(r){return r.json()})}
function money(n){return n?'$'+Number(n).toLocaleString():''}
function ago(s){if(!s)return'';var d=(Date.now()-new Date(s.replace(' ','T')+'Z'))/1000;if(d<3600)return Math.max(1,Math.round(d/60))+'m';if(d<86400)return Math.round(d/3600)+'h';return Math.round(d/86400)+'d'}
function local(s){return s?new Date(s.replace(' ','T')+'Z').toLocaleString():''}
function name(L){return ((L.first_name||'')+' '+(L.last_name||'')).trim()||L.email}
function load(){api('leads?days='+$('#vaep-days').value).then(function(r){ALL=Array.isArray(r)?r:[];draw()})}
function draw(){
 var q=$('#vaep-q').value.toLowerCase(),showLost=$('#vaep-lost').checked;
 var rows=ALL.filter(function(L){if(L.lost==1)if(!showLost)return false;if(!q)return true;return [name(L),L.church,L.email,L.phone].join(' ').toLowerCase().indexOf(q)>-1});
 var reach={lead:0,quote:0,booked:0,converted:0},rank={lead:1,quote:2,booked:3,converted:4};
 ALL.forEach(function(L){ORDER.forEach(function(s){if(rank[L.stage]>=rank[s])reach[s]++})});
 var st=$('#vaep-stats');st.innerHTML='';
 ORDER.forEach(function(s,i){var b=h('div','st');b.appendChild(h('small',null,S[s]));b.appendChild(h('b',null,String(reach[s])));
  if(i>0){var prev=reach[ORDER[i-1]];b.appendChild(h('small',null,(prev?Math.round(reach[s]/prev*100):0)+'% from '+S[ORDER[i-1]].toLowerCase()))}
  st.appendChild(b)});
 var bd=$('#vaep-board');bd.innerHTML='';
 ORDER.forEach(function(s){var col=h('div','col'),hd=h('h2');hd.appendChild(h('span',null,S[s]));var list=rows.filter(function(L){return L.stage===s});
  hd.appendChild(h('span',null,String(list.length)));col.appendChild(hd);
  list.forEach(function(L){var c=h('div','card'+(L.lost==1?' lost':''));if(L.estimate_total)c.appendChild(h('span','tot',money(L.estimate_total)));
   c.appendChild(h('div','nm',name(L)));c.appendChild(h('div','sub',[L.church,L.role].filter(Boolean).join(' · ')));
   c.appendChild(h('div','sub','In stage '+ago(L.stage_at)+' · added '+ago(L.created_at)+' ago'));
   if(L.texted_stage&&L.texted_stage!=='skip')c.appendChild(h('span','pill','Texted'));
   if((L.texts||[]).some(function(t){return t.dir==='in'}))c.appendChild(h('span','pill','Replied'));
   if(L.opted_out==1)c.appendChild(h('span','pill warn','Opted out'));
   if(L.lost==1)c.appendChild(h('span','pill warn','Lost'));
   c.onclick=function(){open(L)};col.appendChild(c)});
  bd.appendChild(col)})}
function kv(box,pairs){var g=h('div','kv');pairs.forEach(function(p){if(p[1]==null||p[1]==='')return;g.appendChild(h('div',null,p[0]));var v=h('div');
 if(p[2]){var a=h('a',null,p[1]);a.href=p[2];v.appendChild(a)}else v.textContent=p[1];g.appendChild(v)});box.appendChild(g)}
function open(L){
 var b=$('#vd-body');b.innerHTML='';b.appendChild(h('h2',null,name(L)));
 kv(b,[['Stage',S[L.stage]+(L.lost==1?' (lost)':'')],['Church',L.church],['Role',L.role],['Email',L.email,'mailto:'+L.email],['Phone',L.phone,'tel:'+L.phone],
  ['Estimate',money(L.estimate_total)],['Summary',(L.quote||{}).summary||''],['Added',local(L.created_at)],['Consent',L.consent_at?local(L.consent_at)+' · '+(L.consent_page||''):'']]);
 var bk=L.booking||{};if(Object.keys(bk).length){b.appendChild(h('h3',null,'Booking'));kv(b,Object.keys(bk).filter(function(k){return k.charAt(0)!=='_'||k==='_slot'}).slice(0,30).map(function(k){return [k.replace(/^_/,'').replace(/_/g,' '),String(bk[k])]}))}
 var tr=L.tracking||{};if(Object.keys(tr).length){b.appendChild(h('h3',null,'Source'));kv(b,Object.keys(tr).map(function(k){return [k,String(tr[k])]}))}
 var a=h('div','acts');
 ORDER.forEach(function(s){if(s===L.stage)return;var x=h('button','button',s==='converted'?'Mark converted':'Move to '+S[s]);x.onclick=function(){act(L,{stage:s})};a.appendChild(x)});
 var pd=h('a','button',(L.stage==='lead'?'Preview':'Download')+' proposal PDF');pd.href=C.pdf.replace(/&amp;/g,'&')+'&id='+L.id;pd.target='_blank';a.appendChild(pd);
 if(L.phone&&L.opted_out!=1){var rs=h('button','button','Resend text');rs.onclick=function(){if(confirm('Send this lead their '+S[L.stage]+' text again at the next check (within a few minutes)?'))act(L,{resend_text:1})};a.appendChild(rs)}
 var lo=h('button','button',L.lost==1?'Not lost':'Mark lost');lo.onclick=function(){act(L,{lost:L.lost==1?0:1})};a.appendChild(lo);b.appendChild(a);
 b.appendChild(h('h3',null,'Texts'));(L.texts||[]).forEach(function(t){var m=h('div','msg '+(t.dir==='in'?'in':'out'),t.text);m.title=local(t.at)+(t.info?' · '+t.info:'');b.appendChild(m)});
 if(!(L.texts||[]).length)b.appendChild(h('p',null,L.opted_out==1?'Opted out.':'No texts yet.'));
 b.appendChild(h('h3',null,'Notes'));(L.notes||[]).forEach(function(n){b.appendChild(h('p',null,local(n.at)+' · '+n.by+': '+n.text))});
 var ta=h('textarea','large-text');ta.rows=3;b.appendChild(ta);var sv=h('button','button button-primary','Add note');sv.onclick=function(){if(ta.value.trim())act(L,{note:ta.value})};b.appendChild(sv);
 $('#vaep-drawer').hidden=false}
function act(L,body){api('leads/'+L.id,{method:'POST',body:JSON.stringify(body)}).then(function(n){if(!n||!n.id)return;ALL=ALL.map(function(x){return x.id===n.id?n:x});draw();open(n)})}
$('#vaep-drawer').onclick=function(e){if(e.target.id==='vaep-drawer')this.hidden=true};
document.querySelector('#vaep .vd-x').onclick=function(){$('#vaep-drawer').hidden=true};
$('#vaep-days').onchange=load;$('#vaep-reload').onclick=load;$('#vaep-q').oninput=draw;$('#vaep-lost').onchange=draw;
load();setInterval(load,60000);
})();
</script>
