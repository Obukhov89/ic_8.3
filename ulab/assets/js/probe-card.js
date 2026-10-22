$(function ($) {
    const $journalMaterial = $('#journal_material_2')
    let lastAssignedNumber = 0;
    const dealId = $('#deal_id').val()
    let extraColsVisible = loadExtraColsState()
    let journalDataTable = $journalMaterial.DataTable({
        bAutoWidth: false,
        autoWidth: false,
        fixedColumns: false,
        processing: true,
        serverSide: true,
        bSortCellsTop: true,
        fixedHeader: false,
        colReorder: false,
        responsive: true,
        stateSave: true,
        stateDuration: -1,

        initComplete: function () {
            applyExtraColsState(extraColsVisible);
        },
        ajax: {
            type: 'POST',
            data: function (d) {
                d.deal_id = dealId
            },
            url: '/ulab/probe/getMaterialProbeToRequestAjax2/',
            dataSrc: function (json) {
                return json.data || [];
            }
        },
        columns: [
            {
                data: 'cipher',
                orderable: false,
                render: function (data, type, item) {
                    console.log(item.cipher)
                    const cipherVal = String(item.cipher ?? '');
                    const cipherDisplay = cipherVal !== '' ? cipherVal : '—';

                    if (type !== 'display') return cipherDisplay;

                    if (item.cipher && item.cipher.includes('#')) {
                        return `
        <div class="d-flex flex-column gap-1 align-items-start">
              <div class="form-check">
        <input class="form-check-input filter-method filter-probe-id probe-check material-id-${item.material_id}"
               type="checkbox"
               data-material_id="${item.material_id}"
               value="${item.id}"
               id="proba_name_${item.id}">
          <strong class="js-cipher-text">${cipherDisplay}</strong>

          <input type="hidden"
                 name="probe[${item.id}][cipher]"
                 class="js-cipher-input"
                 value="">

          <input type="hidden"
                 name="probe[${item.id}][cipher_assigned]"
                 class="js-cipher-assigned"
                 value="0">

          <button type="button"
                  class="btn btn-outline-success btn-sm js-assign-cipher"
                  title="Присвоить шифр по порядковому номеру в списке">
            Присвоить шифр
          </button>

          <span class="text-muted small js-assign-status"></span>
        </div>
      `;
                    }

                    return `
      <div class="form-check">
        <input class="form-check-input filter-method filter-probe-id probe-check material-id-${item.material_id}"
               type="checkbox"
               data-material_id="${item.material_id}"
               value="${item.id}"
               id="proba_name_${item.id}">

        <a href="#" title="Редактировать" data-id="${item.id}" class="edit_probe">
            <strong class="js-cipher-text">${cipherDisplay}</strong>
        </a>
      </div>

      <input type="hidden"
             name="probe[${item.id}][cipher]"
             class="js-cipher-input"
             value="${cipherVal}">
    `;
                }
            },
            {
                data: 'mg_name',
                orderable: false,
                render: function (data, type) {
                    if (data === null || data === undefined) return '-';
                    const s = String(data).trim();
                    if (s === '' || s.toLowerCase() === 'null') return '-';
                    return s;
                }
            },
            {
                data: 'name_for_protocol',
                orderable: false,
                render: function (data, type) {
                    if (data === null || data === undefined) return '-';
                    const s = String(data).trim();
                    if (s === '' || s.toLowerCase() === 'null') return '-';
                    return s;
                }
            },
            {
                data: 'selection_type',
                orderable: false,
                className: 'text-center',
                render: function (_data, type, item) {
                    const checked = Number(item.selection_type ?? 0) === 1 ? 'checked' : '';
                    if (type !== 'display') return Number(item.selection_type ?? 0);

                    return `
            <input type="hidden" name="probe[${item.id}][selection_type]" value="0">
            <div class="d-flex justify-content-center">
                <label class="switch mb-0">
                    <input class="form-check-input js-selection-type"
                           type="checkbox"
                           name="probe[${item.id}][selection_type]"
                           value="1" ${checked}>
                    <span class="slider"></span>
                </label>
            </div>
        `;
                }
            },
            {
                data: 'place',
                orderable: false,
                className: 'js-extra-col d-none',
                render: function (data, type, item) {
                    return `<input type="text"
                            class="form-control form-control-sm place-probe" style="width: 440px"
                            name="probe[${item['id']}][place]"
                            value="${item['place']}">
                        `;
                }
            },
            {
                data: 'date_probe',
                orderable: false,
                className: 'js-extra-col d-none',
                render: function (data, type, item) {
                    return `                                <input type="date"
                                       class="form-control form-control-sm date-probe"
                                       name="probe[${item['id']}][date_probe]"
                                       value="${item['date_probe']}">`
                }
            },
            {
                data: 'quarry',
                orderable: false,
                className: 'js-extra-col d-none',
                render: function (quarries, type, item, meta) {

                    const selectedId = item.quarry_id ? String(item.quarry_id) : '';

                    let options = `<option value="">—</option>`;
                    (Array.isArray(quarries) ? quarries : []).forEach(q => {
                        const qId = String(q.ID);
                        const sel = (selectedId !== '' && qId === selectedId) ? ' selected' : '';
                        options += `<option value="${qId}"${sel}>${q.NAME}</option>`;
                    });

                    return `
        <select class="form-select form-select-sm quarry-probe"
                style="width: 97px"
                name="probe[${item.id}][quarry_id]">
          ${options}
        </select>`;
                }
            },
            {
                data: 'lab_name',
                orderable: false,
            },
            {
                data: 'is_in_act',
                orderable: false,
                className: 'text-center',
                render: function (data, type, item) {
                    if (String(data) === '1' || data === 1) {
                        return `<a href="#" data-id="${item.id}" class="history_probe">
                <i class="fa-regular fa-clock"></i>
              </a>`;
                    }
                    return '';
                }
            },
            {
                data: 'state',
                orderable: false,
                render: function (data, type, item) {
                    if (type !== 'display') return data;

                    const stateText = String(data ?? '');
                    const stateLower = stateText.toLowerCase();
                    const safeStateText = stateText.replace(/[&<>"']/g, function (character) {
                        return {
                            '&': '&amp;',
                            '<': '&lt;',
                            '>': '&gt;',
                            '"': '&quot;',
                            "'": '&#039;'
                        }[character];
                    });

                    if (stateLower === 'в работе') {
                        return `<span class="badge bg-warning text-dark">В работе</span>`;
                    }
                    if (stateLower.startsWith('ожидает подтверждения:')) {
                        return `<span class="badge bg-warning text-dark">${safeStateText}</span>`;
                    }
                    if (stateLower.startsWith('подтверждено ')) {
                        return `<span class="badge bg-info text-dark">${safeStateText}</span>`;
                    }
                    if (stateLower.startsWith('проба принята всеми')) {
                        return `<span class="badge bg-success">${safeStateText}</span>`;
                    }

                    return safeStateText;
                }
            },
            {
                data: null,
                orderable: false,
                className: 'text-center',
                render: function (_data, _type, item) {
                    const id = item.id;
                    const URI = window.APP_URI || '';

                    const isHandOver = item.is_hand_over === true || item.is_hand_over === 1 || item.is_hand_over === '1';

                    if (isHandOver) {
                        console.log(item)
                        if (!item.ptlid) {
                            return `<a href="/ulab/probe/transferProbe/${id}">Передать</a>`;
                        }
                        return `<a href="#" class="disabled" onclick="return false;">Передано</a>`;
                    }

                    const st = parseInt(item.user_status, 10);

                    if (st === -1) return '-';
                    if (st === 1) return `<a href="#" class="disabled" onclick="return false;">Принято</a>`;

                    return `<a href="/ulab/probe/takeProbe/${id}">Принять</a>`;
                }
            },
            {
                data: 'lab_info',
                orderable: false,
                className: 'text-center',
                render: function (labs, type, item) {
                    if (type !== 'display') return '';
                    let currentUserId = BX.message("USER_ID");
                    if (currentUserId != 156) return '';
                    if (!Array.isArray(labs) || labs.length === 0) {
                        return '<span class="text-muted"></span>';
                    }

                    const html = labs.map(lab => {
                        const shortName = lab.short_name ?? '';
                        const labId = Number(lab.ID);
                        const probeId = Number(item.id);

                        if (!lab.date_send) {
                            return `
                              <a href="#"
                                 class="send-probe-lab"
                                 data-lab-name="${shortName}"
                                 data-lab-id="${labId}"
                                 data-probe-id="${probeId}">
                                Отметить готовность ${shortName}
                              </a>`;
                        }
                        return `<span>Проба для ${shortName} готова</span>`;
                    }).join('');

                    return `<div class="d-flex flex-column gap-1 align-items-start">${html}</div>`;
                }
            },
            {
                data: 'irrevocable',
                orderable: false,
                className: 'text-center',
                render: function (data, type, item) {
                    let currentUserId = BX.message("USER_ID");
                    if (currentUserId != 61) return '';

                    const isChecked = String(item.irrevocable) === '1' || item.irrevocable === 1;

                    return `
                  <input class="irrevocable"
                         key="${item.id}"
                         type="checkbox"
                         name="irrevocable"
                         value="${isChecked ? '1' : '0'}"
                         ${isChecked ? 'checked' : ''}>
                `;
                }
            },

        ],
        createdRow: function (row, data, dataIndex) {
            const api = this.api();
            const start = api.page.info().start;
            const rownum = start + dataIndex + 1;

            $(row).attr('data-rownum', rownum);
            $(row).attr('data-probe-id', data.id); // ✅ ВАЖНО
        },
        drawCallback: function () {
            // чтобы доп.колонки корректно применялись при каждом redraw
            applyExtraColsState(extraColsVisible);

            const api = this.api();

            const rowNodes = api.rows({ page: 'current' }).nodes();
            const rowData  = api.rows({ page: 'current' }).data();

            let lastMaterialId = null;

            rowData.each(function (d, i) {
                if (lastMaterialId !== d.material_id) {
                    $(rowNodes).eq(i).before(`
                <tr class="material-group-row">
                  <td colspan="100%">
                    <div class="form-check">
                      <input class="form-check-input material-check material-check-name"
                             type="checkbox"
                             data-material_id="${d.material_id}"
                             id="material_name_${d.material_id}">
                      <label class="form-check-label" for="material_name_${d.material_id}">
                        <strong>${d.material_name}</strong>
                      </label>
                    </div>
                  </td>
                </tr>
            `);
                    lastMaterialId = d.material_id;
                }
            });

            // обновляем состояние массовых кнопок после перерисовки
            updateBulkButtonsState();
            ensureBulkButtons();
        },
        language: dataTablesSettings.language,
        lengthMenu: [[10, 25, 50, 100, -1], [10,25, 50, 100, "Все"]],
        pageLength: 25,
        order: [[ 0, "asc" ]],
        dom: 'frt<"bottom"lip>',
        buttons: dataTablesSettings.buttons,
    })
    let selectionTypeAllVal = null; // запомним значение мастера 0/1

    function applySelectionTypeToCurrentPage(val) {
        const nodes = journalDataTable.rows({ page: 'current' }).nodes();
        $(nodes).find('input.js-selection-type').prop('checked', !!val);
    }

    const $master = $('input.selection-type');
    console.log('bind master, found:', $master.length);

    $master.off('change.masterSel').on('change.masterSel', function () {
        const val = $(this).prop('checked') ? 1 : 0;
        selectionTypeAllVal = val;

        console.log('master changed', val, 'found:', $('input.js-selection-type').length);

        applySelectionTypeToCurrentPage(val);
    });

// чтобы после draw (перерисовки DataTables) визуально не откатывалось
    journalDataTable.off('draw.masterSel').on('draw.masterSel', function () {
        if (selectionTypeAllVal === null) return;
        applySelectionTypeToCurrentPage(selectionTypeAllVal);
    });
    let $body = $('body')
    // ----------------------------------------------------
// NEW: Заглушки прав доступа (поменяйте под себя)
// ----------------------------------------------------
    const currentUserId = Number(BX.message("USER_ID") || 0);

// только "Руководитель пробоподготовки" (заглушка)
    const BULK_READY_ALLOWED_USERS = [156, 61];

// кто может массово присваивать шифры (заглушка)
    const BULK_CIPHER_ALLOWED_USERS = [212, 220, 234, 61, 83, 123];

    const BULK_TRANSFER_ALLOWED_USERS = [212, 220, 234, 61, 83, 123]; // <-- заглушка, поменяйте ID

    function canBulkReady() {
        return BULK_READY_ALLOWED_USERS.includes(currentUserId);
    }
    function canBulkAssignCiphers() {
        return BULK_CIPHER_ALLOWED_USERS.includes(currentUserId);
    }

// ----------------------------------------------------
// NEW: Вставка кнопок в тулбар
// ----------------------------------------------------
    function ensureBulkButtons() {
        // куда вставлять (у вас уже есть .btn-group-toolbar внизу)
        let $toolbar = $('.btn-group-toolbar');
        if (!$toolbar.length) {
            // fallback — если на странице нет .btn-group-toolbar
            $toolbar = $('<div class="btn-group-toolbar d-flex gap-2 mt-2"></div>');
            $('#journal_material_2').before($toolbar);
        }

        if (canBulkReady() && !$('#btn-bulk-ready').length) {
            $toolbar.append(`
      <button type="button"
              id="btn-bulk-ready"
              class="btn btn-outline-primary btn-sm"
              disabled>
        Отметить готовность выбранных проб
      </button>
    `);
        }

        if (canBulkAssignCiphers() && !$('#btn-bulk-assign-ciphers').length) {
            $toolbar.append(`
      <button type="button"
              id="btn-bulk-assign-ciphers"
              class="btn btn-outline-success btn-sm"
              disabled>
        Присвоить шифры
      </button>
    `);
        }

        if (canTransferToWork() && !$('#btn-bulk-transfer-to-work').length) {
            $toolbar.append(`
    <button type="button"
            id="btn-bulk-transfer-to-work"
            class="btn btn-primary btn-sm"
            disabled>
      Пробы в работу
    </button>
  `);
        }
    }

// вызывать можно сразу, но лучше после инициализации DOM/таблицы
    ensureBulkButtons();

// ----------------------------------------------------
// NEW: Включение/выключение кнопок по наличию галочек
// ----------------------------------------------------
    function updateBulkButtonsState() {
        const checkedCount = $body.find('#journal_material_2 .probe-check:checked').length;

        if ($('#btn-bulk-ready').length) {
            $('#btn-bulk-ready').prop('disabled', checkedCount === 0);
        }
        if ($('#btn-bulk-assign-ciphers').length) {
            $('#btn-bulk-assign-ciphers').prop('disabled', checkedCount === 0);
        }

        if ($('#btn-bulk-transfer-to-work').length) {
            $('#btn-bulk-transfer-to-work').prop('disabled', checkedCount === 0);
        }
    }

// при любом клике по галочкам
    $body.on('change', '#journal_material_2 .probe-check', updateBulkButtonsState);

// ВАЖНО: ваши material-check сейчас просто ставят prop("checked"), но не вызывают change.
// Чтобы состояние кнопок обновлялось, добавим trigger('change'):

    $body.off('change.materialCheckPatch').on('change.materialCheckPatch', '.material-check', function () {
        let materialId = $(this).data('material_id');
        $body.find(`.material-id-${materialId}`)
            .prop("checked", $(this).prop("checked"))
            .trigger('change');
    });

    $body.off('change.materialCheckAllPatch').on('change.materialCheckAllPatch', '.material-check-all', function () {
        $body.find(`.material-check-name`).prop("checked", $(this).prop("checked"));
        $body.find(`.probe-check`).prop("checked", $(this).prop("checked")).trigger('change');
    });

// при перерисовке таблицы тоже обновим
    journalDataTable.on('draw', function () {
        ensureBulkButtons();
        updateBulkButtonsState();
    });

// ----------------------------------------------------
// NEW: Вспомогательное — получить выбранные строки (только текущая страница)
// ----------------------------------------------------
    function getSelectedProbeRowsOnPage() {
        const rows = [];
        $body.find('#journal_material_2 .probe-check:checked').each(function () {
            const $cb = $(this);
            const $tr = $cb.closest('tr');
            const rowData = journalDataTable.row($tr).data(); // данные только для текущей страницы
            if (!rowData) return;

            rows.push({
                probeId: Number($cb.val()),
                $tr,
                data: rowData,
            });
        });
        return rows;
    }

// ----------------------------------------------------
// NEW: Массовая "готовность выбранных проб"
// отправляем в /sendProbe/{probeId} для всех lab_info без date_send
// ----------------------------------------------------
    $body.on('click', '#btn-bulk-ready', async function () {
        const $btn = $(this);
        const selected = getSelectedProbeRowsOnPage();

        if (!selected.length) return;

        // собираем запросы
        const requests = [];
        let planned = 0;

        selected.forEach(r => {
            const labs = Array.isArray(r.data.lab_info) ? r.data.lab_info : [];
            labs.forEach(lab => {
                if (!lab.date_send) {
                    planned++;
                    requests.push(
                        $.ajax({
                            url: `/ulab/probe/sendProbe/${r.probeId}`,
                            data: { lab_id: Number(lab.ID) },
                            dataType: "json",
                            method: "POST",
                        })
                    );
                }
            });
        });

        if (planned === 0) {
            alert('Для выбранных проб нет лабораторий без отметки готовности.');
            return;
        }

        if (!confirm(`Отметить готовность для выбранных проб (отправок: ${planned})?`)) {
            return;
        }

        $btn.prop('disabled', true);

        try {
            await Promise.allSettled(requests);
            // чтобы обновились "Проба для ... готова"
            journalDataTable.ajax.reload(null, false);
        } finally {
            updateBulkButtonsState();
        }
    });

// ----------------------------------------------------
// NEW: Массовое присвоение шифров по галочкам
// (последовательно, чтобы lastAssignedNumber шёл корректно)
// ----------------------------------------------------
    function requestNextCipherNumber() {
        return $.ajax({
            url: "/ulab/probe/getNextCipherAjax/",
            data: {
                dealId: dealId,
                currentMax: lastAssignedNumber,
            },
            dataType: "json",
            method: "POST",
        });
    }

    function getActMeta() {
        const $form = $('#act-probes-form');
        const actNum = String($form.data('act-num') || '').trim();
        const actDate = String($form.data('act-date') || '').trim();

        if (!actNum) throw new Error('Не найден номер акта (data-act-num).');
        const year = parseActYear(actDate);
        if (!year) throw new Error('Не удалось определить год из даты акта: ' + actDate);

        return { actNum, yearPart: makeYearPart(year) };
    }

    async function assignCipherToRow($tr, actNum, yearPart) {
        // если уже есть шифр — пропускаем
        const existingCipher = String($tr.find('.js-cipher-input').val() || '').trim();
        if (existingCipher) return { skipped: true, cipher: existingCipher };

        // запрос следующего номера
        const nextNum = await requestNextCipherNumber();
        lastAssignedNumber = nextNum;

        const cipher = actNum + '.' + lastAssignedNumber + '/' + yearPart;

        $tr.find('.js-cipher-input')
            .val(cipher)
            .trigger('change');
        $tr.find('.js-cipher-text').text(cipher);

        // если вдруг есть "статус" как в вашей ветке is_in_act==0
        const $status = $tr.find('.js-assign-status');
        if ($status.length) $status.text('Назначено: ' + cipher);

        // если вдруг есть .js-cipher-assigned
        const $assigned = $tr.find('.js-cipher-assigned');
        if ($assigned.length) $assigned.val(1);

        return { skipped: false, cipher };
    }

    $body.on('click', '#btn-bulk-assign-ciphers', async function () {
        const $btn = $(this);
        const selected = getSelectedProbeRowsOnPage();
        if (!selected.length) return;

        let actMeta;
        try {
            actMeta = getActMeta();
        } catch (e) {
            alert(e.message);
            return;
        }

        // сортируем по номеру строки (как отображается)
        selected.sort((a, b) => {
            const ra = Number(a.$tr.data('rownum') || 0);
            const rb = Number(b.$tr.data('rownum') || 0);
            return ra - rb;
        });

        // посчитаем, сколько реально без шифра
        const toAssign = selected.filter(r => {
            const v = String(r.$tr.find('.js-cipher-input').val() || '').trim();
            return !v;
        });

        if (!toAssign.length) {
            alert('У выбранных проб уже заполнены шифры.');
            return;
        }

        if (!confirm(`Присвоить шифры выбранным пробам (без шифра: ${toAssign.length})?`)) {
            return;
        }

        $btn.prop('disabled', true);

        try {
            for (const r of toAssign) {
                await assignCipherToRow(r.$tr, actMeta.actNum, actMeta.yearPart);
            }
        } catch (e) {
            console.error(e);
            alert('Ошибка при присвоении шифров. Подробности в консоли.');
        } finally {
            // если шифры сохраняются только при отправке формы — перезагрузка не обязательна
            // но можно оставить, чтобы подтянуть данные и привести всё к общему виду:
            // journalDataTable.ajax.reload(null, false);

            updateBulkButtonsState();
        }
    });

    function canTransferToWork() {
        return BULK_TRANSFER_ALLOWED_USERS.includes(currentUserId);
    }

    $body.on('click', '#btn-bulk-transfer-to-work', async function (e) {
        e.preventDefault();

        const $btn = $(this);
        const selected = getSelectedProbeRowsOnPage();
        if (!selected.length) return;

        const ids = selected.map(r => r.probeId);

        if (!confirm(`Направить в работу выбранные пробы (${ids.length} шт.)?`)) return;

        $btn.prop('disabled', true);
        console.log(ids)
        try {
            await $.ajax({
                url: '/ulab/probe/transferProbeAjax/',
                method: 'POST',
                dataType: 'json',
                data: { arr: ids }   // jQuery отправит arr[]=1&arr[]=2...
            });

            journalDataTable.ajax.reload(null, false);
            updateBulkButtonsState();
        } catch (xhr) {
            console.log('textStatus=', xhr?.statusText);
            console.log('response(0..300)=', (xhr?.responseText || '').slice(0, 300));
        } finally {
            $btn.prop('disabled', false);
        }
    });
    // ---------------------------
    // Доп. колонки свернуть/развернуть
    // ---------------------------
    function getExtraColsStorageKey() {
        const $form = $('#act-probes-form')
        const userId = String($form.data('user-id') || '0')
        return 'act_extra_cols_visible_user_' + userId
    }

    $body.on('change', '.material-check', function () {
        let materialId = $(this).data('material_id')
        $body.find(`.material-id-${materialId}`).prop("checked", $(this).prop("checked"))
    })

    $body.on('change', '.material-check-all', function () {
        $body.find(`.material-check-name`).prop("checked", $(this).prop("checked"))
        $body.find(`.probe-check`).prop("checked", $(this).prop("checked"))
    })

    $('#place_all').on('change', function (){
        let place = $(this).val()
        $('.place-probe').val(place).trigger('change')
    })

    $('#date_all').on('change', function (){
        let date = $(this).val()
        $('.date-probe').val(date).trigger('change')
    })

    $('#quarry_all').on('change', function (){
        let quarry = $(this).val()
        $(`.quarry-probe option[value="${quarry}"]`).prop('selected', true).trigger('change');
    })

    function applyExtraColsState(visible) {
        $('.js-extra-col').toggleClass('d-none', !visible)
    }

    function loadExtraColsState() {
        try {
            const key = getExtraColsStorageKey()
            const v = localStorage.getItem(key)
            // по умолчанию: скрыто (как у вас сейчас d-none в шаблоне)
            return v === '1'
        } catch (e) {
            return false
        }
    }

    function saveExtraColsState(visible) {
        try {
            const key = getExtraColsStorageKey()
            localStorage.setItem(key, visible ? '1' : '0')
        } catch (e) {}
    }

// применяем сохранённое состояние сразу при загрузке
    applyExtraColsState(loadExtraColsState())

    $body.on('click', '#toggle-extra-cols', function () {
        const isCurrentlyVisible = !$('.js-extra-col').first().hasClass('d-none')
        const nextVisible = !isCurrentlyVisible

        applyExtraColsState(nextVisible)
        saveExtraColsState(nextVisible)

        return false
    })

    // ---------------------------
    // Присвоить шифр по порядковому номеру в списке
    // cipher = ACT_NUM . '.' . rownum . '/' . yearPart
    // yearPart: как у вас в PHP:
    //   если year % 10 != 0 => последние 2 цифры
    //   иначе => полный год (например 2020, 2030)
    // ---------------------------
    function parseActYear(actDateStr) {
        // actDateStr может быть "YYYY-MM-DD" или "DD.MM.YYYY" или любая строка, где есть год
        if (!actDateStr) return null

        // YYYY-MM-DD
        if (/^\d{4}-\d{2}-\d{2}/.test(actDateStr)) {
            const y = parseInt(actDateStr.slice(0, 4), 10)
            return isNaN(y) ? null : y
        }

        // DD.MM.YYYY
        if (/^\d{2}\.\d{2}\.\d{4}$/.test(actDateStr)) {
            const parts = actDateStr.split('.')
            const y = parseInt(parts[2], 10)
            return isNaN(y) ? null : y
        }

        // fallback: ищем 4 цифры года
        const m = actDateStr.match(/(\d{4})/)
        if (m && m[1]) {
            const y = parseInt(m[1], 10)
            return isNaN(y) ? null : y
        }

        return null
    }

    function makeYearPart(year) {
        if (!year) return ''
        return (year % 10 !== 0) ? String(year).slice(-2) : String(year)
    }

    let isAssigning = false; // Глобальный флаг

    $body.on('click', '.js-assign-cipher', function () {
        // Проверяем глобальную блокировку
        if (isAssigning) {
            console.log('Назначение уже выполняется, подождите...');
            return false;
        }

        const $btn = $(this);
        const $form = $('#act-probes-form')
        const actNum = String($form.data('act-num') || '').trim()
        const actDate = String($form.data('act-date') || '').trim()

        if (!actNum) {
            alert('Не найден номер акта (act_number).')
            return false
        }

        const year = parseActYear(actDate)
        if (!year) {
            alert('Не удалось определить год из даты акта: ' + actDate)
            return false
        }

        const yearPart = makeYearPart(year)

        const $tr = $btn.closest('tr')
        const rownum = parseInt($tr.data('rownum'), 10)

        if (!rownum || rownum <= 0) {
            alert('Не найден порядковый номер строки (rownum).')
            return false
        }

        const isAssigned = parseInt($tr.find('.js-cipher-assigned').val(), 10) === 1;
        const existingCipher = $tr.find('.js-cipher-input').val();

        if (isAssigned && existingCipher) {
            $tr.find('.js-assign-status').text('Шифр уже назначен: ' + existingCipher);
            return false;
        }

        // Блокируем все кнопки назначения
        isAssigning = true;
        $('.js-assign-cipher').prop('disabled', true);
        $tr.find('.js-assign-status').text('Назначение...');

        $.ajax({
            url: "/ulab/probe/getNextCipherAjax/",
            data: {
                "dealId": dealId,
                "currentMax": lastAssignedNumber
            },
            dataType: "json",
            method: "POST",
            success: function (data) {
                lastAssignedNumber = data;
                let cipher = actNum + '.' + lastAssignedNumber + '/' + yearPart;

                $tr.find('.js-cipher-input').val(cipher).trigger('change'); // <-- важно
                $tr.find('.js-cipher-assigned').val(1);
                $tr.find('.js-cipher-text').text(cipher);
                $tr.find('.js-assign-status').text('Назначено: ' + cipher);
            },
            error: function(xhr, status, error) {
                console.error('Ошибка получения шифра:', error);
                $tr.find('.js-assign-status').text('Ошибка назначения');
            },
            complete: function() {
                // Разблокируем кнопки в любом случае
                isAssigning = false;
                $('.js-assign-cipher').prop('disabled', false);
            }
        });

        return false
    })

    // ---------------------------
    // Ваш текущий функционал (оставлен как есть)
    // ---------------------------

    $body.on('click', '.edit_probe', function () {
        const id = $(this).data('id')
        const $form = $('#edit-modal-form')

        $.ajax({
            url: "/ulab/probe/getAjax/",
            data: {"id": id},
            dataType: "json",
            method: "POST",
            success: function (data) {
                console.log(data)
                $form.find('.probe_id').val(id)
                $form.find('.name_for_protocol').val(data.name_for_protocol)
                $form.find('.probe_place').val(data.place)
                $form.find('.probe_date').val(data.date_probe)
                $form.find('.probe_quarry_id').val(data.quarry_id)

                $.magnificPopup.open({
                    items: {
                        src: '#edit-modal-form',
                        type: 'inline',
                    },
                    fixedContentPos: false,
                })
            }
        })

        return false
    })

    $body.on('change', '.selection-type', function () {
        const id = $(this).data('id')
        let val = $(this).prop('checked')

        $.ajax({
            url: "/ulab/probe/changeSelectionTypeAjax/",
            data: {"id": id, "checked": val},
            dataType: "json",
            method: "POST",
            success: function (data) {
                console.log(data)
            }
        })

        return false
    })

    $body.on('click', '.history_probe', function () {
        const id = $(this).data('id')
        const $form = $('#history-modal-form')

        $form.find('.cipher').empty()
        $form.find('.history-info').empty()

        $.ajax({
            url: "/ulab/probe/getHistoryAjax/",
            data: {"id": id},
            dataType: "json",
            method: "POST",
            success: function (data) {
                console.log(data)

                $form.find('.cipher').text(data.info.cipher)

                let html = ``

                $.each(data.history, function (i, item) {
                    html +=
                        `<div class="row">
                            <div class="col">${item.date}</div>
                            <div class="col">${item.action}</div>
                            <div class="col">${item.short_name}</div>
                        </div>`
                })

                if (html === '') {
                    html = `У пробы еще нет истории`
                }

                $form.find('.history-info').html(html)

                $.magnificPopup.open({
                    items: {
                        src: '#history-modal-form',
                        type: 'inline',
                    },
                    fixedContentPos: false,
                })
            }
        })

        return false
    })

    $body.on('click', '.send-probe-lab', function () {
        let probeId = $(this).data('probe-id')
        let labId = $(this).data('lab-id')
        let labName = $(this).data('lab-name')
        let currentApprove = $(this)

        $.ajax({
            url: `/ulab/probe/sendProbe/${probeId}`,
            data: { 'lab_id': labId },
            dataType: "json",
            method: "POST",
            success: function (data) {
                // при желании можно обработать success
            },
            error: function (e) {
                currentApprove.replaceWith(function () {
                    return $('<span>').html(`Проба для ${labName} готова`)
                })
            }
        })
    })

    $body.on('click', '.irrevocable', function () {
        let val = 0
        if ($(this).prop('checked')) {
            val = 1
        }

        $.ajax({
            url: "/ulab/probe/updateProbeAjax/",
            data: {
                "id": $(this).attr('key'),
                "val": val,
                "field": 'irrevocable',
            },
            dataType: "json",
            method: "POST",
            success: function (json) {
                console.log(json)
            },
            error: function (json) {
                console.log(json.error)
            }
        })
    })
    journalDataTable.columns().every( function () {
        $(this.header()).closest('thead').find('.search:eq('+ this.index() +')').on( 'keyup change clear', function () {
            journalDataTable
                .column( $(this).parent().index() )
                .search( this.value )
                .draw();
        })
    })

    /*journal filters*/
    $('.filter-btn-search').on('click', function () {
        $('#journal_requests_filter').addClass('is-open')
        $('.filter-btn-search').hide()
    })

    $('.filter').on('change', function () {

        journalDataTable.ajax.reload()
        journalDataTable.draw()
    })

    /*journal buttons*/
    let container = $('div.dataTables_scrollBody'),
        scroll = $('#journal_material_2').width()

    $('.btnRightTable, .arrowRight').hover(function() {
            container.animate(
                {
                    scrollLeft: scroll
                },
                {
                    duration: 4000, queue: false
                }
            )
        },
        function() {
            container.stop();
        })

    $('.btnLeftTable, .arrowLeft').hover(function() {
            container.animate(
                {
                    scrollLeft: -scroll
                },
                {
                    duration: 4000, queue: false
                }
            )
        },
        function() {
            container.stop();
        })

    $(document).scroll(function () {
        let maxScroll = $(document).height() - $(window).height();
        let scrollTop = $(window).scrollTop();

        let bottomInt = (10 + maxScroll - scrollTop - 100) + "px";
        let bottomText = (10 + maxScroll - scrollTop - 100);

        if (scrollTop >= maxScroll - 100) {
            $(".btn-group-toolbar").css("bottom", "10px")
        } else {
            $(".btn-group-toolbar").css("bottom", bottomText)
        }

    })
    // ------------------------------
// Отслеживание присвоенных/изменённых шифров + отправка в работу после submit
// ------------------------------
    const changedCipherProbeIds = new Set();

    /**
     * Инициализируем "старые" значения для текущих hidden-инпутов шифра.
     * Нужно, потому что DataTable (serverSide) перерисовывает DOM.
     */
    function initOldCipherValuesOnPage() {
        $('#journal_material_2 .js-cipher-input').each(function () {
            const $i = $(this);
            if ($i.data('old') === undefined) {
                $i.data('old', String($i.val() || '').trim());
            }
        });
    }

// после каждой перерисовки таблицы
    journalDataTable.on('draw', initOldCipherValuesOnPage);
// и один раз сразу
    initOldCipherValuesOnPage();

    /**
     * Ловим изменения шифра именно на .js-cipher-input
     * ВАЖНО: при присвоении шифра кодом обязательно делайте .trigger('change')
     */
    $body.on('change', '#journal_material_2 .js-cipher-input', function () {
        const $i = $(this);

        const newVal = String($i.val() || '').trim();
        const oldVal = String($i.data('old') || '').trim();

        const probeId = $i.closest('tr').data('probe-id'); // ставится в createdRow
        if (!probeId) return;

        if (newVal !== '' && newVal !== oldVal) {
            changedCipherProbeIds.add(Number(probeId));
        } else {
            // если очистили или вернули как было
            changedCipherProbeIds.delete(Number(probeId));
        }

        // обновляем old
        $i.data('old', newVal);
    });

// Модалка "Направить пробы в работу?"
    function askSendToWork() {
        const dfd = $.Deferred();

        $.magnificPopup.open({
            items: { src: '#send-to-work-modal' },
            type: 'inline',
            closeOnBgClick: false,
            callbacks: {
                open: function () {
                    $('#btn-send-to-work-yes')
                        .off('click.send')
                        .on('click.send', function () {
                            dfd.resolve(true);
                            $.magnificPopup.close();
                        });

                    $('#btn-send-to-work-no')
                        .off('click.send')
                        .on('click.send', function () {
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

                    $('#btn-probeIcDate-ok')
                        .off('click.askDate')
                        .on('click.askDate', function () {
                            const date = ($input.val() || '').trim();
                            if (!date) {
                                $err.removeClass('d-none');
                                $input.focus();
                                return;
                            }
                            dfd.resolve(date);
                            $.magnificPopup.close();
                        });

                    $('#btn-probeIcDate-cancel')
                        .off('click.askDate')
                        .on('click.askDate', function () {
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
    $(document)
        .off('submit.sendToWork', '#act-probes-form')
        .on('submit.sendToWork', '#act-probes-form', function (e) {
            e.preventDefault();

            const $form = $(this);
            const ids = Array.from(changedCipherProbeIds);

            $('#date_probe_ic').val('');

            const needAskDate = ids.length > 0;

            const datePromise = needAskDate
                ? askProbeIcDate()
                : $.Deferred().resolve(null).promise();

            datePromise
                .then(function (date) {
                    // если нужно было спросить дату, но отменили — выходим, ничего не сохраняем
                    if (needAskDate && !date) return $.Deferred().reject('cancel').promise();

                    if (date) $('#date_probe_ic').val(date);

                    // 1) сохраняем изменения
                    return $.ajax({
                        url: $form.attr('action'),
                        method: 'POST',
                        data: $form.serialize(),
                    });
                })
                .then(function () {
                    // если шифров не было — больше ничего не делаем
                    if (ids.length === 0) return;

                    // 2) ваше существующее окно (оно уже jQuery deferred)
                    return askSendToWork().then(function (send) {
                        if (!send) {
                            changedCipherProbeIds.clear();
                            return;
                        }

                        // 3) отправляем в работу
                        return $.ajax({
                            url: '/ulab/probe/transferProbesToWorkAjax/',
                            method: 'POST',
                            dataType: 'json',
                            data: { probe_ids: ids }
                        }).done(function () {
                            changedCipherProbeIds.clear();
                            journalDataTable.ajax.reload(null, false);
                        });
                    });
                })
                .fail(function (err) {
                    if (err === 'cancel') return; // пользователь отменил дату — это не ошибка
                    console.log('save/flow failed:', err);
                });
        });

})