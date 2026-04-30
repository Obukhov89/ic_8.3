$(function ($) {
    let $body = $('body')

    // ---------------------------
    // Доп. колонки свернуть/развернуть
    // ---------------------------
    function getExtraColsStorageKey() {
        const $form = $('#act-probes-form')
        const userId = String($form.data('user-id') || '0')
        return 'act_extra_cols_visible_user_' + userId
    }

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

    $body.on('click', '.js-assign-cipher', function () {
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

        const $tr = $(this).closest('tr')
        const rownum = parseInt($tr.data('rownum'), 10)

        if (!rownum || rownum <= 0) {
            alert('Не найден порядковый номер строки (rownum).')
            return false
        }

        const cipher = actNum + '.' + (rownum) + '/' + yearPart

        $tr.find('.js-cipher-input').val(cipher)
        $tr.find('.js-cipher-assigned').val(1)   // <-- ВАЖНО
        $tr.find('.js-cipher-text').text(cipher)
        $tr.find('.js-assign-status').text('Назначено: ' + cipher)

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
})