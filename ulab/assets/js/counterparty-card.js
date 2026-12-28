$(function () {
    const $form = $('#counterparty_form')
    const $help = $('#counterparty-help')
    const field = name => $form.find(`[name="${name}"]`)
    let timer = null

    // overwrite = true - перезаписать уже заполненные поля (по кнопке)
    function check(needData, overwrite) {
        const inn = field('INN').val().trim()
        const kpp = field('KPP').val().trim()

        if (![9, 10, 12].includes(inn.length)) {
            $help.removeClass('text-green text-red').text(inn ? 'ИНН должен содержать 9, 10 или 12 цифр' : '')
            return
        }

        $help.removeClass('text-green text-red').text('Идет проверка...')

        $.ajax({
            url: '/ulab/counterparty/checkInnAjax/',
            method: 'POST',
            dataType: 'json',
            data: {inn: inn, kpp: kpp, id: field('id').val(), need_data: needData ? 1 : 0},
            success: function (data) {
                // пока шел запрос, ИНН или КПП могли изменить
                if (inn !== field('INN').val().trim() || kpp !== field('KPP').val().trim()) {
                    return
                }

                const fns = data.fns || {}
                const found = !!fns.inn

                if (found) {
                    const clean = v => (v || '').replace(/(\s*,\s*)+/g, ', ').replace(/^[\s,.]+|[\s,]+$/g, '').trim()
                    const map = {
                        company: fns.name_short, CompanyFullName: fns.name, KPP: fns.kpp, OGRN: fns.ogrn,
                        ADDR: clean(fns.adress), Position2: fns.position_name, DirectorFIO: clean(fns.official_name)
                    }
                    if (inn.length === 12) {
                        field('check_ip').prop('checked', true).trigger('change')
                        map.OGRNIP = fns.ogrn
                        delete map.OGRN
                    }
                    $.each(map, function (name, value) {
                        const $input = field(name)
                        // введенный пользователем КПП (обособленное подразделение) не трогаем
                        if (value && (!$input.val().trim() || (overwrite && name !== 'KPP'))) {
                            $input.val(value)
                        }
                    })
                    // после подстановки КПП проверяем дубль еще раз
                    if (!kpp && field('KPP').val().trim()) {
                        check(false)
                        return
                    }
                }

                if (data.double && data.double.ID) {
                    $help.addClass('text-red').text(`Такой ИНН и КПП уже есть в справочнике: ${data.double.TITLE}`)
                } else if (needData && !found) {
                    $help.addClass('text-red').text('Данные по ИНН не получены, заполните поля вручную')
                } else {
                    $help.addClass('text-green').text(found ? 'Данные по ИНН получены' : 'Совпадений в справочнике нет')
                }
            },
            error: function () {
                $help.addClass('text-red').text('Ошибка проверки ИНН')
            }
        })
    }

    $form.on('input', '[name="INN"], [name="KPP"]', function () {
        const needData = this.name === 'INN'
        clearTimeout(timer)
        timer = setTimeout(() => check(needData), 600)
    })

    $('#fns-fill').on('click', () => check(true, true))
})
