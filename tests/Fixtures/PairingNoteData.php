<?php

namespace Rushing\LaravelDataSchemas\Tests\Fixtures;

use Rushing\LaravelDataSchemas\Attributes\Description;
use Spatie\LaravelData\Data;

class PairingNoteData extends Data
{
    public function __construct(
        #[Description('One sentence on why the pairing works.')]
        public string $body,

        public ?StatusEnum $status,
    ) {}
}
