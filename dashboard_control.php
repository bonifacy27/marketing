<?php
const MARKETING_CONTROL_DEFAULTS = [
    'critical'=>5, 'soon'=>2, 'idle'=>5, 'long_idle'=>10,
    'waiting'=>3, 'review'=>2, 'long'=>10, 'returns'=>2,
];

/** Open tasks at a point in time. Keep a single risk row even when several rules match. */
function marketingControl(array $tasks, $at, array $config, array $stageMap, $history, array $statuses, array $stages, $defaultStage, ?array $creators)
{
    $limits = $config['control'];
    $result = ['open'=>0, 'issues'=>[], 'people'=>[], 'counts'=>[], 'sides'=>['worker'=>[], 'reviewer'=>[]], 'unknown'=>0];
    $cache = [];
    $zone = new DateTimeZone($config['timezone']);
    $days = static function ($from, $to) use (&$cache, $config, $zone) {
        if ($from >= $to) { return 0; }
        $key = (new DateTimeImmutable('@'.$from))->setTimezone($zone)->format('Ymd').':'.
            (new DateTimeImmutable('@'.$to))->setTimezone($zone)->format('Ymd');
        if (!isset($cache[$key])) { $cache[$key] = marketingOverdueDays($from, $to, $config); }
        return $cache[$key];
    };
    foreach ($tasks as $id=>$task) {
        if (!marketingTaskInScope($task, $at+1, $statuses, $stages, $defaultStage, $creators)) { continue; }
        $status = marketingStatusAt($task, $at+1);
        if (in_array($status, [5,7], true)) { continue; }
        $user = $task['responsible'];
        ++$result['open'];
        if (!isset($result['people'][$user])) {
            $result['people'][$user] = ['open'=>0, 'total'=>0, 'levels'=>[0,0,0]];
        }
        $person = &$result['people'][$user];
        ++$person['open'];
        $last = $task['created'];
        if ($task['changed'] && $task['changed'] <= $at) { $last = max($last, $task['changed']); }
        $since = null;
        $returned = [];
        foreach ($task['logs'] as $log) {
            if ($log['at'] > $at) { break; }
            $last = max($last, $log['at']);
            if ($log['field'] === 'STATUS' && marketingDashboardStatus($log['from']) !== marketingDashboardStatus($log['to'])) {
                $since = marketingDashboardStatus($log['to']) === $status ? $log['at'] : null;
            }
            if (marketingIsReturn($log, $stageMap)) { $returned[$log['at']] = true; }
        }
        if (!$since && $status === 2 && $history) { $since = $task['created']; }
        if (!$since && $status === 3 && $task['start'] && $task['start'] <= $at) { $since = $task['start']; }
        $age = $since ? $days($since, $at) : null;
        if ($age === null && in_array($status, [2,3,4], true)) { ++$result['unknown']; }
        $idle = $days($last, $at);
        $late = $task['deadline'] ? $days($task['deadline'], $at) : 0;
        $returns = $history ? count($returned) : null;
        $points = [];
        if ($late) {
            $points['late'] = $late > $limits['critical'] ? 30 : ($late > 3 ? 20 : 10);
        } elseif (!$task['deadline']) {
            $points['missing'] = 5;
        } elseif ($days($at, $task['deadline']) <= $limits['soon']) {
            $points['soon'] = 10;
        }
        if ($idle > $limits['idle']) { $points['idle'] = $idle > $limits['long_idle'] ? 30 : 20; }
        if ($age !== null) {
            foreach ([2=>'waiting',3=>'long',4=>'review'] as $code=>$key) {
                if ($status === $code && $age > $limits[$key]) { $points[$key] = 15; }
            }
        }
        if ($returns >= $limits['returns']) { $points['returns'] = min(20, 5*$returns); }
        if (!$points) { unset($person); continue; }
        $flags = array_keys($points);
        if ($returns === 1) { $points['repeat'] = 5; }
        if (($task['priority'] ?? 1) === 2) { $points['priority'] = 10; }
        $score = array_sum($points);
        $level = ($late || isset($points['idle']) || isset($points['returns']) || $score >= 50) ? 0 : ($score >= 10 ? 1 : 2);
        ++$person['total'];
        ++$person['levels'][$level];
        foreach ($flags as $key) {
            $result['counts'][$key] = ($result['counts'][$key] ?? 0)+1;
        }
        unset($person);
        $side = null;
        $owner = null;
        if ($status === 4 && (isset($points['review']) || $late || isset($points['idle']))) {
            $side = 'reviewer';
            $owner = $task['creator'];
        } elseif (in_array($status,[2,3],true) && ($late || isset($points['idle']) || isset($points['waiting']) || isset($points['long']))) {
            $side = 'worker';
            $owner = $user;
        }
        if ($side) {
            $result['sides'][$side][$owner][] = ['age'=>$age, 'late'=>$late];
        }
        $result['issues'][$id] = compact('status','user','score','level','points','late','idle','age','returns','side','owner');
    }
    uasort($result['issues'], static function ($a,$b) { return [$b['score'],$b['late'],$b['idle']] <=> [$a['score'],$a['late'],$a['idle']]; });
    uasort($result['people'], static function ($a,$b) { return $b['total'] <=> $a['total']; });
    return $result;
}

function marketingControlBaseline(DateTimeImmutable $now, $interval)
{
    if ($interval !== 'month') { return $now->modify('-7 days'); }
    // Subtracting a month directly can roll March 31 back into March.
    $first = $now->modify('first day of previous month');
    $day = min((int)$now->format('j'), (int)$first->format('t'));
    return $first->setDate((int)$first->format('Y'), (int)$first->format('n'), $day);
}
