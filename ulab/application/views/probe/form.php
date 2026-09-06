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
				<a class="nav-link popup-help" href="/ulab/help/LIMS_Manual_Stand/Create_request_card/Create_request_card.html" title="ПОМОГИТЕ">
					<i class="fa-solid fa-question"></i>
				</a>
			</li>
		</ul>
	</nav>
</header>

<h2 class="d-flex mb-3">
	Заявка <?= $this->data['deal_title'] ?? '' ?>
</h2>

<form id="act-probes-form" action="/ulab/probe/insertUpdateActProbeNew/<?=$this->data['deal_id']?>" method="post">
    <input type="hidden" id="deal_id" value="<?=$this->data['deal_id']?>">
    <input type="hidden" name="act[deal_id]" value="<?=$this->data['deal_id']?>">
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
                <div class="row">
                    <div class="form-group col-sm-6">
                        <label class="form-label mb-1" for="infoObject">Номер акта</label>
                        <input type="text" class="form-control object" name="act[ACT_NUM]" list="objects" value="<?= $this->data['new_act_number'] ?>" >
                        <label class="form-label mb-1" for="infoDescription" style="margin-top: 15px">Дата создания акта</label>
                        <input type="date" class="form-control bg-white" name="act[ACT_DATE]" value="<?=date('Y-m-d')?>" readonly>
                    </div>
                </div>

                <div class="row mb-2">
                    <div class="form-group col-sm-6">
                        <label class="form-label mb-1" for="protocolDeadline">Пробу передал</label>
                        <input type="text" class="form-control bg-white w-100" name="act[deliveryman]">
                    </div>
                    <div class="form-group col-sm-6">
                        <label class="form-label mb-1" for="protocolDeadline">Пробу принял</label>
                        <input type="text" class="form-control w-100" value="<?=$this->data['current_user']['short_name']?>"  readonly>
                    </div>
                </div>

                <div class="row mb-2">
                    <div class="form-group col-sm-6 row">
                        <div class="col-6">
                            <div>Заказчик</div>
                            <div><strong><?= $this->data['company_name'] ?></strong></div>
                        </div>
                        <div class="col-6">
                            <div>Отбор специалистами ООО "УралНИИстром"</div>
                            <div>
                                <label class="switch">
                                    <input class="form-check-input js-selection-type-master" type="checkbox" value="1">
                                    <span class="slider"></span>
                                </label>
                            </div>
                        </div>
                    </div>
                    <div class="form-group col-sm-6">
                        <div>Основание для проведения испытаний</div>
                        <strong>
                            <?php if ( !empty($this->data['contract_number']) ): ?>
                                <?= $this->data['contract_type'] ?> №<?= $this->data['contract_number'] ?> от <?= $this->data['contract_date'] ?>
                            <?php else: ?>
                                Договор еще не составлен
                            <?php endif; ?>
                        </strong>
                    </div>
                </div>
            </div>
            <!--./wrapper-add-info-->
        </div>
        <!--./panel-body-->
    </div>
    <div class="panel panel-default">
        <header class="panel-heading">
            Информация о пробах (образцах)
            <span class="tools float-end">
                        <a href="javascript:;" class="fa fa-star-of-life bg-transparent text-danger d-none"></a>
                        <a href="#" class="fa fa-chevron-up"></a>
                     </span>
        </header>
        <div class="panel-body">
            <div class="row mb-2">
                <div class="form-group col-sm-6">
                    <label class="form-label mb-1" for="protocolDeadline">Место отбора (общее)</label>
                    <input type="text" class="form-control bg-white w-100" id="place_all" name="act[place_all]">
                </div>
                <div class="form-group col-sm-2">
                    <label class="form-label mb-1" for="protocolDeadline">Дата отбора (общее)</label>
                    <input type="date" class="form-control bg-white w-100" id="date_all" name="act[date_all]">
                </div>
                <div class="form-group col-sm-4">
                    <label class="form-label mb-1">Карьер</label>
                    <div class="input-group">
                        <select class="form-control select2" id="quarry_all" name="act[quarry_all]">
                            <option value="">Нет карьера</option>
                            <?php foreach($this->data['quarry_list'] as $quarry): ?>
                                <option value="<?=$quarry['ID']?>"><?=$quarry['NAME']?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
			<input type="hidden" name="act[deal_id]" value="<?=$this->data['deal_id']?>">
			<input type="hidden" name="act[act_type]" value="1">


			<table id="journal_material_2" class="table">
				<thead>
				<th>
                    <label class="switch">
                        <input class="form-check-input act-in" type="checkbox">
                        <span class="slider"></span>
                    </label>
                </th>
				<th>№</th>
                <th>Отбор специалистами ООО "УралНИИстром"</th>
				<th>Наименование проб (образцов)</th>
				<th>Маркировка заказчика (при наличии)</th>
				<th>Место отбора</th>
				<th>Дата отбора</th>
				<th>Карьер</th>
				</thead>
				<tbody>

				</tbody>
			</table>

        </div>
    </div>

    <button class="form-control btn btn-primary mw-100 save" id="save" name="save" type="submit">Сохранить</button>
</form>

<div id="send-to-work-modal" class="bg-light mfp-hide col-md-4 m-auto p-3 position-relative">
    <div class="title mb-3 h-5">Направить пробы в работу?</div>
    <div class="line-dashed-small"></div>

    <div class="mb-3">
        После присвоения шифров можно автоматически отправить пробы в работу.
    </div>

    <div class="d-flex gap-2 justify-content-end">
        <button type="button" class="btn btn-outline-secondary" id="btn-send-to-work-no">Нет</button>
        <button type="button" class="btn btn-primary" id="btn-send-to-work-yes">Да</button>
    </div>
</div>

<div id="probe-ic-date-modal" class="bg-light mfp-hide col-md-4 m-auto p-3 position-relative">
    <div class="title mb-3 h-5">Дата поступления проб в ИЦ</div>
    <div class="line-dashed-small"></div>
    <input type="hidden" name="act[date_probe_ic]" id="date_probe_ic" value="">

    <div class="mb-3 mt-3">
        <input type="date" id="probeIcDateInput" class="form-control">
        <div id="probeIcDateError" class="text-danger small mt-2 d-none">Укажите дату</div>
    </div>

    <div class="d-flex gap-2 justify-content-end">
        <button type="button" class="btn btn-outline-secondary" id="btn-probeIcDate-cancel">Отмена</button>
        <button type="button" class="btn btn-primary" id="btn-probeIcDate-ok">ОК</button>
    </div>
</div>


