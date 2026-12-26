<?php

namespace App\Console\Commands;

class PiiGround extends PiiDetect
{
    protected $signature = 'pii:ground {document} {--revision=} {--detector= : Comma-separated detectors, defaults to available results}';
    protected $description = 'Merge and ground saved findings against a private revision';
}
