<?php

namespace App\Lib\LLM;

/** A billable request can still return unusable output. Never log the body. */
final class InvalidModelResponse extends \RuntimeException
{
    public function __construct(public readonly int $inputTokens, public readonly int $outputTokens)
    {
        parent::__construct('The model returned an invalid response.');
    }
}
