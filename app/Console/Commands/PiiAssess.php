<?php

namespace App\Console\Commands;

class PiiAssess extends PiiDetect
{
    protected $signature = 'pii:assess {document} {--revision=} {--extraction=}';
    protected $description = 'Apply current risk rules and overrides to a grounded extraction without model calls';
}
