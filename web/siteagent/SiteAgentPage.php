<?php
// The webdev agent's page and its JSON calls, behind siteauth.
//
//   GET  /webdev/                 the chat page
//   GET  /webdev/?api=state       the conversation
//   POST /webdev/?api=send        {"text": "..."}
//   POST /webdev/?api=step        one model call; the page repeats it until done
//   POST /webdev/?api=reset       start a new conversation
//
// POSTs must carry the header X-SiteAgent: 1 (a cross-site form can't send it),
// and the session cookie is SameSite=Lax.

final class SiteAgentPage
{
    const PRIVILEGE = 'site.publish';

    /** $cfg: SiteAgent's config without email and state_dir; state_dir defaults beside siteauth's. */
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
        $site = htmlspecialchars($cfg['site_name'], ENT_QUOTES);
        echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Webdev agent · $site</title>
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
</style>
</head>
<body>
<header><h1>Webdev agent</h1><p>Ask for a change to $site in plain words. Changes go live when Claude finishes.</p></header>
<div id="log" aria-live="polite"></div>
<form id="f"><div>
<textarea id="t" rows="1" placeholder="What should change?" aria-label="Your request"></textarea>
<button id="go" type="submit">Send</button>
<button id="new" class="quiet" type="button" title="Start a new conversation">New</button>
</div></form>
<script src="/auth/badge.js" defer></script>
<script>
(function(){
  var log=document.getElementById('log'), t=document.getElementById('t'), go=document.getElementById('go'), nw=document.getElementById('new');
  var working=false, ready=true;
  function call(api, body){
    var opt = body===undefined ? {} : {method:'POST', headers:{'Content-Type':'application/json','X-SiteAgent':'1'}, body:JSON.stringify(body)};
    opt.credentials='same-origin';
    return fetch('?api='+api, opt).then(function(r){ return r.json().then(function(j){ if(!r.ok) throw new Error(j.error||('HTTP '+r.status)); return j; }); });
  }
  function draw(v){
    ready=v.ready;
    log.textContent='';
    if(!v.ready){ var e=document.createElement('div'); e.className='empty'; e.textContent='The agent is not set up yet: it needs the Anthropic API key and the GitHub token (see the site notes).'; log.appendChild(e); }
    else if(!v.log.length){ var e2=document.createElement('div'); e2.className='empty'; e2.textContent='For example: "Add our Sunday service time under the heading" or "Make the title a deeper blue".'; log.appendChild(e2); }
    v.log.forEach(function(m){ var d=document.createElement('div'); d.className='m '+m.role; d.textContent=m.text; log.appendChild(d); });
    if(v.busy){ var w=document.createElement('div'); w.className='m note'; w.textContent='Claude is working…'; log.appendChild(w); }
    log.scrollTop=log.scrollHeight;
    busy(v.busy);
  }
  function busy(b){ working=b; go.disabled=b||!ready; nw.disabled=b; t.disabled=!ready; }
  function loop(){
    call('step',{}).then(function(v){ draw(v); if(!v.done) setTimeout(loop, v.busy ? 200 : 1500); })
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
  call('state').then(function(v){ draw(v); if(v.busy) loop(); }, oops);
})();
</script>
</body>
</html>
HTML;
    }
}
