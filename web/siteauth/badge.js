// Signed-in badge for the siteauth sites: who you are, your roles on hover,
// and a menu of what you can open. Add to any page with
//   <script src="/auth/badge.js" defer></script>
// It asks /auth/me.php (same site, the session cookie) and draws nothing else.
// It shows only what belongs to this website: me.php's "here" (roles.json, sites).
// The menu also has a checkbox per privilege you hold here: untick some and Apply to
// use the site without them. The server enforces it (siteauth.php); this only asks.
// While any is off, the pill shows how many.
// It floats at the top right, unless the page gives it a place in its own
// layout: an element with the attribute data-siteauth-badge, which it then
// sits in as an ordinary item (for a toolbar, so it never covers a button).
(function () {
  "use strict";
  if (window.__siteauthBadge) return;
  window.__siteauthBadge = true;

  var MENU = [
    { privilege: "music", label: "Hinários", href: "/hinarios/" },
    { privilege: "emorph", label: "eMorph", href: "/emorph/app/" },
    { privilege: "site.publish", label: "Webdev agent", href: "/webdev/" },
    { privilege: null, label: "Your sign-in", href: "/auth/" },
  ];

  var css =
    ".sa-badge{position:fixed;top:12px;right:12px;z-index:2147483000;font:14px/1.3 system-ui,-apple-system,Segoe UI,sans-serif}" +
    ".sa-badge a,.sa-badge button{font:inherit;color:#1d2433;text-decoration:none}" +
    ".sa-pill{display:flex;align-items:center;gap:6px;max-width:min(70vw,320px);padding:6px 12px;border:1px solid rgba(0,0,0,.15);border-radius:999px;background:rgba(255,255,255,.92);box-shadow:0 1px 4px rgba(0,0,0,.12);cursor:pointer}" +
    ".sa-pill span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}" +
    ".sa-dot{flex:none;width:8px;height:8px;border-radius:50%;background:#2e9d5b}" +
    ".sa-badge.sa-inline{position:relative;top:auto;right:auto;z-index:auto;font-size:inherit}" +
    ".sa-inline .sa-pill{max-width:100%}" +
    ".sa-menu{position:absolute;right:0;z-index:2147483000;margin-top:6px;min-width:200px;padding:6px 0;border:1px solid rgba(0,0,0,.15);border-radius:10px;background:#fff;box-shadow:0 4px 16px rgba(0,0,0,.18)}" +
    ".sa-menu[hidden]{display:none}" +
    ".sa-off{flex:none;padding:0 6px;border-radius:999px;background:#b45309;color:#fff;font-size:.85em}" +
    ".sa-some-off .sa-dot{background:#b45309}" +
    ".sa-menu{box-sizing:border-box;max-height:min(80vh,640px);overflow:hidden auto}" +
    ".sa-menu.sa-wide{width:min(320px,calc(100vw - 24px))}" +
    ".sa-privs{padding:4px 14px 8px;border-bottom:1px solid #eceef2;margin-bottom:4px;color:#1d2433;text-align:left}" +
    ".sa-privs summary{padding:4px 0;cursor:pointer}" +
    ".sa-privs p{margin:4px 0;color:#5b6475;font-size:12px}" +
    ".sa-privs p.sa-err{color:#b42318}" +
    ".sa-privs label{display:flex;gap:8px;align-items:flex-start;padding:6px 0;font-size:14px;cursor:pointer}" +
    // Apply stays in view while the list scrolls
    ".sa-bar{position:sticky;bottom:-6px;padding:4px 0;background:#fff;font-size:14px}" +
    ".sa-privs input{flex:none;width:18px;height:18px;margin:0}" +
    ".sa-privs button{margin:6px 8px 2px 0;padding:6px 12px;border:1px solid rgba(0,0,0,.2);border-radius:6px;background:none;cursor:pointer}" +
    ".sa-privs button:disabled{opacity:.45;cursor:default}" +
    ".sa-menu a,.sa-menu .sa-roles{display:block;padding:8px 14px}" +
    ".sa-menu a:hover,.sa-menu a:focus{background:#f0f2f6}" +
    ".sa-roles{color:#5b6475;font-size:12px;border-bottom:1px solid #eceef2;margin-bottom:4px}" +
    "@media (prefers-color-scheme:dark){.sa-badge a,.sa-badge button{color:#e8ebf2}.sa-pill,.sa-menu{background:rgba(32,36,46,.95);border-color:rgba(255,255,255,.18)}.sa-menu a:hover,.sa-menu a:focus{background:#2c3240}.sa-roles,.sa-privs p{color:#a6adbb}.sa-roles,.sa-privs{border-color:#353b48}.sa-privs{color:#e8ebf2}.sa-bar{background:#20242e}.sa-privs p.sa-err{color:#ff9c8f}.sa-privs button{border-color:rgba(255,255,255,.3)}}" +
    "@media print{.sa-badge{display:none}}";

  function el(tag, attrs, text) {
    var e = document.createElement(tag);
    for (var k in attrs) e.setAttribute(k, attrs[k]);
    if (text != null) e.textContent = text;
    return e;
  }

  function here() {
    return location.pathname + location.search;
  }

  function ask(url, init) {
    return fetch(url, Object.assign({ credentials: "same-origin", cache: "no-store" }, init)).then(function (r) {
      return r.json().then(function (j) {
        if (!r.ok || !j || j.error) throw new Error((j && j.error) || "You are signed out. Reload the page to sign in again.");
        return j;
      });
    });
  }

  // The checkboxes. The list is asked for when the section first opens (?held=1), and the token a
  // change needs just before it is sent, so a page left open for hours still works.
  function privileges(user) {
    var box = el("details", { class: "sa-privs" });
    var body = el("div");
    box.appendChild(el("summary", {}, "Your privileges on " + user.site + (user.offHere ? " (" + user.offHere + " off)" : "")));
    box.appendChild(body);
    box.addEventListener("click", function (ev) { ev.stopPropagation(); });   // the page's click closes the menu
    // nor do the page's own keys (Space plays in the hymn viewer) act while a checkbox has the focus
    box.addEventListener("keydown", function (ev) { if (ev.key !== "Escape") ev.stopPropagation(); });

    function fail(e) {
      var err = body.querySelector(".sa-err") || (body.querySelector(".sa-bar") || body).appendChild(el("p", { class: "sa-err", role: "alert" }));
      err.textContent = "Not changed: " + e.message;
    }
    function save(off) {
      return ask("/auth/me.php?held=1").then(function (me) {
        return ask("/auth/me.php", {
          method: "POST",
          headers: { "Content-Type": "application/json", "X-SiteAuth-CSRF": me.csrf },
          body: JSON.stringify({ off: off }),
        });
      }).then(function () { location.reload(); });
    }
    function list(me) {
      body.textContent = "";
      body.appendChild(el("p", {}, "Untick one to use the site without it. It changes only what you can do, in this browser, until you tick it again or sign out."));
      var boxes = me.held.map(function (p) {
        var label = el("label");
        var input = el("input", { type: "checkbox", value: p.key });
        input.checked = input.defaultChecked = p.on;
        input.addEventListener("change", changed);
        label.appendChild(input);
        label.appendChild(el("span", {}, p.description));
        body.appendChild(label);
        return input;
      });
      var apply = el("button", { type: "button" }, "Apply");
      var all = el("button", { type: "button" }, "Turn all on");
      function changed() {
        apply.disabled = !boxes.some(function (b) { return b.checked !== b.defaultChecked; });
      }
      function run(off) {
        apply.disabled = all.disabled = true;
        save(off).catch(function (e) {
          fail(e);
          all.disabled = false;
          changed();
        });
      }
      apply.addEventListener("click", function () {
        run(boxes.filter(function (b) { return !b.checked; }).map(function (b) { return b.value; }));
      });
      all.addEventListener("click", function () { run([]); });
      var bar = body.appendChild(el("div", { class: "sa-bar" }));
      bar.appendChild(apply);
      if (me.held.some(function (p) { return !p.on; })) bar.appendChild(all);
      changed();
    }
    box.addEventListener("toggle", function () {
      box.parentNode.classList.toggle("sa-wide", box.open);
      if (box.open && !body.firstChild) ask("/auth/me.php?held=1").then(list, fail);
    });
    return box;
  }

  function draw(user) {
    var style = el("style");
    style.textContent = css;
    document.head.appendChild(style);
    var slot = document.querySelector("[data-siteauth-badge]");
    var box = el("div", { class: slot ? "sa-badge sa-inline" : "sa-badge" });
    var home = slot || document.body;

    if (!user) {
      var signIn = el("a", { class: "sa-pill", href: "/auth/?next=" + encodeURIComponent(here()) }, "Sign in");
      box.appendChild(signIn);
      home.appendChild(box);
      return;
    }

    var roles = user.roles.length ? user.roles.join(", ") : "none";
    // needs_passkey: theirs too, once they open the page and use their passkey (multi-site login)
    function has(p) { return user.privileges.concat(user.needs_passkey || []).indexOf(p) !== -1; }
    function onSite(p) { return user.here.indexOf(p) !== -1; }
    var off = user.offHere = user.off.filter(onSite).length;
    var pill = el("button", {
      class: off ? "sa-pill sa-some-off" : "sa-pill",
      type: "button",
      title: "Signed in as " + user.email + "\nRoles on " + user.site + ": " + roles + (off ? "\nPrivileges you switched off: " + off : ""),
      "aria-expanded": "false",
    });
    pill.appendChild(el("i", { class: "sa-dot", "aria-hidden": "true" }));
    if (off) pill.appendChild(el("b", { class: "sa-off" }, off + " off"));
    pill.appendChild(el("span", {}, user.email));

    var menu = el("div", { class: "sa-menu", hidden: "" });
    menu.appendChild(el("div", { class: "sa-roles" }, "Roles on " + user.site + ": " + roles));
    MENU.forEach(function (item) {
      if ((item.privilege === null || (onSite(item.privilege) && has(item.privilege))) && location.pathname.indexOf(item.href) !== 0) {
        menu.appendChild(el("a", { href: item.href }, item.label));
      }
    });
    if (off || user.privileges.some(onSite)) menu.appendChild(privileges(user));
    menu.appendChild(el("a", { href: "/auth/logout.php" }, "Sign out"));

    function open(on) {
      menu.hidden = !on;
      pill.setAttribute("aria-expanded", on ? "true" : "false");
    }
    pill.addEventListener("click", function (ev) {
      ev.stopPropagation();
      open(menu.hidden);
    });
    document.addEventListener("click", function () { open(false); });
    document.addEventListener("keydown", function (ev) { if (ev.key === "Escape") open(false); });

    box.appendChild(pill);
    box.appendChild(menu);
    home.appendChild(box);
  }

  function start() {
    fetch("/auth/me.php", { credentials: "same-origin", cache: "no-store" })
      .then(function (r) {
        // Multi-site login, in a browser that used it here before: fetch the sign-in, and come back to this page.
        if (r.headers.get("X-SiteAuth-Come-Back")) return location.replace("/auth/central.php?quiet=1&next=" + encodeURIComponent(here() + location.hash));
        return r.ok ? r.json() : null;
      })
      .then(draw, function () {});
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start);
  else start();
})();
