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
        ? env('CODEX_MODEL', 'gpt-6-luna')
        : env('OPENAI_MODEL', 'gpt-5.4')),

    // Character budget per user prompt, including metadata and headings.
    'max_input_chars' => (int)env('PII_MAX_INPUT_CHARS', $driver === 'codex' ? 40000 : 250000),

    // Zero splits the whole file. An explicit positive cutoff requires review.
    'max_file_chars' => (int)env('PII_MAX_FILE_CHARS', 0),

    // Pause before a new worker call once reported UTC-day usage reaches this threshold.
    'daily_token_cap' => (int)env('PII_DAILY_TOKEN_CAP', 2000000),

    // Optionally include all visible public imports starting at this document ID.
    'scan_from_id' => (int)env('PII_SCAN_FROM_ID', 0),

    // Automatic extractions dispatched per pii:enqueue run (once a minute).
    'enqueue_batch' => (int)env('PII_ENQUEUE_BATCH', 5),

    // Pending extraction rows older than this are re-dispatched (lost job).
    'requeue_after_minutes' => (int)env('PII_REQUEUE_AFTER_MINUTES', 30),

    // Python interpreter and PDF redaction script.
    'python' => env('PII_PYTHON', 'python3'),
    // Keep saved parser evidence valid when moving an identical Python environment.
    'python_identity' => env('PII_PYTHON_IDENTITY'),
    'soffice' => env('PII_SOFFICE', 'soffice'),

    // Opt in only on the isolated local review site with private local storage.
    'review_originals' => env('DOCS_DEV_REVIEW_ORIGINALS', false),
    'local_publication' => env('DOCS_DEV_LOCAL_PUBLICATION', false),

    // Disk names.
    'public_disk' => 'r2',
    'private_disk' => 'r2_private',
];
