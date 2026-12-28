$(function ($) {
    const escapeHtml = value => $('<div>').text(value || '').html()

    const table = $('#journal_counterparty').DataTable({
        processing: true,
        serverSide: true,
        autoWidth: false,
        ajax: {
            type: 'POST',
            url: '/ulab/counterparty/getListAjax/'
        },
        columns: [
            {
                data: 'TITLE',
                render: function (data, type, item) {
                    return `<a class="results-link" href="/ulab/counterparty/card/${item.ID}">
                                ${escapeHtml(data || '(без названия)')}
                            </a>`
                }
            },
            {data: 'INN', width: '180px', render: data => escapeHtml(data)},
            {data: 'KPP', width: '180px', render: data => escapeHtml(data)}
        ],
        language: dataTablesSettings.language,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Все']],
        pageLength: 25,
        order: [[0, 'asc']],
        orderCellsTop: true,
        dom: 'rt<"bottom"lip>'
    })

    const timers = []
    $('#journal_counterparty thead .search').on('input', function () {
        const index = $(this).closest('th').index()
        const value = this.value
        clearTimeout(timers[index])
        timers[index] = setTimeout(() => table.column(index).search(value).draw(), 300)
    })
})
