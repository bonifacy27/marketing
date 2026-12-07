<?php
/** Fetch group tasks and ancestor metadata; ancestors never expand report scope. */
function marketingLoadDashboardTasks(callable $fetch, $groupId, callable $fetchDetails)
{
    $tasks = [];
    foreach ($fetch(['GROUP_ID'=>(int)$groupId, 'REAL_STATUS'=>[1,2,3,4,5,6,7], 'ONLY_ROOT_TASKS'=>'N']) as $row) {
        $row['IN_REPORT_GROUP'] = true;
        $tasks[(int)$row['ID']] = $row;
    }
    $attempted = [];
    while (true) {
        $missing = [];
        foreach ($tasks as $row) {
            $parent = (int)$row['PARENT_ID'];
            if ($parent > 0 && !isset($tasks[$parent]) && !isset($attempted[$parent])) { $missing[$parent] = $parent; }
        }
        if (!$missing) { break; }
        foreach (array_chunk(array_values($missing),500) as $ids) {
            foreach ($ids as $id) { $attempted[$id] = true; }
            foreach ($fetch(['ID'=>$ids, 'ONLY_ROOT_TASKS'=>'N']) as $row) {
                $id = (int)$row['ID'];
                if (!isset($missing[$id])) { continue; }
                $row['IN_REPORT_GROUP'] = false;
                $tasks[$id] = $row;
            }
        }
    }
    // Load typed dates and the stored status only for IDs selected by the Tasks API.
    $result = [];
    foreach (array_chunk(array_keys($tasks), 500) as $ids) {
        $detailsById = array_column($fetchDetails($ids), null, 'ID');
        foreach ($ids as $id) {
            if (isset($detailsById[$id])) {
                $result[] = array_replace($tasks[$id], $detailsById[$id]);
            }
        }
    }
    return $result;
}

/** The Tasks API resolves the tag storage used by the installed Bitrix version. */
function marketingLoadDashboardTags(callable $fetch, array $taskIds)
{
    $tags = [];
    foreach (array_chunk($taskIds, 500) as $ids) {
        $requested = array_fill_keys($ids, true);
        $rows = $fetch($ids);
        while ($row = $rows->Fetch()) {
            $id = (int)$row['TASK_ID'];
            $name = (string)$row['NAME'];
            if (isset($requested[$id]) && $name !== '') {
                $tags[$id][] = $name;
            }
        }
    }
    return $tags;
}
