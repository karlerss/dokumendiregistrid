<?php

namespace App\Domain\Documents;

interface ObjectStore
{
    public function write(string $key, string $bytes, bool $private): void;
    public function delete(string $key, bool $private): void;
}
