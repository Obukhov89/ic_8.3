<div class="filters mb-4">
    <button id="add-new-dogovor" class="nav-link mb-4 border-5 border-black" style="background-color: #ffffff; width: content-box; padding: 5px" title="Добавить новый договор">
        Создать договор
    </button>

    <div class="row">
        <div class="col">
            <input type="date" id="inputDateStart" class="form-control filter filter-date-start" value="<?=$this->data['date_start'] ?? '2010-01-01'?>" placeholder="Введите дату начала:">
        </div>

        <div class="col">
            <input type="date" id="inputDateEnd" class="form-control filter filter-date-end" value="<?=date('Y-m-d')?>" placeholder="Введите дату окончания:">
        </div>

        <div class="col-auto">
            <button type="button" class="btn btn-outline-secondary filter-btn-reset">Сбросить</button>
        </div>
    </div>
</div>

<table id="journal_order" class="table table-striped journal">
    <thead>
    <tr class="table-light">
        <th scope="col"></th>
        <th scope="col" class="text-nowrap">№</th>
        <th scope="col" class="text-nowrap">Дата</th>
        <th scope="col" class="text-nowrap">Тип договора</th>
        <th scope="col" class="text-nowrap">Контрагент</th>
        <th scope="col" class="text-nowrap">PDF</th>
        <th scope="col" class="text-nowrap">Подписанная версия</th>
    </tr>
    <tr class="header-search">
        <th scope="col"></th>
        <th scope="col">
            <input type="text" class="form-control search">
        </th>
        <th scope="col">
            <input type="text" class="form-control search">
        </th>
        <th scope="col">
            <select class="form-select bg-white search">
                <option value="" selected>Все</option>
                <option value="Договор">Договор</option>
                <option value="Счет-оферта">Счет-оферта</option>
            </select>
        </th>
        <th scope="col">
            <input type="text" class="form-control search">
        </th>
        <th scope="col"></th>
        <th scope="col">
            <select class="form-select bg-white search">
                <option value="0" selected>Не выбрано</option>
                <option value="1">Загружена</option>
                <option value="2">Не загружена</option>
            </select>
        </th>
    </tr>
    </thead>
    <tbody>
    </tbody>
</table>

<div class="line-dashed"></div>

<form id="new_dogovor" class="bg-light mfp-hide col-md-4 m-auto p-3 position-relative" action="/ulab/order/createNewDogovor" method="post" enctype="multipart/form-data">
    <div class="title mb-3 h-2">
        Создание договора
    </div>

    <div class="line-dashed-small"></div>

    <input type="hidden" name="form[custom_number]" step="any" value="0" id="custom_number" required>
    <input type="hidden" name="form[next_number]" step="any" value="0" id="next_number" required>

    <div class="mb-3">
        <label class="form-label" for="number">Номер</label>
        <input type="text" class="form-control w-100 bg-white" id="number" name="form[number]" required>
    </div>

    <div class="mb-3">
        <label class="form-label" for="type">Тип договора</label>
        <select class="form-control w-100 bg-white" id="type" name="form[type]" step="any" required>
            <?php foreach ($this->data['order_types'] as $value): ?>
                <option value="<?= $value['id'] ?>"><?= $value['name'] ?></option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="mb-3">
        <label class="form-label">Контрагент</label>
        <?php
        $cp = ['field' => 'form[client_id]'];
        include APP_PATH . 'views/counterparty/search.php';
        ?>
        <div class="form-text"><a href="<?=URI?>/counterparty/card/" target="_blank">Добавить контрагента в справочник</a></div>
    </div>

    <div class="mb-3">
        <label class="form-label" for="assigned_id">Подписант</label>
        <select class="form-control w-100 bg-white" id="assigned_id" name="form[assigned_id]" step="any" required>
            <option value="Ахтямов Рашид Якубович">Ахтямов Р.Я.</option>
            <option value="Ахтямов Эльдар Рашидович">Ахтямов Э.Р.</option>
        </select>
    </div>

    <button type="submit" class="btn btn-primary">Создать</button>
</form>
