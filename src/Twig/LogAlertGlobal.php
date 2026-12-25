<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\User\User;
use App\Service\Monitoring\AdminLiveAlertService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether the user menu should be outlined, and why.
 *
 * The topbar renders on every authenticated page from a layout, so there is no
 * controller in the middle to thread a variable through — the same reason
 * CalendarGlobal exists.
 *
 * Admins only. The outline is a shortcut to Administration, and for a user
 * who cannot open it, it would be an alarm about something they are not
 * allowed to look at.
 *
 * Live state, not the log. A warning that recovered on the next run stays in
 * Admin → Logs until somebody clears it or the prune runs; lighting the menu
 * for that taught admins that the ring meant "something happened" rather than
 * "something is still wrong". AccountHealthGlobal already works this way for
 * the user's own accounts. This is the instance-wide counterpart.
 *
 * Per-request memoised, including the null: the button renders once, but a
 * global that queried on every call would be a query per include the moment
 * something else wanted this.
 */
class LogAlertGlobal implements ResetInterface
{
    private bool $resolved = false;

    /** @var array{tone: string, count: int}|null */
    private ?array $active = null;

    public function __construct(
        private readonly AdminLiveAlertService $alerts,
        private readonly Security              $security,
    ) {
    }

    /**
     * Worker-mode hygiene: FrankenPHP keeps this service alive across
     * requests, so the per-request memo above is per-request only because the
     * kernel resets us between them. Without this, the first value a worker
     * computes is the value every later request - and every later USER - gets,
     * which is exactly the stale log badge that survived an emptied table.
     * InviteReader and ProposalReader already live by this rule.
     */
    public function reset(): void
    {
        $this->resolved = false;
        $this->active   = null;
    }

    /**
     * The live problems on this install, as a tone and a count, or null when
     * there is nothing still wrong.
     *
     * Named `unseen` because the topbar has always read `logAlert.unseen`.
     * The value is no longer "unread log rows": it is conditions that clear
     * themselves on recovery.
     *
     * @return array{tone: string, count: int}|null
     */
    public function getUnseen(): ?array
    {
        if (true === $this->resolved) {
            return $this->active;
        }

        $this->resolved = true;
        $user           = $this->security->getUser();

        if (false === $user instanceof User || false === $this->security->isGranted('ROLE_ADMIN')) {
            return null;
        }

        $count = $this->alerts->count();

        if (0 === $count) {
            return null;
        }

        $this->active = [
            'tone'  => 'danger',
            'count' => $count,
        ];

        return $this->active;
    }
}
