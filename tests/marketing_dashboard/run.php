<?php
require dirname(__DIR__, 2).'/dashboard_tasks.php';
require dirname(__DIR__, 2).'/dashboard_metrics.php';
$config = require dirname(__DIR__, 2).'/dashboard_config.php';

function checkDashboard($condition, $message)
{
    if (!$condition) { throw new RuntimeException($message); }
}

$fetch = static function ($filter) {
    checkDashboard(($filter['GROUP_ID'] ?? null) === 242 && $filter['ONLY_ROOT_TASKS'] === 'N', 'Unexpected ancestor lookup');
    return [
        ['ID'=>247384, 'GROUP_ID'=>163],
        ['ID'=>247385, 'GROUP_ID'=>242, 'PARENT_ID'=>247384],
        ['ID'=>261208, 'GROUP_ID'=>163],
        ['ID'=>261209, 'GROUP_ID'=>242, 'PARENT_ID'=>261208],
        ['ID'=>300000, 'GROUP_ID'=>242, 'PARENT_ID'=>247385],
    ];
};
$rows = marketingLoadDashboardTasks($fetch, 242, static function ($ids) {
    checkDashboard($ids === [247385,261209,300000], 'Wrong group selection');
    return [['ID'=>247385,'STATUS'=>3], ['ID'=>261209,'STATUS'=>2], ['ID'=>300000,'STATUS'=>7]];
});
$start = strtotime('2025-01-01');
$mid = strtotime('2025-02-01');
$end = strtotime('2025-03-01');
$tasks = [];
foreach ($rows as $row) {
    $tasks[$row['ID']] = [
        'title'=>'Task '.$row['ID'], 'status'=>$row['STATUS'], 'created'=>$start, 'changed'=>null,
        'stage'=>1, 'closed'=>null, 'start'=>null, 'responsible'=>10, 'creator'=>11, 'accomplices'=>[],
        'tags'=>['Test'], 'logs'=>[], 'elapsed'=>[],
    ];
}
$tasks[247385]['logs'][] = ['field'=>'STATUS', 'at'=>$mid, 'from'=>4, 'to'=>3];
$report = static function ($from, $to) use ($tasks, $end, $config) {
    return marketingReport($tasks, $from, $to, $end, 7, $config, [1=>'done'],
        ['history'=>true,'elapsed'=>true], [], [], null, [11=>true], [11=>[12]]);
};
$a = $report($mid, $end);
$b = $report($start, $mid);
checkDashboard(array_keys($a['rows']) === [247385,261209,300000] && $a['tasks'] === 3, 'Tasks were merged');
checkDashboard($a['statuses'][2] === 1 && $a['statuses'][3] === 1 && $a['statuses'][7] === 1, 'Status counts');
checkDashboard(count($a['stale']) === 2 && $a['returns'] === 1 && !$b['returns'], 'Stale or return count');
foreach (['employees'=>10,'initiators'=>11,'departments'=>12,'tags'=>'Test'] as $key=>$id) {
    checkDashboard($a[$key][$id]['status_3'] === 1 && $b[$key][$id]['status_4'] === 1, $key);
}
$tasks[300000]['status'] = 1;
$tasks[261209]['logs'][] = ['field'=>'STATUS', 'at'=>$mid, 'from'=>1, 'to'=>2];
$waiting = marketingReport($tasks, $mid, $end, $end, 7, $config, [], ['history'=>true], [2]);
checkDashboard($waiting['tasks'] === 2 && $waiting['statuses'][2] === 2, 'Merged waiting filter');
checkDashboard($waiting["statusOptions"][3] === 1 && $waiting["statuses"][3] === 0, "Other status choices remain available");
checkDashboard(marketingStatusAt($tasks[261209], $mid) === 2, 'Historical waiting status');
$timeline = marketingTaskTimeline($tasks[261209], 'STATUS', $end);
checkDashboard($timeline['segments'] === [['state'=>2,'from'=>$start,'to'=>$end]], 'Merged waiting interval');
$deadline = strtotime('2025-02-07 10:00 Europe/Moscow'); // Friday
foreach (['2025-02-07 19:00'=>0, '2025-02-09 19:00'=>0, '2025-02-10 00:01'=>1, '2025-02-11 19:00'=>2] as $date=>$expected) {
    checkDashboard(marketingOverdueDays($deadline, strtotime($date.' Europe/Moscow'), $config) === $expected, $date);
}
$calendar = $config;
$calendar['holidays'][] = '2025-02-10';
$closed = strtotime('2025-02-10 19:00 Europe/Moscow');
checkDashboard(marketingOverdueDays($deadline, $closed, $calendar) === 0, 'Holiday');
$calendar['working_dates'][] = '2025-02-08';
checkDashboard(marketingOverdueDays($deadline, $closed, $calendar) === 1, 'Working Saturday');

require dirname(__DIR__, 2).'/dashboard_control.php';
$open = $tasks[261209];
$open['created'] = $start;
$open['logs'] = [];
$open['status'] = 3;
$open['deadline'] = $mid;
$review = $open;
$review['status'] = 4;
$review['logs'] = [['at'=>$mid,'field'=>'STATUS','from'=>3,'to'=>4]];
$done = $open;
$done['status'] = 5;
$ignored = $open;
$ignored['included'] = false;
$open['logs'] = [
    ['at'=>$mid,'field'=>'STATUS','from'=>4,'to'=>3],
    ['at'=>$mid,'field'=>'STAGE_ID','from'=>7,'to'=>8],
    ['at'=>$mid+1,'field'=>'STATUS','from'=>4,'to'=>3],
];
$watch = marketingControl([$open,$review,$done,$ignored],$end,$config,[7=>'review',8=>'work'],true,[],[],null,null);
checkDashboard($watch['open'] === 2 && $watch['counts']['late'] === 2, 'Open tasks only');
checkDashboard($watch['counts']['review'] === 1 && $watch['issues'][0]['returns'] === 2, 'Review and unique returns');
checkDashboard(array_sum($watch['people'][10]['levels']) === 2 && $watch['counts']['idle'] === 2, 'Unique chart counts');
checkDashboard(count($watch['sides']['worker'][10]) === 1 && count($watch['sides']['reviewer'][11]) === 1, 'Separate sides');
$review['logs'] = [];
$watch = marketingControl([$review],$end,$config,[],false,[],[],null,null);
checkDashboard($watch['unknown'] === 1 && !isset($watch['counts']['review']) && $watch['issues'][0]['returns'] === null, 'Missing history');

$friday = strtotime('2025-02-07 12:00 Europe/Moscow');
$monday = strtotime('2025-02-10 12:00 Europe/Moscow');
$segments = [['from'=>$friday,'to'=>$monday]];
checkDashboard(marketingTimelineDays($segments,$config)['total'] === 1, 'Weekend in status');
checkDashboard(marketingTimelineDays($segments,$calendar)['total'] === 2, 'Working Saturday and holiday rounding');
$sample = $tasks[261209];
$sample['logs'] = [];
$sample['changed'] = $friday;
$sample['status'] = 3;
$finished = $sample;
$finished['status'] = 5;
$finished['deadline'] = $friday;
$finished['closed'] = $monday;
foreach (['2025-02-16'=>5, '2025-02-17'=>6] as $date=>$expected) {
    $at = strtotime($date.' 19:00 Europe/Moscow');
    $snapshot = marketingReport([1=>$sample,2=>$finished],$mid,$end,$at,5,$config,[],['history'=>true]);
    checkDashboard(($snapshot['stale'][1]['days'] ?? null) === ($expected > 5 ? $expected : null), 'Five working day boundary');
    checkDashboard($snapshot['deadlineTasks'][2] === 1 && !$snapshot['onTime'], 'One working day overdue');
}

$changes = [
    ['field'=>'DEADLINE','at'=>1,'from'=>null,'to'=>'07.02.2025 12:00'],
    ['field'=>'DEADLINE','at'=>2,'from'=>'07.02.2025 12:00','to'=>'2025-02-11 12:00:00'],
    ['field'=>'DEADLINE','at'=>3,'from'=>'2025-02-11 12:00:00','to'=>(string)$monday],
    ['field'=>'DEADLINE','at'=>4,'from'=>$monday,'to'=>'10.02.2025 15:00'],
    ['field'=>'DEADLINE','at'=>5,'from'=>'10.02.2025 15:00','to'=>''],
    ['field'=>'DEADLINE','at'=>6,'from'=>'not a date','to'=>$monday],
];
$history = marketingDeadlineHistory($changes,6,$config);
checkDashboard($history['complete'] && $history['count'] === 3 && $history['net'] === 1, 'Deadline shift totals');
checkDashboard(array_column($history['changes'],'days') === [null,2,-1,0,null], 'Signed working days and deadline setup');
checkDashboard(!marketingDeadlineHistory($changes,7,$config)['complete'], 'Unrecognised log date');

foreach (['2024-03-31'=>'2024-02-29','2025-03-31'=>'2025-02-28','2025-01-15'=>'2024-12-15'] as $date=>$expected) {
    $instant = new DateTimeImmutable($date.' 15:23:42', new DateTimeZone('Europe/Moscow'));
    checkDashboard(marketingControlBaseline($instant,'month')->format('Y-m-d H:i:s') === $expected.' 15:23:42', 'Previous calendar month');
}
checkDashboard(marketingControlBaseline($instant,'week')->format('Y-m-d H:i:s') === '2025-01-08 15:23:42', 'Seven calendar days');
echo "OK\n";
