<?php

declare(strict_types=1);

namespace YorvoID\Core\Authorization;

/**
 * Why a decision couldn't be made: every Indeterminate carries one or more. New cases can come
 * in a minor release, so a match of yours on them needs a default arm.
 *
 * @api
 */
enum IndeterminateReason: string
{
    /** A store couldn't be reached: connection refused or lost, a timeout, a failover in progress */
    case StoreUnreachable = 'store_unreachable';

    /** A forbid that matches couldn't be evaluated, so it can't be ruled out */
    case UnknownForbid = 'unknown_forbid';

    /** A signature the decision depends on couldn't be verified */
    case UnverifiableSignature = 'unverifiable_signature';

    /** A record the decision needs is missing, or a policy has nothing to decide with */
    case MissingData = 'missing_data';

    /** Records the decision depends on contradict each other */
    case ConflictingRecords = 'conflicting_records';

    /** A policy element or check failed with an error */
    case EvaluationError = 'evaluation_error';

    /** The decision would have permitted, but its record couldn't be written, and it mustn't permit without one */
    case AuditUnavailable = 'audit_unavailable';

    /** The actor is of a kind nothing proves (ProvesActors), so it can't be taken at its word */
    case UnprovenActor = 'unproven_actor';
}
