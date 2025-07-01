$(function ($) {
    let $body = $('body')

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

        console.log(val)
        $.ajax({
            url: "/ulab/probe/changeSelectionTypeAjax/",
            data: {"id": id,
                   "checked": val},
            dataType: "json",
            method: "POST",
            success: function (data) {
                console.log(data)
                // $form.find('.probe_id').val(id)
                // $form.find('.name_for_protocol').val(data.name_for_protocol)
                // $form.find('.probe_place').val(data.place)
                // $form.find('.probe_date').val(data.date_probe)
                // $form.find('.probe_quarry_id').val(data.quarry_id)
                //
                // $.magnificPopup.open({
                //     items: {
                //         src: '#edit-modal-form',
                //         type: 'inline',
                //     },
                //     fixedContentPos: false,
                // })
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

                if ( html === '' ) {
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
            data:
            {
                'lab_id': labId
            },
            dataType: "json",
            method: "POST",
            success: function (data) {

            },
            error: function (e) {
                currentApprove.replaceWith(function (index, oldHTML) {
                    return $('<span>').html(`Проба для ${labName} готова`)
                })
            }
        })
    })
    $body.on('click', '.irrevocable', function () {
        let val = 0
        if($(this).prop('checked')) {
            val = 1
        }
        console.log($(this).attr('key'))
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
                console.log(json);
            },
            error: function (json) {
                console.log(json.error);
            }
        })
    })
})
