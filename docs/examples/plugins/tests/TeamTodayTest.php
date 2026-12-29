<?php

declare(strict_types=1);

$kimaiDir = getenv('KIMAI_DIR');
if ($kimaiDir === false || $kimaiDir === '') {
    fwrite(STDERR, "FAIL: set KIMAI_DIR to the Kimai installation directory\n");
    exit(1);
}
$pluginsDir = $kimaiDir . '/var/plugins/TeamTodayBundle';

require $kimaiDir . '/vendor/autoload.php';

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Widget\WidgetInterface;
use KimaiPlugin\TeamTodayBundle\Widget\TeamToday;

class TestableTeamToday extends TeamToday
{
    public static int $auditQueries = 0;
    private array $candidates;
    private array $entries;
    private array $grants;
    private string $fixedNow;

    public function __construct(array $candidates, array $entries, array $grants, string $fixedNow)
    {
        $this->candidates = $candidates;
        $this->entries = $entries;
        $this->grants = $grants;
        $this->fixedNow = $fixedNow;
    }

    protected function loadCandidateUsers(): array
    {
        return $this->candidates;
    }

    protected function fetchActiveEntries(array $userIds, DateTimeInterface $tomorrowUtc): array
    {
        return array_values(array_filter(
            $this->entries,
            static function (Timesheet $ts) use ($userIds, $tomorrowUtc): bool {
                if ($ts->getEnd() !== null || !in_array($ts->getUser()?->getId(), $userIds, true)) {
                    return false;
                }
                $begin = $ts->getBegin();

                return $begin !== null && $begin < $tomorrowUtc;
            }
        ));
    }

    protected function fetchAuditEntries(array $userIds, DateTimeInterface $monthStartUtc, DateTimeInterface $tomorrowUtc): array
    {
        self::$auditQueries++;
        return array_values(array_filter(
            $this->entries,
            function (Timesheet $ts) use ($userIds, $monthStartUtc, $tomorrowUtc): bool {
                if ($ts->getEnd() === null || $ts->isExported()
                    || !in_array($ts->getUser()?->getId(), $userIds, true)) {
                    return false;
                }
                $begin = $ts->getBegin();
                if ($begin === null || $begin < $monthStartUtc || $begin >= $tomorrowUtc) {
                    return false;
                }

                return $this->auditFlags($ts) !== [];
            }
        ));
    }

    protected function fetchStoppedEntries(array $userIds, DateTimeImmutable $todayUtc, DateTimeImmutable $tomorrowUtc): array
    {
        return array_values(array_filter(
            $this->entries,
            static function (Timesheet $ts) use ($userIds, $todayUtc, $tomorrowUtc): bool {
                if ($ts->getEnd() === null || !in_array($ts->getUser()?->getId(), $userIds, true)) {
                    return false;
                }
                $begin = $ts->getBegin();
                $end = $ts->getEnd();
                if ($begin === null || $end === null) {
                    return false;
                }

                return $begin < $tomorrowUtc && $end > $todayUtc;
            }
        ));
    }

    protected function isGranted(string $permission): bool
    {
        return in_array($permission, $this->grants, true);
    }

    protected function getNow(DateTimeZone $tz): DateTimeImmutable
    {
        return new DateTimeImmutable($this->fixedNow, $tz);
    }
}

function makeUser(int $id, string $name, bool $enabled = true, bool $system = false, array $roles = [User::ROLE_USER], ?string $timezone = null): User
{
    $user = new User();
    $user->setUsername('user' . $id);
    $user->setAlias($name);
    $user->setEnabled($enabled);
    $user->setSystemAccount($system);
    $user->setRoles($roles);
    if ($timezone !== null) {
        $user->setTimezone($timezone);
    } else {
        // Test users default to the app's target timezone unless a case sets another one.
        $user->setTimezone('Asia/Jakarta');
    }

    $prop = new ReflectionProperty(User::class, 'id');
    $prop->setAccessible(true);
    $prop->setValue($user, $id);

    return $user;
}

function makeCustomer(string $name, int $id): Customer
{
    $customer = new Customer($name);
    $prop = new ReflectionProperty(Customer::class, 'id');
    $prop->setAccessible(true);
    $prop->setValue($customer, $id);

    return $customer;
}

function makeProject(string $name, int $id, ?Customer $customer = null): Project
{
    $project = new Project();
    $project->setName($name);
    if ($customer !== null) {
        $project->setCustomer($customer);
    }
    $prop = new ReflectionProperty(Project::class, 'id');
    $prop->setAccessible(true);
    $prop->setValue($project, $id);

    return $project;
}

/**
 * @param array{project?: ?Project, activity?: string, tz?: string} $extra
 */
function makeEntry(User $user, string $begin, ?string $end, array $extra = []): Timesheet
{
    $tz = new DateTimeZone($extra['tz'] ?? 'Asia/Jakarta');
    $ts = new Timesheet();
    $ts->setUser($user);

    if (array_key_exists('project', $extra)) {
        $ts->setProject($extra['project']);
    } else {
        $ts->setProject(makeProject('Project A', 1));
    }

    $activityName = $extra['activity'] ?? 'Activity A';
    if ($activityName !== '') {
        $a = new Activity();
        $a->setName($activityName);
        $ts->setActivity($a);
    }

    $ts->setBegin(new DateTime($begin, $tz));
    if ($end !== null) {
        $ts->setEnd(new DateTime($end, $tz));
    }
    if (array_key_exists('billable', $extra)) {
        $ts->setBillable((bool) $extra['billable']);
    }
    if (array_key_exists('rate', $extra)) {
        $ts->setRate((float) $extra['rate']);
    }
    if (array_key_exists('description', $extra)) {
        $ts->setDescription($extra['description']);
    }
    if (array_key_exists('duration', $extra)) {
        $ts->setDuration($extra['duration']);
    }
    if (array_key_exists('exported', $extra)) {
        $ts->setExported((bool) $extra['exported']);
    }

    return $ts;
}

function runWidget(User $current, array $candidates, array $entries, array $grants, string $now): array
{
    $widget = new TestableTeamToday($candidates, $entries, $grants, $now);
    $widget->setUser($current);

    return $widget->getData();
}

function findRow(array $data, int $userId): ?array
{
    foreach ($data['rows'] as $row) {
        if ($row['user_id'] === $userId) {
            return $row;
        }
    }

    return null;
}

function findProject(array $data, int $projectId): ?array
{
    foreach ($data['projects'] as $project) {
        if ($project['project_id'] === $projectId) {
            return $project;
        }
    }

    return null;
}

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

// Metadata checks
$meta = new TestableTeamToday([], [], [], '2026-12-22 12:00:00');
$assert($meta instanceof WidgetInterface, 'widget implements WidgetInterface');
$assert($meta->getId() === 'teamToday', 'widget id');
$assert($meta->getTitle() === 'team_today.title', 'widget title key');
$assert($meta->getWidth() === WidgetInterface::WIDTH_FULL, 'widget width WIDTH_FULL');
$assert($meta->getHeight() === WidgetInterface::HEIGHT_LARGE, 'widget height HEIGHT_LARGE');
$assert($meta->getPermissions() === ['view_other_timesheet'], 'widget permission');
$assert($meta->getTemplateName() === '@team_today/widget-teamtoday.html.twig', 'widget template namespace');

$admin = makeUser(10, 'Admin', true, false, [User::ROLE_ADMIN]);
$u1 = makeUser(1, 'User 1');
$u2 = makeUser(2, 'User 2');
$u3 = makeUser(3, 'User 3');
$u4 = makeUser(4, 'User 4');
$u5 = makeUser(5, 'User 5', false);
$u6 = makeUser(6, 'User 6', true, true);

// T1: active today 09:00 - 12:00
$data = runWidget($admin, [$u1], [makeEntry($u1, '2026-12-22 09:00:00', null)], ['view_all_data'], '2026-12-22 12:00:00');
$row = findRow($data, 1);
$assert($row !== null && $row['status'] === 'working', 'T1 status working');
$assert($row['duration'] === '03:00:00', 'T1 duration 03:00:00');
$assert($row['start'] === '09:00:00', 'T1 start 09:00:00');
$assert($row['cross_day'] === false, 'T1 not cross-day');
$assert($row['alert_level'] === 'none', 'T1 alert none');
$assert($data['counts']['working'] === 1, 'T1 count working');

// T2: active cross-midnight yesterday 23:00 - now 08:00 => today 08:00:00, elapsed 09:00:00 warn
$data = runWidget($admin, [$u1], [makeEntry($u1, '2026-12-21 23:00:00', null)], ['view_all_data'], '2026-12-22 08:00:00');
$row = findRow($data, 1);
$assert($row !== null && $row['status'] === 'working', 'T2 status working');
$assert($row['duration'] === '08:00:00', 'T2 duration 08:00:00');
$assert($row['cross_day'] === true, 'T2 cross-day flag');
$assert($row['start'] === '21/12 23:00:00', 'T2 start date+time');
$assert($row['active_elapsed'] === '09:00:00', 'T2 active elapsed 09:00:00');
$assert($row['alert_level'] === 'warn', 'T2 alert warn');

// T3: stopped cross-midnight yesterday 22:00 -> today 02:00 => 02:00:00 done
$data = runWidget($admin, [$u1], [makeEntry($u1, '2026-12-21 22:00:00', '2026-12-22 02:00:00')], ['view_all_data'], '2026-12-22 08:00:00');
$row = findRow($data, 1);
$assert($row !== null && $row['status'] === 'done', 'T3 status done');
$assert($row['duration'] === '02:00:00', 'T3 duration 02:00:00');
$assert($row['cross_day'] === true, 'T3 cross-day flag');
$assert($row['alert_level'] === 'none', 'T3 alert none when stopped');

// T4: yesterday ended 23:59:59 WIB must not count today
$data = runWidget($admin, [$u1], [makeEntry($u1, '2026-12-21 22:00:00', '2026-12-21 23:59:59')], ['view_all_data'], '2026-12-22 08:00:00');
$row = findRow($data, 1);
$assert($row !== null && $row['status'] === 'none', 'T4 status none');
$assert($row['duration'] === '00:00:00', 'T4 duration zero');

// T5: enabled non-system without entries => none
$data = runWidget($admin, [$u1], [], ['view_all_data'], '2026-12-22 12:00:00');
$row = findRow($data, 1);
$assert($row !== null && $row['status'] === 'none', 'T5 no entries status none');
$assert($data['counts']['none'] === 1, 'T5 count none');

// T6: disabled and system accounts excluded
$data = runWidget($admin, [$u1, $u5, $u6], [], ['view_all_data'], '2026-12-22 12:00:00');
$assert(findRow($data, 1) !== null, 'T6 enabled user present');
$assert(findRow($data, 5) === null, 'T6 disabled user excluded');
$assert(findRow($data, 6) === null, 'T6 system user excluded');

// T7: teamlead only sees own team + self
$lead = makeUser(20, 'Lead User', true, false, [User::ROLE_TEAMLEAD]);
$memberA = makeUser(21, 'Member A');
$memberB = makeUser(22, 'Member B');
$outsider = makeUser(23, 'Outsider');
$team = new Team('Team A');
$team->addTeamlead($lead);
$team->addUser($memberA);
$otherTeam = new Team('Team B');
$otherTeam->addUser($memberB);

$data = runWidget($lead, [$lead, $memberA, $memberB, $outsider], [], ['view_other_timesheet'], '2026-12-22 12:00:00');
$assert($data['allowed'] === true, 'T7 allowed');
$assert(count($data['rows']) === 2, 'T7 teamlead row count 2, got ' . count($data['rows']));
$assert(findRow($data, 20) !== null && findRow($data, 21) !== null, 'T7 sees self and team member');
$assert(findRow($data, 22) === null && findRow($data, 23) === null, 'T7 does not see other team/outsider');

// T8: view_all_data sees all enabled non-system
$data = runWidget($admin, [$lead, $memberA, $memberB, $outsider, $u5, $u6], [], ['view_all_data'], '2026-12-22 12:00:00');
$assert(count($data['rows']) === 4, 'T8 view_all_data row count 4, got ' . count($data['rows']));

// T9: ROLE_USER has no permission
$normal = makeUser(30, 'Normal User');
$data = runWidget($normal, [$normal], [], [], '2026-12-22 12:00:00');
$assert($data['allowed'] === false && $data['rows'] === [], 'T9 role user denied');

// T10: super admin sees all even without explicit grants
$super = makeUser(40, 'Super User', true, false, [User::ROLE_SUPER_ADMIN]);
$data = runWidget($super, [$memberA, $outsider], [], [], '2026-12-22 12:00:00');
$assert($data['allowed'] === true && count($data['rows']) === 2, 'T10 super admin sees all');

// T11: ordering working -> done -> none, then name; total sum
$nameA = makeUser(51, 'A User');
$nameB = makeUser(52, 'B User');
$nameC = makeUser(53, 'C User');
$nameD = makeUser(54, 'D User');
$entries = [
    makeEntry($nameC, '2026-12-22 09:00:00', null),
    makeEntry($nameA, '2026-12-22 08:00:00', '2026-12-22 09:00:00'),
    makeEntry($nameB, '2026-12-22 10:00:00', '2026-12-22 11:00:00'),
];
$data = runWidget($admin, [$nameD, $nameC, $nameB, $nameA], $entries, ['view_all_data'], '2026-12-22 12:00:00');
$order = array_map(static fn (array $r): string => $r['name'], $data['rows']);
$assert($order === ['C User', 'A User', 'B User', 'D User'], 'T11 ordering: ' . implode(', ', $order));
$assert($data['total_duration'] === '05:00:00', 'T11 total duration 05:00:00, got ' . $data['total_duration']);
$assert($data['generated_at'] === '12:00:00' && $data['timezone'] === 'Asia/Jakarta', 'T11 snapshot/timezone');
$assert($data['timezone_label'] === 'WIB', 'T11 timezone label WIB');

// T12: static checks for v1.1.0 query structure (two separate queries, no OR)
$src = file_get_contents($pluginsDir . '/Widget/TeamToday.php');
$assert(str_contains($src, 'fetchActiveEntries'), 'T12 has fetchActiveEntries');
$assert(str_contains($src, 'fetchStoppedEntries'), 'T12 has fetchStoppedEntries');
$assert(!str_contains($src, 't.end IS NULL OR'), 'T12 no combined OR condition');
$assert(!str_contains($src, 'function fetchEntries('), 'T12 old fetchEntries removed');
$assert(str_contains($src, 't.end IS NOT NULL'), 'T12 stopped query has IS NOT NULL');
$assert(str_contains($src, 't.end IS NULL'), 'T12 active query has IS NULL');
$assert(substr_count($src, 'createQueryBuilder') === 3, 'T12 exactly 3 query builders (active/stopped/audit)');
$assert(substr_count($src, '->getQuery()->getResult()') === 3, 'T12 exactly 3 query executions');
$assert(!str_contains($src, 'countActiveUsers('), 'T12 does not use countActiveUsers');
$assert(!str_contains($src, 'date_tz') && !str_contains($src, 't.date'), 'T12 does not rely on date_tz/t.date');
$assert(str_contains($src, "DEFAULT_TIMEZONE = 'Asia/Jakarta'"), 'T12 default timezone constant');

// T13: translations XML well-formed and keys present
foreach (['messages.id.xlf', 'messages.en.xlf'] as $file) {
    $path = $pluginsDir . '/Resources/translations/' . $file;
    $dom = new DOMDocument();
    $assert($dom->load($path) === true, 'T13 XML valid ' . $file);
    $content = file_get_contents($path);
    foreach ([
        'team_today.title', 'team_today.status_working', 'team_today.status_done', 'team_today.status_none',
        'team_today.cross_day', 'team_today.snapshot', 'team_today.col_running', 'team_today.col_alert',
        'team_today.tab_members', 'team_today.tab_projects', 'team_today.export_csv',
        'team_today.auto_refresh', 'team_today.alert_warn', 'team_today.alert_danger', 'team_today.alert_critical',
    ] as $key) {
        $assert(str_contains($content, 'resname="' . $key . '"'), 'T13 ' . $file . ' has ' . $key);
    }
}

// ===== v1.1.0 tests =====

// T14: alert thresholds exact boundaries (active single entry, elapsed = now - begin)
$tzJkt = new DateTimeZone('Asia/Jakarta');
$nowTs = new DateTimeImmutable('2026-12-22 23:59:59', $tzJkt);
foreach ([[28799, '07:59:59', 'none'], [28800, '08:00:00', 'warn'], [36000, '10:00:00', 'danger'], [43200, '12:00:00', 'critical']] as [$seconds, $duration, $expected]) {
    $startTs = (new DateTimeImmutable('@' . ($nowTs->getTimestamp() - $seconds)))->setTimezone($tzJkt);
    $data = runWidget($admin, [$u1], [makeEntry($u1, $startTs->format('Y-m-d H:i:s'), null, ['tz' => 'Asia/Jakarta'])], ['view_all_data'], $nowTs->format('Y-m-d H:i:s'));
    $row = findRow($data, 1);
    $assert($row !== null, 'T14 row present for ' . $duration);
    $assert($row['active_elapsed_seconds'] === $seconds, "T14 elapsed seconds {$seconds}, got {$row['active_elapsed_seconds']}");
    $assert($row['alert_level'] === $expected, "T14 elapsed {$duration} => {$expected}, got {$row['alert_level']}");
    $assert($row['active_elapsed'] === $duration, "T14 active_elapsed formatted {$duration}, got {$row['active_elapsed']}");
}

// T15: cross-midnight active timer 22:00 -> now 08:00 => today 08:00:00, elapsed 10:00:00 => danger (not warn)
$data = runWidget($admin, [$u1], [makeEntry($u1, '2026-12-21 22:00:00', null)], ['view_all_data'], '2026-12-22 08:00:00');
$row = findRow($data, 1);
$assert($row !== null && $row['duration'] === '08:00:00', 'T15 clipped today duration 08:00:00');
$assert($row['cross_day'] === true, 'T15 cross_day true');
$assert($row['active_elapsed_seconds'] === 36000, 'T15 active elapsed seconds 36000');
$assert($row['active_elapsed'] === '10:00:00', 'T15 active elapsed 10:00:00');
$assert($row['alert_level'] === 'danger', 'T15 alert danger (not warn), got ' . $row['alert_level']);

// T16: multiple active timers on one user => longest elapsed wins
$data = runWidget($admin, [$u1], [
    makeEntry($u1, '2026-12-22 09:00:00', null),
    makeEntry($u1, '2026-12-22 02:00:00', null),
], ['view_all_data'], '2026-12-22 12:00:00');
$row = findRow($data, 1);
$assert($row !== null && $row['active_elapsed_seconds'] === 36000, 'T16 longest active 10h picked');
$assert($row['alert_level'] === 'danger', 'T16 danger from longest timer');

// T17: timezone Asia/Makassar (WITA, UTC+8)
$mks = makeUser(60, 'Makassar User', true, false, [User::ROLE_USER], 'Asia/Makassar');
$data = runWidget($mks, [$mks], [
    makeEntry($mks, '2026-12-22 07:00:00', null, ['tz' => 'Asia/Makassar']),
], ['view_other_timesheet'], '2026-12-22 12:00:00');
$row = findRow($data, 60);
$assert($data['timezone'] === 'Asia/Makassar', 'T17 timezone name Asia/Makassar');
$assert($data['timezone_label'] === 'WITA', 'T17 timezone label WITA');
$assert($row !== null && $row['duration'] === '05:00:00', 'T17 duration computed in WITA');
$assert($row['start'] === '07:00:00', 'T17 start rendered in WITA');

// T18: timezone UTC => IANA name as label
$utcUser = makeUser(61, 'UTC User', true, false, [User::ROLE_USER], 'UTC');
$data = runWidget($utcUser, [$utcUser], [], [], '2026-12-22 12:00:00');
$assert($data['timezone'] === 'UTC', 'T18 timezone UTC');
$assert($data['timezone_label'] === 'UTC', 'T18 label falls back to IANA name');

// T19: empty timezone falls back to Asia/Jakarta
$fallback = makeUser(62, 'Empty TZ', true, false, [User::ROLE_USER], '');
$data = runWidget($fallback, [$fallback], [], [], '2026-12-22 12:00:00');
$assert($data['timezone'] === 'Asia/Jakarta', 'T19 empty timezone fallback');
$assert($data['timezone_label'] === 'WIB', 'T19 fallback label WIB');

// T20: invalid timezone falls back to Asia/Jakarta
$invalid = makeUser(63, 'Invalid TZ', true, false, [User::ROLE_USER], 'Not/AZone');
$data = runWidget($invalid, [$invalid], [], [], '2026-12-22 12:00:00');
$assert($data['timezone'] === 'Asia/Jakarta', 'T20 invalid timezone fallback');
$assert($data['timezone_label'] === 'WIB', 'T20 invalid timezone label WIB');

// T21: project aggregation — 2 users in 1 project, sorted descending, active counts
$projA = makeProject('Project Alpha', 101, makeCustomer('Customer One', 201));
$projB = makeProject('Project Beta', 102, makeCustomer('Customer Two', 202));
$pUser1 = makeUser(71, 'P User 1');
$pUser2 = makeUser(72, 'P User 2');
$data = runWidget($admin, [$pUser1, $pUser2], [
    makeEntry($pUser1, '2026-12-22 08:00:00', '2026-12-22 12:00:00', ['project' => $projA]),
    makeEntry($pUser2, '2026-12-22 09:00:00', null, ['project' => $projA]),
    makeEntry($pUser1, '2026-12-22 13:00:00', '2026-12-22 15:00:00', ['project' => $projB]),
], ['view_all_data'], '2026-12-22 15:00:00');
$pa = findProject($data, 101);
$pb = findProject($data, 102);
$assert($pa !== null && $pb !== null, 'T21 projects aggregated');
$assert($pa['label'] === 'Customer One — Project Alpha', 'T21 project label format, got ' . $pa['label']);
$assert($pa['duration'] === '10:00:00', 'T21 project A duration 10:00:00, got ' . $pa['duration']);
$assert($pa['user_count'] === 2, 'T21 project A user_count 2');
$assert($pa['active_user_count'] === 1, 'T21 project A active_user_count 1');
$assert($pb['duration'] === '02:00:00', 'T21 project B duration 02:00:00');
$assert($pb['user_count'] === 1 && $pb['active_user_count'] === 0, 'T21 project B counts');
$assert($data['projects'][0]['project_id'] === 101, 'T21 sorted descending by duration');
$assert($data['projects'][1]['project_id'] === 102, 'T21 second project B');

// T22: 1 user switching between 2 projects in one day
$switcher = makeUser(73, 'Switcher');
$data = runWidget($admin, [$switcher], [
    makeEntry($switcher, '2026-12-22 08:00:00', '2026-12-22 10:00:00', ['project' => $projA]),
    makeEntry($switcher, '2026-12-22 10:00:00', '2026-12-22 13:00:00', ['project' => $projB]),
], ['view_all_data'], '2026-12-22 14:00:00');
$pa = findProject($data, 101);
$pb = findProject($data, 102);
$assert($pa !== null && $pb !== null, 'T22 both projects present');
$assert($pa['duration'] === '02:00:00' && $pb['duration'] === '03:00:00', 'T22 durations split correctly');
$assert($pa['user_count'] === 1 && $pb['user_count'] === 1, 'T22 user_count per project 1');
$assert($data['projects'][0]['project_id'] === 102, 'T22 larger duration first');

// T23: same project name under two customers must NOT merge (keyed by project_id)
$projSame1 = makeProject('Shared Name', 301, makeCustomer('Cust X', 401));
$projSame2 = makeProject('Shared Name', 302, makeCustomer('Cust Y', 402));
$s1 = makeUser(81, 'Same 1');
$s2 = makeUser(82, 'Same 2');
$data = runWidget($admin, [$s1, $s2], [
    makeEntry($s1, '2026-12-22 08:00:00', '2026-12-22 09:00:00', ['project' => $projSame1]),
    makeEntry($s2, '2026-12-22 08:00:00', '2026-12-22 11:00:00', ['project' => $projSame2]),
], ['view_all_data'], '2026-12-22 12:00:00');
$assert(count($data['projects']) === 2, 'T23 same project name different customer not merged, got ' . count($data['projects']));
$p1 = findProject($data, 301);
$p2 = findProject($data, 302);
$assert($p1 !== null && $p1['duration'] === '01:00:00', 'T23 project 301 duration 01:00:00');
$assert($p2 !== null && $p2['duration'] === '03:00:00', 'T23 project 302 duration 03:00:00');
$assert($data['projects'][0]['project_id'] === 302, 'T23 ordering by duration');

// T24: CSV data payload present and aligned with rows/projects
$assert(isset($data['csv_rows'], $data['csv_projects']), 'T24 csv payload keys exist');
$assert(count($data['csv_rows']) === count($data['rows']), 'T24 csv_rows aligned with rows');
$assert(count($data['csv_projects']) === count($data['projects']), 'T24 csv_projects aligned with projects');

// T25: template uses no inline onclick, data-* attributes, sessionStorage, visibilityState
$tpl = file_get_contents($pluginsDir . '/Resources/views/widget-teamtoday.html.twig');
$assert(!str_contains($tpl, 'onclick='), 'T25 no inline onclick handler');
$assert(str_contains($tpl, 'sessionStorage'), 'T25 auto-refresh stores state in sessionStorage');
$assert(str_contains($tpl, "var key = 'teamToday.autoRefresh';"), 'T25b auto-refresh storage key is fixed global (no uid)');
$assert(!str_contains($tpl, "'teamToday.autoRefresh.' + uid"), 'T25c auto-refresh key not uid-scoped');
$assert(str_contains($tpl, "document.visibilityState === 'visible'"), 'T25 reload only when visible');
$assert(str_contains($tpl, 'data-csv-rows'), 'T25 csv data in data-* attribute');
$assert(str_contains($tpl, 'clearInterval'), 'T25 timer cleaned on disable');
$assert(str_contains($tpl, 'ufeff'), 'T25 UTF-8 BOM in CSV');
$assert(str_contains($tpl, "replace(/^\\s+/, '')"), 'T25 formula injection trim check');
$assert(str_contains($tpl, 'text = "\'" + text'), 'T25 formula injection prefix quote');
$assert(!str_contains($tpl, 'cdn.'), 'T25 no external CDN');


// ===== v1.2.0 tests =====

// T26: backlog #2 — active timer on/after tomorrow boundary excluded from today snapshot
$data = runWidget($admin, [$u1], [
    makeEntry($u1, '2026-12-22 09:00:00', null),
], ['view_all_data'], '2026-12-22 12:00:00');
$row = findRow($data, 1);
$assert($row !== null && $row['status'] === 'working' && $row['duration'] === '03:00:00', 'T26 active today still shows');

$data = runWidget($admin, [$u1], [
    makeEntry($u1, '2026-12-23 01:00:00', null),
], ['view_all_data'], '2026-12-22 12:00:00');
$row = findRow($data, 1);
$assert($row !== null && $row['status'] === 'none' && $row['duration'] === '00:00:00', 'T26b active timer starting tomorrow excluded');
$src = file_get_contents($pluginsDir . '/Widget/TeamToday.php');
$assert(preg_match('/function fetchActiveEntries\(array \$userIds, DateTimeInterface \$tomorrowUtc\)/', $src) === 1, 'T26c fetchActiveEntries signature updated');
$assert(str_contains($src, "->andWhere('t.begin < :tomorrowUtc')"), 'T26d active query has begin < tomorrowUtc');

// T27: backlog #1 — unique uid per instance + unique DOM ids
$dataA = runWidget($admin, [$u1], [], ['view_all_data'], '2026-12-22 12:00:00');
$dataB = runWidget($admin, [$u1], [], ['view_all_data'], '2026-12-22 12:00:00');
$assert(preg_match('/^[a-f0-9]{8}$/', $dataA['uid']) === 1, 'T27 uid alphanumeric 8 chars');
$assert($dataA['uid'] !== $dataB['uid'], 'T27 two instances get different uid');
$assert(isset($dataA['audit_rows']), 'T27 audit payload key present');

function loadXlf(string $pluginsDir, string $locale): array
{
    $path = $pluginsDir . '/Resources/translations/messages.' . $locale . '.xlf';
    $dom = new DOMDocument();
    $dom->load($path);
    $out = [];
    foreach ($dom->getElementsByTagName('trans-unit') as $unit) {
        $out[$unit->getAttribute('resname')] = $unit->getElementsByTagName('target')->item(0)?->textContent ?? '';
    }
    return $out;
}

function renderWidget(string $kimaiDir, string $pluginsDir, array $data, string $locale = 'id'): string
{
    $loader = new \Twig\Loader\FilesystemLoader();
    $loader->addPath($pluginsDir . '/Resources/views', 'team_today');
    $loader->addPath($kimaiDir . '/vendor/kevinpapst/tabler-bundle/templates', 'theme');
    $loader->addPath($kimaiDir . '/vendor/kevinpapst/tabler-bundle/templates', 'Tabler');
    $twig = new \Twig\Environment($loader, ['cache' => false, 'strict_variables' => false]);
    $map = loadXlf($pluginsDir, $locale);
    $twig->addFilter(new \Twig\TwigFilter('trans', static function (string $key, array $params = [], ?string $domain = null) use ($map): string {
        $text = $map[$key] ?? $key;
        foreach ($params as $k => $v) {
            $text = str_replace((string) $k, (string) $v, $text);
        }
        return $text;
    }));
    $twig->addFunction(new \Twig\TwigFunction('icon', static fn (string $name = '', bool $raw = false): string => '<svg data-icon="' . $name . '"></svg>', ['is_safe' => ['html']]));
    $twig->addFunction(new \Twig\TwigFunction('tabler_icon', static fn (string $name = '', bool $raw = false): string => '<svg data-tabler-icon="' . $name . '"></svg>', ['is_safe' => ['html']]));
    $twig->addFunction(new \Twig\TwigFunction('tabler_unique_id', static function (string $prefix = ''): string {
        static $n = 0;
        return $prefix . (++$n);
    }));
    return $twig->render('@team_today/widget-teamtoday.html.twig', ['data' => $data, 'title' => 'team_today.title']);
}

$htmlA = renderWidget($kimaiDir, $pluginsDir, $dataA, 'id');
$htmlB = renderWidget($kimaiDir, $pluginsDir, $dataB, 'id');
foreach (['TeamTodayBox', 'team-today-members', 'team-today-projects', 'TeamTodayExportCsv', 'TeamTodayRefreshBtn', 'TeamTodayAutoRefresh'] as $baseId) {
    $assert(str_contains($htmlA, $baseId . '-' . $dataA['uid']), 'T27 DOM id suffix A ' . $baseId);
    $assert(str_contains($htmlB, $baseId . '-' . $dataB['uid']), 'T27 DOM id suffix B ' . $baseId);
}
$assert(str_contains($htmlA, 'for="TeamTodayAutoRefresh-' . $dataA['uid'] . '"'), 'T27 label for matches auto refresh id');
$assert(str_contains($htmlA, 'data-bs-target="#team-today-members-' . $dataA['uid'] . '"'), 'T27 tab data-bs-target scoped');
$assert(str_contains($htmlA, 'aria-controls="team-today-projects-' . $dataA['uid'] . '"'), 'T27 tab aria-controls scoped');
$assert(!str_contains($htmlA, 'id="TeamTodayBox"'), 'T27 no bare global root id');
$assert(str_contains(file_get_contents($pluginsDir . '/Resources/views/widget-teamtoday.html.twig'), "box.querySelector('[data-team-today-role=\"refresh\"]')"), 'T27 script selects within root box');

// T28: canAudit authorization matrix
TestableTeamToday::$auditQueries = 0;
$guest = makeUser(90, 'Guest');
$data = runWidget($guest, [$guest], [], [], '2026-12-22 12:00:00');
$assert($data['allowed'] === false && $data['can_audit'] === false, 'T28 ROLE_USER no audit');
$assert(TestableTeamToday::$auditQueries === 0, 'T28 ROLE_USER audit query not called');

$lead2 = makeUser(91, 'Lead 2', true, false, [User::ROLE_TEAMLEAD]);
$data = runWidget($lead2, [$lead2], [], ['view_other_timesheet', 'view_rate_other_timesheet'], '2026-12-22 12:00:00');
$assert($data['allowed'] === true && $data['can_audit'] === false, 'T28 teamlead canAudit false even with view_rate_other_timesheet');
$assert(TestableTeamToday::$auditQueries === 0, 'T28 teamlead audit query not called');

$admin2 = makeUser(92, 'Admin 2', true, false, [User::ROLE_ADMIN]);
$data = runWidget($admin2, [$u1], [], ['view_all_data', 'view_other_timesheet', 'view_rate_other_timesheet'], '2026-12-22 12:00:00');
$assert($data['can_audit'] === true, 'T28 admin canAudit true');
$assert(TestableTeamToday::$auditQueries === 1, 'T28 admin audit query called once');

$super2 = makeUser(93, 'Super 2', true, false, [User::ROLE_SUPER_ADMIN]);
$data = runWidget($super2, [$u1], [], [], '2026-12-22 12:00:00');
$assert($data['can_audit'] === true, 'T28 superadmin canAudit true without grants');
$assert(TestableTeamToday::$auditQueries === 2, 'T28 superadmin audit query called');

// T29: audit filters — active end NULL excluded, exported excluded, month/tomorrow window
$auditActor = $admin2;
$grantsAudit = ['view_all_data', 'view_other_timesheet', 'view_rate_other_timesheet'];
$data = runWidget($auditActor, [$u1], [
    makeEntry($u1, '2026-12-22 08:00:00', null, ['billable' => true, 'rate' => 0, 'description' => '']), // active -> excluded
    makeEntry($u1, '2026-12-22 08:00:00', '2026-12-22 09:00:00', ['billable' => true, 'rate' => 0, 'description' => 'ok', 'exported' => true]), // exported -> excluded
    makeEntry($u1, '2026-11-30 08:00:00', '2026-11-30 09:00:00', ['billable' => true, 'rate' => 0, 'description' => 'ok']), // before month -> excluded
    makeEntry($u1, '2026-12-23 01:00:00', '2026-12-23 02:00:00', ['billable' => true, 'rate' => 0, 'description' => 'ok']), // tomorrow -> excluded
    makeEntry($u1, '2026-12-10 08:00:00', '2026-12-10 09:00:00', ['billable' => true, 'rate' => 0, 'description' => 'ok']), // included
], $grantsAudit, '2026-12-22 12:00:00');
$assert($data['audit_total_count'] === 1 && count($data['audit_rows']) === 1, 'T29 only in-window finished non-exported included, got ' . $data['audit_total_count']);
$assert($data['audit_rows'][0]['date'] === '2026-12-10', 'T29 audit row local date');

// T30: flag detection rules
$data = runWidget($auditActor, [$u1], [
    makeEntry($u1, '2026-12-05 08:00:00', '2026-12-05 09:00:00', ['billable' => true, 'rate' => 0, 'description' => 'ok']), // rate_zero
    makeEntry($u1, '2026-12-06 08:00:00', '2026-12-06 09:00:00', ['billable' => false, 'rate' => 0, 'description' => 'ok']), // non-billable zero: no flag
    makeEntry($u1, '2026-12-07 08:00:00', '2026-12-07 09:00:00', ['billable' => true, 'rate' => 50000, 'description' => null]), // empty_desc
    makeEntry($u1, '2026-12-08 08:00:00', '2026-12-08 09:00:00', ['billable' => true, 'rate' => 50000, 'description' => '   ']), // empty_desc whitespace
    makeEntry($u1, '2026-12-09 08:00:00', '2026-12-09 09:00:00', ['billable' => true, 'rate' => 50000, 'description' => 'ok', 'duration' => 43199]), // no long flag
    makeEntry($u1, '2026-12-10 08:00:00', '2026-12-10 20:00:00', ['billable' => true, 'rate' => 50000, 'description' => 'ok', 'duration' => 43200]), // long_duration
], $grantsAudit, '2026-12-22 12:00:00');
$assert($data['audit_total_count'] === 4, 'T30 four flagged entries, got ' . $data['audit_total_count']);
$assert($data['rate_zero_count'] === 1, 'T30 rate_zero only billable=true & rate=0, got ' . $data['rate_zero_count']);
$assert($data['empty_desc_count'] === 2, 'T30 empty_desc null+whitespace, got ' . $data['empty_desc_count']);
$assert($data['long_duration_count'] === 1, 'T30 long_duration 43200 only, got ' . $data['long_duration_count']);

// T31: privacy — no rate/internal_rate/hourly_rate/description keys or values in data or HTML
$secretDesc = 'RAHASIA-DESC-XYZ';
$data = runWidget($auditActor, [$u1], [
    makeEntry($u1, '2026-12-11 08:00:00', '2026-12-11 20:00:00', ['billable' => true, 'rate' => 0, 'description' => $secretDesc, 'duration' => 43200]),
], $grantsAudit, '2026-12-22 12:00:00');
$assert(isset($data['audit_rows'][0]), 'T31 audit row present');
$rowKeys = array_keys($data['audit_rows'][0]);
sort($rowKeys);
$assert($rowKeys === ['date', 'duration', 'flags', 'project', 'user'], 'T31 audit row keys exact, got ' . implode(',', $rowKeys));
$encoded = json_encode($data);
$assert(!str_contains($encoded, $secretDesc), 'T31 description not leaked into data');
foreach (['"rate"', '"internal_rate"', '"hourly_rate"', '"description"'] as $needle) {
    $assert(!str_contains($encoded, $needle), 'T31 forbidden key absent ' . $needle);
}
$html = renderWidget($kimaiDir, $pluginsDir, $data, 'id');
$assert(!str_contains($html, $secretDesc), 'T31 description not leaked into HTML');

// T32: truncation at >50 rows
$many = [];
for ($i = 1; $i <= 55; $i++) {
    $begin = sprintf('2026-12-%02d %02d:00:00', 1 + intdiv($i - 1, 4), 2 + ($i % 4));
    $end = sprintf('2026-12-%02d %02d:30:00', 1 + intdiv($i - 1, 4), 2 + ($i % 4));
    $many[] = makeEntry($u1, $begin, $end, ['billable' => true, 'rate' => 0, 'description' => 'ok']);
}
$data = runWidget($auditActor, [$u1], $many, $grantsAudit, '2026-12-22 22:00:00');
$assert($data['audit_total_count'] === 55, 'T32 audit_total_count 55, got ' . $data['audit_total_count']);
$assert($data['audit_truncated'] === true, 'T32 audit_truncated true');
$assert(count($data['audit_rows']) === 50, 'T32 audit_rows capped at 50, got ' . count($data['audit_rows']));
$assert($data['rate_zero_count'] === 55, 'T32 per-flag count uses all flagged rows, got ' . $data['rate_zero_count']);
$dates = array_column($data['audit_rows'], 'date');
$sorted = $dates;
rsort($sorted);
$assert($dates === $sorted, 'T32 audit rows sorted newest first');

// T33: Twig render audit true/false, both locales, no broken markers, no onclick, CSV formula sanitization
$auditHtmlId = renderWidget($kimaiDir, $pluginsDir, $data, 'id');
$auditHtmlEn = renderWidget($kimaiDir, $pluginsDir, $data, 'en');
foreach (['id' => $auditHtmlId, 'en' => $auditHtmlEn] as $loc => $rendered) {
    $assert(str_contains($rendered, 'team-today-tab-audit-' . $data['uid']), 'T33 ' . $loc . ' audit tab rendered');
    $assert(str_contains($rendered, 'team-today-audit-' . $data['uid']), 'T33 ' . $loc . ' audit panel rendered');
    $assert(str_contains($rendered, 'data-csv-audit='), 'T33 ' . $loc . ' data-csv-audit present when can_audit');
    $assert(str_contains($rendered, 'data-csv-header-audit='), 'T33 ' . $loc . ' header audit present');
    $assert(substr_count($rendered, 'onclick=') === 0, 'T33 ' . $loc . ' no onclick');
    $assert(substr_count($rendered, '{{') === 0 && substr_count($rendered, '{%') === 0, 'T33 ' . $loc . ' broken_marker=0');
    $assert(preg_match('/team_today\.[a-z_]+/', $rendered) === 0, 'T33 ' . $loc . ' untranslated_keys=0');
}
$assert(str_contains($auditHtmlId, 'Temuan'), 'T33 id locale flag header');
$assert(str_contains($auditHtmlId, 'Menampilkan 50 baris terbaru dari 55 temuan.'), 'T33 id truncation note');
$assert(str_contains($auditHtmlEn, 'Flags'), 'T33 en locale flag header');
$assert(str_contains($auditHtmlEn, 'Showing the latest 50 of 55 findings.'), 'T33 en truncation note');

// empty audit findings with can_audit true still shows tab + audit_empty
$dataEmptyAudit = runWidget($auditActor, [$u1], [], $grantsAudit, '2026-12-22 12:00:00');
$assert($dataEmptyAudit['can_audit'] === true && $dataEmptyAudit['audit_total_count'] === 0, 'T33b can_audit true with empty findings');
$htmlEmptyId = renderWidget($kimaiDir, $pluginsDir, $dataEmptyAudit, 'id');
$htmlEmptyEn = renderWidget($kimaiDir, $pluginsDir, $dataEmptyAudit, 'en');
$assert(str_contains($htmlEmptyId, 'Tidak ada temuan audit bulan ini.'), 'T33b empty audit message id');
$assert(str_contains($htmlEmptyEn, 'No audit findings this month.'), 'T33b empty audit message en');

// can_audit false: no audit tab/panel/data attrs at all
$noAuditData = runWidget($lead2, [$lead2], [], ['view_other_timesheet', 'view_rate_other_timesheet'], '2026-12-22 12:00:00');
$noAuditHtml = renderWidget($kimaiDir, $pluginsDir, $noAuditData, 'id');
$assert($noAuditData['can_audit'] === false, 'T33c can_audit false');
$assert(!str_contains($noAuditHtml, 'team-today-tab-audit'), 'T33c no audit tab');
$assert(!str_contains($noAuditHtml, 'team-today-audit-'), 'T33c no audit panel');
$assert(preg_match('/\\sdata-csv-audit="/', $noAuditHtml) === 0, 'T33c no data-csv-audit attribute');
$assert(preg_match('/\\sdata-csv-header-audit="/', $noAuditHtml) === 0, 'T33c no audit header attribute');

// CSV formula sanitization: leading '=' value remains raw in data-* for JS csvCell to prefix with quote
$csvInj = makeEntry($u1, '2026-12-22 08:00:00', '2026-12-22 09:00:00', ['project' => makeProject('=HYPERLINK("x")', 777, makeCustomer('=2+2', 888))]);
$injData = runWidget($admin, [$u1], [$csvInj], ['view_all_data'], '2026-12-22 12:00:00');
$injHtml = renderWidget($kimaiDir, $pluginsDir, $injData, 'id');
$assert(str_contains($injHtml, 'HYPERLINK'), 'T33d csv payload carries formula cell (entity-escaped)');
$assert(!str_contains($injHtml, '="=HYPERLINK'), 'T33d raw attribute injection blocked');
$assert(str_contains(file_get_contents($pluginsDir . '/Resources/views/widget-teamtoday.html.twig'), "text = \"'\" + text"), 'T33d JS prefixes quote for formula injection');

// T34: XLF key parity / no duplicate ids
$domId = new DOMDocument();
$domId->load($pluginsDir . '/Resources/translations/messages.id.xlf');
$domEn = new DOMDocument();
$domEn->load($pluginsDir . '/Resources/translations/messages.en.xlf');
$idKeys = [];
foreach ($domId->getElementsByTagName('trans-unit') as $u) { $idKeys[] = $u->getAttribute('id'); }
$enKeys = [];
foreach ($domEn->getElementsByTagName('trans-unit') as $u) { $enKeys[] = $u->getAttribute('id'); }
$assert(count($idKeys) === count($enKeys) && count($idKeys) > 33, 'T34 XLF same trans-unit count > 33');
$assert(count($idKeys) === count(array_unique($idKeys)), 'T34 no duplicate trans-unit ids');
foreach (['team_today.tab_audit', 'team_today.audit_empty', 'team_today.audit_truncated', 'team_today.flag_rate_zero', 'team_today.flag_empty_desc', 'team_today.flag_long_duration', 'team_today.col_flags'] as $key) {
    $assert(str_contains(file_get_contents($pluginsDir . '/Resources/translations/messages.id.xlf'), 'resname="' . $key . '"'), 'T34 id xlf has ' . $key);
    $assert(str_contains(file_get_contents($pluginsDir . '/Resources/translations/messages.en.xlf'), 'resname="' . $key . '"'), 'T34 en xlf has ' . $key);
}

echo "PASS ({$checks} assertions)\n";
