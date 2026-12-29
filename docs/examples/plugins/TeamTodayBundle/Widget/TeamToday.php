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
    public const DEFAULT_TIMEZONE = 'Asia/Jakarta';
    public const ALERT_WARN = 28800;      // 8h
    public const ALERT_DANGER = 36000;    // 10h
    public const ALERT_CRITICAL = 43200;  // 12h
    public const AUDIT_LONG_DURATION = 43200; // 12h
    public const AUDIT_MAX_ROWS = 50;
    public const AUDIT_FLAGS = ['rate_zero', 'empty_desc', 'long_duration'];

    private const TIMEZONE_LABELS = [
        'Asia/Jakarta' => 'WIB',
        'Asia/Makassar' => 'WITA',
        'Asia/Jayapura' => 'WIT',
    ];

    public function __construct(
        protected UserRepository $userRepository,
        protected EntityManagerInterface $entityManager,
        protected AuthorizationCheckerInterface $authorizationChecker,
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
        $tz = $this->resolveTimezone($user);
        $timezoneName = $tz->getName();
        $timezoneLabel = self::timezoneLabel($timezoneName);
        $nowLocal = $this->getNow($tz);
        $snapshot = $nowLocal->format('H:i:s');
        $todayLocal = $nowLocal->setTime(0, 0, 0);
        $todayDate = $todayLocal->format('Y-m-d');
        $widgetUid = $this->generateUid();

        $isSuperAdmin = $user->isSuperAdmin();
        $seeAll = $isSuperAdmin || $this->isGranted('view_all_data');
        $canViewOthers = $this->isGranted('view_other_timesheet');
        $canAudit = $isSuperAdmin || ($seeAll && $this->isGranted('view_rate_other_timesheet'));

        if (!$seeAll && !$canViewOthers) {
            return $this->emptyData($snapshot, $todayDate, false, $timezoneName, $timezoneLabel, $widgetUid);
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
            return $this->emptyData($snapshot, $todayDate, true, $timezoneName, $timezoneLabel, $widgetUid);
        }

        $userIds = array_keys($visible);
        // Two separate queries instead of one "end IS NULL OR (...)" condition.
        $active = $this->fetchActiveEntries($userIds, $tomorrowUtc);
        $stopped = $this->fetchStoppedEntries($userIds, $todayUtc, $tomorrowUtc);

        $activeByUser = [];
        foreach ($active as $entry) {
            if (!$entry instanceof Timesheet) {
                continue;
            }
            $uid = $entry->getUser()?->getId();
            if ($uid === null || !isset($visible[$uid])) {
                continue;
            }
            $activeByUser[$uid][] = $entry;
        }

        $stoppedByUser = [];
        foreach ($stopped as $entry) {
            if (!$entry instanceof Timesheet) {
                continue;
            }
            $uid = $entry->getUser()?->getId();
            if ($uid === null || !isset($visible[$uid])) {
                continue;
            }
            $stoppedByUser[$uid][] = $entry;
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
                $activeByUser[$uid] ?? [],
                $stoppedByUser[$uid] ?? [],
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

        $projects = $this->summarizeProjects($visible, $activeByUser, $stoppedByUser, $durationFormatter, $todayTs, $tomorrowTs, $nowTs);

        $audit = [
            'rows' => [],
            'total' => 0,
            'truncated' => false,
            'rate_zero_count' => 0,
            'empty_desc_count' => 0,
            'long_duration_count' => 0,
        ];
        if ($canAudit) {
            $monthStartLocal = $todayLocal
                ->setDate((int) $todayLocal->format('Y'), (int) $todayLocal->format('m'), 1)
                ->setTime(0, 0, 0);
            $monthStartUtc = $monthStartLocal->setTimezone($utc);
            $auditEntries = $this->fetchAuditEntries($userIds, $monthStartUtc, $tomorrowUtc);
            $audit = $this->buildAuditData($auditEntries, $visible, $tz, $durationFormatter);
        }

        $csvRows = [];
        foreach ($rows as $row) {
            $csvRows[] = [
                $row['name'],
                $row['status'],
                $row['project'],
                $row['activity'],
                $row['start'],
                $row['duration'],
                $row['active_elapsed'],
                $row['alert_level'],
            ];
        }
        $csvProjects = [];
        foreach ($projects as $project) {
            $csvProjects[] = [
                $project['label'],
                $project['duration'],
                (string) $project['user_count'],
                (string) $project['active_user_count'],
            ];
        }

        return [
            'uid' => $widgetUid,
            'allowed' => true,
            'can_audit' => $canAudit,
            'generated_at' => $snapshot,
            'today' => $todayDate,
            'timezone' => $timezoneName,
            'timezone_label' => $timezoneLabel,
            'counts' => $counts,
            'rows' => $rows,
            'projects' => $projects,
            'total_seconds' => $totalSeconds,
            'total_duration' => $durationFormatter->format($totalSeconds) ?? '00:00:00',
            'csv_rows' => $csvRows,
            'csv_projects' => $csvProjects,
            'audit_rows' => $audit['rows'],
            'audit_total_count' => $audit['total'],
            'audit_truncated' => $audit['truncated'],
            'rate_zero_count' => $audit['rate_zero_count'],
            'empty_desc_count' => $audit['empty_desc_count'],
            'long_duration_count' => $audit['long_duration_count'],
        ];
    }

    /**
     * Reads the login user's timezone; invalid/empty values fall back to DEFAULT_TIMEZONE.
     */
    protected function resolveTimezone(User $user): DateTimeZone
    {
        $name = $user->getTimezone();
        if (is_string($name) && $name !== '') {
            try {
                return new DateTimeZone($name);
            } catch (\Throwable) {
                // fall through to safe default
            }
        }

        return new DateTimeZone(self::DEFAULT_TIMEZONE);
    }

    public static function timezoneLabel(string $name): string
    {
        return self::TIMEZONE_LABELS[$name] ?? $name;
    }

    public static function alertLevel(int $elapsedSeconds): string
    {
        if ($elapsedSeconds >= self::ALERT_CRITICAL) {
            return 'critical';
        }
        if ($elapsedSeconds >= self::ALERT_DANGER) {
            return 'danger';
        }
        if ($elapsedSeconds >= self::ALERT_WARN) {
            return 'warn';
        }

        return 'none';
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
     * Query A: running timers (t.end IS NULL).
     *
     * @param int[] $userIds
     * @return array<int, Timesheet>
     */
    protected function fetchActiveEntries(array $userIds, DateTimeInterface $tomorrowUtc): array
    {
        if ($userIds === []) {
            return [];
        }

        $qb = $this->entityManager->createQueryBuilder();
        $qb->select('t')
            ->addSelect('u', 'p', 'a', 'c')
            ->from(Timesheet::class, 't')
            ->join('t.user', 'u')
            ->leftJoin('t.project', 'p')
            ->leftJoin('p.customer', 'c')
            ->leftJoin('t.activity', 'a')
            ->andWhere($qb->expr()->in('t.user', ':userIds'))
            ->andWhere('t.end IS NULL')
            ->andWhere('t.begin < :tomorrowUtc')
            ->setParameter('userIds', $userIds)
            ->setParameter('tomorrowUtc', $tomorrowUtc)
            ->orderBy('t.begin', 'ASC');

        return $qb->getQuery()->getResult();
    }

    /**
     * Query B: finished entries overlapping today's window.
     *
     * @param int[] $userIds
     * @return array<int, Timesheet>
     */
    protected function fetchStoppedEntries(array $userIds, DateTimeImmutable $todayUtc, DateTimeImmutable $tomorrowUtc): array
    {
        if ($userIds === []) {
            return [];
        }

        $qb = $this->entityManager->createQueryBuilder();
        $qb->select('t')
            ->addSelect('u', 'p', 'a', 'c')
            ->from(Timesheet::class, 't')
            ->join('t.user', 'u')
            ->leftJoin('t.project', 'p')
            ->leftJoin('p.customer', 'c')
            ->leftJoin('t.activity', 'a')
            ->andWhere($qb->expr()->in('t.user', ':userIds'))
            ->andWhere('t.end IS NOT NULL')
            ->andWhere('t.begin < :tomorrowUtc')
            ->andWhere('t.end > :todayUtc')
            ->setParameter('userIds', $userIds)
            ->setParameter('tomorrowUtc', $tomorrowUtc)
            ->setParameter('todayUtc', $todayUtc)
            ->orderBy('t.begin', 'ASC');

        return $qb->getQuery()->getResult();
    }

    /**
     * Query C: flagged finished entries for the audit tab (current month, not exported).
     *
     * @param int[] $userIds
     * @return array<int, Timesheet>
     */
    protected function fetchAuditEntries(array $userIds, DateTimeInterface $monthStartUtc, DateTimeInterface $tomorrowUtc): array
    {
        if ($userIds === []) {
            return [];
        }

        $qb = $this->entityManager->createQueryBuilder();
        $qb->select('t')
            ->addSelect('u', 'p', 'a', 'c')
            ->from(Timesheet::class, 't')
            ->join('t.user', 'u')
            ->leftJoin('t.project', 'p')
            ->leftJoin('p.customer', 'c')
            ->leftJoin('t.activity', 'a')
            ->andWhere($qb->expr()->in('t.user', ':userIds'))
            ->andWhere('t.end IS NOT NULL')
            ->andWhere('t.exported = :exported')
            ->andWhere('t.begin >= :monthStartUtc')
            ->andWhere('t.begin < :tomorrowUtc')
            ->andWhere('(t.billable = :billableTrue AND t.rate = 0) OR (t.description IS NULL OR TRIM(t.description) = \'\') OR (t.duration >= :longDuration)')
            ->setParameter('userIds', $userIds)
            ->setParameter('exported', false)
            ->setParameter('billableTrue', true)
            ->setParameter('monthStartUtc', $monthStartUtc)
            ->setParameter('tomorrowUtc', $tomorrowUtc)
            ->setParameter('longDuration', self::AUDIT_LONG_DURATION)
            ->orderBy('t.begin', 'DESC')
            ->addOrderBy('t.id', 'DESC');

        return $qb->getQuery()->getResult();
    }

    protected function isGranted(string $permission): bool
    {
        return $this->authorizationChecker->isGranted($permission);
    }

    protected function generateUid(): string
    {
        try {
            return bin2hex(random_bytes(4));
        } catch (\Throwable) {
            return substr(md5(uniqid('', true)), 0, 8);
        }
    }

    /**
     * @return string[]
     */
    protected function auditFlags(Timesheet $entry): array
    {
        $flags = [];

        if ($entry->isBillable() && $entry->getRate() == 0.0) {
            $flags[] = 'rate_zero';
        }

        $description = $entry->getDescription();
        if ($description === null || trim($description) === '') {
            $flags[] = 'empty_desc';
        }

        $duration = $entry->getDuration();
        if ($duration !== null && $duration >= self::AUDIT_LONG_DURATION) {
            $flags[] = 'long_duration';
        }

        return $flags;
    }

    protected function auditProjectLabel(Timesheet $entry): string
    {
        $project = $entry->getProject();
        if ($project === null) {
            return '-';
        }
        $customer = $project->getCustomer();
        $customerName = $customer?->getName();
        $projectName = $project->getName();

        if ($customerName !== null && $customerName !== '' && $projectName !== null && $projectName !== '') {
            return $customerName . ' — ' . $projectName;
        }
        if ($projectName !== null && $projectName !== '') {
            return $projectName;
        }
        if ($customerName !== null && $customerName !== '') {
            return $customerName;
        }

        return '-';
    }

    /**
     * @param array<int, Timesheet> $entries
     * @param array<int, User> $visible
     * @return array<string, mixed>
     */
    protected function buildAuditData(array $entries, array $visible, DateTimeZone $tz, Duration $durationFormatter): array
    {
        $counts = ['rate_zero_count' => 0, 'empty_desc_count' => 0, 'long_duration_count' => 0];
        $items = [];

        foreach ($entries as $entry) {
            if (!$entry instanceof Timesheet) {
                continue;
            }
            $uid = $entry->getUser()?->getId();
            if ($uid === null || !isset($visible[$uid])) {
                continue;
            }
            $flags = $this->auditFlags($entry);
            if ($flags === []) {
                continue;
            }
            foreach ($flags as $flag) {
                $counts[$flag . '_count']++;
            }
            $begin = $entry->getBegin();
            $durationSeconds = $entry->getDuration() ?? 0;
            $items[] = [
                'ts' => $begin?->getTimestamp() ?? 0,
                'id' => $entry->getId() ?? 0,
                'date' => $begin !== null ? (new DateTimeImmutable('@' . $begin->getTimestamp()))->setTimezone($tz)->format('Y-m-d') : '',
                'user' => $visible[$uid]->getDisplayName(),
                'project' => $this->auditProjectLabel($entry),
                'duration' => $durationFormatter->format($durationSeconds) ?? '00:00:00',
                'flags' => $flags,
            ];
        }

        usort($items, static function (array $a, array $b): int {
            return [$b['ts'], $b['id']] <=> [$a['ts'], $a['id']];
        });

        $total = count($items);
        $truncated = $total > self::AUDIT_MAX_ROWS;
        if ($truncated) {
            $items = array_slice($items, 0, self::AUDIT_MAX_ROWS);
        }
        foreach ($items as &$item) {
            unset($item['ts'], $item['id']);
        }
        unset($item);

        return [
            'rows' => $items,
            'total' => $total,
            'truncated' => $truncated,
            'rate_zero_count' => $counts['rate_zero_count'],
            'empty_desc_count' => $counts['empty_desc_count'],
            'long_duration_count' => $counts['long_duration_count'],
        ];
    }

    protected function getNow(DateTimeZone $tz): DateTimeImmutable
    {
        return new DateTimeImmutable('now', $tz);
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
     * @param Timesheet[] $active
     * @param Timesheet[] $stopped
     * @return array<string, mixed>
     */
    protected function buildRow(
        User $user,
        array $active,
        array $stopped,
        Duration $durationFormatter,
        DateTimeZone $tz,
        int $todayTs,
        int $tomorrowTs,
        int $nowTs,
    ): array {
        $durationSeconds = 0;
        $activeElapsed = 0;

        foreach ($active as $entry) {
            $begin = $entry->getBegin();
            if ($begin === null) {
                continue;
            }
            $beginTs = $begin->getTimestamp();
            $clipStart = max($beginTs, $todayTs);
            $clipEnd = min($nowTs, $tomorrowTs);
            if ($clipEnd > $clipStart) {
                $durationSeconds += $clipEnd - $clipStart;
            }
            // True elapsed time since the real start (not clipped at midnight).
            $activeElapsed = max($activeElapsed, max(0, $nowTs - $beginTs));
        }

        foreach ($stopped as $entry) {
            $begin = $entry->getBegin();
            $end = $entry->getEnd();
            if ($begin === null || $end === null) {
                continue;
            }
            $beginTs = $begin->getTimestamp();
            $endTs = $end->getTimestamp();
            if ($beginTs >= $tomorrowTs || $endTs <= $todayTs) {
                continue;
            }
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
        $alertLevel = $status === 'working' ? self::alertLevel($activeElapsed) : 'none';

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
            'active_elapsed_seconds' => $activeElapsed,
            'active_elapsed' => $activeElapsed > 0 ? ($durationFormatter->format($activeElapsed) ?? '00:00:00') : '',
            'alert_level' => $alertLevel,
            'entries' => count($active) + count($stopped),
        ];
    }

    /**
     * @param array<int, User> $visible
     * @param array<int, array<int, Timesheet>> $activeByUser
     * @param array<int, array<int, Timesheet>> $stoppedByUser
     * @return array<int, array<string, mixed>>
     */
    protected function summarizeProjects(
        array $visible,
        array $activeByUser,
        array $stoppedByUser,
        Duration $durationFormatter,
        int $todayTs,
        int $tomorrowTs,
        int $nowTs,
    ): array {
        $stats = [];
        $userIds = array_unique(array_merge(array_keys($activeByUser), array_keys($stoppedByUser)));

        foreach ($userIds as $uid) {
            if (!isset($visible[$uid])) {
                continue;
            }
            $entries = array_merge($activeByUser[$uid] ?? [], $stoppedByUser[$uid] ?? []);
            foreach ($entries as $entry) {
                if (!$entry instanceof Timesheet) {
                    continue;
                }
                $begin = $entry->getBegin();
                if ($begin === null) {
                    continue;
                }
                $project = $entry->getProject();
                $pid = $project?->getId();
                if ($pid === null) {
                    continue;
                }
                $beginTs = $begin->getTimestamp();
                $end = $entry->getEnd();
                $isActive = $end === null;
                if ($isActive) {
                    $clipStart = max($beginTs, $todayTs);
                    $clipEnd = min($nowTs, $tomorrowTs);
                } else {
                    $endTs = $end->getTimestamp();
                    if ($beginTs >= $tomorrowTs || $endTs <= $todayTs) {
                        continue;
                    }
                    $clipStart = max($beginTs, $todayTs);
                    $clipEnd = min($endTs, $tomorrowTs);
                }
                if ($clipEnd <= $clipStart) {
                    continue;
                }
                if (!isset($stats[$pid])) {
                    $customer = $project->getCustomer()?->getName();
                    $name = $project->getName();
                    $label = ($customer !== null && $customer !== '') ? $customer . ' — ' . $name : $name;
                    $stats[$pid] = [
                        'project_id' => $pid,
                        'project' => $name,
                        'customer' => $customer ?? '',
                        'label' => $label,
                        'duration_seconds' => 0,
                        'users' => [],
                        'active_users' => [],
                    ];
                }
                $stats[$pid]['duration_seconds'] += $clipEnd - $clipStart;
                $stats[$pid]['users'][$uid] = true;
                if ($isActive) {
                    $stats[$pid]['active_users'][$uid] = true;
                }
            }
        }

        $projects = [];
        foreach ($stats as $stat) {
            $projects[] = [
                'project_id' => $stat['project_id'],
                'project' => $stat['project'],
                'customer' => $stat['customer'],
                'label' => $stat['label'],
                'duration_seconds' => $stat['duration_seconds'],
                'duration' => $durationFormatter->format($stat['duration_seconds']) ?? '00:00:00',
                'user_count' => count($stat['users']),
                'active_user_count' => count($stat['active_users']),
            ];
        }

        usort($projects, static function (array $a, array $b): int {
            $cmp = $b['duration_seconds'] <=> $a['duration_seconds'];
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcasecmp($a['label'], $b['label']);
        });

        return $projects;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyData(string $snapshot, string $todayDate, bool $allowed, string $timezoneName, string $timezoneLabel, string $uid): array
    {
        return [
            'uid' => $uid,
            'allowed' => $allowed,
            'can_audit' => false,
            'generated_at' => $snapshot,
            'today' => $todayDate,
            'timezone' => $timezoneName,
            'timezone_label' => $timezoneLabel,
            'counts' => ['working' => 0, 'done' => 0, 'none' => 0],
            'rows' => [],
            'projects' => [],
            'total_seconds' => 0,
            'total_duration' => '00:00:00',
            'csv_rows' => [],
            'csv_projects' => [],
            'audit_rows' => [],
            'audit_total_count' => 0,
            'audit_truncated' => false,
            'rate_zero_count' => 0,
            'empty_desc_count' => 0,
            'long_duration_count' => 0,
        ];
    }
}
