<?php
/**
 * Поле выбора контрагента.
 * Ожидает $cp = ['field' => имя поля id, 'id' => ..., 'name' => ..., 'inn' => ..., 'kpp' => ...]
 * Значения name/inn/kpp передаются без экранирования.
 */
?>
<div class="js-counterparty">
    <div class="row g-2">
        <div class="col-8">
            <input type="text" class="form-control js-cp-name" name="company" placeholder="Наименование" autocomplete="off" required
                   value="<?=htmlspecialchars($cp['name'] ?? '', ENT_QUOTES, 'UTF-8', false)?>">
        </div>
        <div class="col-4">
            <input type="text" class="form-control js-cp-inn" name="INN" placeholder="ИНН" autocomplete="off" inputmode="numeric"
                   value="<?=htmlspecialchars($cp['inn'] ?? '', ENT_QUOTES, 'UTF-8', false)?>">
        </div>
    </div>
    <input type="hidden" class="js-cp-id" name="<?=$cp['field']?>" value="<?=(int)($cp['id'] ?? 0) ?: ''?>">
    <div class="list-group js-cp-list" style="display:none; max-height:300px; overflow-y:auto;"></div>
    <div class="form-text js-cp-info"><?=!empty($cp['kpp']) ? 'КПП: ' . htmlspecialchars($cp['kpp'], ENT_QUOTES, 'UTF-8', false) : ''?></div>
</div>
