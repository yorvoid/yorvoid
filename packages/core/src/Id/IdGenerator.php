<?php

declare(strict_types=1);

namespace YorvoID\Core\Id;

/**
 * Creates the IDs of YorvoID's records. The default creates UUIDv7 from the clock; tests and
 * scenario fixtures replace it to make IDs reproducible.
 *
 * @api
 */
interface IdGenerator
{
    public function next(): Id;
}
