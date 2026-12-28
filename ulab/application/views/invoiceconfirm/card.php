<?php
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$inv = $this->data['inv'];
$badge = ['draft' => 'secondary', 'review' => 'warning', 'rejected' => 'danger', 'approved' => 'info', 'done' => 'success'];
$roles = ['approver' => 'Согласующий', 'executor' => 'Исполнитель', 'observer' => 'Наблюдатель'];
$stepStatus = [
    'wait' => 'Ожидает', 'active' => 'На рассмотрении', 'approved' => 'Согласовано',
    'rejected' => 'Отклонено', 'done' => 'Исполнено', 'observer' => 'Уведомлен',
];
$actions = ['send' => 'Отправлен на согласование', 'approve' => 'Согласовано', 'reject' => 'Отклонено', 'done' => 'Исполнено'];
$id = (int)$inv['id'];
?>
<div class="wrapper-requirement m-auto" style="max-width: 900px;">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="m-0">
            <?= $h($this->data['type_name']) ?>: <?= $h($inv['number']) ?>
            <span class="badge bg-<?= $badge[$inv['status']] ?? 'secondary' ?> fs-6"><?= $h($this->data['status_name']) ?></span>
        </h2>
        <a href="<?= URI ?>/invoiceconfirm/" class="btn btn-outline-secondary">К списку</a>
    </div>

    <?php if ($inv['status'] === 'rejected' && !empty($inv['reject_reason'])): ?>
        <div class="alert alert-danger">
            <strong>Причина отклонения:</strong> <?= nl2br($h($inv['reject_reason'])) ?>
        </div>
    <?php endif; ?>

    <table class="table table-bordered mb-4">
        <tr><th style="width: 220px;">Инициатор</th><td><?= $h($inv['initiator_name']) ?></td></tr>
        <tr><th>Подразделение</th><td><?= $h($inv['dep_name']) ?></td></tr>
        <tr><th>Тип счета</th><td><?= $h($this->data['type_name']) ?></td></tr>
        <tr><th>Сумма</th><td><?= number_format((float)$inv['amount'], 2, ',', ' ') ?> руб.</td></tr>
        <tr><th>Краткое описание</th><td><?= nl2br($h($inv['description'])) ?></td></tr>
        <tr><th>Создан</th><td><?= date('d.m.Y H:i', strtotime($inv['date_create'])) ?></td></tr>
        <?php if (!empty($inv['date_send'])): ?>
            <tr><th>Отправлен на согласование</th><td><?= date('d.m.Y H:i', strtotime($inv['date_send'])) ?></td></tr>
        <?php endif; ?>
        <?php if (!empty($inv['date_done'])): ?>
            <tr><th>Исполнен</th><td><?= date('d.m.Y H:i', strtotime($inv['date_done'])) ?></td></tr>
        <?php endif; ?>
    </table>

    <div class="d-flex flex-wrap gap-2 mb-4">
        <?php if ($this->data['can_edit']): ?>
            <a href="<?= URI ?>/invoiceconfirm/edit/<?= $id ?>" class="btn btn-primary">Редактировать</a>
            <form method="post" action="<?= URI ?>/invoiceconfirm/send/" class="m-0">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <button type="submit" class="btn btn-success">Отправить на согласование</button>
            </form>
        <?php endif; ?>

        <?php if ($this->data['can_approve']): ?>
            <form method="post" action="<?= URI ?>/invoiceconfirm/approve/" class="m-0">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <button type="submit" class="btn btn-success">Согласовать</button>
            </form>
        <?php endif; ?>

        <?php if ($this->data['can_done']): ?>
            <form method="post" action="<?= URI ?>/invoiceconfirm/done/" class="m-0">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <button type="submit" class="btn btn-success">Исполнено</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($this->data['can_approve']): ?>
        <details class="mb-4">
            <summary class="btn btn-danger">Отклонить</summary>
            <form method="post" action="<?= URI ?>/invoiceconfirm/reject/" class="mt-3">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <label class="form-label" for="ic-reject">Причина отклонения <span class="text-danger">*</span></label>
                <textarea class="form-control mb-2" id="ic-reject" name="comment" rows="3" required></textarea>
                <button type="submit" class="btn btn-danger">Отклонить счет</button>
            </form>
        </details>
    <?php endif; ?>

    <?php if (!empty($this->data['steps'])): ?>
        <h4>Маршрут согласования</h4>
        <table class="table table-striped mb-4">
            <thead><tr><th>Роль</th><th>Сотрудник</th><th>Статус</th><th>Дата</th><th>Комментарий</th></tr></thead>
            <tbody>
            <?php foreach ($this->data['steps'] as $step): ?>
                <tr>
                    <td><?= $h($roles[$step['role']] ?? $step['role']) ?></td>
                    <td><?= $h($step['user_name']) ?></td>
                    <td><?= $h($stepStatus[$step['status']] ?? $step['status']) ?></td>
                    <td><?= !empty($step['date_reply']) ? date('d.m.Y H:i', strtotime($step['date_reply'])) : '' ?></td>
                    <td><?= $h($step['comment']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <?php if (!empty($this->data['history'])): ?>
        <h4>История</h4>
        <table class="table table-sm">
            <tbody>
            <?php foreach ($this->data['history'] as $row): ?>
                <tr>
                    <td style="width: 160px;"><?= date('d.m.Y H:i', strtotime($row['date'])) ?></td>
                    <td><?= $h($row['user_name']) ?></td>
                    <td><?= $h($actions[$row['action']] ?? $row['action']) ?></td>
                    <td><?= $h($row['comment']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
