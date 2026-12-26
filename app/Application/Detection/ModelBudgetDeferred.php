<?php

namespace App\Application\Detection;

/** The next worker request must wait for another request to finish or a new UTC day. */
final class ModelBudgetDeferred extends \RuntimeException
{
}
