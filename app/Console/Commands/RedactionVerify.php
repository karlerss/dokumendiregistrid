<?php

namespace App\Console\Commands;

class RedactionVerify extends RedactionGenerate
{
    protected $signature = 'redaction:verify {redaction} {--file=} {--text} {--force : Recheck even a previously verified candidate}';

    protected $description = 'Independently verify existing candidates without publishing them';
}
