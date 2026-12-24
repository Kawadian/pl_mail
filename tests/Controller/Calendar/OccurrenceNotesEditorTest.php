<?php

declare(strict_types=1);

namespace App\Tests\Controller\Calendar;

use App\Domain\Enum\Calendar\CalendarRole;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\Calendar\CalendarEventOccurrence;
use App\Entity\User\User;
use App\Repository\Calendar\CalendarEvent\CalendarEventRepository;
use App\Service\Calendar\CalendarEventWriter;
use App\Service\Calendar\EventInstanceEditor;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Notes and a place written on one occurrence of a series have to show up
 * when that occurrence is opened, and stay there after a save scoped to
 * "This event".
 *
 * The occurrence row has no description or location column, so both the
 * details panel and the editor have to read the patch. A save that posted
 * the series' notes back would silently undo a change made in Google, and a
 * save that rewrote the series would change every other week.
 */
final class OccurrenceNotesEditorTest extends WebTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private CalendarEventWriter $writer;
    private CalendarEventRepository $events;
    private User $user;
    private Calendar $calendar;

    protected function tearDown(): void
    {
        if (true === isset($this->connection) && true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testDetailsAndTheEditorShowTheOccurrenceNotesAndPlace(): void
    {
        $client   = $this->signIn();
        $event    = $this->weeklySeries();
        $instance = $this->instanceAt($event, 1);

        self::getContainer()->get(EventInstanceEditor::class)->edit(
            $event,
            $instance,
            'Standup',
            $instance->startsAt ?? $this->start(),
            $instance->endsAt ?? $this->start()->modify('+30 minutes'),
            'Bring the laptop',
            'Room 9',
        );
        $this->em->flush();

        $id       = (int) $event->id;
        $identity = $instance->recurrenceId?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

        $details = $client->request('GET', sprintf('/calendar/event/%d/details?instance=%s', $id, $identity))->text();

        self::assertStringContainsString('Bring the laptop', $details);
        self::assertStringContainsString('Room 9', $details);
        self::assertStringNotContainsString('Series notes', $details);
        self::assertStringNotContainsString('Room 3', $details);

        $editor = $client->request('GET', sprintf('/calendar/event/%d/edit?instance=%s', $id, $identity));

        self::assertSame('Bring the laptop', $editor->filter('textarea[name="description"]')->text());
        self::assertSame('Room 9', $editor->filter('input[name="location"]')->attr('value'));

        $other = $client->request(
            'GET',
            sprintf(
                '/calendar/event/%d/details?instance=%s',
                $id,
                $this->instanceAt($this->reload($event), 2)->recurrenceId
                    ?->setTimezone(new DateTimeZone('UTC'))
                    ->format('Y-m-d\TH:i:s\Z'),
            ),
        )->text();

        self::assertStringContainsString('Series notes', $other);
        self::assertStringContainsString('Room 3', $other);
        self::assertStringNotContainsString('Bring the laptop', $other);
    }

    public function testSavingThisEventKeepsTheNotesOnThatOccurrenceOnly(): void
    {
        $client   = $this->signIn();
        $event    = $this->weeklySeries();
        $instance = $this->instanceAt($event, 1);
        $identity = $instance->recurrenceId?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

        $crawler = $client->request(
            'GET',
            sprintf('/calendar/event/%d/edit?instance=%s', $event->id, $identity),
        );

        $client->request('POST', '/calendar/event/save', [
            '_token'       => (string) $crawler->filter('form[action$="/calendar/event/save"] input[name="_token"]')->first()->attr('value'),
            'eventId'      => $event->id,
            'calendars'    => [(string) $this->calendar->id],
            'title'        => 'Standup',
            'description'  => 'Bring the laptop',
            'location'     => 'Room 9',
            'timeZone'     => 'UTC',
            'startsAt'     => $instance->startsAt?->format('Y-m-d\TH:i:s'),
            'endsAt'       => $instance->endsAt?->format('Y-m-d\TH:i:s'),
            'scope'        => 'instance',
            'recurrenceId' => $identity,
        ]);

        self::assertResponseRedirects();

        $saved = $this->reload($event);
        $key   = $instance->recurrenceId?->format('Y-m-d\TH:i:s');

        self::assertSame('Bring the laptop', $saved->jscalendar['recurrenceOverrides'][$key]['description'] ?? null);
        self::assertSame('Room 9', $saved->jscalendar['recurrenceOverrides'][$key]['locations']['1']['name'] ?? null);
        self::assertSame('Series notes', $saved->jscalendar['description'] ?? null);
        self::assertSame('Room 3', $saved->location);
        self::assertSame('Bring the laptop', $saved->descriptionAt($instance->recurrenceId));
        self::assertSame('Room 9', $saved->locationAt($instance->recurrenceId));
        self::assertSame('Series notes', $saved->descriptionAt($this->instanceAt($saved, 2)->recurrenceId));
        self::assertSame('Room 3', $saved->locationAt($this->instanceAt($saved, 2)->recurrenceId));
    }

    private function weeklySeries(): CalendarEvent
    {
        $start = $this->start();

        $event = $this->writer->write(
            event:          new CalendarEvent(),
            calendar:       $this->calendar,
            user:           $this->user,
            title:          'Standup',
            startsAt:       $start,
            endsAt:         $start->modify('+30 minutes'),
            timeZone:       'UTC',
            location:       'Room 3',
            description:    'Series notes',
            recurrenceRule: ['@type' => 'RecurrenceRule', 'frequency' => 'weekly', 'count' => 8],
        );

        $this->em->flush();

        return $event;
    }

    private function start(): DateTimeImmutable
    {
        return new DateTimeImmutable('monday next week 09:00', new DateTimeZone('UTC'));
    }

    private function instanceAt(CalendarEvent $event, int $index): CalendarEventOccurrence
    {
        $wanted = $this->start()->modify(sprintf('+%d weeks', $index))->format(DATE_ATOM);

        foreach ($event->occurrences as $occurrence) {
            if ($occurrence->recurrenceId?->format(DATE_ATOM) === $wanted) {
                return $occurrence;
            }
        }

        self::fail(sprintf('the series should have an instance %d weeks in', $index));
    }

    private function reload(CalendarEvent $event): CalendarEvent
    {
        $this->em->clear();

        $reloaded = $this->events->find($event->id);

        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function signIn(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->writer     = $container->get(CalendarEventWriter::class);
        $this->events     = $container->get(CalendarEventRepository::class);

        $this->connection->beginTransaction();

        $user            = new User();
        $user->email     = 'occurrencenotes-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Notes';
        $user->nameLast  = 'Editor';
        $user->roles     = ['ROLE_USER'];
        $user->password  = '$2y$04$abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHIJKLMNOP';
        $this->em->persist($user);

        $calendar            = new Calendar();
        $calendar->usr       = $user;
        $calendar->name      = 'Notes fixture';
        $calendar->role      = CalendarRole::Custom;
        $calendar->timeZone  = 'UTC';
        $calendar->isDefault = true;
        $this->em->persist($calendar);

        $this->em->flush();

        $this->user     = $user;
        $this->calendar = $calendar;

        $client->loginUser($user);

        return $client;
    }
}
