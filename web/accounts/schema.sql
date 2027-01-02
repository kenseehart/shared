-- Layout 1 of a site's accounts file (accounts.php). Dates are UTC, as gmdate('c') writes them.
CREATE TABLE accounts (
  id         TEXT PRIMARY KEY CHECK (length(id) = 16),     -- random, never reused: what new work is filed under
  data_key   TEXT NOT NULL UNIQUE,                         -- the address everything saved so far is filed under; it never changes
  name       TEXT NOT NULL,
  status     TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open','blocked','closed')),
  created_at TEXT NOT NULL
);
CREATE TABLE addresses (
  email      TEXT PRIMARY KEY CHECK (email = lower(trim(email))),
  account    TEXT NOT NULL REFERENCES accounts(id),
  main       INTEGER NOT NULL CHECK (main IN (0,1)),
  source     TEXT NOT NULL CHECK (source IN ('config','request')),   -- who says so: the site's config file, or a request
  added_at   TEXT NOT NULL
);
CREATE UNIQUE INDEX one_main_address ON addresses(account) WHERE main = 1;
CREATE TABLE grants (
  account    TEXT NOT NULL REFERENCES accounts(id),
  role       TEXT NOT NULL,
  source     TEXT NOT NULL CHECK (source IN ('request','hand','plan','group')),
  granted_by TEXT NOT NULL,
  at         TEXT NOT NULL,
  until      TEXT,                                         -- NULL: no end
  PRIMARY KEY (account, role, source)
);
CREATE TABLE requests (
  product    TEXT NOT NULL,
  email      TEXT NOT NULL CHECK (email = lower(trim(email))),
  name       TEXT NOT NULL,
  about      TEXT NOT NULL,
  at         TEXT NOT NULL,
  status     TEXT NOT NULL CHECK (status IN ('pending','approved','declined')),
  decided_at TEXT,
  notified   TEXT,
  account    TEXT REFERENCES accounts(id),
  PRIMARY KEY (product, email)
);
CREATE TABLE log (
  n          INTEGER PRIMARY KEY AUTOINCREMENT,
  at         TEXT NOT NULL,
  who        TEXT NOT NULL,                                -- an admin's account, or the part of the site that did it
  did        TEXT NOT NULL,
  account    TEXT,
  detail     TEXT NOT NULL
);
