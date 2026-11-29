<?php

declare(strict_types=1);

namespace YorvoID\Core\Authorization;

/**
 * A rule that refuses a request when its condition holds, whatever permits it; when its condition is
 * unknown, the decision is Indeterminate.
 *
 * @api
 */
interface ForbidElement extends PolicyElement
{
}
