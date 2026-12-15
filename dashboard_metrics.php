<?php
/** Pure analytics; timestamps are normalized by the Bitrix adapter. */
function marketingWorkingDays($start, $end, array $calendar)
{
    if (!$start || !$end || $end < $start) { return null; }
    $day = (new DateTimeImmutable('@' . $start))->setTimezone(new DateTimeZone($calendar['timezone']))->setTime(0, 0);
    $last = (new DateTimeImmutable('@' . $end))->setTimezone($day->getTimezone())->setTime(0, 0);
    $count = 0;
    while ($day <= $last) {
        if (marketingWorkingDate($day, $calendar)) { ++$count; }
        $day = $day->modify('+1 day');
    }
    return $count;
}
function marketingWorkingDate(DateTimeImmutable $day, array $calendar)
{
    $date = $day->format('Y-m-d');
    return in_array($date, $calendar['working_dates'], true) ||
        (!in_array((int)$day->format('N'), $calendar['weekends'], true) &&
         !in_array($date, $calendar['holidays'], true) &&
         !in_array($day->format('j.n'), $calendar['annual_holidays'], true));
}

// Each interval is half-open so a transition never counts the same time twice.
function marketingTimelineDays(array $segments, array $calendar)
{
    $zone = new DateTimeZone($calendar['timezone']);
    $total = 0;
    $durations = [];
    foreach ($segments as $segment) {
        $day = (new DateTimeImmutable('@'.$segment['from']))->setTimezone($zone)->setTime(0, 0);
        $duration = 0;
        while ($day->getTimestamp() < $segment['to']) {
            $next = $day->modify('+1 day');
            if (marketingWorkingDate($day, $calendar)) {
                $start = max($day->getTimestamp(), $segment['from']);
                $end = min($next->getTimestamp(), $segment['to']);
                $duration += ($end - $start) / ($next->getTimestamp() - $day->getTimestamp());
            }
            $day = $next;
        }
        $total += $duration;
        $durations[] = (int)round($duration);
    }
    return ['total'=>(int)round($total), 'segments'=>$durations];
}

function marketingOverdueDays($deadline, $closed, array $calendar)
{
    if ($closed <= $deadline) { return 0; }
    $first = (new DateTimeImmutable('@'.$deadline))
        ->setTimezone(new DateTimeZone($calendar['timezone']))
        ->setTime(0, 0)->modify('+1 day')->getTimestamp();
    return $closed < $first ? 0 : marketingWorkingDays($first, $closed, $calendar);
}

function marketingFieldAt(array $task, $field, $cutoff)
{
    $value = $task[$field === 'STATUS' ? 'status' : 'stage'];
    foreach (array_reverse($task['logs']) as $log) {
        if ($log['at'] < $cutoff) { break; }
        if ($log['field'] === $field) { $value = (int)$log['from']; }
    }
    return $value;
}

function marketingDashboardStatus($status)
{
    return (int)$status === 1 ? 2 : (int)$status;
}

function marketingStatusAt(array $task, $cutoff)
{
    $status = marketingDashboardStatus(marketingFieldAt($task, 'STATUS', $cutoff));
    // Older records may have a completion date but no corresponding status event.
    if ($status === 5 && $task['closed'] && $task['closed'] >= $cutoff) {
        foreach (array_reverse($task['logs']) as $log) {
            if ($log['at'] < $cutoff) { break; }
            if ($log['field'] === 'STATUS') { return $status; }
        }
        return 0;
    }
    return $status;
}

function marketingTaskTimeline(array $task, $field, $cutoff, $defaultStage = null)
{
    if (!$task['created'] || $task['created'] >= $cutoff) { return null; }

    $completion = null;
    if (marketingStatusAt($task, $cutoff) === 5) {
        foreach (array_reverse($task['logs']) as $log) {
            if ($log['at'] < $cutoff && $log['field'] === 'STATUS' && (int)$log['to'] === 5) {
                $completion = $log['at'];
                break;
            }
        }
        if ($task['closed'] && $task['closed'] < $cutoff) {
            $completion = max($completion ?? 0, $task['closed']);
        }
    }

    $events = array_values(array_filter($task['logs'], static function ($log) use ($field) {
        return $log['field'] === $field;
    }));
    if ($field === 'STAGE_ID' && !$events) { return null; }

    $end = max($task['created'], $completion ?? $cutoff);
    $cursor = $task['created'];
    $state = isset($events[0]) ? (int)$events[0]['from'] : null;
    $segments = [];
    foreach ($events as $log) {
        if ($log['at'] > $end || $log['at'] >= $cutoff) { break; }
        $at = max($cursor, $log['at']);
        if ($at > $cursor) {
            $segments[] = ['state'=>$state === (int)$log['from'] ? $state : null, 'from'=>$cursor, 'to'=>$at];
        }
        $cursor = $at;
        $state = (int)$log['to'];
    }
    if ($cursor < $end) {
        // The next event can confirm state in an interval ending before the event.
        $expected = marketingFieldAt($task, $field, $end + (int)($completion !== null));
        $segments[] = ['state'=>$state === $expected ? $state : null, 'from'=>$cursor, 'to'=>$end];
    }
    if ($field === 'STATUS') {
        $merged = [];
        foreach ($segments as $segment) {
            if ($segment['state'] !== null) {
                $segment['state'] = marketingDashboardStatus($segment['state']);
            }
            $last = count($merged) - 1;
            if ($last >= 0 && $segment['state'] === 2 && $merged[$last]['state'] === 2) {
                $merged[$last]['to'] = $segment['to'];
            } else {
                $merged[] = $segment;
            }
        }
        $segments = $merged;
    }
    if ($field === 'STAGE_ID' && $defaultStage !== null) {
        foreach ($segments as &$segment) {
            if ($segment['state'] === 0) { $segment['state'] = $defaultStage; }
        }
        unset($segment);
    }
    return ['segments'=>$segments, 'seconds'=>$end - $task['created'], 'completed'=>$completion !== null];
}

function marketingTaskInScope(array $task, $cutoff, array $statuses, array $stages, $defaultStage, ?array $creatorIds)
{
    if (isset($task['included']) && !$task['included']) { return false; }
    if ($creatorIds !== null && !isset($creatorIds[$task['creator'] ?? 0])) { return false; }
    if (!$task['created'] || $task['created'] >= $cutoff) { return false; }
    if ($statuses && !in_array(marketingStatusAt($task, $cutoff), $statuses, true)) { return false; }
    if (!$stages) { return true; }
    $stage = marketingFieldAt($task, 'STAGE_ID', $cutoff) ?: $defaultStage;
    return in_array($stage, $stages, true);
}

function marketingMonthlyActivity(array $tasks, DateTimeImmutable $from, DateTimeImmutable $to, $now, array $statuses, array $stages, $defaultStage, ?array $creatorIds, $historyAvailable)
{
    $cutoff = min($to->getTimestamp(), $now + 1);
    $months = [];
    for ($month = $from->modify('first day of this month'); $month->getTimestamp() < $cutoff; $month = $next) {
        $next = $month->modify('first day of next month');
        $start = max($month->getTimestamp(), $from->getTimestamp());
        $end = min($next->getTimestamp(), $cutoff);
        $row = ['created'=>0, 'closed'=>0, 'waiting'=>$historyAvailable ? 0 : null];
        foreach ($tasks as $task) {
            if (!marketingTaskInScope($task, $end, $statuses, $stages, $defaultStage, $creatorIds)) { continue; }
            if ($task['created'] >= $start) { ++$row['created']; }
            if ($task['closed'] && $task['closed'] >= $start && $task['closed'] < $end) { ++$row['closed']; }
            if ($historyAvailable && marketingStatusAt($task, $end) === 2) { ++$row['waiting']; }
        }
        $months[$month->format('m.Y')] = $row;
    }
    return $months;
}

function marketingIsReturn(array $log, array $stageMap)
{
    $returned = $log['field'] === 'STATUS' && in_array((int)$log['from'],[4,5],true) && in_array((int)$log['to'],[1,2,3],true);
    if ($log['field'] === 'STAGE_ID') { $returned = ($stageMap[(int)$log['from']] ?? '') === 'review' && ($stageMap[(int)$log['to']] ?? '') === 'work'; }
    return $returned;
}

function marketingReport(array $tasks, $from, $to, $now, $staleDays, array $calendar, array $stageMap, array $availability, array $statuses = [], array $stages = [], $defaultStage = null, ?array $creatorIds = null, array $userDepartments = [])
{
    $cutoff = min($to, $now + 1);
    $returnTimes = [];
    $report = [
        'tasks'=>0, 'statuses'=>array_fill(0, 8, 0), 'statusOptions'=>array_fill(0, 8, 0), 'rows'=>[], 'taskReturns'=>[], 'deadlineTasks'=>[], 'taskHours'=>[],
        'employees'=>[], 'initiators'=>[], 'departments'=>[], 'tags'=>[], 'closed'=>0, 'withDeadline'=>0,
        'onTime'=>0, 'returns'=>0, 'stale'=>[], 'hours'=>0,
    ];
    foreach ($tasks as $id => $task) {
        if (!marketingTaskInScope($task, $cutoff, [], $stages, $defaultStage, $creatorIds)) { continue; }
        $status = marketingStatusAt($task, $cutoff);
        $completed = $status === 5;
        if ($completed && $task['closed'] && $task['closed'] < $from) { continue; }
        $matchesStatus = !$statuses || in_array($status, $statuses, true);
        if (!isset($report['statuses'][$status]) || (!$availability['history'] && $cutoff <= $now)) {
            $status = 0;
        }
        // Keep counts for the other choices when a status filter is active.
        ++$report['statusOptions'][$status];
        if (!$matchesStatus) { continue; }
        ++$report['tasks'];
        ++$report['statuses'][$status];
        $end = $task['closed'] && $task['closed'] < $cutoff ? $task['closed'] : $cutoff - 1;
        $row = [
            'id'=>$id, 'title'=>$task['title'], 'status'=>$status, 'responsible'=>$task['responsible'],
            'days'=>marketingWorkingDays($task['start'] ?: $task['created'], $end, $calendar),
            'returns'=>0, 'hours'=>0, 'members'=>[], 'employeeHours'=>[],
        ];
        $user = $task['responsible'];
        if (!isset($report['employees'][$user])) { $report['employees'][$user] = ['tasks'=>0,'done'=>0,'returns'=>0,'stale'=>0,'hours'=>0]; }
        ++$report['employees'][$user]['tasks'];
        $statusKey = 'status_' . $status;
        $report['employees'][$user][$statusKey] = ($report['employees'][$user][$statusKey] ?? 0) + 1;
        foreach (array_unique(array_merge([$user], $task['accomplices'])) as $member) { $row['members'][$member] = true; }
        $closedInPeriod = $task['closed'] && $task['closed'] >= $from && $task['closed'] < $cutoff && $completed;
        if ($closedInPeriod) {
            ++$report['closed']; ++$report['employees'][$user]['done'];
            if ($task['deadline']) {
                $overdue = marketingOverdueDays($task['deadline'], $task['closed'], $calendar);
                $report['deadlineTasks'][$id] = $overdue;
                ++$report['withDeadline'];
                $report['onTime'] += (int)($overdue === 0);
            }
        }
        $report['taskReturns'][$id] = 0;
        $lastActivity = $task['created'];
        foreach ($task['logs'] as $log) {
            if ($log['at'] < $cutoff) { $lastActivity = max($lastActivity, $log['at']); }
            if ($log['at'] < $from || $log['at'] >= $cutoff) { continue; }
            $returned = marketingIsReturn($log, $stageMap);
            // A simultaneous STATUS + STAGE_ID change counts as one return.
            if ($returned && !isset($returnTimes[$id][$log['at']])) {
                $returnTimes[$id][$log['at']] = true; ++$report['returns']; ++$report['taskReturns'][$id]; ++$row['returns']; ++$report['employees'][$user]['returns'];
            }
        }
        if ($task['changed'] && $task['changed'] < $cutoff) { $lastActivity = max($lastActivity,$task['changed']); }
        $idleDays = $completed || $status === 7 ? 0 : marketingOverdueDays($lastActivity, $cutoff - 1, $calendar);
        $isStale = $idleDays > $staleDays;
        if ($isStale) {
            $report['stale'][$id] = ['title'=>$task['title'],'days'=>$idleDays,'returns'=>$returnTimes[$id] ?? []];
            ++$report['employees'][$user]['stale'];
        }
        $taskHours = 0;
        foreach ($task['elapsed'] as $entry) {
            if ($entry['at'] < $from || $entry['at'] >= $cutoff) { continue; }
            $hours = $entry['seconds'] / 3600; $report['hours'] += $hours; $row['hours'] += $hours; $taskHours += $hours;
            $worker = $entry['user'];
            $row['employeeHours'][$worker] = ($row['employeeHours'][$worker] ?? 0) + $hours;
            if (!isset($report['employees'][$worker])) { $report['employees'][$worker] = ['tasks'=>0,'done'=>0,'returns'=>0,'stale'=>0,'hours'=>0]; }
            $report['employees'][$worker]['hours'] += $hours;
        }
        if ($taskHours > 0) { $report['taskHours'][$id] = $taskHours; }
        $creator = $task['creator'] ?? 0;
        $departmentIds = array_unique($userDepartments[$creator] ?? []) ?: [0];
        $taskMetrics = [
            'tasks'=>1, $statusKey=>1,
            'done'=>(int)$closedInPeriod,
            'returns'=>$report['taskReturns'][$id],
            'stale'=>(int)$isStale,
            'hours'=>$taskHours,
        ];
        $groups = [
            'initiators'=>[$creator],
            'departments'=>$departmentIds,
            'tags'=>array_unique($task['tags'] ?? []),
        ];
        foreach ($groups as $dimension=>$ids) {
            foreach ($ids as $groupId) {
                foreach ($taskMetrics as $key=>$value) {
                    $report[$dimension][$groupId][$key] = ($report[$dimension][$groupId][$key] ?? 0) + $value;
                }
            }
        }
        $report['rows'][$id] = $row;
    }
    $report['percent'] = $report['withDeadline'] ? round(100 * $report['onTime'] / $report['withDeadline'],1) : null;
    return $report;
}
/** Bitrix log values may contain a formatted local date or a Unix timestamp. */
function marketingLogDeadline($value, DateTimeZone $zone)
{
    $value = trim((string)$value);
    if ($value === '' || $value === '0' || $value === '0000-00-00 00:00:00') { return null; }
    if (preg_match('/^\d{9,10}$/D', $value)) { return (int)$value; }
    $parts = date_parse($value);
    if ($parts['error_count'] || $parts['warning_count'] || !$parts['year'] || !$parts['month'] || !$parts['day']) {
        return false;
    }
    return (new DateTimeImmutable($value, $zone))->getTimestamp();
}

function marketingDeadlineHistory(array $logs, $cutoff, array $calendar)
{
    $zone = new DateTimeZone($calendar['timezone']);
    $changes = [];
    $count = 0;
    $net = 0;
    $complete = true;
    foreach ($logs as $log) {
        if ($log['field'] !== 'DEADLINE' || $log['at'] >= $cutoff) { continue; }
        $from = marketingLogDeadline($log['from'], $zone);
        $to = marketingLogDeadline($log['to'], $zone);
        $days = null;
        if ($from === false || $to === false) {
            $complete = false;
        } elseif ($from === $to) {
            continue;
        } elseif ($from !== null && $to !== null) {
            ++$count;
            $days = $to > $from ? marketingOverdueDays($from, $to, $calendar)
                : -marketingOverdueDays($to, $from, $calendar);
            $net += $days;
        }
        $changes[] = ['at'=>$log['at'], 'from'=>$from, 'to'=>$to, 'days'=>$days];
    }
    return compact('changes','count','net','complete');
}
