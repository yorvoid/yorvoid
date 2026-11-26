<?php

declare(strict_types=1);

namespace YorvoID\Tests\Core\Operation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use YorvoID\Authn\Session\AuthenticationContext;
use YorvoID\Authn\Session\AuthenticationFactor;
use YorvoID\Authn\Session\AuthenticationMethod;
use YorvoID\Authn\Session\EndSession;
use YorvoID\Authn\Session\Session;
use YorvoID\Authn\Session\SessionEndReason;
use YorvoID\Authn\Session\SessionId;
use YorvoID\Core\Operation\AuthorizedBy;
use YorvoID\Core\Operation\Operation;
use YorvoID\Core\Operation\OperationCatalogue;
use YorvoID\Core\Principal\IdentifierKind;
use YorvoID\Core\Principal\PrincipalId;
use YorvoID\Core\Principal\SetIdentifier;
use YorvoID\Core\Realm;
use YorvoID\Testing\Ids;
use YorvoID\Tests\Core\Operation\Fixtures\Badges\Member;

/**
 * Who may run each of YorvoID's operations (D-38), as a reviewed list: a change to it shows in review.
 */
final class WhatAuthorizesYorvoIDsOperationsTest extends TestCase
{
    private const array EXPECTED = [
        'yorvoid.ability.grant' => ['ability', 'operator'],
        'yorvoid.ability.reset' => ['ability', 'operator'],
        'yorvoid.ability.revoke' => ['ability', 'operator'],
        'yorvoid.ability.set' => ['ability', 'operator'],
        'yorvoid.attribute.forget_all' => ['consequence'],
        'yorvoid.attribute.set' => ['ability', 'operator'],
        'yorvoid.credential.add' => ['consequence'],
        'yorvoid.credential.disable' => ['consequence'],
        'yorvoid.credential.forget_all' => ['consequence'],
        'yorvoid.credential.remove' => ['self'],
        'yorvoid.credential.rename' => ['self'],
        'yorvoid.delegation.issue' => ['ability'],
        'yorvoid.delegation.revoke' => ['ability', 'operator'],
        'yorvoid.delegation.revoke_all' => ['ability', 'operator'],
        'yorvoid.email_verification.confirm' => ['authentication'],
        'yorvoid.group.add_member' => ['ability', 'operator'],
        'yorvoid.group.assign_role' => ['ability', 'operator'],
        'yorvoid.group.create' => ['ability', 'operator'],
        'yorvoid.group.delete' => ['ability', 'operator'],
        'yorvoid.group.remove_member' => ['ability', 'operator'],
        'yorvoid.group.unassign_role' => ['ability', 'operator'],
        'yorvoid.identifier.remove' => ['self', 'ability', 'operator'],
        'yorvoid.identifier.set' => ['self', 'ability', 'operator'],
        'yorvoid.identifier.verify' => ['consequence'],
        'yorvoid.invitation.accept' => ['authentication'],
        'yorvoid.invitation.resend' => ['ability', 'operator'],
        'yorvoid.invitation.send' => ['ability', 'operator'],
        'yorvoid.invitation.withdraw' => ['ability', 'operator'],
        'yorvoid.not_me.issue' => ['operator'],
        'yorvoid.notification.not_me' => ['authentication'],
        'yorvoid.passkey.register' => ['self'],
        'yorvoid.passkey.sign_in' => ['authentication'],
        'yorvoid.passkey.step_up' => ['authentication'],
        'yorvoid.principal.activate' => ['ability', 'operator'],
        'yorvoid.principal.change_owner' => ['ability', 'operator'],
        'yorvoid.principal.create' => ['ability', 'operator'],
        'yorvoid.principal.delete' => ['ability', 'operator'],
        'yorvoid.principal.suspend' => ['ability', 'operator'],
        'yorvoid.recovery.cool_down' => ['consequence'],
        'yorvoid.recovery_code.recover' => ['authentication'],
        'yorvoid.recovery_code.redeem' => ['authentication'],
        'yorvoid.recovery_codes.generate' => ['self'],
        'yorvoid.recovery_link.issue' => ['ability', 'operator'],
        'yorvoid.recovery_link.use' => ['authentication'],
        'yorvoid.relation.add' => ['ability', 'operator'],
        'yorvoid.relation.forget_all' => ['consequence'],
        'yorvoid.relation.remove' => ['ability', 'operator'],
        'yorvoid.role.assign' => ['ability', 'operator'],
        'yorvoid.role.create' => ['ability', 'operator'],
        'yorvoid.role.delete' => ['ability', 'operator'],
        'yorvoid.role.forget_all' => ['consequence'],
        'yorvoid.role.relabel' => ['ability', 'operator'],
        'yorvoid.role.unassign' => ['ability', 'operator'],
        'yorvoid.session.end' => ['self', 'ability', 'operator'],
        'yorvoid.session.end_all' => ['self', 'ability', 'operator'],
        'yorvoid.session.start' => ['consequence'],
        'yorvoid.session.step_up' => ['consequence'],
        'yorvoid.setup.claim' => ['authentication'],
        'yorvoid.setup.create_code' => ['operator'],
        'yorvoid.testing.sign_in' => ['authentication'],
        'yorvoid.token.issue' => ['ability', 'operator'],
        'yorvoid.token.revoke' => ['ability', 'operator'],
        'yorvoid.view_as.begin' => ['ability'],
    ];

    /** What each runs as its consequences (#[Operation(causes: [...])]): a permit gives nothing else */
    private const array CAUSES = [
        'yorvoid.credential.remove' => ['yorvoid.session.end_all'],
        'yorvoid.email_verification.confirm' => ['yorvoid.identifier.verify'],
        'yorvoid.identifier.set' => ['yorvoid.token.issue'],
        'yorvoid.invitation.accept' => ['yorvoid.principal.activate', 'yorvoid.identifier.verify', 'yorvoid.session.start'],
        'yorvoid.invitation.resend' => ['yorvoid.token.issue'],
        'yorvoid.invitation.send' => ['yorvoid.principal.create', 'yorvoid.token.issue'],
        'yorvoid.invitation.withdraw' => ['yorvoid.token.revoke', 'yorvoid.principal.delete'],
        'yorvoid.not_me.issue' => ['yorvoid.token.issue'],
        'yorvoid.notification.not_me' => ['yorvoid.credential.disable', 'yorvoid.session.end_all'],
        'yorvoid.passkey.register' => ['yorvoid.credential.add'],
        'yorvoid.passkey.sign_in' => ['yorvoid.credential.disable', 'yorvoid.session.start'],
        'yorvoid.passkey.step_up' => ['yorvoid.credential.disable', 'yorvoid.session.step_up'],
        'yorvoid.principal.create' => ['yorvoid.token.issue'],
        'yorvoid.principal.delete' => ['yorvoid.session.end_all', 'yorvoid.credential.forget_all', 'yorvoid.role.forget_all', 'yorvoid.relation.forget_all', 'yorvoid.attribute.forget_all', 'yorvoid.delegation.revoke_all'],
        'yorvoid.principal.suspend' => ['yorvoid.session.end_all'],
        'yorvoid.recovery_code.recover' => ['yorvoid.session.end_all', 'yorvoid.recovery.cool_down', 'yorvoid.session.start'],
        'yorvoid.recovery_code.redeem' => ['yorvoid.session.end_all', 'yorvoid.recovery.cool_down', 'yorvoid.session.start'],
        'yorvoid.recovery_codes.generate' => ['yorvoid.credential.add'],
        'yorvoid.recovery_link.issue' => ['yorvoid.token.issue'],
        'yorvoid.recovery_link.use' => ['yorvoid.session.end_all', 'yorvoid.recovery.cool_down', 'yorvoid.session.start'],
        'yorvoid.setup.claim' => ['yorvoid.principal.create', 'yorvoid.session.start'],
        'yorvoid.testing.sign_in' => ['yorvoid.session.start'],
    ];

    public function testEachOperationSaysWhatAuthorizesIt(): void
    {
        $actual = array_map(static fn ($operation): array => array_map(static fn (AuthorizedBy $by): string => $by->value, $operation->authorizedBy), new OperationCatalogue(self::commands())->all());

        self::assertSame(self::EXPECTED, $actual);
    }

    public function testEachOperationSaysWhatItCauses(): void
    {
        $actual = array_filter(array_map(static fn ($operation): array => $operation->causes, new OperationCatalogue(self::commands())->all()));

        self::assertSame(self::CAUSES, $actual);
    }

    public function testNobodyMarksTheirOwnAddressVerified(): void
    {
        $realm = new Realm('acme');
        $ana = new PrincipalId(Ids::next());
        $actor = new Member($realm, $ana);

        self::assertTrue(new SetIdentifier($realm, $ana, IdentifierKind::Email, 'ana@example.com')->concerns($actor));
        self::assertFalse(new SetIdentifier($realm, $ana, IdentifierKind::Email, 'ana@example.com', verified: true)->concerns($actor));
        self::assertFalse(new SetIdentifier($realm, new PrincipalId(Ids::next()), IdentifierKind::Email, 'ana@example.com')->concerns($actor));
    }

    public function testOnlyTheSessionItselfEndsItselfOnItsOwnSay(): void
    {
        $realm = new Realm('acme');
        $ana = new PrincipalId(Ids::next());
        $now = new \DateTimeImmutable();
        $session = new Session(new SessionId(Ids::next()), $realm, $ana, 1, new AuthenticationContext(new AuthenticationFactor(AuthenticationMethod::Passkey, $now, true, true)), $now, $now, $now, $now);

        self::assertTrue(new EndSession($realm, $session->id, SessionEndReason::SignedOut)->concerns($session));
        self::assertFalse(new EndSession($realm, new SessionId(Ids::next()), SessionEndReason::SignedOut)->concerns($session));
        self::assertFalse(new EndSession($realm, $session->id, SessionEndReason::SignedOut)->concerns(new Member($realm, $ana)), 'Not by the principal without the session.');
    }

    /**
     * @return list<class-string>
     */
    private static function commands(): array
    {
        $commands = [];

        foreach (new Finder()->files()->in(__DIR__.'/../../../packages/*/src')->name('*.php')->contains('#[Operation(') as $file) {
            $class = 1 === preg_match('/^namespace ([^;]+);/m', $file->getContents(), $namespace) ? $namespace[1].'\\'.$file->getBasename('.php') : '';

            if (class_exists($class) && [] !== new \ReflectionClass($class)->getAttributes(Operation::class)) {
                $commands[] = $class;
            }
        }

        self::assertCount(63, $commands, 'The operations moved.');

        return $commands;
    }
}
