<?php

namespace Rushing\LaravelDataSchemas\Tests\Fixtures;

use Rushing\LaravelDataSchemas\Attributes\ArrayItems;
use Rushing\LaravelDataSchemas\Attributes\Description;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

class PairingSuggestionData extends Data
{
    /**
     * @param  list<PairingNoteData>  $notes
     * @param  list<string>  $tags
     */
    public function __construct(
        #[Description('A short headline for the pairing.')]
        public string $headline,

        public StatusEnum $status,

        #[DataCollectionOf(PairingNoteData::class)]
        public array $notes,

        #[ArrayItems('string')]
        public array $tags,

        public ?UserData $author,

        public string|Optional|null $subtitle,
    ) {}
}
