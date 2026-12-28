# dokumendiregistrid.karlerss.com

An application that aggregates documents from Estonian public-sector
document registries into a single searchable archive.

It periodically scrapes the registries, downloads attached files, extracts
text from a wide range of formats, and exposes the result through a web UI
and full-text search.

A live instance is hosted at <https://dokumendiregistrid.karlerss.com/>.

## What it indexes

Fetchers exist for the following registries:

- **ADR** (`adr.rik.ee`, `adr.politsei.ee`, `adr.smit.ee`, etc.) — ministries,
  prosecutor's office, courts, agencies. See `resources/registries.txt` for
  the full list seeded into the database.
- **RMK** (`adr.rmk.ee`) — Riigimetsa Majandamise Keskus.
- **Riigikantselei** (`dhs.riigikantselei.ee`).
- **Riigikogu** (`riigikogu.ee/tegevus/dokumendiregister`).
- **Tallinn** (`dhs.tallinn.ee/atp`).

For each document the application stores metadata (title, type, date,
counterparties, access restriction, etc.), downloads attached files, and
parses them into searchable plain text and HTML.

## Supported file formats

Imports and replacement uploads use `FileParser::forPath()`. A local
[Docling Serve](https://github.com/docling-project/docling-serve) process
converts documents to searchable text and HTML, reusing models between files.

- PDF, including mixed digital and scanned pages, and image attachments
  (JPEG, PNG, GIF, TIFF, BMP, WebP). Tesseract reads bitmap regions in
  Estonian and English while Docling retains embedded PDF text.
- Word, Excel, PowerPoint, OpenDocument, RTF, CSV, plain text, HTML/MHTML,
  Markdown, AsciiDoc, LaTeX, EPUB, WebVTT and iCalendar.
- MSG and decoded EML bodies. The mail parsers still unpack attachments
  recursively. EML headers remain separate for redaction.
- ASiC-E and BDOC containers keep their signature records and file hierarchy.
  Their attachments follow the same conversion path as top-level files.

If conversion times out, fails, returns partial results or finds no text,
the existing PDFBox, LibreOffice, RTF, text and email parsers provide
fallbacks where available. Other attachments retain their original bytes
without extracted text. Existing database rows are unchanged. Rebuilding
the search index alone does not reparse files.

## Requirements

- PHP 8.3 with `ext-dom`, `ext-libxml`, `ext-simplexml`, `ext-zip`.
- Composer.
- Node.js + npm (for the front-end assets).
- Java for the bundled PDFBox fallback, LibreOffice for legacy Office
  formats and RTF, and Tesseract with Estonian, English and OSD data for OCR.
- Python 3.11+ for Docling Serve (tested with Python 3.12).
- Python 3 with the [`extract_msg`](https://pypi.org/project/extract-msg/)
  module (required for parsing Outlook `.msg` files).
- SQLite (default database; FTS5 is used for full-text search).
- For PII extraction and summaries, configure the OpenAI API or
  [Codex CLI](#codex-cli-driver). Offline diagnostics work without either.

## Installation

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan db:seed --class=OrgSeeder
npm run build
```

Then serve the application with `php artisan serve` (or any PHP-FPM /
web-server setup).

### Local conversion and OCR

Install the service on the ingestion host. On Debian or Ubuntu, install
`python3-venv libreoffice tesseract-ocr tesseract-ocr-est tesseract-ocr-eng tesseract-ocr-osd`.
Check that `tesseract --list-langs` includes `est`, `eng` and `osd`.
From the repository root, run these setup commands as root for systemd:

```bash
python3 -m venv /opt/docling/venv
/opt/docling/venv/bin/pip install -r deploy/docling-requirements.txt
/opt/docling/venv/bin/docling-tools models download -o /opt/docling/models layout tableformer
cp deploy/docregistries-docling.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now docregistries-docling
curl -fsS http://127.0.0.1:5001/health
```

For development, install the same requirements in a virtual environment
and run `DOCLING_SERVE_LOAD_MODELS_AT_BOOT=false docling-serve run --host 127.0.0.1 --port 5001`.
The development server downloads missing models on first use. The systemd
unit uses the preloaded model directory and restricts network access to
loopback. Keep the service private because it receives document bytes.
PHP uses the interpreter configured by `PII_PYTHON` for Outlook attachments.

The defaults in `.env.example` enable local conversion and OCR. Set
`DOCLING_URL=` to bypass Docling, `DOCLING_OCR=false` to disable ingestion OCR,
or `DOCLING_OCR_LANGUAGES=est,eng` to select installed Tesseract language
codes. `DOCLING_TIMEOUT` is the HTTP timeout in seconds per attachment.
If increasing it, also raise the server's `DOCLING_SERVE_MAX_SYNC_WAIT`
and check the caller's timeout. The standard test suite uses fakes or
fallbacks and does not require the service.

To check a running service with synthetic bilingual scans and a mixed PDF,
install PHP GD with FreeType and run the opt-in integration test:

```bash
DOCLING_TEST_URL=http://127.0.0.1:5001 vendor/bin/phpunit tests/Integration/DoclingOcrTest.php
```

## Configuration

Relevant `.env` entries beyond the Laravel defaults:

- `DB_CONNECTION=sqlite` — the application is developed against SQLite and
  relies on its FTS5 virtual table.
- `OPENAI_SECRET` — to enable OpenAI-powered summarisation
  (`app/Lib/LLM/OpenAI.php`).
- `ADMIN_TOKEN` — bearer credential for the compliance MCP endpoint only.

## Portal accounts

The migrations install the Spatie Laravel Permission tables and the three
web roles. No accounts or passwords are seeded. Existing users need an
explicit role. The old shared token and admin session flag no longer grant
web access. Create the first admin after migrating, then sign in at `/login`.

```bash
php artisan users:create admin@example.com --role=admin --name="Portal admin"
php artisan users:create reader@example.com
php artisan users:create reviewer@example.com --role=regulator
php artisan users:role reader@example.com regulator
php artisan users:role reviewer@example.com none
php artisan permission:show web
```

Creation prompts twice for a password and defaults to `user`. The role
command replaces the account's roles. Use `none` to remove them all.
There is no public registration or account management page.

| Role | Web access, including when the portal is closed |
| --- | --- |
| `user` | Read visible documents and their currently published files. |
| `regulator` | Also inspect hidden records, removal requests, source checks, personal data assessments and per-document audit history. |
| `admin` | All of the above, plus decisions, file and document changes, and the public access switch. |

Signed-in readers and regulators cannot submit changes. The public
request and verification workflow remains available to guests while the
portal is open. Web compliance actions record the initiating account as
`user:<id>`, including decisions processed by queued batches.

## Ingesting documents

The primary ingestion command is `app:fetch`:

```bash
# Fetch recent documents for an organisation (by id from the organisations table)
php artisan app:fetch <orgId>

# Walk a date range
php artisan app:fetch <orgId> --start=2024-01-01 --end=2024-01-31

# Fetch a single date, going backwards through the registry
php artisan app:fetch <orgId> --date=2024-06-01 --backwards --limit=100

# Skip downloading attached files (metadata only)
php artisan app:fetch <orgId> --no-files
```

Other useful commands:

- `php artisan app:fetch-single <orgId> <docId>` — re-fetch a specific
  document.
- `php artisan app:orgs [--with-names]` — list configured organisations.
- `php artisan fts:reindex-documents [--chunk=1000]` — rebuild the SQLite
  FTS index.
- `php artisan document:fast-rebuild` — rebuild derived document state.

## Re-checking documents at the source

`app:recheck-daemon` is a long-running process that re-fetches every
document that was public at ingest and records whether it is still public,
has become access-restricted (personal-data restrictions under AvTS § 35 lg 1
p 12 are flagged separately) or has disappeared from the registry. It never
hides or deletes anything by itself: every change lands in the admin review
queue at `/haldus/kontroll`, where the admin can hide the document, delete
its files, re-fetch it or dismiss the change. A daily digest is mailed to
`ADMIN_EMAIL`.

```bash
# Run continuously (see deploy/docregistries-recheck.service for systemd)
php artisan app:recheck-daemon

# Process everything currently due, then exit
php artisan app:recheck-daemon --once

# Probe without writing anything
php artisan app:recheck-daemon --dry-run --limit=20

# Specific documents / organisation
php artisan app:recheck-daemon --document=123 --document=456
php artisan app:recheck-daemon --once --org=7

# From cron, hourly: mail the admin if the daemon has stopped
php artisan app:recheck-health

# Undo "gone" verdicts recorded on HTTP 429/403 and re-queue those documents
php artisan app:recheck-reset-false-gone [--dry-run] [--http-status=429 ...]
```

Behaviour is configured in `config/recheck.php` (per-host request spacing
with per-host overrides, re-check intervals, error backoff). Only HTTP 404
and 410 mean a document is gone. Transient errors (5xx, timeouts, bot
checks, 429 rate limits, 403) never change a document's recorded state; the
host is paused and retried later, and a 429 does not count against the
document's own error backoff. The daemon writes constantly, so the SQLite connection is
configured for WAL mode (`DB_JOURNAL_MODE`, `DB_BUSY_TIMEOUT` in `.env`).

## Web routes

The public UI is in Estonian; the most relevant routes (see
`routes/web.php`) are:

- `/` — search and recent documents.
- `/dokumendid/{document}` — document detail page.
- `/toimikud/{slug}` — dossier (grouped documents).
- `/arhiiv`, `/arhiiv/{org}`, `/arhiiv/{org}/{year}`,
  `/arhiiv/{org}/{year}/{month}` — archive browsing.
- `/projektist` — about page.
- `/sitemap.xml` and per-organisation sitemaps under `/sitemaps/...`.

Documents with `visible = false` (hidden or removed) are left out of
search, the API list, dossiers, archive month pages, sitemaps and related
documents. Removed documents answer `410 Gone`.

## Compliance review queue (MCP)

Documents that need a data-protection decision wait in a review queue
(`review_items`). Every flagged document has one open item, which is closed
by a single decision: **remove** (deletes every stored copy of the files plus
the text, leaving only an identifying row so fetchers do not re-ingest it),
**redact** (the PII assessment's plan, or strings the reviewer names) or **keep**
(records the reason and releases a verified staged replacement, if present). Nothing is removed automatically. Every decision and
its effects are logged in `compliance_actions`.

Agents work the queue over MCP at `POST /mcp` (`routes/ai.php`, tools in
`app/Mcp/Tools`). Every tool, reads included, requires the admin token:

```bash
claude mcp add --transport http registrid https://dokumendiregistrid.karlerss.com/mcp --header "Authorization: Bearer $ADMIN_TOKEN"
```

Tools: `flag` (enter the URLs a letter names), `list_queue`, `get_item`,
`resolve_urls`, `check_exposure` (live HTTP probes, also usable as proof) and
`decide`. Preview REMOVE, REDACT and any KEEP that releases a replacement.
Pass the returned `plan_id` back with `confirm=true`. Each flag records whether its
requester is a public-sector body and whether it concerns personal data;
`list_queue` filters on both (`public_sector`, `personal_data`, the latter
also matching documents the source restricts under AvTS § 35 lg 1 p 12).

`COMPLIANCE_TOMBSTONE_KEEP_TEXT=false` makes removal also blank the title,
recipient and responsible person (default: kept).

The file Worker serves R2 objects with private, no-store responses.
Set `CLOUDFLARE_ZONE_ID` and `CLOUDFLARE_API_TOKEN` (a token with
only Zone > Cache Purge > Purge on the zone) so every delete, withhold or
removal of a public file invalidates any legacy cached responses.
`check_exposure` probes with a
one-byte GET, so it sees what the cache serves and reports `cache`
(`HIT`, `MISS`, ...).

## Tests

```bash
./vendor/bin/phpunit
```

The suite uses an in-memory SQLite database and does not touch the
configured registry endpoints — fetcher tests are driven by fixtures under
`tests/__fixtures/`.

## License

Licensed under the [GNU Affero General Public License v3.0](LICENSE)
(AGPL-3.0). Any modified version — including one offered as a network
service — must be made available under the same license.

## Document processing and personal data

The [pipeline plan](document_pipeline_plan.md) describes the backend. A document
has a current revision for processing and a published revision for readers.
Replacement uploads and registry refetches stage the whole tree privately and
open a review. The previous publication stays available during processing.

A human KEEP releases a verified replacement automatically. Incomplete page
coverage, missing originals or surviving previously removed strings block
release. KEEP on the published revision records the review without changing
public data. When the registry recheck action refetches a hidden document
that has become public again, a successful human KEEP or REDACT also unhides
the page if the latest source change still says public. Other replacements
preserve visibility.

### Rollout

1. Drain old queue workers and check for unfinished legacy redactions. Jobs
   without a revision and authorization cannot safely resume publication.
   Back up SQLite and both buckets according to the site's retention policy.
2. Install the pinned Python dependencies in the environment used by PHP,
   including web requests and queue workers. Set `PII_PYTHON` to its absolute
   interpreter path. Install LibreOffice and Tesseract with the languages in
   `DOCLING_OCR_LANGUAGES` (default `est,eng`). Local verification runs even
   with Docling or ingestion OCR disabled.
3. Configure distinct public and private R2 buckets. Keep `R2_PRIVATE_BUCKET`
   inaccessible to readers and grant the app access to both. Use a shared
   lock-capable cache for all workers. Deploy the file Worker with the app
   so it accepts the signed integer file IDs allocated during staging.
4. Apply migrations, refresh cached configuration if used and restart workers.
   Schedule `php artisan schedule:run` every minute. The database, Redis and
   Beanstalkd reservations are at least 3,900 seconds for jobs up to 3,600
   seconds. Use the updated [systemd unit](deploy/docregistries-queue.service).

```bash
python3 -m venv .venv
.venv/bin/python -m pip install -r deploy/redaction-requirements.txt
.venv/bin/python -m unittest discover -s tests/Integration -p 'test_*.py' -v
php artisan migrate
php artisan queue:restart
php artisan documents:backfill-revisions --limit=100
```

Repeat the backfill in batches until no documents remain. It reads originals
and trusted before-snapshots and leaves public fields unchanged. First use can
also initialize a revision. Investigate `needs review` results before planning.
Allow storage for private original versions, OCR, detections and candidates.

### Private analysis

For a local installation without R2 credentials, set `APP_ENV=local` and
`PII_LOCAL_PRIVATE_STORAGE=true` before staging any documents. The app and
workers then share `storage/app/private/pipeline` for private files. Keep this
directory outside the web root and back it up with the database. Switching
storage does not migrate existing files.

On the isolated development site, `DOCS_DEV_REVIEW_ORIGINALS=true` lets
signed-in reviewers with `view-compliance` open the current unpublished
revision's originals on the document page. This setting defaults to false
and requires the local environment and a local private disk. Keep the
originals outside the public web root.

To test review decisions end to end without R2, also set
`DOCS_DEV_LOCAL_PUBLICATION=true` on both the app and worker in the local
environment. Point both at the same database, database queue, cache with the
same prefix, and writable storage. Run them under an unprivileged account.
Use `manage-portal` for decisions and keep guest access closed. Approval,
redaction and restore write to `storage/app/private/published`. Only signed-in
reviewers can open current files. Keep this directory outside the web root.
The default publication disk remains R2.

If relocating an identical Python environment, set `PII_PYTHON_IDENTITY` to
the previous interpreter path on both services to preserve the parser
fingerprint. Leave it unset when changing the actual parser dependencies.

The regular **Failid** viewer shows the original PDF in the browser's
PDF viewer and the extracted text under **Tekst**. Reviewers can download
the original bytes. Each request checks
the current revision and the stored SHA-256 hash. Access ends when the
revision changes, publication starts or the document is removed. Reviewing
a file leaves the document's visibility unchanged.

Scheduled jobs, admin requests, `pii:detect` and the `detect` stage of
`pipeline:run` default to the model alone (`--detector=llm`). **Detection
sends document content to the configured provider.** Run it only on
documents approved for that provider. Grounding and reassessment use saved
results without a model call.

Use the reported document, revision, file and result IDs. These examples use
document 123, file 456 and extraction 321. Page numbers start at one.

```bash
php artisan documents:parse 123 --file=456
php artisan documents:ocr 123 --file=456 --pages=1,3 --force
php artisan pii:detect 123
php artisan pii:ground 123
php artisan pii:assess 123 --extraction=321
php artisan pipeline:run 123 --from=parse --to=assess
php artisan pipeline:run 123 --only=ocr,detect,assess
php artisan pipeline:status 123
php artisan pipeline:run 123 --resume
```

Parsing uses stored bytes. Reparse and run OCR on any missing pages before
repeating detection. The workflow shows required intermediate stages and
records attempts, elapsed time, token use and result IDs. Select history with
`--revision=ID` for private analysis or `--run=ID` to resume a particular run.
For workflows involving publication, repeat the authorized `--redaction=ID`
on resume. A forced rerun still checks authorization and evidence.

Prompt v4 asks the model to check every recipient, including individual
work addresses among shared inboxes. It excludes general mailboxes,
community aliases, office addresses and official document references
from personal identifiers. It distinguishes a person's capacity from their
role in the correspondence and asks for each spelling of a name, including
abbreviated Estonian case forms. Grounding checks the reported evidence
against the source text and validates personal codes.
The pipeline also checks page coverage and verifies redacted output before
publication. These checks cannot find every person the model missed.

Reviewers can correct a person's context and the document category in the
document's PII panel. The panel retains the model's answer and shows the
reviewer, time and reason for each active correction. Selecting the original
context or returning the category to the model's choice appends a clearing
entry to the history. Context changes recalculate the risk assessment
and proposed actions. Category changes affect filtering and the explanation
of legitimate interest. Neither action authorizes publication.

Context corrections carry forward within the same revision only when
exactly one person matches the recorded identity evidence. Unmatched
corrections require review. Category corrections apply to runs over the
same immutable content inventory and expire when that inventory changes.

For offline diagnostics, select the same detectors explicitly at both stages.
These commands make no model calls. Including either diagnostic detector,
even alongside `llm`, yields partial evidence that requires review and cannot
authorize assessment-based redaction. Default grounding uses only the
model's findings, even when saved diagnostics exist.

```bash
php artisan pii:detect 123 --detector=personal-code,contacts
php artisan pii:ground 123 --detector=personal-code,contacts
```

### Codex CLI driver

The default `AI_DRIVER=openai` keeps the existing API calls. To use
[non-interactive Codex](https://developers.openai.com/codex/noninteractive/)
for PII model calls and admin summaries, install the CLI on each host that
runs them. Use a dedicated service account and check `codex login status`
as that account. The implementation was tested with Codex CLI 0.180.0.
Set these values in the environment, refresh cached configuration if used
and restart queue workers.

```dotenv
AI_DRIVER=codex
CODEX_BINARY=codex
CODEX_MODEL=gpt-6-luna
CODEX_TIMEOUT=300
```

Use an absolute executable path if the service has a limited `PATH`.
Choose a model available to the CLI login. An explicit `PII_MODEL` takes
precedence over the driver model. The timeout is in seconds per call.
Leave room for setup and grounding within the 900-second extraction job.
The admin summary request is synchronous.

Each call runs `codex exec` in a private temporary directory with an
ephemeral session, a read-only sandbox and user configuration ignored.
The driver disables shell tools, web search, apps, plugins and subagents.
It passes document content over standard input and sends it to the model
under the CLI account. Use only a login approved to process that content.
The driver checks the schema and requires token counts from the completed
turn. An invalid reply or CLI failure cannot switch providers or silently
produce an empty result.

Changing the driver, model or extraction prompt invalidates cached model results.
The existing worker budget counts Codex input and output tokens including
the CLI's own context. Cached input tokens are already part of the input
count. For a one-off private check on a host without cached configuration,
replace 123 with a document ID approved for model processing.

```bash
AI_DRIVER=codex PII_MODEL=gpt-6-luna php artisan pipeline:run 123 --from=detect --to=assess
```

### Approval and publication

Preview the assessment's plan or supply manual strings directly. For sensitive
strings, use `--strings-stdin` with a protected file containing one value per
line to avoid shell history and process arguments. Repeat the same inputs with
the preview hash, reviewer identity and reason. This authorizes private work.
Publication is a separate command. Substitute the returned redaction ID for
789 below.

```bash
php artisan redaction:plan 123
php artisan redaction:plan 123 --strings-stdin < "$PRIVATE_STRINGS"
php artisan redaction:plan 123 --strings-stdin --authorize="$PLAN_HASH" \
    --actor="$REVIEWER" --reason="Approved review" < "$PRIVATE_STRINGS"
php artisan redaction:generate 789
php artisan redaction:verify 789
php artisan redaction:publish 789
php artisan documents:exposure 123
```

Generation and verification accept `--text` or `--file=456` and `--force`.
To retry a failed file, generate and verify just that file and publish again.
Publication requires verified text and an explicit result for every file.
An affected file with a recorded failure stays withheld. Missing verification
blocks publication. A changed revision, file list or assessment requires a
fresh preview. Only the active applied redaction can be reverted.

Native, mixed and scanned PDFs undergo text, fresh OCR, occurrence and saved
image checks. The planner counts each spelling separately on the embedded
text and OCR layer of each page, then adds the higher counts across pages.
A stronger count from the stored document text still applies. When the model
reports both full and abbreviated names, the preview can match a missing
abbreviated spelling using a verified surname variant for the same person.
This requires exact source matches and an unambiguous abbreviation.
Previously authorized plans retain their original targets and counts.
Generate and approve a fresh preview to apply the updated matching rules.

If pixel removal is uncertain the worker can rebuild the page
from sanitized pixels and verify it again. Review sensitive scans visually
because OCR can miss text. Office files go through LibreOffice, with spreadsheet
cells and properties sanitized before conversion. Mail and HTML are rendered
to sanitized PDFs. Affected signed originals are withheld and their children
are processed separately. Publication updates text, file links, signatures
and the search index together.

### Scheduled work and recovery

Run the scheduler every minute and keep queue workers running. Use
`php artisan pii:enqueue --dry-run` to see the next batch without changing
records or sending content. Check the registered jobs with
`php artisan schedule:list`.

| Command | Schedule | Work |
| --- | --- | --- |
| `pii:enqueue` | Every minute | Select eligible documents, recover pending jobs and catch up missing assessments. |
| `pipeline:coordinate` | Every minute | Discover previously failed files and dispatch up to 20 due checks, including retries. |
| `pipeline:recover` | Every 10 minutes | Retry outstanding purges, approved KEEP releases and restores. |
| `pipeline:notify` | Every 15 minutes | Email the administrator about unresolved or stalled tasks. |
| `pii:auto-redact` | Daily at 03:30 | Apply the standing policy to eligible published documents. |

**Analysis scope.** By default the scheduler selects visible documents with a
personal data restriction at the registry, confirmed pending takedowns and
privately staged replacements. It inspects PDFs and images page by page,
attempts OCR on missing pages, then runs detection, grounding and assessment.
A direct request involving a partially readable PDF can trigger a second
assessment after page repair. Initial public imports keep their existing
visibility. This workflow does not screen every new import before publication.

A positive `PII_SCAN_FROM_ID` also includes visible public documents with IDs
at or above that value. Setting it to 1 includes the entire eligible public
collection. This sends content to the configured model and can create a
large backlog. Leave it at 0 to keep the default scope. `PII_ENQUEUE_BATCH`
limits discovery to five documents per minute by default.

**Large documents.** PII detection splits text into prompts of at most
`PII_MAX_INPUT_CHARS` Unicode characters including headings. Defaults are
40,000 for Codex and 250,000 for the OpenAI API. Pieces of the same text
overlap by up to 128 characters to preserve names across boundaries.
Continuation prompts can include a short introduction from the same
file to help interpret roles. It counts toward the prompt limit and
stays outside the source ranges being extracted.
Set `PII_MAX_FILE_CHARS=0` to process entire files. Older installations
may still specify 400,000. A positive value cuts off body and page text
at that many characters per file and marks incomplete results `too_large`.

Each queued Codex job makes at most one new model call. The scheduler
resumes pending chunks on subsequent ticks. Completed responses retain
source offsets and remain reusable for the same content and configuration.
Only after all chunks finish does the pipeline merge findings, ground
them against the original text and assess the document. Manual
`pii:detect` and `pipeline:run` commands process all chunks in one invocation.

**Model usage.** `PII_DAILY_TOKEN_CAP` is a daily threshold shared by all
routine documents. It defaults to 2,000,000 input and output tokens.
The worker checks usage before each uncached model request. Set the
threshold to 0 to pause routine model calls. The last response
can take usage above the threshold because the provider reports tokens after
the call. Deferred jobs resume when budget is available, normally after
00:00 UTC. Completed chunks are reused. Admin and confirmed takedown
requests remain exempt from the worker budget.

**Publication.** The standing rule covers unreviewed HIGH and WARN assessments
after `COMPLIANCE_AUTO_REDACT_AFTER_DAYS` (default 7, set 0 to disable).
Staged replacements require a reviewer. Human decisions take precedence on
that revision. A permanent REMOVE requires explicit approval and retains a
tombstone. A failed file remains withheld while the worker retries just that
file under the existing decision. It verifies the new copy and checks that
the decision, original and file list still match. An intentional withholding
or a newer manual preview prevents automatic release.

The coordinator checks the page, file links and retired public keys after
publication, file recovery, restoration and removal. An accessible retired
key, pending purge or inconclusive probe needs follow-up. Configure the
Cloudflare purge credentials described above. For an immediate read-only
check, run `php artisan documents:exposure 123`.

**Recovery.** Coverage, assessment, failed-file and exposure checks retry
after 5 and 30 minutes. After three attempts they go to review. A queue
claim left unfinished for 70 minutes can be reclaimed. Unsupported input
and ambiguous evidence can require review immediately. Check the compliance
monitor at `/haldus/torustik` for status, attempts and document links.
Configure `ADMIN_EMAIL` and mail delivery for a digest of up to 50 issues
per run. The digest includes work requiring review and tasks stalled for
at least two hours. An unchanged issue is marked notified only after a
successful send. The monitor remains available without email.

After fixing the cause, run `php artisan pipeline:retry 42` with the task ID
shown in the monitor. This requeues an unresolved coverage, assessment,
file or exposure check and records the request. The worker revalidates the
inputs and authorization. Retry a failed extraction on its document page.
Storage operations have separate recovery records. Retry interrupted manual
publication with the same redaction ID and interrupted removal on the same
open review.

## Public access switch

A new deployment starts closed. Sign in at `/login` and use **Juurdepääs**
at `/haldus/juurdepaas`. Closing takes effect for guests, API requests and
direct file links. Opening requires entering `AVA` and exposes the public
bucket again. Signed-in accounts retain access according to their role. Load a
portal page after login to enable direct file links in the same browser.
JavaScript exchanges a 60-second grant for a Secure, HttpOnly cookie scoped
to the file host. The Laravel session cookie stays on the portal. The Worker
checks each read against the live session without extending it. For ordinary
readers, use the links from the document page. The Worker passes the file ID
and object key to Laravel to verify visibility and the current copy. Logout
and expiry revoke file access. Office files are downloaded locally while
closed because the external viewer has no portal session. The token-guarded
MCP endpoint and health check remain available. Background jobs are independent.

Keep the single production origin's `storage/app` persistent and outside
the public web root. The presence of `storage/app/portal-open` enables
public access. Removing it closes access, including during app recovery.
Do not add this marker to a build or restore it inadvertently from a backup.

Install `deploy/docreg-access.conf` inside the portal's Nginx server block,
adjust the absolute marker path if necessary, test the config and reload.
Keep both R2 buckets private, including their development URLs. The file
hostname belongs to the Worker in `deploy/file-worker`. Deploy from that
directory with Wrangler. The Worker reads only the EU adr-docs bucket.
Deploy the updated Worker alongside the app to enable reader downloads.
It requires an explicit file access response from the stateless Laravel `/_file-session`
endpoint or an explicit open response from Nginx at `/_file-access`.
Keep the session and cache server-side and shared across PHP requests,
and preserve the Authorization header to PHP. Never cache either hostname
ahead of the access checks.
Use `node --test deploy/file-worker/worker.test.mjs` and
`./vendor/bin/phpunit --filter 'UserRolesTest|PortalAccessTest|FileSessionTest|DocumentAdminPanelTest'` before deployment.
After cutover purge both hostnames, check a real cached URL with GET,
HEAD and a one-byte range, and confirm the public homepage gives the
notice while the admin control remains usable.
