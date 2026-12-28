<?php $card = $this->data['card']; ?>
<div class="mb-3">
    <a href="<?=URI?>/counterparty/list/">&larr; К списку контрагентов</a>
</div>

<form class="form-horizontal" method="post" id="counterparty_form" action="<?=URI?>/counterparty/save/">
    <?=bitrix_sessid_post()?>
    <input type="hidden" name="id" value="<?=(int)$this->data['id']?>">
    <div class="panel panel-default">
        <header class="panel-heading">
            Реквизиты
            <span class="tools float-end"><a href="#" class="fa fa-chevron-up"></a></span>
        </header>
        <div class="panel-body">
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">Клиент <span class="redStars">*</span></label>
                <div class="col-sm-8">
                    <input type="text" name="company" class="form-control clearable" required value="<?=htmlspecialchars($card['company'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">ИП</label>
                <div class="col-sm-8">
                    <input class="form-check-input check-ip" type="checkbox" name="check_ip" value="1" <?=!empty($card['check_ip']) ? 'checked' : ''?>>
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">Полное наименование компании</label>
                <div class="col-sm-8">
                    <input type="text" name="CompanyFullName" class="form-control clearable" value="<?=htmlspecialchars($card['CompanyFullName'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">ИНН <span class="redStars">*</span></label>
                <div class="col-sm-8">
                    <input type="text" name="INN" class="form-control number-only" required value="<?=htmlspecialchars($card['INN'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">КПП <span class="redStars">*</span></label>
                <div class="col-sm-8">
                    <input type="text" name="KPP" class="form-control " value="<?=htmlspecialchars($card['KPP'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <div class="col-sm-2"></div>
                <div class="col-sm-8">
                    <button type="button" class="btn btn-outline-primary btn-sm" id="fns-fill">Заполнить по ИНН</button>
                    <div id="counterparty-help" class="form-text"></div>
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">ОГРНИП</label>
                <div class="col-sm-8">
                    <input type="text" name="OGRNIP" id="ogrnip" class="form-control number-only" <?=!empty($card['check_ip']) ? '' : 'disabled'?> value="<?=htmlspecialchars($card['OGRNIP'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">ОГРН</label>
                <div class="col-sm-8">
                    <input type="text" name="OGRN" class="form-control clearable" value="<?=htmlspecialchars($card['OGRN'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">Адрес</label>
                <div class="col-sm-8">
                    <input type="text" name="ADDR" class="form-control clearable" value="<?=htmlspecialchars($card['ADDR'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">Фактический адрес</label>
                <div class="col-sm-8">
                    <input type="text" name="ACTUAL_ADDRESS" class="form-control clearable" value="<?=htmlspecialchars($card['ACTUAL_ADDRESS'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">Почтовый адрес</label>
                <div class="col-sm-8">
                    <input type="text" name="mailingAddress" class="form-control clearable" value="<?=htmlspecialchars($card['mailingAddress'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">E-mail для договора</label>
                <div class="col-sm-8">
                    <input type="email" name="EMAIL" class="form-control clearable" value="<?=htmlspecialchars($card['EMAIL'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">Должность руководителя</label>
                <div class="col-sm-8">
                    <input type="text" name="Position2" class="form-control clearable" value="<?=htmlspecialchars($card['Position2'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">Должность руководителя в родительном падеже</label>
                <div class="col-sm-8">
                    <input type="text" name="PositionGenitive" class="form-control clearable" value="<?=htmlspecialchars($card['PositionGenitive'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">ФИО руководителя</label>
                <div class="col-sm-8">
                    <input type="text" name="DirectorFIO" class="form-control clearable" value="<?=htmlspecialchars($card['DirectorFIO'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">Действует на основании</label>
                <div class="col-sm-8">
                    <input type="text" name="ACTS_BASIS" class="form-control" value="<?=htmlspecialchars($card['ACTS_BASIS'] ?? 'Устава')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">Расчетный счет</label>
                <div class="col-sm-8">
                    <input type="text" name="RaschSchet" class="form-control clearable" value="<?=htmlspecialchars($card['RaschSchet'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">Кор. счёт</label>
                <div class="col-sm-8">
                    <input type="text" name="KSchet" class="form-control clearable" value="<?=htmlspecialchars($card['KSchet'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">Лицевой счёт</label>
                <div class="col-sm-8">
                    <input type="text" name="l_schet" class="form-control clearable" value="<?=htmlspecialchars($card['l_schet'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">БИК</label>
                <div class="col-sm-8">
                    <input type="text" name="BIK" class="form-control clearable" value="<?=htmlspecialchars($card['BIK'] ?? '')?>">
                </div>
            </div>
            <div class="form-group row">
                <label class="col-sm-2 col-form-label">Наименование банка</label>
                <div class="col-sm-8">
                    <input type="text" name="BankName" class="form-control clearable" value="<?=htmlspecialchars($card['BankName'] ?? '')?>">
                </div>
            </div>
        </div>
    </div>

    <button class="btn btn-primary" type="submit" id="counterparty-save">Сохранить</button>
</form>
