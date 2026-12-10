<?php

namespace Schemastud\DataSchemas\Tests\Fixtures;

use Schemastud\DataSchemas\Attributes\Description;
use Spatie\LaravelData\Data;

class PairingNoteData extends Data
{
    public function __construct(
        #[Description('One sentence on why the pairing works.')]
        public string $body,

        public ?StatusEnum $status,
    ) {}
}
