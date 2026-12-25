<?php

declare(strict_types=1);

namespace App\Service\Monitoring;

use App\Repository\AddressBook\AddressBook\AddressBookRepository;
use App\Repository\Calendar\Calendar\CalendarRepository;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Monitoring\MessengerQueue\MessengerQueueRepository;
use App\Repository\Task\TaskListRepository;

/**
 * What is still wrong on this install, for the admin outline on the user menu.
 *
 * A log is a record of things that happened, and a recovered blip stays in it
 * until somebody clears the browser or the nightly prune runs. The outline
 * used to count those unread rows, so a transient sync failure kept the menu
 * ring lit after the next successful run. This reads the live fields those
 * operations already clear on success — last_sync_error, lastError, the
 * failure transport, stale heartbeats — so the ring goes when the problem
 * does.
 *
 * Counts rather than lists: the topbar renders on every authenticated page,
 * and the admin who wants the names opens System.
 */
final readonly class AdminLiveAlertService
{
    public function __construct(
        private AccountRepository           $accounts,
        private CalendarRepository          $calendars,
        private AddressBookRepository       $addressBooks,
        private TaskListRepository          $taskLists,
        private IntegrationRepository       $integrations,
        private MessengerQueueRepository    $queues,
        private AdminMonitoringService      $monitoring,
    ) {
    }

    /**
     * How many live problems there are, or 0 when the install is quiet.
     *
     * Each stored failure is one: an account whose sync and token refresh
     * have both failed is still one account, which is how countWithActiveError()
     * already counts it.
     */
    public function count(): int
    {
        return $this->accounts->countWithActiveError()
            + $this->calendars->countWithActiveSyncError()
            + $this->addressBooks->countWithActiveSyncError()
            + $this->taskLists->countWithActiveSyncError()
            + $this->integrations->countWithActiveError()
            + $this->queues->countFailed()
            + $this->staleHeartbeats();
    }

    /**
     * Heartbeat rows that have gone quiet. An install that has never run a
     * worker has none, and that is not an outage — the same rule /healthz
     * uses. A row with no beat at all is stale: something registered and
     * then never reported.
     */
    private function staleHeartbeats(): int
    {
        $stale = 0;

        foreach ($this->monitoring->heartbeats() as $row) {
            if (false === $row['healthy']) {
                ++$stale;
            }
        }

        return $stale;
    }
}
