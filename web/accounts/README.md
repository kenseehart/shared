# accounts: a site's account records

One SQLite file per site and tier, `~/.siteauth/<domain>/accounts.db` (the test site has its own). Each person: a permanent
id, one or more addresses, the roles they were given and how, and their requests; plus a log of every change.
`schema.sql` is the layout, `accounts.php` the one class that reads and writes it.

- **The sign-in** (`web/siteauth`) is unchanged: `Accounts::lists()` gives the `users` and `more_emails` its config takes.
- **Filing name:** everything a site saves per person today is filed under the account's main address. The record keeps it as
  `data_key`, which never changes. New work (usage, billing) is filed under the id.
- **Sysadmins stay in the site's config file**, so nothing done on a page can lock them out. They get an account too.
- **What people prove to the sign-in themselves stays with it:** addresses they added on `/auth/` (`added-emails.json`), passkeys.
- **From a list to records:** a site that has a list (agi.green's `signups.json`) calls `update()` or `sync()` with it. The records
  then give exactly that list back, and the sign-in exactly the same people, or nothing is saved. First beside the list, then
  in charge of it, with the list still written for an earlier version of the site. `agrees()` says whether the two still match:
  if they don't, something changed one of them alone, and the site must stop rather than pick.
- **Broken or missing:** an `AccountsError`, never an empty list. The site must stop its sign-in and say so.
- **Backup:** `copy.php`, the one command of an ssh key, prints a copy made by SQLite itself. To put one back: first delete `accounts.db-journal`
  if there is one (it belongs to the old file and would spoil the new one), then put the copy in place, mode 600.

Used by agi.green (its deploy copies `accounts.php`, `schema.sql` and `copy.php` beside siteauth). Tests, with made-up people:
`php web/accounts/tests/accounts_test.php`.
