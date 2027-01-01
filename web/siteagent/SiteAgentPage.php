<?php
// The webdev agent's page and its JSON calls, behind siteauth.
//
//   GET  /webdev/                 the chat page
//   GET  /webdev/?api=state       the conversation
//   POST /webdev/?api=send        {"text": "..."}
//   POST /webdev/?api=step        one model call; the page repeats it until done
//   POST /webdev/?api=reset       start a new conversation
//   POST /webdev/?api=picture     {"name": "...", "data": base64}: a picture for the next request
//   POST /webdev/?api=nopictures  takes those back
//   GET  /webdev/?api=changes     what was published, by everybody, and whether it is live
//   POST /webdev/?api=undo        {"commit": "..."}: puts a published change back
//   POST /webdev/?api=release     {"stage": "..."}: on a site with a test site, puts what waits there on the live one
//
// POSTs must carry the header X-SiteAgent: 1 (a cross-site form can't send it),
// and the session cookie is SameSite=Lax.

final class SiteAgentPage
{
    const PRIVILEGE = 'site.publish';

    /**
     * $cfg: SiteAgent's config without email, and for the page itself (all optional): home ([address, label] of the
     * page it belongs to), example (what to ask for, shown in an empty chat), setup (the address where its keys are set, for someone who may), warning (a line to show on top).
     */
    public static function handle(array $cfg)
    {
        $user = SiteAuth::requirePrivilege(self::PRIVILEGE);
        $api = isset($_GET['api']) ? (string)$_GET['api'] : '';
        if ($api === '') {
            self::page($cfg);
            return;
        }
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        try {
            $agent = new SiteAgent($cfg + ['email' => $user['email']]);
            if ($api === 'state') {
                $out = $agent->view();
            } elseif ($api === 'changes') {
                $out = ['changes' => $agent->changes(), 'now' => time()];
                if (!empty($cfg['live'])) $out['waiting'] = $agent->waiting();
            } else {
                if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (isset($_SERVER['HTTP_X_SITEAGENT']) ? $_SERVER['HTTP_X_SITEAGENT'] : '') !== '1') {
                    http_response_code(400);
                    echo json_encode(['error' => 'Bad request.']);
                    return;
                }
                $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
                if ($api === 'send') {
                    $out = $agent->send(isset($in['text']) ? $in['text'] : '');
                } elseif ($api === 'step') {
                    @set_time_limit(300);
                    ignore_user_abort(true);
                    $out = $agent->step();
                } elseif ($api === 'reset') {
                    $out = $agent->reset();
                } elseif ($api === 'picture') {
                    $out = $agent->picture(is_string($in['name'] ?? null) ? $in['name'] : '', (string)base64_decode(is_string($in['data'] ?? null) ? $in['data'] : ''));
                } elseif ($api === 'nopictures') {
                    $out = $agent->noPictures();
                } elseif ($api === 'undo') {
                    $out = $agent->undo(is_string($in['commit'] ?? null) ? $in['commit'] : '');
                } elseif ($api === 'release') {
                    $out = $agent->release(is_string($in['stage'] ?? null) ? $in['stage'] : '');
                } else {
                    http_response_code(404);
                    $out = ['error' => 'Unknown call.'];
                }
            }
            echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (SiteAgentError $e) {
            http_response_code(409);
            echo json_encode(['error' => $e->getMessage()]);
        }
    }

    private static function page(array $cfg)
    {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
        $site = $h($cfg['site_name']);
        $links = empty($cfg['home']) ? '' : '<a href="' . $h($cfg['home'][0]) . '">' . $h($cfg['home'][1]) . '</a>';
        if (!empty($cfg['setup'])) $links .= ($links ? ' · ' : '') . '<a href="' . $h($cfg['setup']) . '">Settings</a>';
        $links = $links ? "<p>$links</p>" : '';
        $live = empty($cfg['live']) ? null : ['domain' => $cfg['live']['domain'], 'open' => !empty($cfg['live']['open']), 'why' => $cfg['live']['why'] ?? 'Publishing is not open yet.', 'ask' => $cfg['live']['ask'] ?? "the site's owner"];
        $what = $live ? 'Claude changes the <a href="/" target="_blank">test site</a>. ' . $h($live['domain']) . ' stays as it is until you press Publish.' : 'Claude does it and publishes it.';
        $listed = $live ? 'Changes' : 'Published changes';
        $json = function ($v) { return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); };
        $liveJs = $json($live);
        $example = $json('For example: ' . ($cfg['example'] ?? '"Add a page about our church, with a link to it on the home page" or "Put this picture under the heading".'));
        $warning = empty($cfg['warning']) ? '' : '<p class="warn" role="alert">' . $h($cfg['warning']) . '</p>';
        echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Change the website · $site</title>
<style>
:root{--bg:#f6f7f9;--panel:#fff;--text:#1d2433;--muted:#5b6475;--line:#e2e5ea;--me:#e8eefc;--accent:#3559c7}
@media (prefers-color-scheme:dark){:root{--bg:#15181e;--panel:#1e222a;--text:#e8ebf2;--muted:#a6adbb;--line:#323845;--me:#26324d;--accent:#8aa6ff}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font:16px/1.5 system-ui,-apple-system,Segoe UI,sans-serif;display:flex;flex-direction:column;height:100vh;height:100dvh}
header{padding:14px 16px;padding-right:200px;border-bottom:1px solid var(--line);background:var(--panel)}
header h1{margin:0;font-size:17px}
header p{margin:2px 0 0;color:var(--muted);font-size:13px}
#log{flex:1;overflow-y:auto;padding:16px;display:flex;flex-direction:column;gap:10px;max-width:820px;width:100%;margin:0 auto}
.m{padding:10px 14px;border-radius:12px;white-space:pre-wrap;word-wrap:break-word;max-width:92%}
.user{align-self:flex-end;background:var(--me)}
.assistant{align-self:flex-start;background:var(--panel);border:1px solid var(--line)}
.note{align-self:center;color:var(--muted);font-size:14px;text-align:center}
.activity{align-self:flex-start;color:var(--muted);font-size:13px;padding:0 14px}
.empty{color:var(--muted);text-align:center;margin-top:20vh}
form{display:flex;gap:8px;padding:12px 16px;border-top:1px solid var(--line);background:var(--panel)}
form>div{display:flex;gap:8px;max-width:820px;width:100%;margin:0 auto}
textarea{flex:1;resize:none;min-height:44px;max-height:30vh;padding:10px 12px;border:1px solid var(--line);border-radius:10px;font:inherit;background:var(--bg);color:var(--text)}
button{font:inherit;border:0;border-radius:10px;padding:0 16px;background:var(--accent);color:#fff;cursor:pointer}
button.quiet{background:transparent;color:var(--muted);border:1px solid var(--line)}
button:disabled{opacity:.5;cursor:default}
header a,button.link{color:var(--accent)}
button.link{background:none;padding:0;text-decoration:underline}
header .warn{color:#b42318;font-weight:600}
@media (prefers-color-scheme:dark){header .warn{color:#ff9c8f}}
#pics{max-width:820px;margin:0 auto 8px;font-size:14px;color:var(--muted)}
form{flex-direction:column;gap:0}
form>div{align-items:stretch}
#changes{border-top:1px solid var(--line);background:var(--panel);padding:8px 16px;font-size:14px}
#changes summary{cursor:pointer;max-width:820px;margin:0 auto}
#changes ul{list-style:none;margin:8px auto 0;padding:0;max-width:820px;max-height:34vh;overflow-y:auto}
#changes li{display:flex;gap:10px;justify-content:space-between;align-items:center;padding:6px 0;border-top:1px solid var(--line)}
#changes li>span{min-width:0;overflow-wrap:anywhere}
#changes small{display:block;color:var(--muted)}
#changes button{padding:6px 12px;flex:none}
#pub{border-top:1px solid var(--line);background:var(--panel);padding:10px 16px;font-size:14px}
#pub>div{display:flex;gap:12px;justify-content:space-between;align-items:center;max-width:820px;margin:0 auto}
#pub span{min-width:0;overflow-wrap:anywhere}
#pub button{flex:none;min-height:38px}
#pub[hidden]{display:none}
@media (max-width:560px){header{padding-right:16px;padding-top:56px}button{padding:0 11px}textarea{min-width:0}}
</style>
</head>
<body>
<header><h1>Change the website</h1><p>Say in plain words what to add or change on the $site site. $what</p>$links$warning</header>
<div id="log" aria-live="polite"></div>
<details id="changes"><summary>$listed<span id="wait"></span></summary><ul></ul></details>
<div id="pub" hidden><div><span role="status"></span><button id="publish" type="button">Publish</button></div></div>
<form id="f"><p id="pics" hidden><span></span> <button id="nopics" class="link" type="button">Remove</button></p><div>
<input id="file" type="file" accept="image/*" multiple hidden>
<button id="pic" class="quiet" type="button" title="Add a picture" aria-label="Add a picture">Picture</button>
<textarea id="t" rows="1" placeholder="What should change?" aria-label="Your request"></textarea>
<button id="go" type="submit">Send</button>
<button id="new" class="quiet" type="button" title="Start a new conversation">New</button>
</div></form>
<script src="/auth/badge.js" defer></script>
<script>
(function(){
  var log=document.getElementById('log'), t=document.getElementById('t'), go=document.getElementById('go'), nw=document.getElementById('new');
  var working=false, ready=true, waiting=false;
  var LIVE=$liveJs, pub=document.getElementById('pub'), publish=document.getElementById('publish'), shown=null;   // LIVE: the public site, where this one is its test site
  var ch=document.getElementById('changes'), pics=document.getElementById('pics'), pic=document.getElementById('pic'), file=document.getElementById('file');
  function call(api, body){
    var opt = body===undefined ? {} : {method:'POST', headers:{'Content-Type':'application/json','X-SiteAgent':'1'}, body:JSON.stringify(body)};
    opt.credentials='same-origin';
    return fetch('?api='+api, opt).then(function(r){ return r.json().then(function(j){ if(!r.ok) throw new Error(j.error||('HTTP '+r.status)); return j; }); });
  }
  function draw(v){
    ready=v.ready;
    log.textContent='';
    if(!v.ready){ var e=document.createElement('div'); e.className='empty'; e.textContent='This is not set up yet. Please tell '+(LIVE?LIVE.ask:'the site\u2019s owner')+'.'; log.appendChild(e); }
    else if(!v.log.length){ var e2=document.createElement('div'); e2.className='empty'; e2.textContent=$example; log.appendChild(e2); }
    v.log.forEach(function(m){ var d=document.createElement('div'); d.className='m '+m.role; d.textContent=m.text; log.appendChild(d); });
    if(v.busy){ var w=document.createElement('div'); w.className='m note'; w.textContent='Claude is working…'; log.appendChild(w); }
    pics.hidden=!v.pictures.length; pics.firstElementChild.textContent='With '+v.pictures.join(', ')+'.';
    log.scrollTop=log.scrollHeight;
    busy(v.busy);
  }
  function busy(b){ working=b; go.disabled=b||!ready; nw.disabled=b; t.disabled=!ready; pic.disabled=b||!ready; ch.querySelectorAll('button').forEach(function(x){ x.disabled=b; }); publish.disabled=b||!mayPublish(); }
  function mayPublish(){ return !!(LIVE&&LIVE.open&&shown&&shown.files&&!shown.blocked&&(!shown.sent||shown.sent.late)); }
  // What is on the test site only, and the button that puts it on the public one.
  function offer(w, now){
    var names=Object.keys(w.files).map(function(f){ return '/'+f; });
    shown={stage:w.stage, files:names.length, names:names, blocked:w.blocked, sent:w.sent};
    pub.hidden=!names.length&&!w.blocked;
    pub.querySelector('span').textContent=w.sent&&!w.sent.late?'Publishing to '+LIVE.domain+'. It takes a few minutes.'
      :w.sent?'The last publish still isn\u2019t on '+LIVE.domain+' after '+ago(now-w.sent.at)+'. Tell '+LIVE.ask+', or try it again.'
      :(names.length?'On the test site only: '+names.join(', ')+'. ':'')+(!LIVE.open?LIVE.why:w.blocked||'');
    publish.disabled=working||!mayPublish();
  }
  publish.onclick=function(){
    if(!confirm('Put this on '+LIVE.domain+' now, for everyone to see?\\n\\n'+shown.names.join('\\n'))) return;
    busy(true); call('release',{stage:shown.stage}).then(function(v){ draw(v); changes(); }, function(e){ oops(e); changes(); });
  };
  // What was published, by everybody: whether it is on the site yet, and Undo.
  function ago(s){ var m=Math.round(s/60); return m<1?'a moment':m<60?m+(m===1?' minute':' minutes'):m<2880?Math.round(m/60)+(m<90?' hour':' hours'):Math.round(m/1440)+' days'; }
  function changes(){
    clearTimeout(waiting); waiting=false;
    return call('changes').then(function(r){
      var ul=ch.querySelector('ul'), n=0; ul.textContent=''; ch.hidden=!r.changes.length;
      r.changes.forEach(function(c){
        var li=document.createElement('li'), s=document.createElement('span'), d=document.createElement('small'), age=r.now-c.at;
        s.textContent=c.request.length>140?c.request.slice(0,139)+'\u2026':c.request;
        var state=c.live!==null?'On the site':age<3600?'Not on the site yet; that usually takes some minutes':'Still not on the site after '+ago(age)+'. It goes there by itself once the computer that publishes the site is running; if it stays like this, tell the site\u2019s owner';
        if(LIVE) state=c.live===null?(age<3600?'On its way to the test site; that usually takes a few minutes':'Still not on the test site after '+ago(age)+'. Tell '+LIVE.ask)
          :r.waiting.changes.indexOf(c.commit)>=0?'On the test site only':c.undone||c.undoes?'Nothing left to publish':'On '+LIVE.domain;
        if(c.live===null) n++;
        d.textContent=state+'. '+c.by+', '+new Date(c.at*1000).toLocaleString([], {month:'short',day:'numeric',hour:'numeric',minute:'2-digit'})+(c.undone?'. Undone':'');
        s.appendChild(d); li.appendChild(s);
        if(!c.undone){ var b=document.createElement('button'); b.type='button'; b.className='quiet'; b.textContent='Undo'; b.disabled=working;
          b.onclick=function(){ if(!confirm('Put this back as it was before?')) return; busy(true); call('undo',{commit:c.commit}).then(function(v){ draw(v); changes(); }, oops); }; li.appendChild(b); }
        ul.appendChild(li);
      });
      document.getElementById('wait').textContent=n?' ('+n+' on the way to the '+(LIVE?'test ':'')+'site)':'';
      if(LIVE) offer(r.waiting, r.now);
      if(n||LIVE&&r.waiting.sent) waiting=setTimeout(changes,20000);
    }, function(e){ ch.hidden=false; document.getElementById('wait').textContent=': '+e.message; });
  }
  // A picture is made smaller here, to at most 1600 pixels, before it is sent.
  function shrink(f){
    return createImageBitmap(f).then(function(b){
      var k=Math.min(1,1600/Math.max(b.width,b.height)), c=document.createElement('canvas'); c.width=Math.round(b.width*k); c.height=Math.round(b.height*k);
      c.getContext('2d').drawImage(b,0,0,c.width,c.height);
      var png=f.type==='image/png'&&f.size<400000;
      return {name:f.name.replace(/\.\w+$/,'')+(png?'.png':'.jpg'), data:c.toDataURL(png?'image/png':'image/jpeg',0.85).split(',')[1]};
    }, function(){ throw new Error(f.name+' is not a picture this browser can open.'); });
  }
  pic.onclick=function(){ file.click(); };
  file.onchange=function(){
    var fs=[].slice.call(file.files); file.value=''; if(!fs.length) return; busy(true);
    fs.reduce(function(p,f){ return p.then(function(){ return shrink(f).then(function(x){ return call('picture',x); }); }).then(draw); }, Promise.resolve()).then(function(){ t.focus(); }, oops);
  };
  document.getElementById('nopics').onclick=function(){ call('nopictures',{}).then(draw, oops); };
  function loop(){
    call('step',{}).then(function(v){ draw(v); if(!v.done) setTimeout(loop, v.busy ? 200 : 1500); else changes(); })
      .catch(function(){ setTimeout(function(){ call('state').then(function(v){ draw(v); if(v.busy) setTimeout(loop,3000); }); }, 3000); });
  }
  function oops(e){ var d=document.createElement('div'); d.className='m note'; d.textContent=e.message; log.appendChild(d); log.scrollTop=log.scrollHeight; busy(false); }
  document.getElementById('f').addEventListener('submit', function(ev){
    ev.preventDefault(); var text=t.value.trim(); if(!text||working) return;
    busy(true); call('send',{text:text}).then(function(v){ t.value=''; draw(v); loop(); }, oops);
  });
  t.addEventListener('keydown', function(ev){ if(ev.key==='Enter' && !ev.shiftKey){ ev.preventDefault(); document.getElementById('go').click(); } });
  t.addEventListener('input', function(){ t.style.height='auto'; t.style.height=Math.min(t.scrollHeight, innerHeight*0.3)+'px'; });
  nw.addEventListener('click', function(){ if(confirm('Start a new conversation? The old one is cleared; published changes stay.')) call('reset',{}).then(draw, oops); });
  call('state').then(function(v){ draw(v); if(v.busy) loop(); if(v.ready) changes(); else ch.hidden=true; }, oops);
})();
</script>
</body>
</html>
HTML;
    }
}
