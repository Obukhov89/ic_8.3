<header class="header-requirement mb-3">
    <nav class="header-menu">
        <ul class="nav">
            <li class="nav-item me-2">
                <a class="nav-link" href="<?=URI?>/request/list/" title="Вернуться к списку">
                    <svg class="icon" width="20" height="20">
                        <use xlink:href="<?=URI?>/assets/images/icons.svg#list"/>
                    </svg>
                </a>
            </li>
            <li class="nav-item me-2">
                <a class="nav-link" href="<?=URI?>/request/card/<?=$this->data['deal_id']?>" title="Вернуться в карточку">
                    <svg class="icon" width="20" height="20">
                        <use xlink:href="<?=URI?>/assets/images/icons.svg#card"/>
                    </svg>
                </a>
            </li>
            <li class="nav-item me-2">
                <a class="nav-link"
                   href="/protocol_generator/label_probe_all.php?ID=<?=$this->data['deal_id']?>&TZ_ID=<?=$this->data['tz_id']?><?= ($this->data['deal_id'] == 15554 || $this->data['deal_id'] == 16166 || $this->data['deal_id'] == 17409) ? '&ACT_ID=' . $this->data['act_id'] : ''?>"
                   title="Скачать этикетки на все пробы">
                    <svg class="icon" width="20" height="20">
                        <use xlink:href="<?=URI?>/assets/images/icons.svg#download"/>
                    </svg>
                </a>
            </li>
        </ul>
    </nav>
</header>

<h2 class="d-flex mb-3">
    Заявка <?= $this->data['deal_title'] ?? '' ?>
</h2>

<div class="panel panel-default">
    <header class="panel-heading">
        Данные акта
        <span class="tools float-end">
            <a href="javascript:;" class="fa fa-star-of-life bg-transparent text-danger d-none"></a>
            <a href="#" class="fa fa-chevron-up"></a>
        </span>
    </header>
    <div class="panel-body">
        <div class="wrapper-add-info mt-2 flex-column">
            <div class="row mb-2">
                <div class="col-4">
                    <div>Номер акта</div>
                    <div><strong><?= htmlspecialchars($this->data['act_number']) ?></strong></div>
                </div>

                <div class="col-4">
                    <div>Проба отобрана не заказчиком</div>
                    <div>
                        <label class="switch">
                            <input class="form-check-input selection-type"
                                   data-id="<?=$this->data['deal_id']?>"
                                   name="act[SELECTION_TYPE]"
                                   type="checkbox"
                                   value="1"
                                <?=$this->data['selection_type'] ? 'checked' : ''?>>
                            <span class="slider"></span>
                        </label>
                    </div>
                </div>

                <div class="col-4">
                    <div>Дата поступления проб в ИЦ (дата доставки проб)</div>
                    <div><strong><?= htmlspecialchars($this->data['act_date']) ?></strong></div>
                </div>
            </div>
        </div>

    </div>
</div>

<?php
// Кол-во колонок: 6 базовых + 3 доп. = 9 + условные
$colspan = 9;
if ((int)$this->data['user_id'] === 156) { $colspan++; }
if ((int)$this->data['user_id'] === 61)  { $colspan++; }
?>

<div class="panel panel-default">
    <header class="panel-heading">
        Информация о пробах (образцах)
        <span class="tools float-end">
            <a href="javascript:;" class="fa fa-star-of-life bg-transparent text-danger d-none"></a>
            <a href="#" class="fa fa-chevron-up"></a>
        </span>
    </header>

    <div class="panel-body">

        <!-- ВАЖНО: action укажите на ваш контроллерный метод,
             который сохранит: cipher/date_probe/place/quarry_id по id пробы -->
        <form id="act-probes-form" action="<?=URI?>/probe/saveActChanges/" method="post"
              data-user-id="<?=(int)$_SESSION['SESS_AUTH']['USER_ID']?>"
              data-act-num="<?= htmlspecialchars($this->data['act_number']) ?>"
              data-act-date="<?= htmlspecialchars($this->data['act_date']) ?>">

            <input type="hidden" name="deal_id" value="<?=$this->data['deal_id']?>">
            <input type="hidden" name="tz_id" value="<?=$this->data['tz_id']?>">

            <div class="d-flex justify-content-between align-items-center mb-2 gap-2 flex-wrap">
                <button type="button" class="btn btn-outline-secondary" id="toggle-extra-cols">
                    Дата/Место/Карьер (свернуть/развернуть)
                </button>
                    <div class="form-group col-sm-2">
                        <label class="form-label mb-1" for="protocolDeadline">Место отбора (общее)</label>
                        <input type="text" class="form-control bg-white w-100" id="place_all" name="act[place_all]">
                    </div>
                    <div class="form-group col-sm-2">
                        <label class="form-label mb-1" for="protocolDeadline">Дата отбора (общее)</label>
                        <input type="date" class="form-control bg-white w-100" id="date_all" name="act[date_all]">
                    </div>
                    <div class="form-group col-sm-2">
                        <label class="form-label mb-1">Карьер</label>
                        <div class="input-group">
                            <select class="form-control select2" id="quarry_all" name="act[quarry_all]">
                                <option value="">Нет карьера</option>
                                <?php foreach($this->data['quarry'] as $quarry): ?>
                                    <option value="<?=$quarry['ID']?>"><?=$quarry['NAME']?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                </div>
                <button type="submit" class="btn btn-primary">
                    Сохранить изменения
                </button>
            </div>

            <table class="table" id="probes-table">
                <thead>
                <tr>
                    <th class="text-center">Шифр пробы</th>
                    <th class="text-center">Маркировка заказчика (при наличии)</th>

                    <th class="text-center js-extra-col d-none">Место отбора</th>
                    <th class="text-center js-extra-col d-none">Дата отбора</th>
                    <th class="text-center js-extra-col d-none">Карьер</th>

                    <th class="text-center">Лаборатория</th>
                    <th class="text-center">История</th>
                    <th class="text-center">Статус нахождения</th>
                    <th class="text-center">Управление</th>

                    <?php if ((int)$this->data['user_id'] === 156): ?>
                        <th class="text-center">Готовность пробы</th>
                    <?php endif; ?>

                    <?php if ((int)$this->data['user_id'] === 61): ?>
                        <th class="text-center">Невозвратность пробы</th>
                    <?php endif; ?>
                </tr>
                </thead>

                <tbody>
                <?php $rowNum = 0; ?>
                <?php foreach ($this->data['material_probe'] as $id_mat => $val): ?>
                    <tr>
                        <td colspan="<?=$colspan?>" style="background-color: #e9ecef;">
                            <strong><?= htmlspecialchars($val['material_name']) ?></strong>
                        </td>
                    </tr>

                    <?php foreach ($val['probe'] as $k => $item): ?>
                        <?php $rowNum++; ?>
                        <tr data-probe-id="<?=$k?>" data-rownum="<?=$rowNum?>">

                            <!-- Шифр -->
                            <td>
                                <?php
                                $cipherVal = (string)($item['cipher'] ?? '');
                                $cipherDisplay = $cipherVal !== '' ? $cipherVal : '—';
                                ?>
                                <?php if ((int)$item['is_in_act'] === 0): ?>
                                    <div class="d-flex flex-column gap-1 align-items-start">
                                        <strong class="js-cipher-text"><?= htmlspecialchars($cipherDisplay) ?></strong>

                                        <!-- Сохраняем шифр только по "Сохранить изменения" -->
                                        <input type="hidden"
                                               name="probe[<?=$k?>][cipher]"
                                               class="js-cipher-input"
                                               value="">

                                        <input type="hidden"
                                               name="probe[<?=$k?>][cipher_assigned]"
                                               class="js-cipher-assigned"
                                               value="0">

                                        <button type="button"
                                                class="btn btn-outline-success btn-sm js-assign-cipher"
                                                title="Присвоить шифр по порядковому номеру в списке">
                                            Присвоить шифр
                                        </button>

                                        <span class="text-muted small js-assign-status"></span>
                                    </div>
                                <?php else: ?>
                                    <a href="#" title="Редактировать" data-id="<?=$k?>" class="edit_probe">
                                        <strong><?= htmlspecialchars($cipherDisplay) ?></strong>
                                    </a>

                                    <!-- На всякий случай тоже отправляем текущий cipher, сервер может игнорировать -->
                                    <input type="hidden"
                                           name="probe[<?=$k?>][cipher]"
                                           class="js-cipher-input"
                                           value="<?= htmlspecialchars($cipherVal) ?>">
                                <?php endif; ?>
                            </td>

                            <!-- Маркировка -->
                            <td class="text-center"><?= htmlspecialchars($item['name_for_protocol'] ?? '-') ?></td>

                            <!-- Доп. колонки -->

                            <td class="text-center js-extra-col d-none">
                                <input type="text"
                                       class="form-control form-control-sm place-probe" style="width: 440px"
                                       name="probe[<?=$k?>][place]"
                                       value="<?= htmlspecialchars($item['place'] ?? '') ?>">
                            </td>
                            <td class="text-center js-extra-col d-none">
                                <!-- DEBUG: date_probe = <?php var_dump($item['date_probe'] ?? 'NOT SET'); ?> -->
                                <input type="date"
                                       class="form-control form-control-sm date-probe"
                                       name="probe[<?=$k?>][date_probe]"
                                       value="<?= htmlspecialchars($item['date_probe'] ?? '') ?>">
                            </td>

                            <td class="text-center js-extra-col d-none">
                                <select class="form-select form-select-sm quarry-probe" style="width: 97px"
                                        name="probe[<?=$k?>][quarry_id]">
                                    <option value="">—</option>
                                    <?php foreach ($this->data['quarry'] as $q): ?>
                                        <option value="<?=$q['ID']?>"
                                            <?= (!empty($item['quarry_id']) && (int)$item['quarry_id'] === (int)$q['ID']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($q['NAME']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>

                            <!-- Лаборатория -->
                            <td class="text-center"><?= htmlspecialchars($item['lab_name']) ?></td>

                            <!-- История -->
                            <td class="text-center">
                                <?php if ((int)$item['is_in_act'] === 1): ?>
                                    <a href="#" data-id="<?=$k?>" class="history_probe"><i class="fa-regular fa-clock"></i></a>
                                <?php endif; ?>
                            </td>

                            <!-- Статус -->
                            <td class="text-center"><?= htmlspecialchars($item['state']) ?></td>

                            <!-- Управление -->
                            <td class="text-center">
                                <?php if (!empty($this->data['is_hand_over'])): ?>
                                    <?php if ($item['state'] == 'МФЦ'): ?>
                                        <a href="<?=URI?>/probe/transferProbe/<?=$k?>">Передать</a>
                                    <?php else: ?>
                                        <a href="#" class="disabled">Передано</a>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <?php if ((int)$item['user_status'] === -1): ?>
                                        -
                                    <?php elseif ((int)$item['user_status'] === 1): ?>
                                        <a href="#" class="disabled">Принято</a>
                                    <?php else: ?>
                                        <a href="<?=URI?>/probe/takeProbe/<?=$k?>">Принять</a>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>

                            <?php if ((int)$this->data['user_id'] === 156): ?>
                                <td class="text-center">
                                    <div class="d-flex flex-column gap-1 align-items-start">
                                        <?php foreach ($item['lab_info'] as $lab): ?>
                                            <?php if (!$lab['date_send']): ?>
                                                <a class="send-probe-lab"
                                                   data-lab-name="<?= htmlspecialchars($lab['short_name']) ?>"
                                                   data-lab-id="<?= (int)$lab['ID'] ?>"
                                                   data-probe-id="<?= (int)$k ?>">
                                                    Отметить готовность <?= htmlspecialchars($lab['short_name']) ?>
                                                </a>
                                            <?php else: ?>
                                                <span>Проба для <?= htmlspecialchars($lab['short_name']) ?> готова</span>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                            <?php endif; ?>

                            <?php if ((int)$this->data['user_id'] === 61): ?>
                                <td class="text-center">
                                    <input class="irrevocable"
                                           key="<?=$k?>"
                                           type="checkbox"
                                           name="irrevocable"
                                           value="<?= (!empty($this->data['probe'][$k]['irrevocable']) && (int)$this->data['probe'][$k]['irrevocable'] === 1) ? '1' : '0' ?>"
                                        <?= (!empty($this->data['probe'][$k]['irrevocable']) && (int)$this->data['probe'][$k]['irrevocable'] === 1) ? 'checked' : '' ?>>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </form>
    </div>
</div>

<form id="edit-modal-form" class="bg-light mfp-hide col-md-4 m-auto p-3 position-relative" action="/ulab/probe/editProbeInfo/" method="post">
    <div class="title mb-3 h-2">Редактирование пробы</div>
    <div class="line-dashed-small"></div>

    <input type="hidden" name="id" class="probe_id" value="">

    <div class="mb-3">
        <label class="form-label">Маркировка заказчика (информация об объекте испытания)</label>
        <input type="text" name="form[name_for_protocol]" class="form-control name_for_protocol" value="">
    </div>

    <div class="mb-3">
        <input type="checkbox" name="" class="form-check-input" value="">
        <label class="form-label">Выводить только маркировку заказчика</label>
    </div>

    <div class="mb-3">
        <label class="form-label">Место отбора</label>
        <input type="text" name="form[place]" class="form-control probe_place" value="">
    </div>

    <div class="mb-3">
        <label class="form-label">Дата отбора</label>
        <input type="date" name="form[date_probe]" class="form-control probe_date" value="">
    </div>

    <div class="mb-3">
        <label class="form-label">Карьер</label>
        <select name="form[quarry_id]" class="form-control probe_quarry_id">
            <?php foreach($this->data['quarry'] as $value): ?>
                <option value='<?=$value['ID']?>'><?=htmlspecialchars($value['NAME'])?></option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="line-dashed-small"></div>
    <button type="submit" class="btn btn-primary">Сохранить</button>
</form>

<div id="history-modal-form" class="bg-light mfp-hide col-md-4 m-auto p-3 position-relative">
    <div class="title mb-3 h-2">
        История пробы <span class="cipher"></span>
    </div>
    <div class="line-dashed-small"></div>
    <div class="history-info"></div>
</div>