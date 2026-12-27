<?php

namespace App\Console\Commands;

class PiiGround extends PiiDetect
{
    protected $signature = 'pii:ground {document} {--revision=} {--detector= : Comma-separated detectors, defaults to saved llm results}';
    protected $description = 'Merge and ground saved findings against a private revision';
}
