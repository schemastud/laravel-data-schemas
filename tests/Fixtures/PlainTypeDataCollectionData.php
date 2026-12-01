<?php

namespace Schemastud\DataSchemas\Tests\Fixtures;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

class PlainTypeDataCollectionData extends Data
{
    public function __construct(
        #[DataCollectionOf(LiteralItemData::class)]
        public DataCollection|string $itemsOrString,
        #[DataCollectionOf(LiteralItemData::class)]
        public DataCollection|string|null $itemsOrNullableString,
        #[DataCollectionOf(LiteralItemData::class)]
        public DataCollection|int $itemsOrInt,
    ) {}
}
