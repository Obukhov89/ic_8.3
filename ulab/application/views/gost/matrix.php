<style>
    /* Фиксированная раскладка: ширина колонок не меняется при фильтрах и прокрутке */
    #journal_matrix,
    .dataTables_scrollHead table,
    .dataTables_scrollBody table {
        table-layout: fixed;
    }

    /* ширину таблицы выставляет JS (setTableWidth), 100% её сжимало */
    #journal_matrix,
    .dataTables_scrollHeadInner,
    .dataTables_scrollHeadInner table {
        max-width: none !important;
    }

    #journal_matrix th,
    #journal_matrix td,
    .dataTables_scrollHead th {
        box-sizing: border-box;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    /* фамилии сотрудников не переносятся */
    .header-search th {
        white-space: nowrap;
    }

    /* Жёсткая фиксация ширины первых трёх колонок (шапка, тело, клоны FixedColumns).
       Ширины должны совпадать с BASE_WIDTH в JS: 95 + 180 + 300 */
    #journal_matrix_wrapper table th:nth-child(1),
    #journal_matrix_wrapper table td:nth-child(1) {
        width: 95px !important;
        min-width: 95px !important;
        max-width: 95px !important;
    }
    #journal_matrix_wrapper table th:nth-child(2),
    #journal_matrix_wrapper table td:nth-child(2) {
        width: 180px !important;
        min-width: 180px !important;
        max-width: 180px !important;
    }
    #journal_matrix_wrapper table th:nth-child(3),
    #journal_matrix_wrapper table td:nth-child(3) {
        width: 300px !important;
        min-width: 300px !important;
        max-width: 300px !important;
    }

    /* Выравнивание по левому краю: DataTables по умолчанию центрирует узкую таблицу (margin: 0 auto) */
    #journal_matrix_wrapper table.dataTable,
    #journal_matrix_wrapper .dataTables_scrollHeadInner,
    #journal_matrix_wrapper .dataTables_scrollHeadInner table {
        margin-left: 0 !important;
        margin-right: auto !important;
    }
    #journal_matrix_wrapper .dataTables_scrollHeadInner {
        box-sizing: content-box;
    }

    /* Ширина таблиц шапки и данных всегда равна сумме колонок (задаётся из JS через --journal-width).
       !important нужен, чтобы перебить inline-ширины, которые DataTables ставит сам (100% и т.п.) */
    #journal_matrix_wrapper table#journal_matrix,
    #journal_matrix_wrapper .dataTables_scrollHeadInner,
    #journal_matrix_wrapper .dataTables_scrollHeadInner > table {
        width: var(--journal-width, auto) !important;
        min-width: var(--journal-width, 0) !important;
        max-width: var(--journal-width, none) !important;
    }

    /* одинаковый расчёт ширины ячеек в шапке и в теле */
    #journal_matrix_wrapper table th,
    #journal_matrix_wrapper table td {
        box-sizing: border-box;
    }

    /* Закрепление колонок 1-3 при горизонтальной прокрутке (position: sticky, без плагина FixedColumns).
       left: 0 / 95px / 275px = накопленная ширина предыдущих колонок (95 + 180) */
    #journal_matrix_wrapper table th:nth-child(1),
    #journal_matrix_wrapper table td:nth-child(1),
    #journal_matrix_wrapper table th:nth-child(2),
    #journal_matrix_wrapper table td:nth-child(2),
    #journal_matrix_wrapper table th:nth-child(3),
    #journal_matrix_wrapper table td:nth-child(3) {
        position: sticky !important;
        z-index: 2;
        background-clip: padding-box;
    }
    #journal_matrix_wrapper table th:nth-child(1),
    #journal_matrix_wrapper table td:nth-child(1) { left: 0; }
    #journal_matrix_wrapper table th:nth-child(2),
    #journal_matrix_wrapper table td:nth-child(2) { left: 95px; }
    #journal_matrix_wrapper table th:nth-child(3),
    #journal_matrix_wrapper table td:nth-child(3) { left: 275px; }

    /* закреплённые ячейки должны быть непрозрачными, иначе под ними видны прокручиваемые колонки */
    #journal_matrix_wrapper table th:nth-child(-n+3) {
        background-color: #fff;
        z-index: 3;
    }
    #journal_matrix_wrapper table tbody tr td:nth-child(-n+3) {
        background-color: #fff;
    }
    #journal_matrix_wrapper table tbody tr.odd td:nth-child(-n+3) {
        background-color: #ebebeb; /* цвет «зебры», подберите под свою тему */
    }

    /* тонкая граница справа от закреплённой области */
    #journal_matrix_wrapper table th:nth-child(3),
    #journal_matrix_wrapper table td:nth-child(3) {
        box-shadow: 2px 0 0 #d5d5d5;
    }
</style>
<div class="filters mb-4">
    <div class="row">
        <div class="col">
            <select id="selectStage" class="form-control filter filter-stage">
                <option value="2">В ОА</option>
                <option value="3">РОА</option>
                <option value="5">Вне ОА</option>
                <option value="1">Актуальные</option>
                <option value="7">Не актуальные</option>
            </select>
        </div>

        <div class="col">
            <select id="selectLab" class="form-control">
                <option value="0">Все лаборатории</option>

                <?php
                // 1. Создаем массив с названиями отделов, которые нужно скрыть
                // (Вставьте сюда точные названия из вашей базы данных)
                $excludedLabs = [
                        'Отдел комплексного обслуживания',
                        'Отдел качества',
                        'Отдел продаж и сопровождения',
                        'Плановый отдел',
                        'Финансовый отдел',
                        'АУП',
                        'Лаборатория специальных бетонов',
                        'ИЦ',
                        'Производственная лаборатория',
                        'Производственная лаборатория НИИ'
                ];

                foreach ($this->data['lab_list'] as $item):
                    // 2. Проверяем, есть ли название текущего элемента в черном списке
                    if (in_array(trim($item['NAME']), $excludedLabs)) {
                        continue; // Если есть — пропускаем итерацию, элемент не выводится
                    }
                    ?>
                    <option value="<?=$item['ID']?>"><?=$item['NAME']?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="col-auto">
            <button type="button" class="btn btn-outline-secondary filter-btn-reset">Сбросить</button>
        </div>
    </div>
</div>


<table id="journal_matrix" class="table table-striped journal table-bordered">
    <thead>
    <tr class="table-light header-title">
        <th scope="col" class="text-nowrap">№ ОА</th>
        <th scope="col" class="text-nowrap">Номер документа</th>
        <th scope="col">Определяемая характеристика / показатель</th>
    </tr>
    <tr class="header-search">
        <th scope="col">
            <input type="text" class="form-control search">
        </th>
        <th scope="col">
            <input type="text" class="form-control search">
        </th>
        <th scope="col">
            <input type="text" class="form-control search">
        </th>
    </tr>
    </thead>
    <tbody>
    </tbody>
</table>

<div class='arrowLeft'>
    <svg class="bi" width="40" height="40">
        <use xlink:href="<?=URI?>/assets/images/icons.svg#arrow-left"/>
    </svg>
</div>
<div class='arrowRight'>
    <svg class="bi" width="40" height="40">
        <use xlink:href="<?=URI?>/assets/images/icons.svg#arrow-right"/>
    </svg>
</div>
