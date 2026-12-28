<header class="header-requirement mb-3">
    <nav class="header-menu">
        <ul class="nav">
            <li class="nav-item me-2">
                <a class="nav-link" href="<?=URI?>/counterparty/card/" title="Добавить контрагента">
                    <i class="fa-solid fa-plus icon-fix"></i>
                </a>
            </li>
        </ul>
    </nav>
</header>

<table id="journal_counterparty" class="table table-striped journal">
    <thead>
    <tr class="table-light">
        <th scope="col">Наименование</th>
        <th scope="col">ИНН</th>
        <th scope="col">КПП</th>
    </tr>
    <tr class="header-search">
        <th scope="col"><input type="text" class="form-control search"></th>
        <th scope="col"><input type="text" class="form-control search"></th>
        <th scope="col"></th>
    </tr>
    </thead>
    <tbody></tbody>
</table>
