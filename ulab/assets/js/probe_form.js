let quarryList = null

function getHtmlOptionsQuarry(quarryList, defaultId = 0) {
	let options = '<option value="">--/--</option>'

	$.each(quarryList, function (i, item) {
		let selected = ``

		if ( item.ID == defaultId ) {
			selected = 'selected'
		}

		options += `<option value="${item.ID}" ${selected}>${item.NAME}</option>`
	})

	return options
}

$(function ($) {

	$.ajax({
		method: 'POST',
		async: false,
		url: '/ulab/requirement/getQuarryAjax',
		dataType: 'json',
		success: function (data) {
			quarryList = data
		}
	})

	const $journal = $('#journal_material_2')

	$('.select2').select2({
		theme: 'bootstrap-5',
	})

	$('#place_all').on('change', function (){
		let place = $(this).val()
		$('.place').val(place).trigger('change')
	})

	$('#date_all').on('change', function (){
		let date = $(this).val()
		$('.date').val(date).trigger('change')
	})

	$('#quarry_all').on('change', function (){
		let quarry = $(this).val()
		$(`.quarry option[value="${quarry}"]`).prop('selected', true).trigger('change');
	})

	let journalDataTable = $journal.DataTable({
		bAutoWidth: false,
		autoWidth: false,
		fixedColumns: false,
		processing: true,
		serverSide: true,
		bSortCellsTop: true,
		scrollX: true,
		fixedHeader: false,
		colReorder: true,
		stateSave: true,
		stateDuration: -1,
		ajax: {
			type : 'POST',
			data: function ( d ) {
				d.deal_id = $('#deal_id').val()
			},
			url : '/ulab/probe/getMaterialProbeToRequestAjax/',
			dataSrc: function (json) {
				return json.data
			}
		},
		columns: [
			{
				data: 'umtr_id',
				orderable: false,
				render: function(data, type, item) {
					return `
					<div>
						<label class="switch">
							<input class="form-check-input act-probe" name="act[probe][umtr_id][]" type="checkbox" value="${item.umtr_id}">
							<span class="slider"></span>
						</label>
					</div>
					`
				}
			},
			{
				data: 'n',
				orderable: false,
			},
			{
				data: 'selection_type',
				orderable: false,
				render: function (data, type, item) {
					const checked = Number(item.selection_type || 0) === 1 ? 'checked' : '';

					return `
      <input type="hidden" name="act[probe][${item.umtr_id}][selection_type]" value="0">
      <label class="switch mb-0">
        <input class="form-check-input js-selection-type"
               type="checkbox"
               name="act[probe][${item.umtr_id}][selection_type]"
               value="1" ${checked}>
        <span class="slider"></span>
      </label>
    `;
				}
			},
			{
				data: 'material_name',
			},
			{
				data: 'name_for_protocol',
				className: 'save-cell name_for_protocol',
				render: function (data, type, item) {
					return `<input type="text" class="form-control" name="act[probe][${item.id}][name_for_protocol]" value="${item.name_for_protocol.replace(/"/g, '&quot;')}">`
				}
			},
			{
				data: 'place',
				className: 'save-cell place',
				render: function (data, type, item) {
					return `<input type="text" class="form-control place" name="act[probe][${item.id}][place]" value="${item.place.replace(/"/g, '&quot;')}">`
				}
			},
			{
				data: 'date_probe',
				className: 'save-cell date_probe',
				render: function (data, type, item) {
					return `<input type="date" class="form-control date" name="act[probe][${item.id}][date_probe]" value="${item.date_probe}">`
				}
			},
			{
				data: 'quarry_id',
				className: 'save-cell quarry_id',
				render: function (data, type, item) {
					return `<select class="form-control select2" name="act[probe][${item.id}][quarry_id]">` + getHtmlOptionsQuarry(quarryList, item.quarry_id) + `</select>`
				}
			},
		],
		language: dataTablesSettings.language,
		lengthMenu: [[10, 25, 50, 100, -1], [10,25, 50, 100, "Все"]],
		pageLength: 25,
		order: [[ 1, "asc" ]],
		dom: 'frtB<"bottom"lip>',
		buttons: dataTablesSettings.buttons,
	}).on('draw', function() {
		$(this).find('.select2').select2({
			theme: 'bootstrap-5',
		})
	}).on('change', 'td.save-cell select, td.save-cell input', function () {
		let $thisCell = $(this).closest('td')
		let $thisRow = $(this).closest('tr')
		let val = $(this).val()
		let data = journalDataTable.row($thisRow.closest('tr')).data()
		let cellName = ''

		if ( $thisCell.hasClass('name_for_protocol') ) {
			cellName = 'name_for_protocol'
		} else if ( $thisCell.hasClass('place') ) {
			cellName = 'place'
		} else if ( $thisCell.hasClass('date_probe') ) {
			cellName = 'date_probe'
		} else if ( $thisCell.hasClass('quarry_id') ) {
			cellName = 'quarry_id'
		} else {
			return false
		}

		$.ajax({
			url: "/ulab/probe/updateProbeAjax/",
			data: {
				"id": data.id,
				"val": val,
				"field": cellName,
			},
			dataType: "json",
			method: "POST",
			success: function (json) {
				if ( json.success ) {
					journalDataTable.ajax.reload()
					journalDataTable.draw()
				} else {
					alert(`При обновлении возникла ошибка: ${json.error}`)
				}
			}
		})
	})

	$('.act-in').on('change', function (){
		$('.act-probe').prop("checked", $(this).prop("checked"))
	})
	$(document).on('change', '.js-selection-type-master', function () {
		const val = $(this).prop('checked');

		const $selectedRows = $('.act-probe:checked').closest('tr');

		if ($selectedRows.length) {
			// применить только к выделенным пробам
			$selectedRows.find('.js-selection-type').prop('checked', val);
		} else {
			// применить ко всем пробам на текущей странице таблицы
			$('#journal_material_2 tbody').find('.js-selection-type').prop('checked', val);
		}
	});
	function getSelectedProbeIds() {
		const ids = [];

		$('.act-probe:checked').each(function () {
			ids.push($(this).val());
		});

		return ids;
	}

	function askSendToWork() {
		const dfd = $.Deferred();

		$.magnificPopup.open({
			items: { src: '#send-to-work-modal' },
			type: 'inline',
			closeOnBgClick: false,
			callbacks: {
				open: function () {
					$('#btn-send-to-work-yes').off('click').on('click', function () {
						dfd.resolve(true);
						$.magnificPopup.close();
					});

					$('#btn-send-to-work-no').off('click').on('click', function () {
						dfd.resolve(false);
						$.magnificPopup.close();
					});
				}
			}
		});

		return dfd.promise();
	}

	function askProbeIcDate() {
		const dfd = $.Deferred();

		$.magnificPopup.open({
			items: { src: '#probe-ic-date-modal' },
			type: 'inline',
			closeOnBgClick: false,
			callbacks: {
				open: function () {
					const $input = $('#probeIcDateInput');
					const $err   = $('#probeIcDateError');

					const today = new Date().toISOString().slice(0, 10); // YYYY-MM-DD
					$input.val(today);
					$err.addClass('d-none');

					$('#btn-probeIcDate-ok').off('click.askDate').on('click.askDate', function () {
						const date = ($input.val() || '').trim();
						if (!date) { $err.removeClass('d-none'); $input.focus(); return; }
						dfd.resolve(date);              // YYYY-MM-DD
						$.magnificPopup.close();
					});

					$('#btn-probeIcDate-cancel').off('click.askDate').on('click.askDate', function () {
						dfd.resolve(null);
						$.magnificPopup.close();
					});
				},
				close: function () {
					if (dfd.state() === 'pending') dfd.resolve(null);
				}
			}
		});

		return dfd.promise();
	}

	$('#act-probes-form').on('submit', function (e) {
		e.preventDefault();

		const dealid2 = $('#deal_id').val();
		const $form = $(this);
		const actNum = $form.find('input[name="act[ACT_NUM]"]').val();

		if (!actNum) {
			alert('Введите номер акта');
			return;
		}

		// какие пробы выделены
		const ids = getSelectedProbeIds(); // <-- эти пробы получат дату
		const needAskDate = ids.length > 0;

		$.ajax({
			url: '/ulab/probe/checkActNumber',
			type: 'POST',
			data: { act_num: actNum },
			dataType: 'json',
			success: function (response) {

				if (response.exists) {
					alert('Акт с номером "' + actNum + '" уже существует в текущем году');
					return;
				}

				const datePromise = needAskDate
					? askProbeIcDate()
					: $.Deferred().resolve(null).promise();

				datePromise.then(function (date) {
					if (needAskDate && !date) return $.Deferred().reject('cancel').promise();

					// соберём данные формы + добавим дату и список id
					const postData = $form.serializeArray();

					if (date) postData.push({ name: 'act[date_probe_ic]', value: date });
					ids.forEach(id => postData.push({ name: 'act[probe_ids_ic][]', value: id }));

					return $.ajax({
						url: $form.attr('action'),
						method: 'POST',
						data: postData,
					});
				}).done(function () {

					if (ids.length === 0) {
						window.location.href = '/ulab/probe/card/' + dealid2;
						return;
					}

					askSendToWork().then(function (send) {
						if (!send) {
							window.location.href = '/ulab/probe/card/' + dealid2;
							return;
						}

						return $.ajax({
							url: '/ulab/probe/transferProbesToWorkAjax',
							method: 'POST',
							dataType: 'json',
							data: {
								deal_id: $('#deal_id').val(),
								probe_ids: ids,
							}
						}).always(function () {
							window.location.href = '/ulab/probe/card/' + dealid2;
						});
					});

				}).fail(function (err) {
					if (err === 'cancel') return;
					console.log('save failed:', err);
				});
			},
			error: function () {
				alert('Ошибка при проверке номера акта. Попробуйте еще раз.');
			}
		});
	});

})