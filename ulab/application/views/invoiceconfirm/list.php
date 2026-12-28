<?php
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$f = $this->data['filter'];
$list = $this->data['list'];
$badge = ['draft' => 'secondary', 'review' => 'warning', 'rejected' => 'danger', 'approved' => 'info', 'done' => 'success'];
$q = function (array $extra = []) use ($f) {
    return http_build_query(array_filter(array_merge($f, $extra), function ($v) { return $v !== '' && $v !== null; }));
};
?>
<div class="wrapper-requirement m-auto">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="m-0">Согласование счетов</h2>
        <a href="<?= URI ?>/invoiceconfirm/create/" class="btn btn-success">Новый счет</a>
    </div>

    <form method="get" action="<?= URI ?>/invoiceconfirm/" class="row g-2 mb-3">
        <div class="col-md-3">
            <input type="text" name="search" class="form-control" placeholder="Номер / наименование"
                   value="<?= $h($f['search']) ?>">
        </div>
        <div class="col-md-2">
            <select name="type_id" class="form-select">
                <option value="">Все типы</option>
                <?php foreach ($this->data['types'] as $id => $name): ?>
                    <option value="<?= $id ?>" <?= (string)$f['type_id'] === (string)$id ? 'selected' : '' ?>><?= $h($name) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <select name="status" class="form-select">
                <option value="">Все статусы</option>
                <?php foreach ($this->data['statuses'] as $key => $name): ?>
                    <option value="<?= $key ?>" <?= $f['status'] === $key ? 'selected' : '' ?>><?= $h($name) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2"><input type="date" name="date_from" class="form-control" value="<?= $h($f['date_from']) ?>"></div>
        <div class="col-md-2"><input type="date" name="date_to" class="form-control" value="<?= $h($f['date_to']) ?>"></div>
        <div class="col-md-1"><button class="btn btn-primary w-100" type="submit">Найти</button></div>
    </form>

    <table class="table table-striped table-hover align-middle">
        <thead>
        <tr>
            <th>№</th>
            <th>Наименование</th>
            <th>Тип</th>
            <th class="text-end">Сумма</th>
            <th>Инициатор</th>
            <th>Статус</th>
            <th>Сейчас у</th>
            <th>Создан</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($list['rows'] as $row): ?>
            <tr>
                <td><?= (int)$row['id'] ?></td>
                <td><a href="<?= URI ?>/invoiceconfirm/card/<?= (int)$row['id'] ?>"><?= $h($row['number']) ?></a></td>
                <td><?= $h($row['type_name']) ?></td>
                <td class="text-end"><?= number_format((float)$row['amount'], 2, ',', ' ') ?></td>
                <td><?= $h($row['initiator_name']) ?></td>
                <td><span class="badge bg-<?= $badge[$row['status']] ?? 'secondary' ?>"><?= $h($row['status_name']) ?></span></td>
                <td><?= $h($row['current_user_name']) ?></td>
                <td><?= date('d.m.Y', strtotime($row['date_create'])) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (empty($list['rows'])): ?>
            <tr><td colspan="8" class="text-center text-muted">Счетов не найдено</td></tr>
        <?php endif; ?>
        </tbody>
    </table>

    <?php if ($list['pages'] > 1): ?>
        <nav>
            <ul class="pagination">
                <?php for ($p = 1; $p <= $list['pages']; $p++): ?>
                    <li class="page-item <?= $p === $list['page'] ? 'active' : '' ?>">
                        <a class="page-link" href="<?= URI ?>/invoiceconfirm/?<?= $h($q(['page' => $p])) ?>"><?= $p ?></a>
                    </li>
                <?php endfor; ?>
            </ul>
        </nav>
    <?php endif; ?>
</div>
