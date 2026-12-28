<?php
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$inv = $this->data['inv'];
$id = (int)$this->data['id'];
?>
<div class="wrapper-requirement m-auto" style="max-width: 720px;">
    <h2 class="mb-3"><?= $id > 0 ? 'Редактирование счета' : 'Новый счет' ?></h2>

    <?php if (!empty($inv['reject_reason'])): ?>
        <div class="alert alert-danger">
            <strong>Причина отклонения:</strong> <?= nl2br($h($inv['reject_reason'])) ?>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= URI ?>/invoiceconfirm/save/">
        <?= bitrix_sessid_post() ?>
        <input type="hidden" name="id" value="<?= $id ?>">

        <div class="mb-3">
            <label class="form-label" for="ic-number">Наименование (номер) счета <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="ic-number" name="number" maxlength="255" required
                   value="<?= $h($inv['number'] ?? '') ?>">
        </div>

        <div class="mb-3">
            <label class="form-label" for="ic-type">Тип счета <span class="text-danger">*</span></label>
            <select class="form-select" id="ic-type" name="type_id" required>
                <option value="">Выберите тип</option>
                <?php foreach ($this->data['types'] as $typeId => $name): ?>
                    <option value="<?= $typeId ?>" <?= (int)($inv['type_id'] ?? 0) === $typeId ? 'selected' : '' ?>><?= $h($name) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="mb-3">
            <label class="form-label" for="ic-amount">Сумма счета, руб. <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="ic-amount" name="amount" inputmode="decimal" required
                   value="<?= isset($inv['amount']) && $inv['amount'] !== '' ? $h($inv['amount']) : '' ?>">
        </div>

        <div class="mb-3">
            <label class="form-label" for="ic-desc">Краткое описание <span class="text-danger">*</span></label>
            <textarea class="form-control" id="ic-desc" name="description" rows="4" required><?= $h($inv['description'] ?? '') ?></textarea>
        </div>

        <div class="d-flex gap-2">
            <button type="submit" class="btn btn-primary">Сохранить</button>
            <button type="submit" name="send" value="1" class="btn btn-success">Отправить на согласование</button>
            <a class="btn btn-outline-secondary ms-auto"
               href="<?= URI ?>/invoiceconfirm/<?= $id > 0 ? 'card/' . $id : '' ?>">Отмена</a>
        </div>
    </form>
</div>
