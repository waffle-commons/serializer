<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Serializer\Fixture\Mixed;

use Waffle\Commons\Contracts\Attribute\Dto;

/**
 * PHP accepts #[Dto] on an enum: neither serializer path treats it as a DTO.
 */
#[Dto]
enum Kind: string
{
    case Book = 'book';
}
