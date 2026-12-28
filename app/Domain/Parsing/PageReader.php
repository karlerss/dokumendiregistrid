<?php

namespace App\Domain\Parsing;

interface PageReader
{
    /**
     * Native inspection never starts OCR. Passing languages explicitly requests OCR.
     * @param list<int> $pages One-based, empty selects all.
     * @return array{count:int,pages:array<int,array{text:string,status:string,words:array}>}
     */
    public function read(string $path, array $pages = [], array $languages = []): array;
}
