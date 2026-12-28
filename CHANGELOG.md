# Changelog

## 0.4.0

XML feeds, and word of how imports went.

### New
- XML feeds: name the record element and a path for each field.
- *Read the feed* on a source lists the feed's field names, to match to ours in a table.
- A source can e-mail the admin when an import fails, at most once a day.
- Webhook event `ext.listing-import.run_finished`.
- Dashboard panel with the last runs (Shopclass 7.3).
- The failure mail names the first failed records, and a preview shows a missing required photo.

### Fixed
- A feed that ends early is refused, so it no longer deactivates listings.
- XML and RSS feeds must be read to the end; a CSV with a short last row imports without deactivating anything.
- A refused record no longer deactivates its listing, and a record with no readable id stops all deactivation in that run.
- An RSS date such as `Mon, 28 Dec 2026 10:00:00 +0000` is accepted.
- An empty feed or file says so.
- Downloads no longer use a proxy set in the server's environment.
- A demo site no longer fetches or takes files from these screens.

## 0.3.3

### Changed
- Tested with Shopclass 7.2.

## 0.3.2

### Fixed
- The edit screen title shows once.

## 0.3.1

### Changed
- Docs: README rewritten in plain language.

## 0.3.0

### Breaking
- Needs Shopclass 7.0. The endpoints moved under `/api/v1/ext/listing-import/`: `/api/v1/listings...` becomes `/api/v1/ext/listing-import/listings...`, `/api/v1/runs/{id}` becomes `/api/v1/ext/listing-import/runs/{id}`.
- Plugin API keys are gone. Make an admin key under **Settings → API** with the `ext:listing-import:write`, `:delete` or `:runs` permission, then list its id on a push source.
- `GET /api/v1/ping` and `GET /api/v1/openapi.json` are gone; the site's own `GET /api/v1/openapi.json` lists these endpoints too.
- Errors are RFC 9457 problems: `errors` with a JSON pointer per field replaces `error.fields`. A record that cannot be imported is a `422 validation_failed`.
- The 0.2 paths are gone; a client needs a new key anyway, so it moves to the new paths at the same time.
- `import:key:create` is gone; use `api:key:create`. The plugin's request-per-minute setting is gone; limits are under **Settings → API**.

### Changed
- The endpoints, keys, scopes, request limits and errors are core's. Import, runs, the owner rule, image limits and address checks work as before.

### New
- A push source lists the key ids that import into it; a key linked to no source is refused with 409.

## 0.2.1

### Fixed
- A listing deleted in the admin stays deleted until its record changes; it was recreated on every import.

## 0.2.0

### New
- Import a file: upload a JSON, NDJSON, CSV or RSS file, preview it, then import it into a source.
- A Help screen with a full record, curl examples, batches, runs and every error code.
- The `images` field takes one address on its own as well as a list.
- A category written as digits, as in CSV, is read as an id.

### Changed
- The admin screens follow core's layout: one menu group under Plugins, and a **?** help on each screen.
- Listings are saved, keys rate-limited and addresses checked through core's own tools instead of the plugin's copies.

## 0.1.0

### New
- API keys: an admin makes, rotates and revokes them under **Plugins → Listing import → API keys**. The secret is shown once and stored only as a hash.
- Every endpoint but ping needs a key with the right permission, and each key is limited to a number of requests a minute.
- An address that fails the key check 20 times in 15 minutes is refused for a while.
- `POST /api/v1/listings` imports one record: it creates a listing, updates the one it made before, or changes nothing when the record is the same.
- Records are placed on the site: category by id, slug, path or name; country, region and city by name; owner by id or e-mail; prices such as "1.234,50" read correctly.
- Imported listings go through core's own listing save, so validation, spam checks, expiry and custom fields apply. The site's moderation and listing limits apply too.
- A record may put its listing in a site account only when its source allows it; off by default.
- Images: each address is downloaded only if every IP its host resolves to is public, on the normal port, over http or https, redirects included. At most 8 MB, and only JPEG, PNG, GIF or WebP.
- A host with a dead address is tried at up to three of its checked addresses, for images and feeds.
- An update adds only images the listing does not already have, compared by content, not by address. An image that fails is a warning; the listing is still imported.
- Downloaded images nothing took are swept from the temp folder after two hours.
- `POST /api/v1/listings:batch` takes up to 200 records and answers at once; each record becomes one job in core's background queue, so core retries it and **Tools → Background jobs** shows it.
- `GET /api/v1/runs/{id}` says how a run went: its counts, whether it is finished, and each failed record with its reasons. A key sees only its own source's runs.
- `php oc-cli.php import:run --file=` imports a JSON or NDJSON file at once, with `--dry-run` to change nothing; `import:status` lists recent runs; `import:key:create` makes a key.
- Pulled feeds: a source can fetch a JSON, NDJSON or CSV feed, or another Shopclass site's RSS, every so many minutes. Field names that differ from ours are mapped one per line.
- A JSON feed may wrap its list in an object, such as `{"products": [...]}`.
- An image the site would refuse, by type or size, is skipped with a warning instead of failing the listing.
- A listing whose record leaves its feed is deactivated, never deleted, and comes back when the record returns. A feed where most records fail deactivates nothing.
- Sources are managed under **Plugins → Listing import → Sources**: a list, an editor core draws from the plugin's declaration, a preview of what a feed would import, and Fetch now.
- A feed address must pass the same public-address check as images, and a feed declaring an XML entity is refused before it is parsed.
- Import log lines older than the retention setting are deleted once a day.
- Every request is a run with its own log lines, and a record that fails names each problem by its field.
- The plugin installs its five tables through core's migration runner and removes them on uninstall.
- `PUT`, `GET` and `DELETE /api/v1/listings/{external_id}` replace, read and delete one listing by your id.
- `GET /api/v1/openapi.json` describes the whole API in OpenAPI 3.1.
- `GET /api/v1/ping` answers with the plugin's version.
- A settings page for the request limit per key and how long import logs are kept.
