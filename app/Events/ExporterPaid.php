<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class ExporterPaid implements ShouldDispatchAfterCommit
{
    public function __construct(public string $paymentId, public int $dealId) {}
}
