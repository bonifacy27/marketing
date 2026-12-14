<?php
$limits = $config['control'];
$reasons = [
    'late'=>'Просрочено', 'soon'=>'Риск просрочки', 'idle'=>'Без движения',
    'review'=>'Зависли на контроле', 'returns'=>'Повторные возвраты',
    'waiting'=>'Не начаты', 'long'=>'Долго в работе', 'missing'=>'Без срока',
];
$bonus = ['priority'=>'Высокая важность', 'repeat'=>'Один возврат'];
$levels = ['Критические','Требуют внимания','Потенциальные'];
$maxCount = max(array_merge([1],array_column($control['people'],'total')));
$personName = static function ($id) use ($name) { return $id ? $name($id) : 'Не указан'; };
?>
<style>
.md .watch-cards,.md .watch-sides{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(185px,100%),1fr));gap:12px}
.md button.watch-card{background:#f7f9fc;color:#243750;text-align:left;max-width:none;padding:14px;border:1px solid #dde5ef;border-top:3px solid #cc4747;display:grid;gap:4px}
.md button.watch-card:nth-child(even){border-top-color:#e48a21}
.md .watch-card strong{font-size:28px}
.md button.watch-card:hover,.md button.watch-card:focus{background:#e8f2ff}
.md .watch h3{margin:28px 0 10px;font-size:17px}
.md .watch button.pick{padding:3px 6px;background:transparent;color:#145cb1;text-align:left;text-decoration:underline;text-underline-offset:3px;white-space:normal}
.md .watch .stack{display:flex;height:23px;border-radius:4px;overflow:hidden;background:#edf1f7}
.md .watch .stack span{display:grid;place-items:center;overflow:hidden;font-size:12px;font-weight:bold}
.md .watch .risk0{background:#b93746;color:white}
.md .watch .risk1{background:#ffad55;color:#462504}
.md .watch .risk2{background:#ffe59a;color:#533c00}
.md .watch .chip{display:inline-block;padding:3px 8px;border-radius:5px;margin:2px}
.md .watch th{white-space:normal;line-height:1.3}
.md .watch .heat td:not(:first-child){text-align:center;border:2px solid white;padding:5px}
.md .watch .heat button.pick{color:inherit;width:100%;text-align:center;font-weight:bold}
.md .watch .why{white-space:normal;min-width:190px}
.md .watch-sides>div{min-width:0}
.md .watch tr[hidden]{display:none}
.md .watch #risk-list{scroll-margin-top:24px}
</style>
<div class="watch">
<p><strong><?= count($control['issues']) ?> из <?= $control['open'] ?> открытых задач требуют внимания</strong> · Все даты создания, на <?= $today->format('d.m.Y H:i') ?> МСК</p>
<table hidden data-sheet="Контроль">
<thead><tr><th>Показатель</th><th>Сейчас</th><th>Неделю назад, оценка</th></tr></thead>
<tbody><?php foreach ($reasons as $key=>$label): ?>
<tr><td><?= $h($label) ?></td><td><?= $key === 'returns' && !$available['history'] ? '—' : ($control['counts'][$key] ?? 0) ?></td>
<td><?= $previous === null ? '—' : ($previous[$key] ?? 0) ?></td></tr>
<?php endforeach ?></tbody></table>
<div class="watch-cards">
<?php foreach (array_slice($reasons,0,5) as $key=>$label):
    $count = $control['counts'][$key] ?? 0;
    $delta = $previous === null ? null : $count - ($previous[$key] ?? 0);
    $missing = $key === 'returns' && !$available['history'];
?>
<button type="button" class="watch-card" data-filter="<?= $key ?>" data-title="<?= $h($label) ?>" <?= $missing || !$control['issues'] ? 'disabled' : '' ?>>
    <span><?= $h($label) ?></span><strong><?= $missing ? '—' : $count ?></strong>
    <small style="color:<?= $delta > 0 ? '#ac2435' : ($delta < 0 ? '#117353' : '#59677b') ?>"><?= $delta === null ? 'Нет истории' : (($delta>0?'+':'').$delta.' за неделю') ?></small>
</button>
<?php endforeach ?>
</div>
<p class="muted">Нажмите на показатель, имя или число в тепловой карте, чтобы открыть задачи. Изменение за неделю приблизительное. Используются доступная история, текущие сроки и назначения.</p>
<?php if ($control['unknown']): ?><p class="notice">Для <?= $control['unknown'] ?> задач не установлено начало статуса. Для них длительность статуса не учитывается.</p><?php endif ?>
<details><summary>Как определяется риск</summary>
<p>Считаем рабочие дни. Просрочка даёт 10 баллов, свыше 3 дней — 20, свыше <?= $limits['critical'] ?> — 30. До срока осталось не более <?= $limits['soon'] ?> дней — 10, без срока — 5. Без движения свыше <?= $limits['idle'] ?> дней — 20, свыше <?= $limits['long_idle'] ?> — 30.</p>
<p>Ожидание выполнения свыше <?= $limits['waiting'] ?> дней, контроля свыше <?= $limits['review'] ?> или выполнение свыше <?= $limits['long'] ?> дают по 15. От <?= $limits['returns'] ?> возвратов — по 5 баллов за возврат, максимум 20. Один возврат и высокая важность добавляют 5 и 10 баллов при наличии других признаков.</p>
<p>Критические задачи имеют просрочку, длительное отсутствие движения, повторные возвраты или от 50 баллов. Остальные требуют внимания от 10 баллов. Ниже 10 — потенциальные проблемы. При отсутствии перехода в ожидание используем дату создания, для выполнения — дату старта.</p>
</details>
<?php if ($control['issues']): ?>
<h3>Проблемные задачи по исполнителям</h3>
<?php foreach ($levels as $i=>$label): ?><span class="chip risk<?= $i ?>"><?= $label ?></span><?php endforeach ?>
<div class="scroll"><table data-sheet="Исполнители">
<thead><tr><th>Исполнитель</th><th style="min-width:230px">Распределение</th><th>Проблемных</th><th>Открыто</th><th>Доля, %</th></tr></thead>
<tbody>
<?php foreach ($control['people'] as $uid=>$person): if (!$person['total']) { continue; } ?>
<tr><td><button class="pick" data-filter="user-<?= $uid ?>"><?= $h($personName($uid)) ?></button></td>
<td data-export-value="Критические <?= $person['levels'][0] ?> · Требуют внимания <?= $person['levels'][1] ?> · Потенциальные <?= $person['levels'][2] ?>"><div class="stack"><?php foreach ($person['levels'] as $i=>$count): if ($count): ?>
<span class="risk<?= $i ?>" style="width:<?= 100*$count/$maxCount ?>%" title="<?= $levels[$i].' · '.$count ?>"><?= $count ?></span>
<?php endif; endforeach ?></div></td>
<td><?= $person['total'] ?></td><td><?= $person['open'] ?></td><td><?= $fmt(round(100*$person['total']/$person['open'],1)) ?></td></tr>
<?php endforeach ?>
</tbody></table></div>
<div id="risk-list">
<h3 id="risk-title">Топ-10 проблемных задач</h3>
<button type="button" class="pick" data-filter="all">Все проблемные задачи</button>
<button type="button" class="pick" data-filter="top">Топ-10</button>
<div class="scroll"><table data-sheet="Проблемные задачи">
<thead><tr><th>Риск</th><th>Задача</th><th>Причины и баллы</th><th>Исполнитель</th><th>Инициатор</th><th>Статус</th><th>Срок</th><th>Просрочка, р.д.</th><th>Без движения, р.д.</th><th>В статусе, р.д.</th><th>Возвраты</th></tr></thead>
<tbody>
<?php $rank=0; foreach ($control['issues'] as $id=>$issue):
    $task = $tasks[$id];
    $tokens = array_keys($issue['points']);
    $tokens[] = 'user-'.$issue['user'];
    if ($issue['side']) { $tokens[] = $issue['side'].'-'.$issue['owner']; }
    $why = [];
    foreach ($issue['points'] as $key=>$points) { $why[] = ($reasons[$key] ?? $bonus[$key]).' +'.$points; }
?>
<tr data-tokens="<?= $h(implode(' ',$tokens)) ?>" <?= ++$rank>10 ? 'hidden' : '' ?>>
<td><span class="chip risk<?= $issue['level'] ?>" title="<?= $h(implode(', ',$why)) ?>"><?= $issue['score'] ?></span></td>
<td class="wrap"><?= $link($id,$task['title']) ?></td><td class="why"><?= $h(implode(', ',$why)) ?></td>
<td><?= $h($personName($issue['user'])) ?></td><td><?= $h($personName($task['creator'])) ?></td>
<td><?= $h($statusLabels[$issue['status']] ?? 'Неизвестен') ?></td>
<td><?= $task['deadline'] ? $h($displayDate($task['deadline'])) : '—' ?></td>
<?php foreach (['late','idle','age','returns'] as $key): ?><td><?= $fmt($issue[$key]) ?></td><?php endforeach ?>
</tr>
<?php endforeach ?>
</tbody></table></div>
<p class="muted">В Excel выгружаются все проблемные задачи по основным фильтрам.</p>
</div>
<h3>Тепловая карта исполнителей</h3>
<p class="muted">Одна задача может попасть в несколько столбцов. Цвет отражает долю от всех открытых задач исполнителя.</p>
<div class="scroll"><table class="heat" data-sheet="Тепловая карта">
<thead><tr><th>Исполнитель</th><?php foreach ($reasons as $label): ?><th><?= $h($label) ?></th><?php endforeach ?></tr></thead>
<tbody>
<?php foreach ($control['people'] as $uid=>$person): ?>
<tr><td><?= $h($personName($uid)) ?></td>
<?php foreach ($reasons as $key=>$label):
    $count = $person['counts'][$key] ?? 0;
    $share = $count/$person['open'];
?>
<td style="background:<?= !$count ? '#f2f6f9' : ($share>=0.3 ? '#ffbfc1' : ($share>=0.15 ? '#ffdbad' : '#fff1c4')) ?>">
<?php if (!$available['history'] && $key==='returns'): ?>—<?php else: ?>
<button class="pick" data-filter="user-<?= $uid ?> <?= $key ?>" data-title="<?= $h($personName($uid).' · '.$label) ?>"><?= $count ?></button>
<?php endif ?></td>
<?php endforeach ?></tr>
<?php endforeach ?>
</tbody></table></div>
<h3>От кого ожидается следующий шаг</h3>
<p class="muted">Оценка по текущему статусу для просроченных, неподвижных и затянувшихся задач. На контроле указан инициатор, в ожидании и выполнении — исполнитель. Отложенные задачи не распределяются. Время в статусе усредняется по известным интервалам, просрочка — по просроченным задачам.</p>
<div class="watch-sides">
<?php foreach (['worker'=>'Исполнители','reviewer'=>'Инициаторы'] as $side=>$label):
    $people = $control['sides'][$side];
    uasort($people,static function ($a,$b) { return count($b)<=>count($a); });
?>
<div><h4><?= $label ?></h4>
<div class="scroll"><table data-sheet="Задержки · <?= $label ?>"><thead><tr><th>Сотрудник</th><th>Задач</th><th>В статусе, ср. р.д.</th><th>Просрочка, ср. р.д.</th></tr></thead><tbody>
<?php foreach ($people as $uid=>$ages):
    $known = array_filter(array_column($ages,'age'),'is_numeric');
    $overdue = array_filter(array_column($ages,'late'));
?>
<tr><td><button class="pick" data-filter="<?= $side.'-'.$uid ?>" data-title="<?= $h($label.' · '.$personName($uid)) ?>"><?= $h($personName($uid)) ?></button></td>
<td><?= count($ages) ?></td><td><?= $fmt($known ? round(array_sum($known)/count($known),1) : null) ?></td>
<td><?= $overdue ? $fmt(round(array_sum($overdue)/count($overdue),1)) : '—' ?></td></tr>
<?php endforeach ?>
<?php if (!$people): ?><tr><td colspan="4">Нет задержек</td></tr><?php endif ?>
</tbody></table></div></div>
<?php endforeach ?>
</div>
<?php else: ?><p>По выбранным условиям проблемных задач не найдено.</p><?php endif ?>
</div>
<script>
(function () {
    const list = document.getElementById('risk-list');
    if (!list) return;
    const rows = list.querySelectorAll('tr[data-tokens]');
    document.querySelectorAll('.watch [data-filter]').forEach(button => {
        button.addEventListener('click', () => {
            const filter = button.dataset.filter;
            let count = 0;
            rows.forEach((row, i) => {
                const tokens = row.dataset.tokens.split(' ');
                row.hidden = filter === 'top' ? i >= 10 :
                    filter !== 'all' && !filter.split(' ').every(key => tokens.includes(key));
                if (!row.hidden) count++;
            });
            const label = button.dataset.title || button.textContent.trim();
            document.getElementById('risk-title').textContent = label + ' · ' + count;
            list.scrollIntoView({block:'start'});
        });
    });
})();
</script>
