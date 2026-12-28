$(function () {
    const $journal = $('#journal_matrix')
    const $trHeaderTitle = $journal.find('.header-title')
    const $trHeaderSearch = $journal.find('.header-search')
    let journalDataTable = null

    const USER_COL_WIDTH = 180
    const BASE_COLS = [95, 180, 300] // ширины первых 3 колонок
    const BASE_WIDTH = BASE_COLS.reduce((a, b) => a + b, 0)

    // сколько колонок сотрудников сейчас показано (с учётом выбранной лаборатории)
    function visibleUsersCount() {
        const labId = $('#selectLab').val()
        if ( !labId || labId == 0 ) {
            return $trHeaderSearch.find('th.lab_visible').length
        }
        return $trHeaderSearch.find(`th.lab_${labId}`).length
    }

    // <colgroup> с жёсткими ширинами: при table-layout: fixed он главнее ширин ячеек,
    // поэтому шапка и тело всегда совпадают и колонки не растягиваются
    function applyColgroup($table, usersCount) {
        if ( !$table.length ) {
            return
        }
        let cols = BASE_COLS.map(w => `<col style="width:${w}px">`).join('')
        cols += `<col style="width:${USER_COL_WIDTH}px">`.repeat(usersCount)

        $table.children('colgroup').remove()
        $table.prepend(`<colgroup>${cols}</colgroup>`)
    }

    // общая ширина = первые 3 колонки + видимые колонки сотрудников
    function setTableWidth() {
        const usersCount = visibleUsersCount()
        const total = BASE_WIDTH + usersCount * USER_COL_WIDTH + 'px'
        const wrapper = document.getElementById('journal_matrix_wrapper')

        if ( wrapper ) {
            wrapper.style.setProperty('--journal-width', total) // читается в CSS с !important
        }

        applyColgroup($('#journal_matrix'), usersCount)
        applyColgroup($('#journal_matrix_wrapper .dataTables_scrollHeadInner > table'), usersCount)
    }

    let columns = [
        {
            data: 'num_oa',
            width: '95px',
            className: 'text-nowrap'
        },
        {
            data: 'reg_doc',
            width: '180px',
            render: function (data, type, item) {
                return `<a href="/ulab/gost/edit/${item.gost_id}">${item.reg_doc} ${item.clause}</a>`
            }
        },
        {
            data: 'name',
            width: '300px',
            render: function (data, type, item) {
                if ( item.method_id === null ) {
                    return `Методик не добавлено`
                }
                if ( item.mp_name === null ) {
                    return `<a href="/ulab/gost/method/${item.method_id}">${item.name}</a>`
                }
                return `<a href="/ulab/gost/method/${item.method_id}">${item.mp_name}</a>`
            }
        },
    ]


    // Индекс колонки сотрудника -> название лаборатории.
    // В Excel стандартный экспорт DataTables берёт только нижний уровень шапки,
    // поэтому название лаборатории добавляем к заголовку каждого её сотрудника.
    const exportColumnLabs = {}
    const exportColumnUsers = {}

    // Убираем HTML-разметку из экспорта: ссылки становятся обычным текстом,
    // а не строками вида <a href="...">...</a>.
    function excelPlainText(value) {
        if ( value === null || value === undefined ) {
            return ''
        }
        if ( typeof value !== 'string' ) {
            return value
        }

        const $temp = $('<div>').html(value)
        $temp.find('br').replaceWith(' ')
        return $temp.text().replace(/\u00a0/g, ' ').replace(/\s+/g, ' ').trim()
    }

    // Для Excel превращаем HTML-чекбоксы в обычные символы:
    // отмечено — ✓, не отмечено — пустая ячейка.
    // На самой странице чекбоксы остаются интерактивными.
    function prepareExcelButtons(buttons) {
        const result = $.extend(true, [], buttons || [])

        function visit(items) {
            $.each(items, function (_, button) {
                if ( !button || typeof button !== 'object' ) {
                    return
                }

                if ( button.extend === 'excelHtml5' || button.extend === 'excel' ) {
                    button.exportOptions = button.exportOptions || {}
                    button.exportOptions.format = button.exportOptions.format || {}

                    const previousBodyFormatter = button.exportOptions.format.body
                    const previousHeaderFormatter = button.exportOptions.format.header

                    button.exportOptions.format.body = function (data, row, column, node) {
                        // Сначала проверяем состояние checkbox по исходному DOM-элементу.
                        const $checkbox = node
                            ? $(node).find('input[type="checkbox"]')
                            : $('<div>').html(typeof data === 'string' ? data : '')
                                .find('input[type="checkbox"]')

                        if ( $checkbox.length ) {
                            return $checkbox.prop('checked') ? '✓' : ''
                        }

                        // Сохраняем пользовательский formatter, но в Excel всегда
                        // отдаём его результат без HTML-тегов и атрибутов ссылок.
                        const formatted = typeof previousBodyFormatter === 'function'
                            ? previousBodyFormatter.call(this, data, row, column, node)
                            : data

                        return excelPlainText(formatted)
                    }

                    // В стандартном XLSX-экспорте DataTables не отображается
                    // родительская строка шапки с colspan (названия лабораторий).
                    // Добавляем лабораторию к заголовку сотрудника: «Лаборатория — ФИО».
                    button.exportOptions.format.header = function (data, column, node) {
                        const formatted = typeof previousHeaderFormatter === 'function'
                            ? previousHeaderFormatter.call(this, data, column, node)
                            : data
                        const headerText = excelPlainText(formatted)
                        const labName = exportColumnLabs[column]
                        // Берём ФИО из исходного объекта пользователя, а не из DOM-шапки:
                        // у многоуровневой шапки DataTables иногда возвращает заголовок группы
                        // (например, «НИЦ») вместо фамилии сотрудника.
                        const userName = exportColumnUsers[column] || headerText

                        return labName
                            ? `${labName} — ${userName}`
                            : userName
                    }
                }

                // Поддерживаем Excel-кнопки, вложенные в меню/collection.
                if ( Array.isArray(button.buttons) ) {
                    visit(button.buttons)
                }
            })
        }

        visit(result)
        return result
    }

    const exportButtons = prepareExcelButtons(dataTablesSettings.buttons)

    let countCell = $trHeaderTitle.find('th').length

    let centerCell = [0]

    $.ajax({
        url: "/ulab/gost/getLabAndUserAjax/",
        async: false,
        // dataType: "json",
        success: function (data) {
            data = JSON.parse(data)
            console.log(data);
            $.each(data, function (i, val) {
                if(val.short_name === '' || val.short_name === 'ОПС' || val.short_name === 'ОКО'
            || val.short_name === 'ИЦ' || val.short_name === 'АУП' || val.short_name === 'ОК' || val.short_name === 'ЛСБ') {
                    return true
                }
                if ( val.users === undefined ) {
                    return true
                }

                let objectUsers = Object.keys(val.users)
                let countUser = objectUsers.length

                $trHeaderTitle.find('th:last-child').after(`<th class="text-center  lab_${val.lab_id} lab_visible" scope="col" colspan="${countUser}">${val.short_name}</th>`)

                $.each(val.users, function (k, user) {
                    if(user.short_name === 'Д. Дудин') {
                        //continue;
                    }
                    $trHeaderSearch.find('th:last-child').after(`<th scope="col" class="text-nowrap lab_${val.lab_id} lab_visible">${user.short_name}</th>`)

                    centerCell.push(countCell++)

                    // Запоминаем лабораторию для этой колонки до её добавления в DataTable.
                    exportColumnLabs[columns.length] = val.short_name
                    exportColumnUsers[columns.length] = user.short_name

                    columns.push(
                        {
                            data: null,
                            width: USER_COL_WIDTH + 'px', // фиксированная ширина колонки сотрудника
                            className: `text-center lab_${val.lab_id} lab_visible`,
                            orderable: false,
                            render: function (data, type, item) {
                                let check = item.assigned.includes(user.id) ? 'checked' : ''

                                return `<input class="form-check-input user_in_method" data-user_id="${user.id}" data-method_id="${item.method_id}" type="checkbox" value="1" ${check}>`
                            }
                        }
                    )
                })


            })

            // без этого таблица сжимается до ширины контейнера и колонки сотрудников становятся узкими
            setTableWidth()

            /*journal requests*/
            journalDataTable = $journal.DataTable({
                bAutoWidth: false,
                autoWidth: false,
                processing: true,
                serverSide: true,
                ajax: {
                    type : 'POST',
                    data: function ( d ) {
                        d.stage = $('#selectStage option:selected').val()
                        // d.lab = $('#selectLab option:selected').val()
                    },
                    url : '/ulab/gost/getJournalMatrixAjax/',
                    dataSrc: function (json) {
                        return json.data
                    }
                },
                columns: columns,
                language: dataTablesSettings.language,
                lengthMenu: [[10, 25, 50, 100, -1], [10,25, 50, 100, "Все"]],
                pageLength: 25,
                order: [[ 0, "desc" ]],
                dom: 'frtB<"bottom"lip>',
                buttons: exportButtons,
                bSortCellsTop: true,
                scrollX: true,
                scrollY: '65vh',        // шапка (обе строки) остаётся на месте при прокрутке вниз
                scrollCollapse: true,   // если строк мало, таблица не растягивается
                // fixedHeader: true,   // удалено: конфликтует со scrollX/scrollY
            });

            // пересчёт раскладки после каждой перерисовки (фильтры, reload, смена страницы)
            journalDataTable.on('draw.dt', function () {
                journalDataTable.columns.adjust()
                setTableWidth()
            })

            journalDataTable.columns().every( function () {
                $(this.header()).closest('thead').find('.search:eq('+ this.index() +')').on( 'keyup change clear', function () {
                    journalDataTable
                        .column( $(this).parent().index() )
                        .search( this.value )
                        .draw();
                })
            })


            $('.filter').on('change', function () {
                journalDataTable.ajax.reload()
                journalDataTable.draw()
            })

            $('#workarea-content').on('change', '.user_in_method', function () {
                const userId = $(this).data('user_id')
                const methodId = $(this).data('method_id')

                $.ajax({
                    url: "/ulab/gost/setAssignedAjax/",
                    method: "POST",
                    data: {
                        user_id: userId,
                        method_id: methodId
                    },
                    success: function (data) {
                        // запоминаем позицию, чтобы после перезагрузки данных экран остался на месте
                        const $scrollBody = $('#journal_matrix_wrapper .dataTables_scrollBody')
                        const scrollTop = $scrollBody.scrollTop()
                        const scrollLeft = $scrollBody.scrollLeft()
                        const pageScrollTop = $(window).scrollTop()

                        // resetPaging = false: остаёмся на текущей странице.
                        // Лишний draw() убран: он сбрасывал таблицу на первую страницу.
                        journalDataTable.ajax.reload(function () {
                            $scrollBody.scrollTop(scrollTop).scrollLeft(scrollLeft)
                            $(window).scrollTop(pageScrollTop)
                        }, false)
                    }
                })

                return true
            })
        }
    })

    // Фильтр по лаборатории через CSS, а не через .hide()/.show() по узлам:
    // правило действует и на строки, которые DataTables создаст позже
    // (смена «Отображать 25/Все», пагинация, сортировка, reload), поэтому состояние не теряется.
    const $labStyle = $('<style id="journal_lab_style"></style>').appendTo('head')

    function applyLabFilter(labId) {
        if ( !labId || labId == 0 ) {
            $labStyle.text('')
        } else {
            $labStyle.text(`#journal_matrix_wrapper .lab_visible:not(.lab_${labId}) { display: none !important; }`)
        }
    }

    $('#selectLab').on('change', function () {
        applyLabFilter($(this).val())

        // прижимаем таблицу к левому краю, чтобы ничего не прыгало
        $('#journal_matrix_wrapper .dataTables_scrollBody, #journal_matrix_wrapper .dataTables_scrollHead').scrollLeft(0)

        journalDataTable.columns.adjust()
        setTableWidth()
    })

    $('.filter-btn-reset').on('click', function () {
        location.reload()
    })

    let container = $('div.dataTables_scrollBody'),
        scroll = $journal.width()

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

    $(document).scroll(function() {
        let positionScroll = $(window).scrollTop(),
            tableScrollBody = container.height()

        if (positionScroll > 265 && positionScroll < tableScrollBody) {
            $('.arrowRight').css('transform',`translateY(${positionScroll-260}px)`);
            $('.arrowLeft').css('transform',`translateY(${positionScroll-250}px)`);
        }
    })
})