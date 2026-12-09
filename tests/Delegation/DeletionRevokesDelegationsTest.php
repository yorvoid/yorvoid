<?php

declare(strict_types=1);

namespace YorvoID\Tests\Delegation;

use PHPUnit\Framework\Attributes\DataProvider;
use YorvoID\Core\Authorization\Selector\Selector;
use YorvoID\Core\Event\Origin;
use YorvoID\Core\Event\OriginKind;
use YorvoID\Core\Exception\IntegratorError;
use YorvoID\Core\Log\LogEntry;
use YorvoID\Core\Operation\Event\OperationRan;
use YorvoID\Core\Operation\OperationCancelled;
use YorvoID\Core\Principal\CreatePrincipal;
use YorvoID\Core\Principal\DeletePrincipal;
use YorvoID\Core\Principal\Event\PrincipalStatusChanging;
use YorvoID\Core\Principal\Principal;
use YorvoID\Core\Principal\PrincipalId;
use YorvoID\Core\Principal\PrincipalKind;
use YorvoID\Core\Principal\PrincipalStatus;
use YorvoID\Core\Principal\SuspendPrincipal;
use YorvoID\Delegation\Change\IssueDelegation;
use YorvoID\Delegation\Delegation;
use YorvoID\Delegation\DelegationStatus;
use YorvoID\Delegation\RevokeDelegationsOfDeletedPrincipals;
use YorvoID\Testing\Ids;
use YorvoID\Tests\Policy\Fixtures\PolicyWorld;
use YorvoID\Tests\Support\DatabaseTestCase;
use YorvoID\Tests\Support\Permits;
use YorvoID\Tests\Support\TestPrincipal;

/**
 * Deleting a principal revokes every delegation issued by or to it, in the deletion's transaction and on
 * its permit: the records say what the chains through it already do at use.
 */
final class DeletionRevokesDelegationsTest extends DatabaseTestCase
{
    private const string EXPIRES = '2026-11-14 20:00:00';

    #[DataProvider('implementations')]
    public function testDeletingAPrincipalRevokesWhatWasGivenToAndByThem(string $implementation): void
    {
        $world = $this->world($implementation);
        [$bea, $given, $passedOn, $other] = $this->delegations($world);
        $world->asOperator(new DeletePrincipal($world->realm, self::id($bea)));

        foreach (['given to them' => $given, 'passed on by them' => $passedOn] as $case => $delegation) {
            $revoked = $world->delegationStore?->get($world->realm, $delegation->id);
            self::assertSame([DelegationStatus::Revoked, RevokeDelegationsOfDeletedPrincipals::WHY, null], [$revoked?->status, $revoked?->revokedWhy, $revoked?->revokedBy], $case.': by the operator who deleted them.');
        }

        self::assertTrue($world->delegationStore?->get($world->realm, $other->id)?->isActive(), 'Another delegation of their delegator stays.');

        if ('memory' === $implementation) {
            self::assertSame(2, self::logged($world, 'yorvoid.delegation.revoke_all')[0]->details['revoked'] ?? null);
        }

        $ran = array_values(array_filter($world->events->of(OperationRan::class), static fn (OperationRan $event): bool => 'yorvoid.delegation.revoke_all' === $event->operation));
        $deleted = array_values(array_filter($world->events->of(OperationRan::class), static fn (OperationRan $event): bool => 'yorvoid.principal.delete' === $event->operation));
        self::assertCount(1, $ran, 'One consequence.');
        self::assertCount(1, $deleted);
        self::assertSame($deleted[0]->decisionId, $ran[0]->parent, 'Under the deletion.');
        self::assertEquals(self::id($bea), $ran[0]->about);
    }

    #[DataProvider('implementations')]
    public function testAnAdministratorsDeletionRevokesAsThem(string $implementation): void
    {
        $world = $this->world($implementation);
        [$bea, $given] = $this->delegations($world);
        $admin = $world->principal('admin');

        $world->as($admin, new DeletePrincipal($world->realm, self::id($bea)));

        self::assertEquals(self::id($admin), $world->delegationStore?->get($world->realm, $given->id)?->revokedBy);
    }

    #[DataProvider('implementations')]
    public function testDeletingAnAgentRevokesWhatItWasGiven(string $implementation): void
    {
        $world = $this->world($implementation);
        [, , $passedOn, $other] = $this->delegations($world);

        $world->asOperator(new DeletePrincipal($world->realm, $other->delegate));

        self::assertSame(DelegationStatus::Revoked, $world->delegationStore?->get($world->realm, $other->id)?->status);
        self::assertTrue($world->delegationStore->get($world->realm, $passedOn->id)?->isActive(), 'Another agent\'s stays.');
    }

    /**
     * Suspending keeps them: the chain fails while the principal is suspended, and holds again after.
     */
    #[DataProvider('implementations')]
    public function testSuspendingRevokesNothing(string $implementation): void
    {
        $world = $this->world($implementation);
        [$bea, $given, $passedOn] = $this->delegations($world);

        $world->asOperator(new SuspendPrincipal($world->realm, self::id($bea)));

        foreach ([$given, $passedOn] as $delegation) {
            self::assertTrue($world->delegationStore?->get($world->realm, $delegation->id)?->isActive());
        }

        self::assertSame([], 'memory' === $implementation ? self::logged($world, 'yorvoid.delegation.revoke_all') : []);
    }

    /**
     * A deletion vetoed after the revocation ran rolls it back with everything else.
     */
    #[DataProvider('implementations')]
    public function testAVetoedDeletionRevokesNothing(string $implementation): void
    {
        $world = $this->world($implementation);
        [$bea, $given, $passedOn] = $this->delegations($world);
        $world->principalEvents->listen(PrincipalStatusChanging::class, static fn (PrincipalStatusChanging $event) => $event->cancel('kept for the audit'));
        $before = $world->delegationStore?->version($world->realm);

        try {
            $world->asOperator(new DeletePrincipal($world->realm, self::id($bea)));
            self::fail('Deleted.');
        } catch (OperationCancelled) {
        }

        foreach ([$given, $passedOn] as $delegation) {
            self::assertTrue($world->delegationStore?->get($world->realm, $delegation->id)?->isActive());
        }

        self::assertSame($before, $world->delegationStore?->version($world->realm));
        self::assertSame([], array_filter($world->events->of(OperationRan::class), static fn (OperationRan $event): bool => 'yorvoid.delegation.revoke_all' === $event->operation));
    }

    /**
     * Only on the deletion's permit, and only about the principal it deletes: an event made up to name
     * another principal revokes nothing of theirs.
     */
    public function testAnEventNamingAnotherPrincipalIsRefused(): void
    {
        $world = new PolicyWorld(delegations: true);
        [$bea, $given] = $this->delegations($world);
        $permit = Permits::for($command = new DeletePrincipal($world->realm, new PrincipalId(Ids::next())));
        $permit->use($command);
        $principal = $world->principalStore->get($world->realm, self::id($bea));
        \assert($principal instanceof Principal);
        $deleted = new Principal($principal->id, $principal->realm, $principal->kind, PrincipalStatus::Deleted, $principal->createdAt, $principal->updatedAt, $principal->statusChangedAt);

        try {
            $world->principalEvents->dispatch(new PrincipalStatusChanging($principal, $deleted, new Origin(OriginKind::Web), null, $permit));
            self::fail('Revoked another principal\'s.');
        } catch (IntegratorError $error) {
            self::assertStringContainsString('about another principal', $error->getMessage());
        }

        self::assertTrue($world->delegationStore?->get($world->realm, $given->id)?->isActive());
    }

    private function world(string $implementation): PolicyWorld
    {
        return new PolicyWorld(stack: 'memory' === $implementation ? null : $this->stack($implementation), delegations: true);
    }

    /**
     * Ana gives Bea publishing, which Bea passes on to an agent; Ana gives another agent the same.
     *
     * @return array{TestPrincipal, Delegation, Delegation, Delegation}
     */
    private function delegations(PolicyWorld $world): array
    {
        $ana = $world->principal('editor');
        $bea = $world->principal();
        [$bot, $other] = [$this->agent($world, $ana), $this->agent($world, $ana)];
        $given = $world->as($ana, new IssueDelegation($world->realm, self::id($bea), ['acme.pages.publish'], new Selector('page'), new \DateTimeImmutable(self::EXPIRES), redelegable: ['acme.pages.publish'], depth: 1));
        $passedOn = $world->as($bea, new IssueDelegation($world->realm, self::id($bot), ['acme.pages.publish'], new Selector('page'), new \DateTimeImmutable('2026-11-10 20:00:00'), parent: $given->id));
        $direct = $world->as($ana, new IssueDelegation($world->realm, self::id($other), ['acme.pages.publish'], new Selector('page'), new \DateTimeImmutable(self::EXPIRES)));

        return [$bea, $given, $passedOn, $direct];
    }

    private function agent(PolicyWorld $world, TestPrincipal $owner): TestPrincipal
    {
        return new TestPrincipal($world->realm, $world->asOperator(new CreatePrincipal($world->realm, PrincipalKind::Agent, owner: self::id($owner)))->id);
    }

    /**
     * What the in-memory log holds.
     *
     * @return list<LogEntry>
     */
    private static function logged(PolicyWorld $world, string $event): array
    {
        return array_values(array_filter(iterator_to_array($world->memory->log->entries($world->realm, 1), false), static fn (LogEntry $entry): bool => $event === $entry->action));
    }

    private static function id(TestPrincipal $principal): PrincipalId
    {
        $id = $principal->principalId;
        \assert(null !== $id);

        return $id;
    }
}
