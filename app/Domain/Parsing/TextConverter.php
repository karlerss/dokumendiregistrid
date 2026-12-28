<?php

namespace App\Domain\Parsing;

interface TextConverter
{
    /** @return array{contents:string,html:?string,ocr:bool,confidence:?float}|null */
    public function docling(string $path, ?string $body = null): ?array;

    public function office(string $path): ?string;
}
