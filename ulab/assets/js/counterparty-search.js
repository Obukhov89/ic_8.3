/**
 * Выбор контрагента по наименованию или ИНН.
 * Разметка: .js-counterparty > .js-cp-name, .js-cp-inn, .js-cp-id, .js-cp-list, .js-cp-info
 * После выбора на .js-counterparty возникает событие "counterparty:selected", при сбросе - "counterparty:cleared"
 */
$(function () {
    let timer = null
    let request = null

    function hideLists() {
        $('.js-cp-list').empty().hide()
    }

    $('body').on('input', '.js-cp-name, .js-cp-inn', function () {
        const $box = $(this).closest('.js-counterparty')
        const byInn = $(this).hasClass('js-cp-inn')
        const value = $(this).val().trim()

        // ручной ввод сбрасывает выбор
        if ($box.find('.js-cp-id').val()) {
            $box.find('.js-cp-id').val('')
            $box.find(byInn ? '.js-cp-name' : '.js-cp-inn').val('')
            $box.find('.js-cp-info').text('')
            $box.trigger('counterparty:cleared')
        }
        $box.find('.js-cp-name')[0].setCustomValidity(value ? 'Выберите контрагента из списка' : '')

        clearTimeout(timer)
        if (request) request.abort()
        hideLists()

        if (value.length < (byInn ? 3 : 2)) return

        timer = setTimeout(function () {
            request = $.ajax({
                url: '/ulab/counterparty/searchAjax/',
                method: 'POST',
                dataType: 'json',
                data: byInn ? {inn: value} : {name: value},
                success: function (items) {
                    const $list = $box.find('.js-cp-list').empty()

                    if (!items.length) {
                        $list.append($('<div class="list-group-item text-muted"></div>')
                            .text('Не найдено. Заведите контрагента в справочнике'))
                    }

                    items.forEach(function (item) {
                        $('<button type="button" class="list-group-item list-group-item-action js-cp-item"></button>')
                            .text(`${item.TITLE} — ИНН ${item.INN || '—'}, КПП ${item.KPP || '—'}`)
                            .data('item', item)
                            .appendTo($list)
                    })

                    $list.show()
                }
            })
        }, 300)
    })

    $('body').on('click', '.js-cp-item', function () {
        const item = $(this).data('item')
        const $box = $(this).closest('.js-counterparty')

        $box.find('.js-cp-id').val(item.ID)
        $box.find('.js-cp-name').val(item.TITLE)[0].setCustomValidity('')
        $box.find('.js-cp-inn').val(item.INN || '')
        $box.find('.js-cp-info').text(item.KPP ? `КПП: ${item.KPP}` : '')
        hideLists()
        $box.trigger('counterparty:selected', [item])
    })

    $('body').on('click', function (e) {
        if (!$(e.target).closest('.js-counterparty').length) hideLists()
    })

    $('body').on('submit', 'form', function (e) {
        const $box = $(this).find('.js-counterparty')
        if ($box.length && !$box.find('.js-cp-id').val()) {
            e.preventDefault()
            alert('Выберите контрагента из списка')
            $(this).find('[type="submit"]').prop('disabled', false)
        }
    })
})
