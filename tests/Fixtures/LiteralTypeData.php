<?php

namespace Schemastud\DataSchemas\Tests\Fixtures;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Optional;

class LiteralTypeData extends Data
{
    public function __construct(
        public false $off,
        public true $on,
        public string|false|null $sentinel,
        public string|false $sentinelRequired,
        public ?false $offOrNull,
        public false|Optional $offOptional,
        public bool $flag,
        public mixed $anything,
    ) {}
}

class LiteralItemData extends Data
{
    public function __construct(public string $name) {}
}

class LiteralCollectionData extends Data
{
    public function __construct(
        #[DataCollectionOf(LiteralItemData::class)]
        public DataCollection|false $items,
        #[DataCollectionOf(LiteralItemData::class)]
        public DataCollection|false|null $itemsOrNull,
    ) {}
}
