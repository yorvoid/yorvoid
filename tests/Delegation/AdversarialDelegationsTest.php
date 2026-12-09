<?php

declare(strict_types=1);

namespace YorvoID\Tests\Delegation;

use PHPUnit\Framework\Attributes\DataProvider;
use YorvoID\Core\Authorization\ResourceRef;
use YorvoID\Core\Authorization\Selector\Selector;
use YorvoID\Core\Event\Origin;
use YorvoID\Core\Event\OriginKind;
use YorvoID\Core\Operation\Actor;
use YorvoID\Core\Operation\Decision;
use YorvoID\Core\Operation\DelegationId;
use YorvoID\Core\Operation\UnderDelegation;
use YorvoID\Core\Operation\Verdict;
use YorvoID\Core\Principal\CreatePrincipal;
use YorvoID\Core\Principal\DeletePrincipal;
use YorvoID\Core\Principal\PrincipalId;
use YorvoID\Core\Principal\PrincipalKind;
use YorvoID\Core\Principal\SuspendPrincipal;
use YorvoID\Core\Realm;
use YorvoID\Core\Storage\VersionedCache;
use YorvoID\Delegation\Change\IssueDelegation;
use YorvoID\Delegation\Change\RevokeDelegation;
use YorvoID\Delegation\Delegation;
use YorvoID\Policy\Ability;
use YorvoID\Policy\Change\UnassignRole;
use YorvoID\Policy\PolicyDeclarations;
use YorvoID\Testing\Ids;
use YorvoID\Tests\Policy\Fixtures\PolicyWorld;
use YorvoID\Tests\Support\DatabaseTestCase;
use YorvoID\Tests\Support\Stack;
use YorvoID\Tests\Support\TestPrincipal;

/**
 * What an attacker holding a delegation, or able to write its records, tries: replaying it where it
 * wasn't given, stretching a pattern over what came later, using it after another process took it back
 * while this one keeps a cache, and forging the chain. Each decides nothing, or can't be established.
 */
final class AdversarialDelegationsTest extends DatabaseTestCase
{
    private const string EXPIRES = '2026-11-14 20:00:00';

    /**
     * A delegation ID shown by an agent of another realm: there's no such delegation there.
     */
    #[DataProvider('implementations')]
    public function testADelegationReplayedFromAnotherRealmDecidesNothing(string $implementation): void
    {
        $world = new PolicyWorld(stack: $this->stackFor($implementation), delegations: true);
        [, $bot, $delegation] = $this->passedOn($world);
        $globex = new Realm('globex');
        $owner = $world->asOperator(new CreatePrincipal($globex, PrincipalKind::Human));
        $agent = new TestPrincipal($globex, $world->asOperator(new CreatePrincipal($globex, PrincipalKind::Agent, owner: $owner->id))->id);

        $decision = $world->policy->decide(new UnderDelegation($agent, $delegation->id), 'acme.pages.publish', $globex, new ResourceRef('page', 'p-1'), new Origin(OriginKind::Web));

        self::assertNotSame(Verdict::Permit, $decision->verdict, $decision->reason);
        self::assertSame(Verdict::Permit, $this->decide($world, new UnderDelegation($bot, $delegation->id))->verdict, 'Where it was given, it holds.');
    }

    /**
     * A pattern is expanded when issued: an action declared later, which it would cover, isn't
     * delegated, also in a process that knows it.
     */
    #[DataProvider('implementations')]
    public function testAPatternDoesntCoverAnActionDeclaredLater(string $implementation): void
    {
        $stack = $this->stackFor($implementation);
        $world = new PolicyWorld(stack: $stack, delegations: true);
        $manager = $world->principal('manager');
        $bot = $this->agent($world, $manager);
        $delegation = $world->as($manager, new IssueDelegation($world->realm, self::id($bot), ['acme.sites.*'], new Selector('site'), new \DateTimeImmutable(self::EXPIRES)));
        $later = new PolicyWorld(stack: $stack, memory: null === $stack ? $world->memory : null, declarations: [new LaterSiteAbility()], delegations: true);
        $under = new UnderDelegation($bot, $delegation->id);

        self::assertTrue($later->allows($manager, 'acme.sites.delete', new ResourceRef('site', 's-1')), 'The delegator holds it.');
        self::assertSame(Verdict::Permit, $this->decide($later, $under, 'acme.sites.update', 's-1')->verdict, 'What it expanded to holds.');
        self::assertSame(Verdict::Deny, $this->decide($later, $under, 'acme.sites.delete', 's-1')->verdict, 'What came later isn\'t delegated.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function takenBack(): iterable
    {
        foreach (self::implementations() as $name => [$implementation]) {
            foreach (['revoked', 'parent revoked', 'link suspended', 'link deleted', 'root lost the role', 'expired'] as $case) {
                yield $name.': '.$case => [$implementation, $case];
            }
        }
    }

    /**
     * Another process takes the authority back; this one decided with it before and keeps a cache. Its
     * next decision sees it gone.
     */
    #[DataProvider('takenBack')]
    public function testWhatAnotherProcessTookBackStopsTheNextDecisionHere(string $implementation, string $case): void
    {
        $stack = $this->stackFor($implementation);
        $here = new PolicyWorld(stack: $stack, cache: new VersionedCache(), delegations: true);
        [$ana, $bot, $child, $bea, $parent] = $this->passedOn($here);
        $there = new PolicyWorld(stack: $stack, memory: null === $stack ? $here->memory : null, delegations: true);
        $under = new UnderDelegation($bot, $child->id);
        self::assertSame(Verdict::Permit, $this->decide($here, $under)->verdict);
        self::assertSame(Verdict::Permit, $this->decide($here, $under)->verdict, 'From the cache.');

        match ($case) {
            'revoked' => $there->as($bea, new RevokeDelegation($there->realm, $child->id, 'done')),
            'parent revoked' => $there->as($ana, new RevokeDelegation($there->realm, $parent->id, 'done')),
            'link suspended' => $there->asOperator(new SuspendPrincipal($there->realm, self::id($bea))),
            'link deleted' => $there->asOperator(new DeletePrincipal($there->realm, self::id($bea))),
            'root lost the role' => $there->asOperator(new UnassignRole($there->realm, self::id($ana), 'editor')),
            'expired' => $here->clock->modify('2026-11-10 20:00:00'),
            default => throw new \LogicException($case),
        };
        $here->newRequest();

        $decision = $this->decide($here, $under);
        self::assertSame(Verdict::Deny, $decision->verdict, $case.': '.$decision->reason);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function forgeries(): iterable
    {
        foreach (self::implementations() as $name => [$implementation]) {
            foreach (['a cycle', 'a parent given to someone else', 'a root the walk disagrees with'] as $case) {
                yield $name.': '.$case => [$implementation, $case];
            }
        }
    }

    /**
     * A record written around the handler, e.g. straight into the table: its chain can't be
     * established, so it decides nothing either way.
     */
    #[DataProvider('forgeries')]
    public function testAForgedChainCantBeEstablished(string $implementation, string $case): void
    {
        $world = new PolicyWorld(stack: $this->stackFor($implementation), delegations: true);
        [, $bot, $child, $bea] = $this->passedOn($world);
        $cara = $world->principal('editor');
        $dan = $world->principal();
        $elsewhere = $world->as($cara, new IssueDelegation($world->realm, self::id($dan), ['acme.pages.publish'], new Selector('page'), new \DateTimeImmutable(self::EXPIRES), redelegable: ['acme.pages.publish'], depth: 1));
        $id = new DelegationId(Ids::next());

        $forged = match ($case) {
            'a cycle' => self::forged($child, $id, parent: $id),
            'a parent given to someone else' => self::forged($child, $id, parent: $elsewhere->id),
            'a root the walk disagrees with' => self::forged($child, $id, root: self::id($cara)),
            default => throw new \LogicException($case),
        };
        self::assertSame(self::id($bea), $forged->delegator);
        ($world->delegationStore ?? throw new \LogicException('No store.'))->add($forged);

        $decision = $this->decide($world, new UnderDelegation($bot, $id));
        self::assertSame(Verdict::Indeterminate, $decision->verdict, $case.': '.$decision->reason);
        self::assertStringContainsString('can\'t be established', $decision->reason);
    }

    private function stackFor(string $implementation): ?Stack
    {
        return 'memory' === $implementation ? null : $this->stack($implementation);
    }

    /**
     * Ana, an editor, gives Bea publishing on every page; Bea passes it on to Ana's agent.
     *
     * @return array{TestPrincipal, TestPrincipal, Delegation, TestPrincipal, Delegation}
     */
    private function passedOn(PolicyWorld $world): array
    {
        $ana = $world->principal('editor');
        $bea = $world->principal();
        $bot = $this->agent($world, $ana);
        $parent = $world->as($ana, new IssueDelegation($world->realm, self::id($bea), ['acme.pages.publish'], new Selector('page'), new \DateTimeImmutable(self::EXPIRES), redelegable: ['acme.pages.publish'], depth: 1));
        $child = $world->as($bea, new IssueDelegation($world->realm, self::id($bot), ['acme.pages.publish'], new Selector('page'), new \DateTimeImmutable('2026-11-10 20:00:00'), parent: $parent->id));

        return [$ana, $bot, $child, $bea, $parent];
    }

    private function agent(PolicyWorld $world, TestPrincipal $owner): TestPrincipal
    {
        return new TestPrincipal($world->realm, $world->asOperator(new CreatePrincipal($world->realm, PrincipalKind::Agent, owner: self::id($owner)))->id);
    }

    private function decide(PolicyWorld $world, Actor $actor, string $ability = 'acme.pages.publish', string $id = 'p-1'): Decision
    {
        return $world->policy->decide($actor, $ability, $world->realm, new ResourceRef(str_starts_with($id, 's-') ? 'site' : 'page', $id), new Origin(OriginKind::Web));
    }

    /**
     * The record as issued, under another ID, with what the forger changed.
     */
    private static function forged(Delegation $from, DelegationId $id, ?DelegationId $parent = null, ?PrincipalId $root = null): Delegation
    {
        return new Delegation($id, $from->realm, $from->delegator, $from->delegate, $parent ?? $from->parent, $root ?? $from->root, $from->depth, $from->actions, $from->patterns, $from->resources, $from->purpose, $from->notBefore, $from->expiresAt, $from->redelegable, $from->remainingDepth, $from->execution, $from->stepUp, $from->issuedBy, $from->issuedAtVersion, $from->issuedAt);
    }

    private static function id(TestPrincipal $principal): PrincipalId
    {
        \assert(null !== $principal->principalId);

        return $principal->principalId;
    }
}

/**
 * A site ability declared after a delegation by pattern was issued.
 */
final readonly class LaterSiteAbility implements PolicyDeclarations
{
    public function abilities(): iterable
    {
        yield new Ability('acme.sites.delete', 'Delete a site', 'acme', ['manager'], 'sites');
    }

    public function roles(): iterable
    {
        return [];
    }
}
