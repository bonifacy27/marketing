<?php
require($_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php');
use Bitrix\Main\Loader;
use Bitrix\Tasks\Helper\Filter as TaskFilter;
use Bitrix\Tasks\Internals\TaskTable;
$APPLICATION->SetTitle('Дашборд маркетинга');
if (!$USER->IsAuthorized() || !Loader::includeModule('tasks')) {
    echo '<p>Для просмотра необходимы авторизация и модуль задач.</p>';
    require($_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php'); return;
}
require_once __DIR__ . '/dashboard_metrics.php';
require_once __DIR__ . '/dashboard_tasks.php';
$config = require __DIR__ . '/dashboard_config.php';
$zone = new DateTimeZone($config['timezone']);
$today = new DateTimeImmutable('now', $zone);
$now = $today->getTimestamp();
$get = static function ($key, $default = '') { return isset($_GET[$key]) && is_string($_GET[$key]) ? $_GET[$key] : $default; };
$defaultGroupId = (int)$config['group_id'];
$groupIds = array_unique(array_merge([$defaultGroupId], array_map('intval', $config['additional_group_ids'] ?? [])));
$requestedGroupId = filter_var($get('group'), FILTER_VALIDATE_INT);
$groupId = in_array($requestedGroupId, $groupIds, true) ? $requestedGroupId : $defaultGroupId;
$groupNames = [];
$socialNetworkAvailable = Loader::includeModule('socialnetwork');
foreach ($groupIds as $id) {
    $group = $socialNetworkAvailable ? CSocNetGroup::GetByID($id) : null;
    $groupNames[$id] = $group['NAME'] ?? ('Группа #'.$id);
}
$parseDate = static function ($value) use ($zone) {
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) { return null; }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
    return $date && $date->format('Y-m-d') === $value ? $date : null;
};
$validRange = static function ($from, $end) {
    return $from && $end && $end >= $from && $end->diff($from)->days <= 3660;
};
$fromDate = $parseDate($get('from', $today->modify('first day of this month')->format('Y-m-d')));
$endDate = $parseDate($get('to', $today->modify('last day of this month')->format('Y-m-d')));
if (!$validRange($fromDate, $endDate)) {
    echo '<p>Укажите корректный диапазон дат (не более 10 лет).</p>';
    require($_SERVER['DOCUMENT_ROOT'].'/bitrix/footer.php');
    return;
}
$toDate = $endDate->modify('+1 day');
$requestedComparisonFrom = $get('compare_from');
$requestedComparisonEnd = $get('compare_to');
$hasComparisonDates = array_key_exists('compare_from', $_GET) || array_key_exists('compare_to', $_GET);
$customComparisonFrom = $parseDate($requestedComparisonFrom);
$customComparisonEnd = $parseDate($requestedComparisonEnd);
$customComparison = $hasComparisonDates && $validRange($customComparisonFrom, $customComparisonEnd);
$comparisonFrom = $customComparison ? $customComparisonFrom
    : $fromDate->modify('-' . $toDate->diff($fromDate)->days . ' days');
$comparisonEnd = $customComparison ? $customComparisonEnd : $fromDate->modify('-1 day');
$comparisonTo = $comparisonEnd->modify('+1 day');
$showComparison = $hasComparisonDates || $get('comparison') === '1';
$staleDays = 7;
$readMultiple = static function ($key) {
    $values = $_GET[$key] ?? [];
    return is_array($values) ? array_values(array_unique(array_filter($values, 'is_string'))) : [];
};
$positiveIds = static function (array $values) {
    $ids = array_map(static function ($value) {
        return preg_match('/^[0-9]+$/D', $value) ? (int)$value : 0;
    }, $values);
    return array_values(array_unique(array_filter($ids)));
};
$selectedEmployees = $positiveIds(array_merge($readMultiple('employees'), [$get('employee')]));
$selectedDepartments = $positiveIds($readMultiple('departments'));
$departmentPickerAvailable = Loader::includeModule('intranet');
$statusNames = [
    1=>'Новая', 2=>'Ждёт выполнения', 3=>'Выполняется', 4=>'Ждёт контроля',
    5=>'Завершена', 6=>'Отложена', 7=>'Отклонена',
];
$presets = is_callable([TaskFilter::class, 'getPresets']) ? TaskFilter::getPresets() : [];
$presetStatuses = $presets['filter_tasks_in_progress']['fields']['STATUS'] ?? [];
$inProgressStatuses = array_values(array_intersect(array_keys($statusNames), (array)$presetStatuses));
$inProgressStatuses = $inProgressStatuses ?: [2, 3, 4, 6];
$inProgressLabel = 'В работе (пресет)';
$statusOptions = ['in_progress'=>$inProgressLabel] + $statusNames;
\CJSCore::Init(['ui.entity-selector']);
$timestamp = static function ($value) use ($zone) {
    if (!$value) { return null; }
    if ($value instanceof \Bitrix\Main\Type\DateTime) { return $value->getTimestamp(); }
    try { return (new DateTimeImmutable((string)$value,$zone))->getTimestamp(); } catch (Exception $e) { return null; }
};
$h = static function ($value) { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
$warnings = [];
try {
    // Use a real active administrator as the API actor; never change the viewer's session.
    $adminFilter = ['ACTIVE'=>'Y', 'GROUPS_ID'=>[1]];
    if (!empty($config['administrator_user_id'])) { $adminFilter['ID'] = (int)$config['administrator_user_id']; }
    $adminBy = 'id'; $adminOrder = 'asc';
    $admins = CUser::GetList($adminBy, $adminOrder, $adminFilter, ['FIELDS'=>['ID']]);
    $administratorId = 0;
    while ($admin = $admins->Fetch()) {
        $candidateId = (int)$admin['ID'];
        if (in_array(1, array_map('intval', CUser::GetUserGroup($candidateId)), true)) { $administratorId = $candidateId; break; }
    }
    if (!$administratorId) {
        echo '<p>Не найден активный администратор для получения задач. Проверьте administrator_user_id в настройках дашборда.</p>';
        require($_SERVER['DOCUMENT_ROOT'].'/bitrix/footer.php'); return;
    }
    $fetchTasks = static function (array $filter) use ($administratorId) {
        [$rows] = CTaskItem::fetchListArray($administratorId, ['ID'=>'ASC'], $filter,
            ['MAKE_ACCESS_FILTER'=>true, 'SORTING_GROUP_ID'=>(int)($filter['GROUP_ID'] ?? 0)],
            ['ID','TITLE','GROUP_ID','PARENT_ID','STAGE_ID','RESPONSIBLE_ID','CREATED_BY']);
        return $rows;
    };
    $fetchTaskDetails = static function (array $ids) {
        return TaskTable::getList([
            'select' => ['ID','STATUS','CREATED_DATE','CHANGED_DATE','ACTIVITY_DATE','CLOSED_DATE','DEADLINE','DATE_START'],
            'filter' => ['@ID' => $ids],
        ])->fetchAll();
    };
    $nativeRows = marketingLoadDashboardTasks($fetchTasks, $groupId, $fetchTaskDetails);
} catch (Throwable $e) {
    AddMessage2Log('Marketing dashboard: native task selection failed', 'tasks');
    echo '<p>Не удалось получить задачи. Обратитесь к администратору.</p>'; require($_SERVER['DOCUMENT_ROOT'].'/bitrix/footer.php'); return;
}
$tasks = [];
foreach ($nativeRows as $row) {
    $id = (int)$row['ID'];
    $tasks[$id] = ['id'=>$id,'in_group'=>!empty($row['IN_REPORT_GROUP']),'group'=>(int)($row['GROUP_ID'] ?? $groupId),'title'=>(string)$row['TITLE'],'parent'=>(int)$row['PARENT_ID'],'status'=>(int)$row['STATUS'],'stage'=>(int)($row['STAGE_ID'] ?? 0), 'responsible'=>(int)$row['RESPONSIBLE_ID'],'creator'=>(int)$row['CREATED_BY'],
        'created'=>$timestamp($row['CREATED_DATE']), 'changed'=>$timestamp($row['ACTIVITY_DATE'] ?? $row['CHANGED_DATE']), 'closed'=>$timestamp($row['CLOSED_DATE']), 'deadline'=>$timestamp($row['DEADLINE']), 'start'=>$timestamp($row['DATE_START']), 'accomplices'=>[], 'tags'=>[], 'logs'=>[], 'elapsed'=>[]];
}
$connection = \Bitrix\Main\Application::getConnection();
$available = ['history'=>false,'elapsed'=>false];
// Additional data belongs only to tasks selected by the administrator API actor.
$load = static function ($table, array $required, $callback) use ($connection, &$tasks, &$warnings) {
    if (!$tasks) { return false; }
    try {
        if (!$connection->isTableExists($table)) { return false; }
        $fields = $connection->getTableFields($table);
        foreach ($required as $field) { if (!isset($fields[$field])) { return false; } }
        foreach (array_chunk(array_keys($tasks),500) as $ids) {
            $rows = $connection->query('SELECT * FROM ' . $table . ' WHERE TASK_ID IN (' . implode(',',array_map('intval',$ids)) . ')');
            while ($row = $rows->fetch()) { $callback($row,$fields); }
        }
        return true;
    } catch (Throwable $e) {
        $warnings[] = 'Не удалось прочитать ' . $table . '; соответствующие показатели недоступны.';
        AddMessage2Log('Marketing dashboard: cannot read ' . $table, 'tasks'); return false;
    }
};
$load('b_tasks_member',['TASK_ID','USER_ID','TYPE'],static function ($row) use (&$tasks) {
    if ($row['TYPE'] === 'A') { $tasks[(int)$row['TASK_ID']]['accomplices'][] = (int)$row['USER_ID']; }
});
$available['history'] = $load('b_tasks_log',['TASK_ID','CREATED_DATE','FIELD','FROM_VALUE','TO_VALUE'],static function ($row) use (&$tasks,$timestamp) {
    $at = $timestamp($row['CREATED_DATE']);
    if ($at) { $tasks[(int)$row['TASK_ID']]['logs'][] = ['at'=>$at,'id'=>(int)($row['ID'] ?? 0),'field'=>$row['FIELD'],'from'=>$row['FROM_VALUE'],'to'=>$row['TO_VALUE']]; }
});
$available['elapsed'] = $load('b_tasks_elapsed_time',['TASK_ID','USER_ID','CREATED_DATE','SECONDS'],static function ($row) use (&$tasks,$timestamp) {
    $at = $timestamp($row['CREATED_DATE']);
    if ($at) { $tasks[(int)$row['TASK_ID']]['elapsed'][] = ['at'=>$at,'user'=>(int)$row['USER_ID'],'seconds'=>max(0,(int)$row['SECONDS'])]; }
});
try {
    $fetchTags = static function (array $ids) {
        return CTaskTags::GetList([], ['TASK_ID'=>$ids]);
    };
    foreach (marketingLoadDashboardTags($fetchTags, array_keys($tasks)) as $id => $tags) {
        $tasks[$id]['tags'] = $tags;
    }
} catch (Throwable $e) {
    $warnings[] = 'Не удалось загрузить теги задач.';
    AddMessage2Log('Marketing dashboard: cannot read task tags: ' . $e->getMessage(), 'tasks');
}
$stageMap = $config['stage_map']; $stageNames=[]; $defaultStage=null;
try {
    if ($connection->isTableExists('b_tasks_stages')) {
        $rows=$connection->query("SELECT ID,TITLE,SYSTEM_TYPE FROM b_tasks_stages WHERE ENTITY_TYPE='G' AND ENTITY_ID=".$groupId." ORDER BY SORT, ID");
        while ($row=$rows->fetch()) {
            $id=(int)$row['ID']; $stageNames[$id]=$row['TITLE'];
            if ($row['SYSTEM_TYPE']==='NEW') { $defaultStage=$id; }
            if (isset($stageMap[$id])) { continue; }
            if ($row['SYSTEM_TYPE']==='NEW') { $stageMap[$id]='new'; }
            elseif (preg_match('/согласован|утвержден|проверке|review/iu',$row['TITLE'])) { $stageMap[$id]='review'; }
            elseif (preg_match('/в работе|выполнении|progress/iu',$row['TITLE'])) { $stageMap[$id]='work'; }
        }
    }
} catch (Throwable $e) { $warnings[]='Стадии канбана недоступны; используются статусы задач.'; }
$tagOptions=[]; $userIds=[];
foreach ($tasks as &$task) {
    usort($task['logs'],static function($a,$b){ return ($a['at'] <=> $b['at']) ?: ($a['id'] <=> $b['id']); });
    $task['tags']=array_values(array_unique($task['tags']));
    if ($task['in_group']) {
        foreach ($task['tags'] as $tag) { $tagOptions[$tag]=$tag; }
    }
    foreach (array_merge([$task['responsible'],$task['creator']],$task['accomplices'],array_column($task['elapsed'],'user')) as $id) { if ($id) { $userIds[$id]=true; } }
}
unset($task); ksort($tagOptions,SORT_NATURAL);
$userIds += array_fill_keys($selectedEmployees, true);
$users = [];
$userDepartments = [];
$departmentIds = array_fill_keys($selectedDepartments, true);
if ($userIds) {
    $by='last_name'; $order='asc';
    $result=CUser::GetList($by,$order,['ID'=>implode('|',array_keys($userIds))],[
        'FIELDS'=>['ID','NAME','LAST_NAME','LOGIN'],
        'SELECT'=>['UF_DEPARTMENT'],
    ]);
    while ($row=$result->Fetch()) {
        $id = (int)$row['ID'];
        $users[$id] = trim($row['LAST_NAME'].' '.$row['NAME']) ?: $row['LOGIN'];
        $userDepartments[$id] = array_values(array_unique(array_filter(array_map('intval', (array)($row['UF_DEPARTMENT'] ?? [])))));
        $departmentIds += array_fill_keys($userDepartments[$id], true);
    }
}
$departmentNames = [];
if ($departmentIds && Loader::includeModule('iblock')) {
    $structureId = (int)COption::GetOptionInt('intranet', 'iblock_structure', 0);
    if ($structureId) {
        $sections = CIBlockSection::GetList([], ['IBLOCK_ID'=>$structureId, 'ID'=>array_keys($departmentIds)], false, ['ID','NAME']);
        while ($row = $sections->Fetch()) {
            $departmentNames[(int)$row['ID']] = $row['NAME'];
        }
    }
}
$name=static function($id) use ($users) { return $users[$id] ?? ('Пользователь #'.$id); };
$departmentName = static function ($id) use ($departmentNames) {
    return $departmentNames[$id] ?? ('Подразделение #'.$id);
};
$selectedTags = array_values(array_filter($readMultiple('tags'), static function ($tag) use ($tagOptions) {
    return isset($tagOptions[$tag]);
}));
$selectedStatusOptions = array_values(array_filter($readMultiple('statuses'), static function ($value) use ($statusOptions) {
    return isset($statusOptions[$value]);
}));
$selectedStatuses = [];
foreach ($selectedStatusOptions as $value) {
    $selectedStatuses = array_merge($selectedStatuses, $value === 'in_progress' ? $inProgressStatuses : [(int)$value]);
}
$selectedStatuses = array_values(array_unique($selectedStatuses));
$selectedStages = array_values(array_filter(array_map('intval', $readMultiple('stages')), static function ($stage) use ($stageNames) {
    return isset($stageNames[$stage]);
}));
$departmentsApplied = true;
$creatorIds = $selectedEmployees || $selectedDepartments ? array_fill_keys($selectedEmployees, true) : null;
if ($selectedDepartments) {
    try {
        if (!$departmentPickerAvailable) { throw new RuntimeException('Intranet module is unavailable'); }
        $members = CIntranetUtils::GetDepartmentEmployees($selectedDepartments, true);
        if (!is_object($members)) { throw new RuntimeException('Department employee lookup failed'); }
        $departmentEmployees = [];
        while ($member = $members->Fetch()) {
            $departmentEmployees[(int)$member['ID']] = true;
        }
        $creatorIds += $departmentEmployees;
    } catch (Throwable $e) {
        $departmentsApplied = false;
        $warnings[] = 'Не удалось получить сотрудников выбранных подразделений. В отчёте учтены сотрудники, выбранные вручную.';
        AddMessage2Log('Marketing dashboard: cannot read department employees: ' . $e->getMessage(), 'tasks');
    }
}
$reportTasks = $tasks;
foreach ($reportTasks as &$task) {
    $task['included'] = $task['in_group']
        && (!$selectedTags || array_intersect($selectedTags, $task['tags']));
}
unset($task);
$current = marketingReport($reportTasks,$fromDate->getTimestamp(),$toDate->getTimestamp(),$now,$staleDays,$config,$stageMap,$available,$selectedStatuses,$selectedStages,$defaultStage,$creatorIds,$userDepartments);
$comparison = marketingReport($reportTasks,$comparisonFrom->getTimestamp(),$comparisonTo->getTimestamp(),$now,$staleDays,$config,$stageMap,$available,$selectedStatuses,$selectedStages,$defaultStage,$creatorIds);
uasort($current['projects'], static function ($a, $b) {
    return strcmp($a['title'], $b['title']);
});
ksort($current['tags'], SORT_NATURAL | SORT_FLAG_CASE);
$cutoff = min($toDate->getTimestamp(), $now + 1);
$fmt=static function($number) { return $number===null ? 'Нет данных' : number_format($number, is_float($number)?1:0, ',', ' '); };
$formatSubtasks = static function (array $report) use ($fmt) {
    return $fmt($report['rootsWithSubtasks']) . ' (' . $fmt($report['subtasksInCountedRoots']) . ')';
};
$viewerId = (int)$USER->GetID();
$link=static function($id,$title) use ($h,$groupId,$tasks,$viewerId) {
    if (!$id) { return $h($title); }
    $taskGroup = (int)($tasks[$id]['group'] ?? $groupId);
    $base = $taskGroup > 0 ? '/workgroups/group/'.$taskGroup.'/' : '/company/personal/user/'.$viewerId.'/';
    return '<a href="'.$base.'tasks/task/view/'.(int)$id.'/" target="_blank" rel="noopener noreferrer">'.$h($title).'</a>';
};
$taskTags = static function ($id) use ($tasks, $h) {
    $tags = $tasks[$id]['tags'] ?? [];
    return $tags ? $h(implode(', ', $tags)) : '—';
};
$multiselects = [
    ['tags', 'Теги', $tagOptions, $selectedTags, 'Нет доступных тегов'],
    ['statuses', 'Статусы', $statusOptions, $selectedStatusOptions, 'Нет доступных статусов'],
    ['stages', 'Стадии канбана', $stageNames, $selectedStages, 'Нет доступных стадий'],
];
$comparisonFilters = [
    'group' => $groupId,
    'from' => $fromDate->format('Y-m-d'),
    'to' => $endDate->format('Y-m-d'),
    'employees' => $selectedEmployees,
    'departments' => $selectedDepartments,
    'tags' => $selectedTags,
    'statuses' => $selectedStatusOptions,
    'stages' => $selectedStages,
    'comparison' => '1',
];
$appliedFilters = [
    'Группа' => $groupNames[$groupId],
    'Период' => $fromDate->format('d.m.Y') . ' — ' . $endDate->format('d.m.Y'),
    'Инициаторы' => $selectedEmployees ? implode(', ', array_map($name, $selectedEmployees))
        : ($selectedDepartments ? 'Без ручного выбора' : 'Все сотрудники'),
    'Подразделения' => !$departmentsApplied ? 'Не удалось применить'
        : ($selectedDepartments ? implode(', ', array_map($departmentName, $selectedDepartments)) : 'Все подразделения'),
    'Теги' => $selectedTags ? implode(', ', $selectedTags) : 'Все теги',
    'Статусы' => (in_array('in_progress', $selectedStatusOptions, true) ? $inProgressLabel . ' · ' : '') . ($selectedStatuses ? implode(', ', array_map(static function ($id) use ($statusNames) { return $statusNames[$id]; }, $selectedStatuses)) : 'Все статусы'),
    'Стадии канбана' => $selectedStages ? implode(', ', array_map(static function ($id) use ($stageNames) { return $stageNames[$id]; }, $selectedStages)) : 'Все стадии',
];
$renderTimeline = static function ($timeline, array $labels, $fallback) use ($h, $zone) {
    if ($timeline === null) {
        echo '<span class="muted">Нет данных о переходах</span>';
        return;
    }
    $days = static function ($seconds) { return number_format($seconds / 86400, 2, ',', ' ') . ' дн.'; };
    $date = static function ($timestamp) use ($zone) {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone)->format('d.m.Y H:i');
    };
    ?>
    <details class="timeline">
        <summary><?= $timeline['completed'] ? 'Завершена за' : 'Всего' ?> <?= $days($timeline['seconds']) ?></summary>
        <ol>
        <?php foreach ($timeline['segments'] as $segment): ?>
            <li>
                <?= $h($segment['state'] === null ? 'Нет данных' : ($labels[$segment['state']] ?? $fallback . ' #' . $segment['state'])) ?>
                · <?= $days($segment['to'] - $segment['from']) ?>
                <div class="muted"><?= $h($date($segment['from']) . ' — ' . $date($segment['to'])) ?></div>
            </li>
        <?php endforeach ?>
        </ol>
    </details>
    <?php
};
?>
<style>
.md{font:14px/1.5 Arial,sans-serif;color:#172a45;max-width:1600px;margin:auto}.md *{box-sizing:border-box}.md h1{font-size:27px;margin:0}.md h2{font-size:19px;margin:0 0 16px}.md .muted{color:#65748b}.md .panel{background:#fff;border:1px solid #dfe6ee;border-radius:12px;padding:22px;margin:18px 0}.md .filters{display:flex;flex-wrap:wrap;gap:14px;align-items:end}.md label{display:flex;flex-direction:column;gap:5px}.md input,.md select,.md button{padding:9px;border:1px solid #bcc9d8;border-radius:6px;font:inherit;max-width:250px}.md button{background:#1565cf;color:white;cursor:pointer}.md .cards{display:grid;grid-template-columns:repeat(4,1fr);gap:14px}.md .card{background:#f4f8ff;border:1px solid #dde8fa;border-radius:10px;padding:18px}.md .value{font-size:29px;font-weight:bold}.md summary{cursor:pointer;font-size:19px;font-weight:bold}.md details[open]>summary{margin-bottom:16px}.md summary:focus-visible{outline:2px solid #1565cf;outline-offset:5px}.md .scroll{overflow:auto}.md table{width:100%;border-collapse:collapse;white-space:nowrap}.md th,.md td{padding:11px 13px;border-bottom:1px solid #e7edf3;text-align:left}.md th{background:#f4f7fa}.md td.wrap{white-space:normal;min-width:220px}.md a{color:#1565cf}.md .funnel{display:grid;grid-template-columns:repeat(4,1fr);gap:12px}.md progress{width:100%;height:14px;accent-color:#1565cf}.md .notice{background:#fff6dc;padding:12px;border-radius:8px;margin:10px 0}@media(max-width:800px){.md .cards,.md .funnel{grid-template-columns:repeat(2,1fr)}.md .panel{padding:14px}}
.md .group-filter{flex-basis:100%;align-items:flex-start}.md .timeline summary{font-size:14px}.md .timeline ol{padding-left:20px;margin:0}.md .timeline li+li{margin-top:8px}.md .employee-picker button{max-width:250px}
.md .choice-filters{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;flex-basis:100%}
.md .choice-filter{position:relative;min-width:0}
.md .choice-filter>summary{font-size:14px;font-weight:normal;border:1px solid #bcc9d8;border-radius:6px;padding:8px 10px;overflow-wrap:anywhere}
.md .choice-filter[open]>summary{margin-bottom:0;border-color:#1565cf}
.md .choice-count{color:#516682}
.md .choice-menu{position:absolute;z-index:5;top:100%;left:0;right:0;background:#fff;border:1px solid #bcc9d8;border-radius:8px;box-shadow:0 6px 18px #172a4526;margin-top:5px;padding:10px}
.md .choice-menu input[type=search]{width:100%;max-width:none;margin-bottom:8px}
.md .choice-options{max-height:230px;overflow:auto}
.md .choice-option[hidden]{display:none}
.md .choice-option{display:flex;flex-direction:row;align-items:flex-start;gap:8px;padding:5px;overflow-wrap:anywhere;cursor:pointer}
.md .choice-option input{flex:none;accent-color:#1565cf}
.md .choice-option:hover{background:#f4f8ff}
.md .choice-empty{margin:4px 0}
.md .applied-filters h2{margin-bottom:10px}
.md .applied-filters dl{display:flex;flex-wrap:wrap;gap:8px;margin:0}
.md .applied-filters dl>div{display:flex;flex-wrap:wrap;gap:0 6px;background:#f4f8ff;border-radius:6px;padding:5px 9px;min-width:0;overflow-wrap:anywhere}
.md .applied-filters dt{font-weight:bold}
.md .applied-filters dd{margin:0;min-width:0}
@media(max-width:620px){.md .choice-filters{grid-template-columns:1fr}}

</style>
<div class="md">
<h1>Маркетинг · задачи и подзадачи</h1><p class="muted"><?= $h($today->format('d.m.Y H:i')) ?> МСК · Все задачи группы · выборка от лица администратора</p>
<form class="panel filters" method="get">
<?php if ($customComparison): ?>
    <input type="hidden" name="compare_from" value="<?= $h($comparisonFrom->format('Y-m-d')) ?>">
    <input type="hidden" name="compare_to" value="<?= $h($comparisonEnd->format('Y-m-d')) ?>">
<?php endif ?>
<label class="group-filter">Группа
    <select name="group" id="md-group">
    <?php foreach ($groupNames as $id=>$label): ?>
        <option value="<?= $id ?>" <?= $id === $groupId ? 'selected' : '' ?>><?= $h($label) ?></option>
    <?php endforeach ?>
    </select>
</label>
<label>С<input type="date" name="from" required value="<?= $h($fromDate->format('Y-m-d')) ?>"></label>
<label>По<input type="date" name="to" required value="<?= $h($endDate->format('Y-m-d')) ?>"></label>
<?php foreach ([
    ['employees', 'user', 'Инициаторы', 'Все сотрудники', $selectedEmployees, true],
    ['departments', 'department', 'Подразделения', 'Выбрать подразделения', $selectedDepartments, $departmentPickerAvailable],
] as [$field, $entity, $label, $placeholder, $selected, $pickerAvailable]): ?>
<div class="employee-picker" data-field="<?= $field ?>" data-entity="<?= $entity ?>" data-placeholder="<?= $h($placeholder) ?>">
    <div id="md-<?= $field ?>-label"><?= $h($label) ?></div>
    <span class="picker-values">
        <?php foreach ($selected as $id): ?><input type="hidden" name="<?= $field ?>[]" value="<?= $id ?>"><?php endforeach ?>
    </span>
    <button type="button" class="picker-select" id="md-<?= $field ?>-select" aria-labelledby="md-<?= $field ?>-label md-<?= $field ?>-select" <?= $pickerAvailable ? '' : 'disabled' ?>><?= $h($selected ? 'Выбрано: ' . count($selected) : $placeholder) ?></button>
    <button type="button" class="picker-clear" aria-label="<?= $h('Очистить выбор: ' . $label) ?>" <?= $selected ? '' : 'hidden' ?>>×</button>
</div>
<?php endforeach ?>
<div class="choice-filters">
<?php foreach ($multiselects as [$field, $label, $options, $selected, $emptyLabel]):
    $selected = array_map('strval', $selected);
?>
    <details class="choice-filter" data-field="<?= $field ?>">
        <summary><?= $h($label) ?> <span class="choice-count">· <?= $selected ? count($selected) . ' выбрано' : 'Все' ?></span></summary>
        <div class="choice-menu">
            <?php if ($options): ?>
                <input type="search" aria-label="<?= $h('Поиск по списку «' . $label . '»') ?>" placeholder="Поиск" autocomplete="off" hidden>
                <div class="choice-options">
                    <?php foreach ($options as $value => $option): ?>
                    <label class="choice-option">
                        <input type="checkbox" name="<?= $field ?>[]" value="<?= $h($value) ?>" <?= in_array((string)$value, $selected, true) ? 'checked' : '' ?>>
                        <span><?= $h($option) ?></span>
                    </label>
                    <?php endforeach ?>
                </div>
                <p class="choice-empty muted" aria-live="polite" hidden>Ничего не найдено</p>
            <?php else: ?>
                <p class="choice-empty muted"><?= $h($emptyLabel) ?></p>
            <?php endif ?>
        </div>
    </details>
<?php endforeach ?>
</div>
<button type="submit">Применить</button><a href="?group=<?= $groupId ?>">Сбросить</a>
</form>
<section class="panel applied-filters" aria-labelledby="md-applied-filters">
    <h2 id="md-applied-filters">Применённые фильтры</h2>
    <dl>
        <?php foreach ($appliedFilters as $label => $value): ?>
        <div><dt><?= $h($label) ?></dt><dd><?= $h($value) ?></dd></div>
        <?php endforeach ?>
    </dl>
</section>
<script>
BX.ready(function () {
    const groupSelect = document.getElementById('md-group');
    groupSelect.addEventListener('change', function () {
        const form = groupSelect.form;
        if (!form.reportValidity()) { return; }

        form.querySelectorAll('.choice-filter[data-field="tags"] :checked, .choice-filter[data-field="stages"] :checked')
            .forEach(function (input) { input.checked = false; });
        form.requestSubmit();
    });

    const choiceFilters = groupSelect.form.querySelectorAll('.choice-filter');
    choiceFilters.forEach(function (picker) {
        const search = picker.querySelector('input[type="search"]');
        const summary = picker.querySelector('summary');

        picker.addEventListener('toggle', function () {
            if (!picker.open) { return; }
            choiceFilters.forEach(function (other) { if (other !== picker) { other.open = false; } });
        });
        picker.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && picker.open) {
                event.preventDefault();
                picker.open = false;
                summary.focus();
            }
        });
        if (!search) { return; }
        search.hidden = false;
        search.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') { event.preventDefault(); }
        });
        const options = Array.from(picker.querySelectorAll('.choice-option'));
        const empty = picker.querySelector('.choice-empty');
        search.addEventListener('input', function () {
            const query = search.value.trim().toLocaleLowerCase('ru');
            options.forEach(function (option) {
                option.hidden = !option.textContent.toLocaleLowerCase('ru').includes(query);
            });
            empty.hidden = options.some(function (option) { return !option.hidden; });
        });
        picker.addEventListener('change', function (event) {
            if (event.target.type !== 'checkbox') { return; }
            const count = picker.querySelectorAll('input:checked').length;
            picker.querySelector('.choice-count').textContent = count ? '· ' + count + ' выбрано' : '· Все';
        });
    });
    document.addEventListener('click', function (event) {
        choiceFilters.forEach(function (picker) {
            if (picker.open && !picker.contains(event.target)) { picker.open = false; }
        });
    });

    document.querySelectorAll('.md .employee-picker').forEach(function (picker) {
        const {field, entity, placeholder} = picker.dataset;
        const values = picker.querySelector('.picker-values');
        const button = picker.querySelector('.picker-select');
        const clear = picker.querySelector('.picker-clear');
        const selected = new Set(Array.from(values.querySelectorAll('input'), function (input) {
            return Number(input.value);
        }));

        function renderSelection() {
            values.replaceChildren();
            selected.forEach(function (id) {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = field + '[]';
                input.value = id;
                values.append(input);
            });
            button.textContent = selected.size ? 'Выбрано: ' + selected.size : placeholder;
            clear.hidden = !selected.size;
        }

        let dialog;
        if (!button.disabled && BX.UI && BX.UI.EntitySelector) {
            dialog = new BX.UI.EntitySelector.Dialog({
                targetNode: button,
                context: 'MARKETING_DASHBOARD_' + field.toUpperCase(),
                multiple: true,
                enableSearch: true,
                entities: [entity === 'department'
                    ? {id: entity, options: {selectMode: 'departmentsOnly'}}
                    : {id: entity}],
                preselectedItems: Array.from(selected, function (id) { return [entity, id]; }),
                events: {
                    'Item:onSelect': function (event) {
                        selected.add(Number(event.getData().item.getId()));
                        renderSelection();
                    },
                    'Item:onDeselect': function (event) {
                        selected.delete(Number(event.getData().item.getId()));
                        renderSelection();
                    }
                }
            });
            button.addEventListener('click', function () { dialog.show(); });
        } else {
            button.disabled = true;
        }
        clear.addEventListener('click', function () {
            if (dialog) {
                dialog.getSelectedItems().forEach(function (item) { item.deselect(); });
            }
            selected.clear();
            renderSelection();
        });
    });
});
</script>

<?php foreach($warnings as $warning): ?><div class="notice"><?= $h($warning) ?></div><?php endforeach ?>
<?php if (!$available['history']): ?><div class="notice">История изменений недоступна: возвраты и исторические статусы не рассчитываются достоверно. Сравнение числа задач и часов доступно; исторические воронки и состояние задач недоступны.</div><?php endif ?>
<?php if (!$available['elapsed']): ?><div class="notice">Учёт времени недоступен. Трудозатраты не заменяются длительностью задачи.</div><?php endif ?>
<?php if (!$tasks): ?><div class="notice">В группе нет задач.</div><?php endif ?>
<div class="cards"><?php foreach(['Задачи'=>$current['projectCount'],'Задач с подзадачами'=>$formatSubtasks($current),'Активные задачи'=>$available['history']?$current['active']:null,'Завершённые задачи'=>$available['history']?$current['done']:null,'Выполнено в срок, %'=>$current['percent'],'Возвраты'=>$available['history']?$current['returns']:null,'Без движения > '.$staleDays.' дней'=>count($current['stale']),'Трудозатраты, ч'=>$available['elapsed']?$current['hours']:null] as $label=>$value): ?><div class="card"><div class="muted"><?= $h($label) ?></div><div class="value"><?= is_string($value) ? $h($value) : $fmt($value) ?></div></div><?php endforeach ?></div>
<section class="panel"><h2>Распределение задач и подзадач на конец периода</h2><div class="funnel"><?php foreach(['new'=>'Новая / отложена','work'=>'В работе','review'=>'Согласование','done'=>'Завершена'] as $key=>$label): ?><div><?= $label ?><div class="value"><?= $available['history']?$current['funnel'][$key]:'—' ?></div><progress max="<?= max(1,$current['tasks']) ?>" value="<?= $available['history']?$current['funnel'][$key]:0 ?>"></progress></div><?php endforeach ?></div></section>
<?php foreach ([
    ['Исполнители', 'Исполнитель', 'Задачи и подзадачи (ответственный)', $current['employees'], static function ($id) use ($name) { return $id ? $name($id) : 'Не указан'; }],
    ['Инициаторы', 'Инициатор', 'Поставлено задач и подзадач', $current['initiators'], static function ($id) use ($name) { return $id ? $name($id) : 'Не указан'; }],
    ['Подразделения', 'Подразделение инициатора', 'Поставлено задач и подзадач', $current['departments'], static function ($id) use ($departmentName) { return $id ? $departmentName($id) : 'Не указано'; }],
    ['Теги', 'Тег', 'Задачи и подзадачи с тегом', $current['tags'], 'strval'],
] as [$title, $groupLabel, $tasksLabel, $rows, $groupName]): ?>
<details class="panel md-list">
    <summary><?= $h($title) ?></summary>
    <div class="scroll">
        <table>
            <thead><tr>
                <th scope="col"><?= $h($groupLabel) ?></th>
                <th scope="col"><?= $h($tasksLabel) ?></th>
                <th scope="col">Завершено за период</th>
                <th scope="col">Возвраты</th>
                <th scope="col">Без движения</th>
                <th scope="col">Записано часов</th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $id=>$row): ?>
                <tr>
                    <td><?= $h($groupName($id)) ?></td>
                    <?php foreach (['tasks','done','returns','stale','hours'] as $key): ?>
                    <td><?= $fmt(($key==='returns' && !$available['history']) || ($key==='hours' && !$available['elapsed']) ? null : $row[$key]) ?></td>
                    <?php endforeach ?>
                </tr>
            <?php endforeach ?>
            <?php if (!$rows): ?><tr><td colspan="6">Нет данных по выбранным условиям</td></tr><?php endif ?>
            </tbody>
        </table>
    </div>
</details>
<?php endforeach ?>
<details class="panel md-list"><summary>Задачи</summary><div class="scroll"><table><thead><tr><th scope="col">Инициатор / подразделение</th><th>Задача</th><th scope="col">Теги</th><th>Ответственный / соисполнители</th><th>Состояние</th><th>Рабочие дни в работе</th><th>Подзадач</th><th>Возвраты</th><th>Часы за период / сотрудники</th><th>Воронка по статусам</th><th>Воронка по стадиям канбана</th></tr></thead><tbody><?php foreach($current['projects'] as $project): ?>
<?php
$root = $tasks[$project['id']] ?? null;
$creator = $root['creator'] ?? 0;
$departments = $userDepartments[$creator] ?? [];
?>
<tr>
<td class="wrap">
    <?= $creator ? $h($name($creator)) : '—' ?>
    <?php if ($departments): ?>
        <div class="muted"><?= $h(implode(', ', array_map($departmentName, $departments))) ?></div>
    <?php endif ?>
</td>
<td class="wrap"><?= $link($project['id'],$project['title']) ?><?php if ($creatorIds !== null && $project['id'] !== null && !isset($creatorIds[$tasks[$project['id']]['creator']])): ?><div class="muted">Родительская задача подзадач из выборки</div><?php endif ?></td><td class="wrap"><?= $project['tags'] ? $h(implode(', ', array_keys($project['tags']))) : '—' ?></td><td class="wrap"><?= $project['responsible']?$h($name($project['responsible'])):'Недоступен' ?><div class="muted"><?php $members=array_diff(array_keys($project['members']),[$project['responsible']]); echo $h(implode(', ',array_map($name,$members))); ?></div></td><td><?= !$available['history']?'Нет данных':($project['state']===null?'Недоступно':($project['state']==='done'?'Завершён':'Активен')) ?></td><td><?= $fmt($project['days']) ?></td><td><?= $project['tasks'] ?></td><td><?= $fmt($available['history']?$project['returns']:null) ?></td><td><?= $fmt($available['elapsed']?$project['hours']:null) ?><?php if ($available['elapsed']): foreach ($project['employeeHours'] as $worker=>$hours): ?><div class="muted"><?= $h($name($worker)) ?>: <?= $fmt($hours) ?> ч</div><?php endforeach; endif ?></td>
<td><?php $renderTimeline($available['history'] && $root ? marketingTaskTimeline($root, 'STATUS', $cutoff) : null, $statusNames, 'Статус'); ?></td>
<td><?php $renderTimeline($available['history'] && $stageNames && !empty($root['in_group']) ? marketingTaskTimeline($root, 'STAGE_ID', $cutoff, $defaultStage) : null, $stageNames, 'Стадия'); ?></td>
</tr><?php endforeach ?></tbody></table></div></details>
<details class="panel md-list"><summary>Задачи и подзадачи без движения</summary><div class="scroll"><table><thead><tr><th>Задача</th><th scope="col">Теги</th><th>Ответственный</th><th>Дней без движения</th></tr></thead><tbody><?php foreach($current['stale'] as $id=>$item): ?><tr><td class="wrap"><?= $link($id,$item['title']) ?></td><td class="wrap"><?= $taskTags($id) ?></td><td><?= $h($name($tasks[$id]['responsible'])) ?></td><td><?= $item['days'] ?></td></tr><?php endforeach ?><?php if (!$current['stale']): ?><tr><td colspan="4">Нет задач по выбранным условиям</td></tr><?php endif ?></tbody></table></div></details>
<details class="panel md-list"><summary>Возвраты по задачам и подзадачам</summary><div class="scroll"><table><thead><tr><th>Задача</th><th scope="col">Теги</th><th>Ответственный</th><th>Возвраты за период</th></tr></thead><tbody><?php foreach($current['taskReturns'] as $id=>$count): ?><tr><td class="wrap"><?= $link($id,$tasks[$id]['title']) ?></td><td class="wrap"><?= $taskTags($id) ?></td><td><?= $h($name($tasks[$id]['responsible'])) ?></td><td><?= $available['history']?$count:'—' ?></td></tr><?php endforeach ?></tbody></table></div></details>
<details class="panel md-list" id="md-comparison" <?= $showComparison ? 'open' : '' ?>>
<summary>Сравнение периодов</summary>
<form class="filters" method="get" action="#md-comparison">
    <?php foreach ($comparisonFilters as $field => $value): ?>
        <?php if (is_array($value)): ?>
            <?php foreach ($value as $item): ?>
                <input type="hidden" name="<?= $field ?>[]" value="<?= $h($item) ?>">
            <?php endforeach ?>
        <?php else: ?>
            <input type="hidden" name="<?= $field ?>" value="<?= $h($value) ?>">
        <?php endif ?>
    <?php endforeach ?>
    <label>Период сравнения с
        <input type="date" name="compare_from" required value="<?= $h($hasComparisonDates && !$customComparisonFrom ? '' : ($customComparisonFrom ?? $comparisonFrom)->format('Y-m-d')) ?>">
    </label>
    <label>По
        <input type="date" name="compare_to" required value="<?= $h($hasComparisonDates && !$customComparisonEnd ? '' : ($customComparisonEnd ?? $comparisonEnd)->format('Y-m-d')) ?>">
    </label>
    <button type="submit">Сравнить</button>
    <?php if ($hasComparisonDates): ?>
        <a href="?<?= $h(http_build_query($comparisonFilters)) ?>#md-comparison">Вернуть предыдущий период</a>
    <?php endif ?>
</form>
<?php if ($hasComparisonDates && !$customComparison): ?>
    <p class="notice" role="alert">Укажите обе даты в правильном порядке. Диапазон должен быть не более 10 лет. Пока показан предыдущий период.</p>
<?php endif ?>
<p class="muted">Текущий период · <?= $h($appliedFilters['Период']) ?>. Период сравнения · <?= $h($comparisonFrom->format('d.m.Y') . ' — ' . $comparisonEnd->format('d.m.Y')) ?>.<?php if ($endDate > $today || $comparisonEnd > $today): ?> Данные за будущие даты не учитываются.<?php endif ?></p>
<div class="scroll"><table><thead><tr><th>Показатель</th><th>Текущий</th><th>Период сравнения</th><th>Изменение</th></tr></thead><tbody><?php foreach(['active'=>'Активные задачи','done'=>'Завершённые задачи','closed'=>'Завершено задач и подзадач за период','percent'=>'В срок, %','returns'=>'Возвраты','hours'=>'Трудозатраты, ч'] as $key=>$label): $a=$current[$key]; $b=$comparison[$key]; if ((!$available['history'] && in_array($key,['active','done','returns'],true)) || (!$available['elapsed'] && $key==='hours')) { $a=$b=null; } ?><tr><td><?= $label ?></td><td><?= $fmt($a) ?></td><td><?= $fmt($b) ?></td><td><?= $a===null||$b===null?'—':(($a-$b>0?'+':'').$fmt($a-$b).($key==='percent'?' п.п.':'')) ?></td></tr><?php endforeach ?><tr>
    <td>Задач с подзадачами</td>
    <td><?= $h($formatSubtasks($current)) ?></td>
    <td><?= $h($formatSubtasks($comparison)) ?></td>
    <td><?= $h($formatSubtasks([
        'rootsWithSubtasks'=>$current['rootsWithSubtasks']-$comparison['rootsWithSubtasks'],
        'subtasksInCountedRoots'=>$current['subtasksInCountedRoots']-$comparison['subtasksInCountedRoots'],
    ])) ?></td>
</tr>
<tr><td>Задачи</td><td><?= $current['projectCount'] ?></td><td><?= $comparison['projectCount'] ?></td><td><?= $current['projectCount']-$comparison['projectCount'] ?></td></tr></tbody></table></div></details>
<details class="panel">
    <summary>Как считаются показатели</summary>
    <p>Задачи верхнего уровня объединяют свои подзадачи. В таблице «Задачи» показаны теги задач и подзадач, вошедших в отчёт по каждой строке. В показателе «Задач с подзадачами» в скобках указано число подзадач, вошедших в отчёт по этим задачам. По постановщику учитываются все выбранные сотрудники и сотрудники выбранных подразделений, включая вложенные отделы. Фильтр «Теги» ищет любое из выбранных значений среди собственных тегов задачи или подзадачи. В фильтре «Статусы» пресет «В работе» объединяет несколько статусов из списка задач Битрикса. Фильтры «Статусы» и «Стадии канбана» используют состояние на конец каждого сравниваемого диапазона. Все заполненные фильтры применяются одновременно.</p>
    <p>Воронки показывают календарное время от создания задачи до завершения или конца выбранного диапазона. Для текущего диапазона расчёт ограничен моментом обновления. При повторном открытии показываются все зафиксированные интервалы до итогового завершения. Названия стадий берутся из канбана группы, переходы — из сохранившегося журнала.</p>
    <p>Рабочие дни считаются по пятидневке и праздничным дням РФ от фактического начала задачи (или создания) до завершения или конца диапазона. Трудозатраты — время, записанное сотрудниками в выбранном диапазоне. В разделе «Исполнители» часы относятся к сотруднику, который их записал. В разделах «Инициаторы», «Подразделения» и «Теги» часы относятся к задаче. Задача с несколькими тегами учитывается в строке каждого своего тега. Если инициатор состоит в нескольких подразделениях, задача учитывается в каждом из них. В долю завершённых в срок входят завершённые задачи и подзадачи с указанным дедлайном. Порог для показателя «Без движения» — <?= $staleDays ?> календарных дней с последней активности.</p>
</details>
</div>
<?php require($_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php'); ?>
