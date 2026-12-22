<?php

declare(strict_types=1);

require '/opt/kimai/vendor/autoload.php';

use App\Entity\Activity;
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

    protected function fetchEntries(array $userIds, DateTimeImmutable $todayUtc, DateTimeImmutable $tomorrowUtc): array
    {
        return array_values(array_filter(
            $this->entries,
            static fn (Timesheet $ts): bool => in_array($ts->getUser()?->getId(), $userIds, true)
        ));
    }

    protected function isGranted(string $permission): bool
    {
        return in_array($permission, $this->grants, true);
    }

    protected function getNow(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->fixedNow, new DateTimeZone('Asia/Jakarta'));
    }
}

function makeUser(int $id, string $name, bool $enabled = true, bool $system = false, array $roles = [User::ROLE_USER]): User
{
    $user = new User();
    $user->setUsername('user' . $id);
    $user->setAlias($name);
    $user->setEnabled($enabled);
    $user->setSystemAccount($system);
    $user->setRoles($roles);

    $prop = new ReflectionProperty(User::class, 'id');
    $prop->setAccessible(true);
    $prop->setValue($user, $id);

    return $user;
}

function makeEntry(User $user, string $begin, ?string $end, string $project = 'Project A', string $activity = 'Activity A'): Timesheet
{
    $tz = new DateTimeZone('Asia/Jakarta');
    $ts = new Timesheet();
    $ts->setUser($user);

    if ($project !== '') {
        $p = new Project();
        $p->setName($project);
        $ts->setProject($p);
    }
    if ($activity !== '') {
        $a = new Activity();
        $a->setName($activity);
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
$assert($data['counts']['working'] === 1, 'T1 count working');

// T2: active cross-midnight yesterday 23:00 - now 08:00 => 08:00:00
$data = runWidget($admin, [$u1], [makeEntry($u1, '2026-12-21 23:00:00', null)], ['view_all_data'], '2026-12-22 08:00:00');
$row = findRow($data, 1);
$assert($row !== null && $row['status'] === 'working', 'T2 status working');
$assert($row['duration'] === '08:00:00', 'T2 duration 08:00:00');
$assert($row['cross_day'] === true, 'T2 cross-day flag');
$assert($row['start'] === '21/12 23:00:00', 'T2 start date+time');

// T3: stopped cross-midnight yesterday 22:00 -> today 02:00 => 02:00:00 done
$data = runWidget($admin, [$u1], [makeEntry($u1, '2026-12-21 22:00:00', '2026-12-22 02:00:00')], ['view_all_data'], '2026-12-22 08:00:00');
$row = findRow($data, 1);
$assert($row !== null && $row['status'] === 'done', 'T3 status done');
$assert($row['duration'] === '02:00:00', 'T3 duration 02:00:00');
$assert($row['cross_day'] === true, 'T3 cross-day flag');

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
    makeEntry($nameC, '2026-12-22 09:00:00', null), // working
    makeEntry($nameA, '2026-12-22 08:00:00', '2026-12-22 09:00:00'), // done
    makeEntry($nameB, '2026-12-22 10:00:00', '2026-12-22 11:00:00'), // done
    // nameD none
];
$data = runWidget($admin, [$nameD, $nameC, $nameB, $nameA], $entries, ['view_all_data'], '2026-12-22 12:00:00');
$order = array_map(static fn (array $r): string => $r['name'], $data['rows']);
$assert($order === ['C User', 'A User', 'B User', 'D User'], 'T11 ordering: ' . implode(', ', $order));
$assert($data['total_duration'] === '05:00:00', 'T11 total duration 05:00:00, got ' . $data['total_duration']);
$assert($data['generated_at'] === '12:00:00' && $data['timezone'] === 'Asia/Jakarta', 'T11 snapshot/timezone');

// T12: static checks for query semantics
$src = file_get_contents('/opt/kimai/var/plugins/TeamTodayBundle/Widget/TeamToday.php');
$assert(str_contains($src, 't.end IS NULL OR (t.begin < :tomorrowUtc AND t.end > :todayUtc)'), 'T12 DQL overlap condition present');
$assert(!str_contains($src, 'countActiveUsers('), 'T12 does not use countActiveUsers');
$assert(!str_contains($src, 'date_tz') && !str_contains($src, 't.date'), 'T12 does not rely on date_tz/t.date');
$assert(str_contains($src, "TIMEZONE = 'Asia/Jakarta'"), 'T12 Asia/Jakarta timezone');

// T13: translations XML well-formed and keys present
foreach (['messages.id.xlf', 'messages.en.xlf'] as $file) {
    $path = '/opt/kimai/var/plugins/TeamTodayBundle/Resources/translations/' . $file;
    $dom = new DOMDocument();
    $assert($dom->load($path) === true, 'T13 XML valid ' . $file);
    $content = file_get_contents($path);
    foreach (['team_today.title', 'team_today.status_working', 'team_today.status_done', 'team_today.status_none', 'team_today.cross_day'] as $key) {
        $assert(str_contains($content, 'resname="' . $key . '"'), 'T13 ' . $file . ' has ' . $key);
    }
}

echo "PASS ({$checks} assertions)\n";
