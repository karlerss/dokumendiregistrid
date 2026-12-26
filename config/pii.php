<?php

/*
 * PII detection, assessment and redaction pipeline. See pii_plan.md.
 *
 * Detection and assessment are private. Publication requires an authorized
 * decision and verified results. See config/compliance.php for standing policy.
 */
$driver = env('AI_DRIVER', 'openai');

return [

    // Choose the model transport explicitly. Never fall back to another provider on failure.
    'driver' => $driver,

    // Model used for extraction. Any model that supports strict JSON schema output.
    'model' => env('PII_MODEL', $driver === 'codex'
        ? env('CODEX_MODEL', 'gpt-6.3-astra')
        : env('OPENAI_MODEL', 'gpt-5.4')),

    // Character budget per user prompt, including metadata and headings.
    'max_input_chars' => (int)env('PII_MAX_INPUT_CHARS', 250000),

    // A single file larger than this is truncated (its tail is dropped) and
    // the extraction is marked too_large.
    'max_file_chars' => (int)env('PII_MAX_FILE_CHARS', 400000),

    // Tokens (input + output) the automatic selection may spend per UTC day.
    // Admin-requested extractions are not counted against it. ~100 documents.
    'daily_token_cap' => (int)env('PII_DAILY_TOKEN_CAP', 2000000),

    // Optionally include all visible public imports starting at this document ID.
    'scan_from_id' => (int)env('PII_SCAN_FROM_ID', 0),

    // Automatic extractions dispatched per pii:enqueue run (once a minute).
    'enqueue_batch' => (int)env('PII_ENQUEUE_BATCH', 5),

    // Pending extraction rows older than this are re-dispatched (lost job).
    'requeue_after_minutes' => (int)env('PII_REQUEUE_AFTER_MINUTES', 30),

    // Python interpreter and PDF redaction script.
    'python' => env('PII_PYTHON', 'python3'),
    'soffice' => env('PII_SOFFICE', 'soffice'),

    // Disk names.
    'public_disk' => 'r2',
    'private_disk' => 'r2_private',
];
