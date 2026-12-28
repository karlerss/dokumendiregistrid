# Modular document processing and redaction

**Status** — Backend implemented following the review of commit `e48e2ef` in
[PR #3](https://github.com/karlerss/dokumendiregistrid/pull/3). See the [operator guide](README.md#document-processing-and-personal-data)
for deployment, commands and recovery. UI work is out of scope.

The goal is to run any stage independently against known inputs, inspect its
result and reuse it in a larger workflow. An operator should be able to OCR one
attachment, reassess existing findings without a model call, or verify a PDF
again without changing what visitors can download.

Keep the application in Laravel with SQLite and the existing queue infrastructure.
Build on [the original PII plan](pii_plan.md) and [the registry recheck
plan](recheck_plan.md). This proposal adds manual Artisan entry points and
accounts for the scheduled redaction policy now present in the application.

## 1. Fix publication and decision bugs first

The following cases were reproduced with isolated data. Turn each into a
regression test before changing the implementation.

| Observed behaviour | Required behaviour |
| --- | --- |
| Reverting a failed follow-up redaction restored an earlier private original while the first redaction remained active. | Only the active, applied publication can be reverted. A failed, pending, superseded or already reverted attempt cannot move files. Recheck this in the worker. |
| After a reviewer chose KEEP, the scheduled HIGH/WARN policy changed the decision to REDACT. | A human decision takes precedence for that revision. Recheck eligibility at execution time. A new review must explicitly supersede the decision. |
| A private email removed from the document appeared in the public legitimate-interest assessment. | Apply the authorized replacements to all public text, including generated explanations. Verify the result before exposing it. Omit an explanation that fails verification. |
| Replacing a file published the new original while the previous redaction and assessment remained active. | Stage replacements and refetches privately. Keep the existing verified publication until the replacement revision is authorized and verified. |
| A file added after planning defaulted to KEEP. Execution reported success with the new original still public. | Bind plans to the exact revision and complete file list. Reject stale or incomplete plans before applying any changes. |
| A match found only in a signature left the original signed container available. | Associate signature findings with their owning container. Withhold an affected signed original and process its children independently. |

Relevant code includes [file replacement](app/Models/File.php),
[refetching](app/Models/Document.php), [policy selection](app/Lib/Compliance/AutoRedaction.php),
[decision recording](app/Lib/Compliance/Decider.php), [public assessments](app/Lib/Pii/LegitimateInterest.php),
[planning](app/Lib/Pii/RedactionPlanner.php) and [execution and revert](app/Lib/Pii/Redactor.php).

### Parsing and detection

- [Parsers](app/Lib/Parser) currently write database rows and upload originals.
  Return an attachment tree with signatures, text, HTML and diagnostics. Let a
  separate action persist it. Stage the complete tree before replacing anything.
  Reparse stored bytes directly, including private originals, without refetching.
- [PromptBuilder](app/Lib/Pii/PromptBuilder.php) drops bodies shorter than 50
  characters. A readable scan containing only a name became `needs_ocr`. Adding
  a longer attachment cleared that status while the name stayed out of the
  prompt. Include all usable text and track coverage per file and page. Record
  empty, unsupported, failed, fallback and OCR-required outcomes separately.
- A 350,000-character attachment produced a 350,261-character prompt with a
  configured limit of 250,000. Split within files, budget for metadata and
  headings, and retain source offsets. Report incomplete coverage explicitly.
- [Extractor](app/Lib/Pii/Extractor.php) combines selection, model requests,
  merging, grounding, personal-code detection and persistence. Use the model
  alone for routine detection. Keep offline diagnostics opt-in and separate
  from model assessments. Save each chunk response and its usage so a later
  failure can be retried without repeating successful calls.
- Give detection and planning the same inventory of content. Include filenames,
  signatures, message headers, HTML, Office comments and metadata currently
  read separately by [OriginalText](app/Lib/Pii/OriginalText.php). Distinguish
  an unreadable source from a source containing no matches. Keep provenance when
  merging subjects and flag ambiguous identities for review.

### Assessment and decisions

- [The scheduler](app/Console/Commands/PiiEnqueue.php) selects unassessed
  extractions but dispatches document IDs. With two usable extractions, the
  worker repeatedly assessed the newer one and left the older one pending.
  Pass the selected extraction ID through to [Assessor](app/Lib/Pii/Assessor.php).
  Explicitly mark obsolete work as superseded when appropriate.
- Retrying extraction can recreate subjects while cached assessment actions
  still reference the old subject IDs. Preserve completed results. Store
  overrides separately, link them to evidence, and require review when they
  cannot be matched unambiguously to a new result.
- Use one resolver for the current revision, findings, overrides, assessment
  and active decision across scheduled jobs, batches, takedowns, MCP and admin
  actions. Guard against stale rules and partial evidence. A recommendation,
  an authorized decision and its execution outcome are separate records.

### Redaction and verification

- [The PDF worker](app/Lib/Pii/bin/redact_pdf.py) requests pixel removal and
  the normal integration test checks the underlying raster. In a fault
  injection test, an applied black overlay with the original raster intact
  still passed the runtime verifier. Retain the target regions and independently
  inspect the saved image data. If removal cannot be established, rebuild the
  affected page from sanitized pixels and verify the resulting PDF again.
- Treat scanned, mixed and native PDFs alike. Attempt redaction for every
  affected PDF. Check page integrity, embedded text, fresh OCR, expected
  occurrences and underlying pixels. **Withhold an affected PDF only when
  verification fails or cannot finish.** Retry that file independently.
  OCR provenance alone never requires withholding.
- Use a shared matching specification and test corpus for PHP and Python,
  covering Unicode, boundaries, inflections, whitespace, split markup and
  repeated occurrences. Preserve format-specific checks for spreadsheets,
  rendered mail and Office conversions.
- Database rollback cannot undo R2 operations. Record private copy, public
  deletion, CDN purge, promotion and restoration separately. Retry interrupted
  transitions. [Exposure checks](app/Lib/Compliance/ExposureChecker.php) must
  probe old public keys even when the database marks the original withheld.
  A failed purge or inconclusive probe needs follow-up.

## 2. Domain boundaries

Use small application actions with explicit input and output types. Jobs,
commands and existing entry points call the same actions. A workflow chooses
which actions run together. An individual action never silently starts the
next stage.

| Domain | Responsibilities |
| --- | --- |
| Documents | Acquire originals, assign revisions, retain attachment relationships and signatures |
| Parsing | Select parsers, run OCR, normalize content and describe coverage |
| Detection | Run detectors, merge candidates and ground occurrences in source content |
| Assessment | Apply versioned rules and overrides, produce risk and legitimate-interest assessments |
| Decisions | Evaluate standing policy, record human decisions and authorize exact plans |
| Redaction | Build plans, generate private candidates and independently verify them |
| Publication | Manage public text, search, files, CDN, exposure checks, restoration and removal |

Place domain logic under `app/Domain`, orchestration and callable actions under
`app/Application`, and external adapters under `app/Infrastructure`. Keep Docling,
Tesseract, PyMuPDF, LibreOffice, OpenAI and R2 behind interfaces. Reuse existing
implementations such as `Rules`, `Grounding`, `PersonalCode`, `AiProvider` and
`SpreadsheetRedactor` as each boundary is introduced.

## 3. Executable stages

| Action | Explicit input | Result |
| --- | --- | --- |
| `ParseFile` | Original file version | Content, attachments, signatures and parser diagnostics |
| `RunOcr` | File version and selected pages | Text, coordinates, language, confidence where available |
| `BuildDocumentContent` | Revision, parse results and metadata | Versioned inventory of searchable content and omissions |
| `DetectPersonalCodes`, `DetectContacts`, `DetectWithLlm` | Content version and detector configuration | Independent findings with source references |
| `MergeFindings`, `GroundFindings` | Detector results and content version | Subjects, verified occurrences and unresolved candidates |
| `AssessRisk` | Grounded findings, overrides and rules version | Risk band, reasons and proposed subject actions |
| `EvaluatePolicy` | Assessment and prior decisions | Eligibility and proposed action |
| `BuildRedactionPlan` | Revision and assessment or reviewer-supplied strings | Immutable replacements, file actions and expected occurrences |
| `RecordDecision` | Revision, actor, reason, authority and plan ID when applicable | Recorded KEEP, REDACT or REMOVE decision |
| `RedactText`, `RedactFile` | Authorized plan and original content | Private candidate text or file |
| `VerifyRedaction` | Candidate, source evidence and expected removals | Per-file or text verification report |
| `PublishRedaction` | Active decision and verified results | Published revision with explicit per-file outcomes |
| `VerifyExposure` | Current and previous public keys | Confirmed exposure or outstanding cleanup |
| `RevertRedaction` | Active publication and authorized actor | Restored revision and audit record |

Manual strings can go directly to planning without a model call. KEEP requires
no generation and releases a verified staged replacement automatically.
A successful reviewer KEEP or REDACT also unhides a document refetched from
a public registry recheck if the source remains public. REMOVE follows its own irreversible, explicitly authorized
workflow. Prepare a preview before authorizing a redaction and bind the decision
to that exact plan. Reject it if the revision or affected file set changes.

## 4. Proposed Artisan commands

These examples illustrate the intended interface. The first group targets
document 123 and attachment 456. The second uses authorized redaction 789.

```bash
php artisan documents:parse 123
php artisan documents:ocr 123 --file=456 --force
php artisan pii:detect 123 --detector=llm
php artisan pii:ground 123
php artisan pii:assess 123
php artisan redaction:plan 123

php artisan redaction:generate 789 --file=456
php artisan redaction:verify 789 --file=456
php artisan redaction:publish 789
php artisan documents:exposure 123
```

Compose stages or resume an interrupted run through the same actions.

```bash
php artisan pipeline:run 123 --from=parse --to=assess
php artisan pipeline:run 123 --only=ocr,detect,assess
php artisan pipeline:run 123 --resume
php artisan pipeline:status 123
```

Resolve and display exact input IDs at the start. Reuse valid prerequisites,
show any required intermediate steps, and stop if a prerequisite is missing
or stale. Allow operators to select an explicit historical result for analysis.
Keep historical runs private. A forced rerun never bypasses authorization,
verification or the check for an active revision.

## 5. Persistence and invalidation

Separate original content, processing results and published content.
`files.contents` currently serves as both extracted text and public text.
Keep the existing public fields as a compatibility layer during migration.

| Proposed table | Purpose |
| --- | --- |
| `document_revisions` | Immutable metadata, file membership, parent relationships and original content hashes |
| `file_parse_results` | Parser and OCR versions, options, text, HTML, provenance, coverage and diagnostics |
| `pipeline_runs` | Requested workflow, actor, pinned inputs and overall state |
| `pipeline_steps` | Attempts, input and output references, status, duration, token usage and errors |
| `pii_findings` | Detector, source file, page or field, offsets or region, evidence and confidence |
| `redaction_files` | Per-file action, private candidate, original location and publication state |
| `redaction_verifications` | Candidate hash, verifier version, checks, outcome and failure reasons |

Extend the existing extraction, assessment, review and redaction records to
reference these results. Keep sensitive artifacts private, avoid raw personal
data in operational logs and include new records and stored objects in
permanent removal. Preserve the tombstone that prevents re-ingestion.

| Change | Work to repeat |
| --- | --- |
| File replaced or refetched | Create a revision, parse changed files and refresh dependent results |
| OCR engine or language settings changed | OCR affected pages and refresh dependent content and findings |
| Model prompt changed | Model detection, merging, grounding and assessment |
| Risk rules or manual overrides changed | Assessment and proposed plan |
| Redaction implementation changed | Generate and verify affected candidates |
| Verifier changed | Verify existing candidates again |

Invalidate dependent proposals without silently changing a live publication.
Backfill existing revisions from trusted originals and before-snapshots. Flag
ambiguous provenance for review. Never treat previously redacted public text
as a new original.

## 6. Queue and recovery

- The database queue defaults to a 90-second reservation while jobs allow
  900–3,600 seconds. Set the reservation above the longest eligible job timeout
  on each connection. Separate expensive parsing, model, redaction and
  publication workloads as capacity requires.
- Claim work atomically. Use a unique key incorporating the stage, input
  revision, dependencies, configuration and implementation version. Serialize
  publication, replacement, removal and revert per document.
- Record each attempt and charge token usage per model request. Resume failed
  stages without overwriting successful evidence or repeating completed work.
- Commit the decision and dispatch intent together. Dispatch after commit and
  recover missed work from persistent state. Link failures to the originating
  review item. Distinguish requested, running, verified, published and failed
  outcomes in the audit record.

## 7. Implementation order and acceptance criteria

1. **Contain publication risks.** Add the regression cases in section 1 and
   fix them against the current code. Test interruption during storage moves,
   failed purges, concurrent operations and stale queued work.
2. **Introduce revisions and processing history.** Backfill without changing
   public data. Prove that a changed file invalidates an old plan and that
   repeated work cannot create duplicate publications.
3. **Separate parsing and OCR.** Reparse one stored file without a registry
   download or public write. Test short scans, mixed pages, nested mail, signed
   containers and unavailable converters.
4. **Separate detection and assessment.** Verify model-only detection
   and test offline diagnostics separately. Replay stored model responses,
   preserve overrides and reassess an extraction without model calls.
5. **Unify decisions.** Route scheduled, batch, MCP, takedown and manual
   requests through the same eligibility and authorization checks. Confirm
   that a human KEEP survives the scheduled run for that revision.
6. **Separate generation, verification and publication.** Retry one failed
   file, reject a retained raster beneath an overlay and verify old public
   URLs after promotion or restoration.
7. **Complete workflow composition.** Add each stage's Artisan command as it
   lands. Test ranges, selected stages, resume and status across the full
   pipeline. Leave UI changes for a separate phase.

The review baseline was 136 focused PHP tests with 1,187 assertions and five
PDF integration tests passing. The isolated reproductions above identify gaps
to add to the permanent test suite.
