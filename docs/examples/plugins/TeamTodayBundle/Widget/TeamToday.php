<?php

declare(strict_types=1);

namespace KimaiPlugin\TeamTodayBundle\Widget;

use App\Entity\Timesheet;
use App\Entity\User;
use App\Repository\Query\UserQuery;
use App\Repository\Query\VisibilityInterface;
use App\Repository\UserRepository;
use App\Utils\Duration;
use App\Widget\Type\AbstractWidgetType;
use App\Widget\WidgetInterface;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

class TeamToday extends AbstractWidgetType
{
    private const TIMEZONE = 'Asia/Jakarta';

    public function __construct(
        protected UserRepository $userRepository,
        protected EntityManagerInterface $entityManager,
        protected AuthorizationCheckerInterface $security,
    ) {
    }

    public function getId(): string
    {
        return 'teamToday';
    }

    public function getTitle(): string
    {
        return 'team_today.title';
    }

    public function getWidth(): int
    {
        return WidgetInterface::WIDTH_FULL;
    }

    public function getHeight(): int
    {
        return WidgetInterface::HEIGHT_LARGE;
    }

    /**
     * Shown only to roles that may inspect other users' timesheets.
     *
     * @return string[]
     */
    public function getPermissions(): array
    {
        return ['view_other_timesheet'];
    }

    public function getTemplateName(): string
    {
        return '@team_today/widget-teamtoday.html.twig';
    }

    /**
     * @param array<string, string|bool|int|null|array<string, mixed>> $options
     */
    public function getData(array $options = []): mixed
    {
        $user = $this->getUser();
        $tz = new DateTimeZone(self::TIMEZONE);
        $nowLocal = $this->getNow();
        $snapshot = $nowLocal->format('H:i:s');
        $todayLocal = $nowLocal->setTime(0, 0, 0);
        $todayDate = $todayLocal->format('Y-m-d');

        $seeAll = $user->isSuperAdmin() || $this->isGranted('view_all_data');
        $canViewOthers = $this->isGranted('view_other_timesheet');

        if (!$seeAll && !$canViewOthers) {
            return $this->emptyData($snapshot, $todayDate, false);
        }

        $tomorrowLocal = $todayLocal->modify('+1 day');
        $utc = new DateTimeZone('UTC');
        $todayUtc = $todayLocal->setTimezone($utc);
        $tomorrowUtc = $tomorrowLocal->setTimezone($utc);
        $nowUtc = $nowLocal->setTimezone($utc);

        $visible = [];
        foreach ($this->loadCandidateUsers() as $candidate) {
            if (!$candidate instanceof User) {
                continue;
            }
            if (!$candidate->isEnabled() || $candidate->isSystemAccount()) {
                continue;
            }
            if (!$this->canSeeCandidate($candidate, $user, $seeAll)) {
                continue;
            }
            $uid = $candidate->getId();
            if ($uid === null) {
                continue;
            }
            $visible[$uid] = $candidate;
        }

        if ($visible === []) {
            return $this->emptyData($snapshot, $todayDate, true);
        }

        $entries = $this->fetchEntries(array_keys($visible), $todayUtc, $tomorrowUtc);
        $grouped = [];
        foreach ($entries as $entry) {
            if (!$entry instanceof Timesheet) {
                continue;
            }
            $entryUser = $entry->getUser();
            $uid = $entryUser?->getId();
            if ($uid === null || !isset($visible[$uid])) {
                continue;
            }
            $grouped[$uid][] = $entry;
        }

        $durationFormatter = new Duration();
        $todayTs = $todayUtc->getTimestamp();
        $tomorrowTs = $tomorrowUtc->getTimestamp();
        $nowTs = $nowUtc->getTimestamp();

        $rows = [];
        $counts = ['working' => 0, 'done' => 0, 'none' => 0];
        $totalSeconds = 0;

        foreach ($visible as $uid => $candidate) {
            $row = $this->buildRow(
                $candidate,
                $grouped[$uid] ?? [],
                $durationFormatter,
                $tz,
                $todayTs,
                $tomorrowTs,
                $nowTs
            );
            $rows[] = $row;
            $counts[$row['status']]++;
            $totalSeconds += $row['duration_seconds'];
        }

        $priority = ['working' => 0, 'done' => 1, 'none' => 2];
        usort($rows, static function (array $a, array $b) use ($priority): int {
            $cmp = $priority[$a['status']] <=> $priority[$b['status']];
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcasecmp($a['name'], $b['name']);
        });

        return [
            'allowed' => true,
            'generated_at' => $snapshot,
            'today' => $todayDate,
            'timezone' => self::TIMEZONE,
            'counts' => $counts,
            'rows' => $rows,
            'total_seconds' => $totalSeconds,
            'total_duration' => $durationFormatter->format($totalSeconds) ?? '00:00:00',
        ];
    }

    /**
     * @return array<int, User>
     */
    protected function loadCandidateUsers(): array
    {
        $query = new UserQuery();
        $query->setVisibility(VisibilityInterface::SHOW_VISIBLE);
        $query->setSystemAccount(false);

        return $this->userRepository->getUsersForQuery($query);
    }

    /**
     * @param int[] $userIds
     * @return array<int, Timesheet>
     */
    protected function fetchEntries(array $userIds, DateTimeImmutable $todayUtc, DateTimeImmutable $tomorrowUtc): array
    {
        if ($userIds === []) {
            return [];
        }

        $qb = $this->entityManager->createQueryBuilder();
        $qb->select('t')
            ->addSelect('u', 'p', 'a')
            ->from(Timesheet::class, 't')
            ->join('t.user', 'u')
            ->leftJoin('t.project', 'p')
            ->leftJoin('t.activity', 'a')
            ->andWhere($qb->expr()->in('t.user', ':userIds'))
            ->andWhere('t.end IS NULL OR (t.begin < :tomorrowUtc AND t.end > :todayUtc)')
            ->setParameter('userIds', $userIds)
            ->setParameter('tomorrowUtc', $tomorrowUtc)
            ->setParameter('todayUtc', $todayUtc)
            ->orderBy('t.begin', 'ASC');

        return $qb->getQuery()->getResult();
    }

    protected function isGranted(string $permission): bool
    {
        return $this->security->isGranted($permission);
    }

    protected function getNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(self::TIMEZONE));
    }

    protected function canSeeCandidate(User $candidate, User $currentUser, bool $seeAll): bool
    {
        if ($seeAll) {
            return true;
        }

        if ($candidate === $currentUser) {
            return true;
        }

        if ($candidate->getId() !== null && $candidate->getId() === $currentUser->getId()) {
            return true;
        }

        return $currentUser->isTeamleadOfUser($candidate);
    }

    /**
     * @param Timesheet[] $entries
     * @return array<string, mixed>
     */
    protected function buildRow(
        User $user,
        array $entries,
        Duration $durationFormatter,
        DateTimeZone $tz,
        int $todayTs,
        int $tomorrowTs,
        int $nowTs,
    ): array {
        $active = [];
        $stopped = [];
        $durationSeconds = 0;

        foreach ($entries as $entry) {
            if (!$entry instanceof Timesheet) {
                continue;
            }
            $begin = $entry->getBegin();
            if ($begin === null) {
                continue;
            }
            $beginTs = $begin->getTimestamp();
            $end = $entry->getEnd();

            if ($end === null) {
                $active[] = $entry;
                $clipStart = max($beginTs, $todayTs);
                $clipEnd = min($nowTs, $tomorrowTs);
                if ($clipEnd > $clipStart) {
                    $durationSeconds += $clipEnd - $clipStart;
                }
                continue;
            }

            $endTs = $end->getTimestamp();
            if ($beginTs >= $tomorrowTs || $endTs <= $todayTs) {
                continue;
            }
            $stopped[] = $entry;
            $clipStart = max($beginTs, $todayTs);
            $clipEnd = min($endTs, $tomorrowTs);
            if ($clipEnd > $clipStart) {
                $durationSeconds += $clipEnd - $clipStart;
            }
        }

        if ($active !== []) {
            $status = 'working';
            $primary = $active[array_key_last($active)];
        } elseif ($stopped !== []) {
            $status = 'done';
            $primary = $stopped[array_key_last($stopped)];
        } else {
            $status = 'none';
            $primary = null;
        }

        $startDisplay = '-';
        $crossDay = false;
        if ($primary !== null) {
            $primaryBeginTs = $primary->getBegin()->getTimestamp();
            $beginLocal = (new DateTimeImmutable('@' . $primaryBeginTs))->setTimezone($tz);
            $crossDay = $primaryBeginTs < $todayTs;
            $startDisplay = $crossDay ? $beginLocal->format('d/m H:i:s') : $beginLocal->format('H:i:s');
        }

        $project = $primary?->getProject()?->getName();
        $activity = $primary?->getActivity()?->getName();

        return [
            'user_id' => $user->getId(),
            'name' => $user->getDisplayName(),
            'status' => $status,
            'project' => $project ?? '',
            'activity' => $activity ?? '',
            'start' => $startDisplay,
            'cross_day' => $crossDay,
            'duration_seconds' => $durationSeconds,
            'duration' => $durationFormatter->format($durationSeconds) ?? '00:00:00',
            'entries' => count($active) + count($stopped),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyData(string $snapshot, string $todayDate, bool $allowed): array
    {
        return [
            'allowed' => $allowed,
            'generated_at' => $snapshot,
            'today' => $todayDate,
            'timezone' => self::TIMEZONE,
            'counts' => ['working' => 0, 'done' => 0, 'none' => 0],
            'rows' => [],
            'total_seconds' => 0,
            'total_duration' => '00:00:00',
        ];
    }
}
