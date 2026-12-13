// Signed-in badge for the siteauth sites: who you are, your roles on hover,
// and a menu of what you can open. Add to any page with
//   <script src="/auth/badge.js" defer></script>
// It asks /auth/me.php (same site, the session cookie) and draws nothing else.
// It floats at the top right, unless the page gives it a place in its own
// layout: an element with the attribute data-siteauth-badge, which it then
// sits in as an ordinary item (for a toolbar, so it never covers a button).
(function () {
  "use strict";
  if (window.__siteauthBadge) return;
  window.__siteauthBadge = true;

  var MENU = [
    { privilege: "music", label: "Hinários", href: "/hinarios/" },
    { privilege: "emorph", label: "eMorph", href: "/emorph/app/", host: "agi.green" },
    { privilege: "site.publish", label: "Webdev agent", href: "/webdev/" },
    { privilege: null, label: "Passkeys", href: "/auth/" },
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
    ".sa-menu a,.sa-menu .sa-roles{display:block;padding:8px 14px}" +
    ".sa-menu a:hover,.sa-menu a:focus{background:#f0f2f6}" +
    ".sa-roles{color:#5b6475;font-size:12px;border-bottom:1px solid #eceef2;margin-bottom:4px}" +
    "@media (prefers-color-scheme:dark){.sa-badge a,.sa-badge button{color:#e8ebf2}.sa-pill,.sa-menu{background:rgba(32,36,46,.95);border-color:rgba(255,255,255,.18)}.sa-menu a:hover,.sa-menu a:focus{background:#2c3240}.sa-roles{color:#a6adbb;border-color:#353b48}}" +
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
    var pill = el("button", {
      class: "sa-pill",
      type: "button",
      title: "Signed in as " + user.email + "\nRoles: " + roles,
      "aria-haspopup": "true",
      "aria-expanded": "false",
    });
    pill.appendChild(el("i", { class: "sa-dot", "aria-hidden": "true" }));
    pill.appendChild(el("span", {}, user.email));

    var menu = el("div", { class: "sa-menu", role: "menu", hidden: "" });
    menu.appendChild(el("div", { class: "sa-roles" }, "Roles: " + roles));
    MENU.forEach(function (item) {
      if ((!item.host || location.hostname === item.host) && (item.privilege === null || user.privileges.indexOf(item.privilege) !== -1) && location.pathname.indexOf(item.href) !== 0) {
        menu.appendChild(el("a", { href: item.href, role: "menuitem" }, item.label));
      }
    });
    menu.appendChild(el("a", { href: "/auth/logout.php", role: "menuitem" }, "Sign out"));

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
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(draw, function () {});
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start);
  else start();
})();
