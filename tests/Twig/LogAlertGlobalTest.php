<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Domain\Enum\Calendar\CalendarRole;
use App\Domain\Enum\Integration\Provider;
use App\Entity\AddressBook\AddressBook;
use App\Entity\Calendar\Calendar;
use App\Entity\Integration\Integration;
use App\Entity\Mail\Account;
use App\Entity\Monitoring\ProcessHeartbeat;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use App\Service\Monitoring\ProcessHeartbeatService;
use App\Twig\LogAlertGlobal;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The admin outline on the user menu.
 *
 * It used to count unread log rows, so a sync that failed once and succeeded
 * on the next run kept the ring lit until somebody opened Logs. These cases
 * pin the replacement: live failures light it, recovery puts it out, and a
 * leftover log row does neither.
 */
final class LogAlertGlobalTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private LogAlertGlobal $alert;
    private User $admin;
    private User $member;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->alert      = $container->get(LogAlertGlobal::class);

        $this->connection->beginTransaction();

        $this->admin   = $this->makeUser('alert-admin', [User::ROLE_USER, User::ROLE_ADMIN]);
        $this->member  = $this->makeUser('alert-member', [User::ROLE_USER]);
        $this->account = $this->makeAccount($this->admin);
        $this->em->flush();

        $this->signIn($this->admin);
        $this->alert->reset();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testANonAdminNeverSeesTheOutline(): void
    {
        $this->account->recordSyncFailure('the server went away');
        $this->em->flush();

        $this->signIn($this->member);
        $this->alert->reset();

        self::assertNull($this->alert->getUnseen());
    }

    public function testALogRowAloneDoesNotLightTheOutline(): void
    {
        $before = $this->alertCount();

        $this->connection->insert('log_entry', [
            'channel'    => 'app',
            'level'      => 400,
            'level_name' => 'ERROR',
            'message'    => 'transient sync failed',
            'context'    => '[]',
            'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            'updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        $this->alert->reset();

        self::assertSame($before, $this->alertCount());
    }

    public function testAnAccountSyncErrorLightsTheOutlineAndRecoveryClearsIt(): void
    {
        $before = $this->alertCount();

        $this->account->recordSyncFailure('the server went away');
        $this->em->flush();
        $this->alert->reset();

        $lit = $this->alert->getUnseen();
        self::assertNotNull($lit);
        self::assertSame('danger', $lit['tone']);
        self::assertSame($before + 1, $lit['count']);

        $this->account->recordSyncSuccess();
        $this->em->flush();
        $this->alert->reset();

        self::assertSame($before, $this->alertCount());
    }

    public function testATokenRefreshErrorLightsTheOutlineAndRecoveryClearsIt(): void
    {
        $before = $this->alertCount();

        $this->account->oauthLastRefreshError = 'invalid_grant';
        $this->em->flush();
        $this->alert->reset();

        self::assertSame($before + 1, $this->alertCount());

        $this->account->oauthLastRefreshError = null;
        $this->em->flush();
        $this->alert->reset();

        self::assertSame($before, $this->alertCount());
    }

    public function testCalendarAddressBookTaskListAndIntegrationErrorsCount(): void
    {
        $before = $this->alertCount();

        $calendar            = new Calendar();
        $calendar->usr       = $this->admin;
        $calendar->name      = 'Failing calendar';
        $calendar->role      = CalendarRole::Custom;
        $calendar->timeZone  = 'UTC';
        $calendar->recordSyncFailure('the calendar did not answer');
        $this->em->persist($calendar);

        $integration = new Integration($this->admin, Provider::CalDav, 'Failing cloud');
        $integration->recordFailure('the password was refused');
        $this->em->persist($integration);

        $book = new AddressBook($this->admin, $integration, 'contacts', 'Failing book');
        $book->recordSyncFailure('the book did not answer');
        $this->em->persist($book);

        $list              = new TaskList();
        $list->usr         = $this->admin;
        $list->integration = $integration;
        $list->name        = 'Failing list';
        $list->remoteId    = 'https://dav.example.test/tasks/';
        $list->recordSyncFailure('the list did not answer');
        $this->em->persist($list);

        $this->em->flush();
        $this->alert->reset();

        // Calendar, integration, book, list — four live failures.
        self::assertSame($before + 4, $this->alertCount());

        $calendar->recordSyncSuccess();
        $integration->recordSuccess();
        $book->recordSyncSuccess();
        $list->recordSyncSuccess();
        $this->em->flush();
        $this->alert->reset();

        self::assertSame($before, $this->alertCount());
    }

    public function testAFailedJobLightsTheOutlineAndLeavingTheQueueClearsIt(): void
    {
        $before = $this->alertCount();
        $now    = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $this->connection->insert('messenger_messages', [
            'body'         => '{}',
            'headers'      => '{}',
            'queue_name'   => 'failed',
            'created_at'   => $now,
            'available_at' => $now,
        ]);
        $id = (int) $this->connection->fetchOne(
            "SELECT id FROM messenger_messages WHERE queue_name = 'failed' ORDER BY id DESC LIMIT 1",
        );

        $this->alert->reset();
        self::assertSame($before + 1, $this->alertCount());

        $this->connection->delete('messenger_messages', ['id' => $id]);
        $this->alert->reset();

        self::assertSame($before, $this->alertCount());
    }

    public function testAStaleHeartbeatLightsTheOutlineAndAFreshBeatClearsIt(): void
    {
        $before = $this->alertCount();

        $heartbeat            = new ProcessHeartbeat();
        $heartbeat->type      = ProcessHeartbeatService::TYPE_MESSENGER_WORKER;
        $heartbeat->key       = 'alert-test-worker';
        $heartbeat->lastBeatAt = new DateTimeImmutable('-1 hour');
        $this->em->persist($heartbeat);
        $this->em->flush();
        $this->alert->reset();

        self::assertSame($before + 1, $this->alertCount());

        $heartbeat->lastBeatAt = new DateTimeImmutable();
        $this->em->flush();
        $this->alert->reset();

        self::assertSame($before, $this->alertCount());
    }

    public function testResetForgetsTheMemoisedAnswer(): void
    {
        $this->account->recordSyncFailure('the server went away');
        $this->em->flush();
        $this->alert->reset();

        $first = $this->alert->getUnseen();
        self::assertNotNull($first);

        $this->account->recordSyncSuccess();
        $this->em->flush();

        self::assertSame($first, $this->alert->getUnseen(), 'without reset the worker would keep the stale outline');

        $this->alert->reset();
        self::assertNotSame($first, $this->alert->getUnseen());
    }

    private function alertCount(): int
    {
        return $this->alert->getUnseen()['count'] ?? 0;
    }

    /** @param list<string> $roles */
    private function makeUser(string $tag, array $roles): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Alert';
        $user->nameLast  = 'Case';
        $user->roles     = $roles;
        $user->password  = 'x';
        $this->em->persist($user);

        return $user;
    }

    private function makeAccount(User $user): Account
    {
        $account                 = new Account();
        $account->usr            = $user;
        $account->email          = $user->email;
        $account->username       = $user->email;
        $account->imapHost       = 'localhost';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'localhost';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = 'password';
        $account->mailEnabled    = true;
        $this->em->persist($account);

        return $account;
    }

    private function signIn(User $user): void
    {
        self::getContainer()->get(TokenStorageInterface::class)
            ->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
