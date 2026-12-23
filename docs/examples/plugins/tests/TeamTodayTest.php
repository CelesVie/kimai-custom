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

    protected function fetchActiveEntries(array $userIds): array
    {
        return array_values(array_filter(
            $this->entries,
            static fn (Timesheet $ts): bool => $ts->getEnd() === null
                && in_array($ts->getUser()?->getId(), $userIds, true)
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
$assert(substr_count($src, 'createQueryBuilder') === 2, 'T12 exactly 2 query builders (no N+1)');
$assert(substr_count($src, '->getQuery()->getResult()') === 2, 'T12 exactly 2 query executions');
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
$assert(str_contains($tpl, "document.visibilityState === 'visible'"), 'T25 reload only when visible');
$assert(str_contains($tpl, 'data-csv-rows'), 'T25 csv data in data-* attribute');
$assert(str_contains($tpl, 'clearInterval'), 'T25 timer cleaned on disable');
$assert(str_contains($tpl, 'ufeff'), 'T25 UTF-8 BOM in CSV');
$assert(str_contains($tpl, "replace(/^\\s+/, '')"), 'T25 formula injection trim check');
$assert(str_contains($tpl, 'text = "\'" + text'), 'T25 formula injection prefix quote');
$assert(!str_contains($tpl, 'cdn.'), 'T25 no external CDN');

echo "PASS ({$checks} assertions)\n";
