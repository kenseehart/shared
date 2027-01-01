# siteauth: one sign-in and role model for every site

*Ken, 2026-11-30: "a role-based auth system ... in a common space", `ken`
sysadmin on all sites, a music-user privilege, and a `webdev` role that gets
the Claude agent that edits the site.*

## The role model (`roles.json`)

A role is a set of privileges, and a person can hold several roles.

| Role | Privileges | What it means |
|---|---|---|
| `music` (alias "music user") | `music` | listen to the hinarios (centerfortheholylight.org/hinarios) |
| `emorph` (alias "emorph beta") | `emorph` | use the eMorph beta app (agi.green/emorph/app) |
| `member` | `member` | member features that cost money to run, such as agent calls (agi.green Open Overlord party looks) |
| `editor` | `site.chat`, `site.preview` | ask the site's Claude agent for changes; see the draft |
| `webdev` (alias `webmaster`) | + `site.publish` | the Claude agent, including publish, discard and undo |
| `sysadmin` (alias `admin`) | everything | every privilege on every site |

`roles.json` is the one definition. `siteauth.php` reads it; host's
site-admin Worker (`kenseehart/host` `admin/src/auth.js`, the webmaster chat
on `admin.<domain>`) uses the same names.

### Which website uses what (`sites`)

Ken, 2026-12-24: "roles should be mapped to websites". `sites` in `roles.json`
says which privileges each website uses, and it is the only place that does:

- The checkboxes (badge menu, `/auth/`) and the badge's links show only this
  site's. A sysadmin still holds every privilege; the rest just isn't listed.
- A role is held on one site (each has its own `config.php`), and a site can
  give only roles whose privileges are all its own, and `sysadmin`.
- Nothing is guessed. These are errors: a privilege on no site, a site
  `sites` doesn't name, a role given where it doesn't belong, and a page that
  asks for a privilege its site doesn't list.
- Saving the checkboxes leaves whatever they didn't show as it was.

So a new privilege needs its site here, and a new site needs its line. A site
that adds its own privileges at deploy (the church site's `music.edit`) must
also add them to its own line in the merged file.

Who holds which role is private and lives with each site: `sites.yaml` in
`kenseehart/host` for the admin chat (`defaults.sysadmins` covers every site),
and a site's `auth/config.php` for the PHP sign-in.

## `siteauth.php`: sign-in for the A2 sites

The sites are static files on A2 shared hosting, which runs PHP, so the gate
is one PHP file with no dependencies (PHP 7.4+).

- **Sign-in by emailed code.** The person types their address and gets a
  six-digit code (10 minutes, one use, five wrong guesses void it, at most
  one a minute and five an hour, however many requests come at once). Only
  addresses with a role get a code, and the page says the same thing either
  way. No passwords exist.
- **Passkeys** (WebAuthn, Ken 2026-12-05). A signed-in person adds one on
  `/auth/` (the badge's "Your sign-in" item); later "Sign in with a passkey" uses
  it, no code. Stored per site in `~/.siteauth/<domain>/passkeys.json` (public
  key, the email it proves, signature counter); a passkey belongs to its
  domain, so each site has its own. ES256, Ed25519 and RS256; attestation is
  not asked for. A person taken out of the config can't sign in with one.
- **Sign in with Google** (OpenID Connect code flow), shown only when the
  site has a Google client: `~/.siteauth/<domain>/google.json` =
  `{"client_id": ..., "client_secret": ...}` (a site's deploy writes it from
  its GitHub secrets). Google proves the email; the site's config still
  decides whether that address has any role. One Google OAuth client can
  serve every site: add `https://<domain>/auth/google.php` for each site as
  an authorized redirect URI.
- **Session**: an HMAC-signed `__Host-` cookie (HTTPS only, HttpOnly,
  SameSite=Lax), 30 days (`session_days`). With `'session_renew' => true` every visit
  starts them again, at most once a day (`/auth/me.php`, which the badge asks on every
  page): only someone away that long signs in again. Each sign-in has a number, and
  signing out, or signing in again, marks it in `<state_dir>/ended/`, so every copy of
  that sign-in stops working. Sessions from before this go on until they end. The key is made on first use in
  `~/.siteauth/<domain>/secret`, outside the web root, and never leaves the
  server. Roles are read from the config on every request, so removing
  someone takes effect at once.
- **Switching your own privileges off and on** (Ken, 2026-12-22: "checkboxes for
  all privileges available to enable or disable"). Everyone signed in gets a
  checkbox per privilege of this site that they hold (a sysadmin: all of them), in
  the badge's menu and on `/auth/`, to use the site as people without it do.
  `user()['privileges']`, `can()`, `requirePrivilege()` and `/auth/me.php` all
  answer with what the roles give minus what is switched off, so it can only
  take away. The choice is in the signed session: this browser only, it ends
  with the sign-in, and changing it needs the CSRF token. `user()['off']` lists
  what is off. A page must decide by `privileges`, never by `roles`: a role
  stays listed while its privileges are off.
- **CSRF**: the forms carry a double-submit token. Redirects after sign-in
  only go to a path on the same site.
- **Protected files** are kept outside the web root and sent by
  `SiteAuth::sendFile()` after a check, with Range support for audio
  seeking. `SiteAuth::resolve()` refuses `..`, dotfiles and symlinks out of
  the root.

### Several addresses, one account (`more_emails`)

Ken, 2026-12-26: "multiple email addresses for the same account ID so that it
doesn't matter which of a user's emails are selected". In a site's config:

```php
'users' => ['singer@example.org' => 'music'],
'more_emails' => ['singer@example.org' => ['singer@home.example', 'singer@work.example']],
```

- Any of the addresses signs in, by code (mailed to the one typed), passkey or
  Google, to the same account. Roles are given once, to the main address (the
  one in `users` or `sysadmins`). A site without `more_emails` works as before.
- `user()['email']` is always the main address, so whatever a site stores per
  person follows the account with no change to the site. `signed_in_with` is
  the address used. `SiteAuth::accountOf($email)` gives any address's main one,
  or null; use it, not the config's keys, to ask whether an address is listed.
- **Keep the main address as it is.** It names the account in what sites store.
  Add a new address beside it; don't swap them.
- An address already used as an account of its own can't be given to another:
  that is an error. Nothing merges two accounts. Taking the old account off the
  list and then linking its address works, but what sites stored under it
  (saves, projects) stays under it, unseen until that is undone.
- An address on two accounts, more addresses for someone who isn't listed, and
  something that isn't an address are errors when the site starts, so no one
  can sign in until it is fixed. Check a config in the site's deploy
  (`SiteAuth::boot()` in the PHP command line) before it goes out.
- A session and a passkey remember the address they came from. Taking an
  address off an account ends both at once; the account's other addresses go on.
- People can add addresses themselves only where the site says so (next).

### Adding your own addresses (`add_emails`)

Ken, 2027-01-01: several addresses are "a feature that everybody could have".
With `'add_emails' => true` in a site's config, `/auth/` shows a signed-in
person the addresses of their account and lets them add up to five and remove
those again. Without it nothing changes.

- **Each address is confirmed** by a six-digit code mailed to it, typed on the
  page that asked. It has the limits of a sign-in code, counted per account:
  ten minutes, one use, five guesses, one a minute, five an hour.
- **It takes a recent proof** of reading the account's mail: a sign-in by code or
  Google in the last 15 minutes. Otherwise the page offers a code first. A
  passkey sign-in doesn't count as that proof. The code that confirms the new
  address then needs only the sign-in.
- **The main address is told** of every address added or removed, and if that
  mail can't be sent nothing is changed.
- **An address that already signs in to another account** can't be added, and the
  page doesn't say so: it answers as for any other. The mail to that address
  says so instead, and has no code.
- **Removing** an address ends its sign-ins and passkeys at once. They stay
  ended if the address later joins an account again. The main address, and the
  ones in the config, can't be removed here.
- **Where it's kept:** `<state_dir>/added-emails.json`, so on the server, per
  site, and apart for stage. It counts beside `users`, `sysadmins` and
  `more_emails`. What those say about an address goes first, so nothing a person
  adds can stop a site or take an address from someone who is listed. A person
  taken off the list takes their added addresses along, and gets them back with
  the account.
- A damaged file is an error that stops the sign-in, never an empty list.
- For a site's own admin page: `SiteAuth::addedEmails($account)` lists them
  (address => when), and `SiteAuth::dropAddedEmail($account, $email)` takes one
  off. A site that keeps more people or addresses of its own asks
  `SiteAuth::accountOf()` before it gives an address to anyone. It should do so
  too before it goes on honouring a token that it gave to `signed_in_with`.

### Using it on a site

```
site/auth/lib/siteauth.php, roles.json   copied here by the site's deploy
site/auth/badge.js                        copied here by the site's deploy
site/auth/config.php                      site name, domain, users => roles
site/auth/boot.php                        define('SITEAUTH',1); require lib; SiteAuth::boot(config)
site/auth/index.php                       SiteAuth::handleLogin()    -> /auth/
site/auth/logout.php, me.php              handleLogout(), handleMe() (JSON: who, signed_in_with, privileges, off, site, here = the privileges this site uses; ?held=1 adds the checkboxes; POST changes them)
site/auth/passkey.php, google.php         handlePasskey() (JSON), handleGoogle()
site/auth/.htaccess, lib/.htaccess        deny boot.php, config.php, lib/
```

A new site keeps only its `auth/config.php`: the action `web/siteauth/install` puts all the rest there in
its deploy (alonsoconcierge.com). The older sites have these few-line pages in their own repos.

A gated page: `require .../auth/boot.php; SiteAuth::requirePrivilege('music');`.
centerfortheholylight.org (in `kenseehart/daime`) is the first user; its
deploy workflow checks this repo out at a pinned commit and copies the two
files in.

## The signed-in badge (`badge.js`)

`<script src="/auth/badge.js" defer></script>` on a page shows who is signed
in at the top right; hovering shows their roles on this site, and a click opens a menu with
what they can open (Hinários for `music`, the Webdev agent for
`site.publish`), "Your privileges" (the checkboxes) and Sign out. While some
are switched off, the pill says how many ("2 off"). Signed out, it shows a Sign in link. It reads
`/auth/me.php` and nothing else.

A page with a toolbar can give the badge a place in it, so it never floats over
a button: put an empty element with the attribute `data-siteauth-badge` where
it belongs (`<span data-siteauth-badge></span>`). The badge then sits there as
an ordinary item; the page may restyle `.sa-pill` inside it to match its own
buttons. Without that element it floats at the top right as before. It is
never printed.

## Tests

```bash
php web/siteauth/tests/siteauth_test.php
php web/siteauth/tests/privileges_test.php      # also over HTTP, on php -S
php web/siteauth/tests/emails_test.php          # several addresses, one account
php web/siteauth/tests/add_emails_test.php      # people add their own, over HTTP
php web/siteauth/tests/sites_test.php           # which site uses and lists what
php web/siteauth/tests/renew_test.php           # a visit starts the days again (session_renew)
php web/siteauth/tests/ended_test.php           # signing out ends a sign-in on the server
php web/siteauth/tests/multisite_test.php       # two sites and a central page, over HTTP
php web/siteauth/tests/codes_test.php           # the limits on codes, also for many requests at once
php web/siteauth/tests/mail_test.php            # the headers of the mail with a code
php web/siteauth/tests/passkey_google_test.php
```

## Multi-site login (`multisite.php`)

Someone with the privilege `multisite` signs in on one site and the others know it
(Ken, 2027-01-01). Off unless a site's config turns it on; then this file is loaded,
else none of it runs. How it works and why is at the top of `multisite.php`.

- **The central page** is a siteauth site of its own (id.agi.green; kenseehart/host
  `id/`). Its config lists the people (`'users' => [address => 'multisite']`, its
  sysadmins have it anyway) and the sites: `'central_of' => ['example.org' => 'Example']`.
  Its front page calls `SiteAuthCentral::home()`. Give it `session_days` 400 and
  `session_renew`.
- **A site** takes part with
  `'central' => ['domain' => 'id.agi.green', 'on' => ['stage'], 'accept' => 'everyone']`
  and one more page, `auth/central.php`, which calls `SiteAuth::handleCentral()`. `on`
  says on which tiers; on another one the site is as it would be without. `accept`:
  `everyone` with the privilege, only the site's own `admins`, or `nobody`.
- **People without it** never pass the central page, and no sign-in page mentions it.
- **Admin pages**: for someone linked, the privileges under `admin` in `roles.json`
  wait for a passkey used on the central page within a day. `requirePrivilege()` sends
  them for it; `can()` is false until then, and `user()['needs_passkey']` names them.
- **Ending it**: signing out of a site ends it there. "Sign out everywhere" on the
  central page ends every sign-in that came from it. Someone who loses the privilege is
  unlinked at their next sign-in on a site; what they have open there ends when its days
  are over, and its admin pages stay closed. Turning `central` off in a site's config ends
  what it opened there.
- **Links** (`multisite/links.json`, account => number) are never replaced: an account or
  a person that is linked already stays so. Should the central page ever lose its key,
  everyone's number changes: then remove that file on each site, and link again.
- Needs all sites on one hosting account: they read each other's public key and
  ended sign-ins in `~/.siteauth/<domain>/multisite/`.

## Not in this version

A page for a sysadmin to add people (today it is an edit to the config and a
push), a list of one's sign-ins in other browsers, and reading the
people from `sites.yaml` directly (the next step: a Sites workflow step that
writes `~/.siteauth/users.json` on A2 from `sites.yaml`, so one list feeds
both the PHP sign-in and the admin chat).
