<?php

declare(strict_types=1);

namespace YorvoID\Delegation;

use YorvoID\Core\Principal\Event\PrincipalStatusChanging;
use YorvoID\Core\Principal\PrincipalStatus;
use YorvoID\Delegation\Change\RevokeDelegationsOf;

/**
 * Revokes every active delegation issued by or to a principal that's being deleted, in the deletion's
 * transaction, with the reason "principal_deleted". A chain through a deleted principal fails at its
 * next use anyway: this keeps the records true, and declares what the deletion takes from delegates.
 *
 * On the deletion's permit: revoking is what DeletePrincipal causes (RevokeDelegationsOf), and only about
 * the principal it deletes.
 *
 * @api
 *
 * @experimental
 */
final readonly class RevokeDelegationsOfDeletedPrincipals
{
    public const string WHY = 'principal_deleted';

    public function __construct(
        private Delegations $delegations,
    ) {
    }

    public function __invoke(PrincipalStatusChanging $event): void
    {
        if (PrincipalStatus::Deleted === $event->after->status) {
            $event->permit->cause($this->delegations->revokeAllOf(...), new RevokeDelegationsOf($event->after->realm, $event->after->id, self::WHY), $event->origin);
        }
    }
}
