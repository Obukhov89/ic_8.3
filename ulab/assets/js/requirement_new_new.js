// ============================================================================
// ВРЕМЕННО, ДЛЯ ТЕСТИРОВАНИЯ: порядок проб и методик как в документе (задание 9503-ГУ) для ТЗ 20763 / заявки 20805.
// Порядок задан по id методик (ulab_gost_to_probe.id) из дампа заявки, а не по тексту названий,
// поэтому опечатки в маркировке и разные редакции ГОСТ не влияют. Для остальных ТЗ ничего не меняется.
// Что не найдено в таблице ниже (например, добавленное позже) — идёт в конец. После тестов блок удалить целиком.
// ============================================================================
const TEST_ORDER_TZ_ID = '20763';
const TEST_ORDER_DEAL_ID = '20805';
// id методики в пробе -> позиция в документе (0 — строка 1, и т.д.; у строк с несколькими показателями позиция одна).
const TEST_GTP_POS = {
    643909: 0,                                   // 1. ГОСТ Р 52056-2025 п.7.3          Полимерные битумные вяжущие
    643910: 1,                                   // 2. ГОСТ Р 59715-2022 п.5            Самоуплотняющиеся бетонные смеси
    643911: 2,                                   // 3. ГОСТ 16588-91 п.1                Пилопродукция
    643912: 3,                                   // 4. МИ 16-А2-2023                    Камень известняковый
    643913: 4, 643914: 4,                        // 5. ГОСТ 8269.0-2025 п.4.8           Щебень (дробимость)
    643757: 5,                                   // 6. ГОСТ 8269.1-97 п.4.8             Щебень (оксиды)
    643917: 6, 643918: 6,                        // 7. ГОСТ 7076-99                     Ячеистые бетоны
    643919: 7, 643920: 7,                        // 8. ГОСТ 22733-2016                  Грунт
    643758: 8,                                   // 9. ГОСТ 8269.0-2025 п.4.2           Щебень (отбор проб)
    643922: 9, 643923: 10,                       // 10. ГОСТ 30744-2001 п.6.2.2 / 6.2.3 Цементы
    643998: 11,                                  // 11. ГОСТ 5382-2019 п.7              Цементы
    643929: 12, 643930: 13, 643931: 14,          // 12. ГОСТ 10180 / 18105 / 12730.1    Бетоны
    643932: 15,                                  // 13. ГОСТ 31149 п.6.2 (адгезия)      Лакокрасочные материалы
    643934: 16, 643935: 17,                      // 14. ГОСТ Р 58527-2023 п.5 / п.6     Кирпич
    643933: 18,                                  // 15. ГОСТ 31993-2024 п.5.4.7         Лакокрасочные материалы
    643936: 19,                                  // 16. ГОСТ Р ИСО 17637-2024           Трубопроводы
    643937: 20, 643938: 20, 643939: 20,          // 17. ГОСТ 12004-81 п.3               Сталь арматурная
    643940: 21,                                  // 18. ГОСТ 17177-94 п.4.6             Изделия теплоизоляционные
    643941: 22,                                  // 19. ГОСТ 4245-72 п.2                Вода
    644000: 23                                   // 20. ГОСТ 58401.10-2019 п.9.1        Асфальтобетон
};
// id пробы -> id её методик (щебень и лакокрасочные материалы в базе уже разнесены по отдельным пробам).
const TEST_PROBE_GTPS = {
    158275: [643909], 158276: [643910], 158277: [643911], 158278: [643912],
    158279: [643913, 643914],      // Щебень: дробимость (строка 5)
    158280: [643757],              // Щебень: оксиды (строка 6)
    158281: [643917, 643918], 158282: [643919, 643920],
    158283: [],                    // Щебень: отбор проб (строка 9) — в дампе у пробы методик нет, позиция задана ниже
    158284: [643922, 643923], 158285: [643929, 643930, 643931],
    158286: [643932],              // Лакокрасочные: адгезия (строка 13)
    158287: [643934, 643935], 158288: [643936], 158289: [643937, 643938, 643939], 158290: [643940],
    158291: [643941], 158292: [644000], 158309: [643998],
    158313: [643933]               // Лакокрасочные: толщина покрытия (строка 15)
};
// Позиция пробы, у которой в дампе нет методик.
const TEST_PROBE_POS = { 158283: 8 };
function testOrderActive() {
    return String($('#tz_id').val() || '') === TEST_ORDER_TZ_ID || String($('#deal_id').val() || '') === TEST_ORDER_DEAL_ID;
}
// Части проб. Проба делится на несколько частей, если между её методиками по документу идут методики других проб
// (Щебень: «Отбор проб» после Грунта; Лакокрасочные: адгезия до Кирпича, толщина покрытия после него).
let testSegmentsCache = null;
function testSegments() {
    if (testSegmentsCache) return testSegmentsCache;
    const all = [];
    Object.keys(TEST_PROBE_GTPS).forEach(function (probeId) {
        TEST_PROBE_GTPS[probeId].forEach(function (gtpId) { all.push({ probe: probeId, pos: TEST_GTP_POS[gtpId] }); });
    });
    const result = {};
    Object.keys(TEST_PROBE_GTPS).forEach(function (probeId) {
        if (!TEST_PROBE_GTPS[probeId].length) {
            result[probeId] = [{ start: TEST_PROBE_POS[probeId] != null ? TEST_PROBE_POS[probeId] : 9999, last: TEST_PROBE_POS[probeId], gtps: [] }];
            return;
        }
        const methods = TEST_PROBE_GTPS[probeId]
            .map(function (gtpId) { return { gtp: gtpId, pos: TEST_GTP_POS[gtpId] }; })
            .sort(function (a, b) { return a.pos - b.pos || a.gtp - b.gtp; });
        const segments = [];
        let current = null;
        methods.forEach(function (method) {
            const interrupted = current && all.some(function (o) { return o.probe !== probeId && o.pos > current.last && o.pos < method.pos; });
            if (!current || interrupted) {
                current = { start: method.pos, last: method.pos, gtps: [method.gtp] };
                segments.push(current);
            } else {
                current.last = method.pos;
                current.gtps.push(method.gtp);
            }
        });
        result[probeId] = segments;
    });
    testSegmentsCache = result;
    return result;
}
function testSplitProbeRows(rows) {
    if (!testOrderActive() || !Array.isArray(rows)) return rows;
    const segments = testSegments();
    const out = [];
    rows.forEach(function (row) {
        const segs = segments[String(row.id)];
        if (!segs || segs.length < 2) { out.push(row); return; }
        segs.forEach(function (seg, index) { out.push(Object.assign({}, row, { __segment: index })); });
    });
    return out;
}
// Ключ сортировки пробы в основной таблице: позиция её части в документе (неизвестные пробы — в конец).
function testProbeSortKey(item) {
    const segs = testSegments()[String(item && item.id)];
    const segment = segs ? segs[Number(item.__segment) || 0] : null;
    return String(segment ? segment.start : 9999).padStart(4, '0');
}
// Методики внутри пробы: порядок документа; если проба разделена на части — только методики своей части.
function testSortMethodRows(rows, probeRow) {
    if (!testOrderActive() || !Array.isArray(rows)) return rows;
    const segs = probeRow ? testSegments()[String(probeRow.id)] : null;
    const segIndex = probeRow && probeRow.__segment ? Number(probeRow.__segment) : 0;
    let list = rows.map(function (row, index) {
        const known = Object.prototype.hasOwnProperty.call(TEST_GTP_POS, row.id);
        return { row: row, index: index, known: known, pos: known ? TEST_GTP_POS[row.id] : 9999 };
    });
    if (segs && segs.length > 1) {
        const mine = segs[segIndex] ? segs[segIndex].gtps.map(String) : [];
        const isLast = segIndex === segs.length - 1;
        // Неизвестные (добавленные позже) методики показываем в последней части.
        list = list.filter(function (item) { return item.known ? mine.indexOf(String(item.row.id)) !== -1 : isLast; });
    }
    return list
        .sort(function (a, b) { return a.pos - b.pos || a.index - b.index; })
        .map(function (item) { return item.row; });
}
// Маркировка «Камня» (методика МИ 16-А2-2023): в документе «Камень известняковый», в БД — только прилагательное (с опечаткой).
function testMarkingOverride(item) {
    const segs = testOrderActive() ? testSegments()[String(item && item.id)] : null;
    return (segs && segs[0].start === 3) ? 'Камень известняковый' : null;
}

// ============================================================================
// Клиентские фильтры списка проб: шифр, группа (колонка), маркировка и верхний список «Группы».
// Применяются к серверным и черновым пробам одинаково (см. getEffectiveProbeRows).
// ============================================================================
function filterNormalizeText(value) {
    return String(value == null ? '' : value).replace(/\u00a0/g, ' ').replace(/\s+/g, ' ').trim().toLocaleLowerCase('ru').replace(/ё/g, 'е');
}
function parseCipherToken(text) {
    const m = /^(\d+)\.(\d+)(?:\/(\d+))?$/.exec(String(text).trim());
    return m ? { num: Number(m[1]), party: Number(m[2]), suffix: m[3] !== undefined ? Number(m[3]) : null } : null;
}
function parseRowCipher(cipher) {
    const m = /^\s*(\d+)\.(\d+)(?:\/(\d+))?/.exec(String(cipher == null ? '' : cipher));
    return m ? { num: Number(m[1]), party: Number(m[2]), suffix: m[3] !== undefined ? Number(m[3]) : null } : null;
}
// Поддерживается то же, что раньше умел сервер: «277.1», «277.1/26», список через запятую, диапазон «277.1-277.11»;
// любой другой текст ищется как подстрока шифра (в том числе «Черновик #1», «Не присвоен шифр #3»).
function matchCipherFilter(row, text) {
    const input = String(text == null ? '' : text).trim();
    if (!input) return true;
    const cipher = String(row.cipher == null ? '' : row.cipher);
    const rowCipher = parseRowCipher(cipher);
    return input.split(/\s*,\s*/).filter(Boolean).some(function (token) {
        const range = /^(.+?)\s*-\s*(.+)$/.exec(token);
        if (range) {
            const from = parseCipherToken(range[1]);
            const to = parseCipherToken(range[2]);
            if (from && to) {
                if (!rowCipher) return false;
                const value = rowCipher.num * 1e6 + rowCipher.party;
                const a = from.num * 1e6 + from.party;
                const b = to.num * 1e6 + to.party;
                return value >= Math.min(a, b) && value <= Math.max(a, b);
            }
        }
        const one = parseCipherToken(token);
        if (one) {
            return !!rowCipher && rowCipher.num === one.num && rowCipher.party === one.party
                && (one.suffix === null || rowCipher.suffix === one.suffix);
        }
        return cipher.toLocaleLowerCase('ru').indexOf(token.toLocaleLowerCase('ru')) !== -1;
    });
}
function matchProbeListFilters(row) {
    if (!matchCipherFilter(row, $('#filter-cipher').val())) return false;

    const groupText = filterNormalizeText($('#filter-group2').val());
    if (groupText && filterNormalizeText(row.material_group_name).indexOf(groupText) === -1) return false;

    const markText = filterNormalizeText($('#filter-mark').val());
    if (markText && filterNormalizeText(row.name_for_protocol).indexOf(markText) === -1) return false;

    const selectedGroup = String($('#filter-group').val() || '');
    if (selectedGroup && String(row.group || 0) !== selectedGroup) return false;

    return true;
}

let methodList = null
let conditionList = null
let quarryList = null

let dnsMulti = null
let $strTotal = null
let $strTotalDns = null
let $inputTotal = null
let $inputDiscount = null

let methodInfo = null

// Все пробы, представленные на странице
let methodsAlreadySet = false;

$.ajax({
    method: 'POST',
    url: '/ulab/requirement/getMethodsAjax',
    dataType: 'json',
    success: function (data) {
        methodList = data
    }
})

$.ajax({
    method: 'POST',
    url: '/ulab/requirement/getTechCondListAjax',
    dataType: 'json',
    success: function (data) {
        conditionList = data
    }
})

$.ajax({
    method: 'POST',
    url: '/ulab/requirement/getQuarryAjax',
    dataType: 'json',
    success: function (data) {
        quarryList = data
    }
})

/**
 * Обновляет select#filter-group на странице, заполняя его методиками из массива
 * @param {Array} probes - массив объектов с пробами (например, [{id: 1, name: '...', ...}, ...])
 */
function updateMethodFilterSelect(probes) {
    const $select = $('#filter-group');
    const prevValue = $select.val();

    // Очищаем все опции, кроме первой ("Все методики")
    $select.find('option:not(:first)').remove();

    // Добавляем новые опции
    if (Array.isArray(probes) && probes.length > 0) {
        // Одна строка на группу (раньше добавлялась по одной на каждую пробу, и названия повторялись).
        const seen = new Set();
        const groups = [];
        probes.forEach(function (probe) {
            const value = String(probe.group == null ? '' : probe.group);
            const name = String(probe.material_group_name ?? '').trim();
            if (!value || value === '0' || !name || seen.has(value)) return;
            seen.add(value);
            groups.push({ value: value, name: name });
        });
        groups.sort(function (a, b) { return a.name.localeCompare(b.name, 'ru'); });
        groups.forEach(function (group) {
            $select.append($('<option>', { value: group.value, text: group.name }));
        });
    }

    // Восстанавливаем выбранное значение, если оно есть в новом списке
    if ($select.find('option[value="' + prevValue + '"]').length) {
        $select.val(prevValue);
    } else {
        $select.val('');
    }

    // Обновляем select2
    if ($select.hasClass('select2')) {
        $select.trigger('change.select2');
    } else {
        $select.trigger('change');
    }
}

/**
 * Данный метод получает все группы, задействованные в пробах, которые представлены на странице.
 * Метод используется для формирования фильтра.
 *
 * @param {Array} probeArray - массив объектов проб (например, [{id: 1, ...}, ...])
 */
function setGroups(probeArray) {
    // Методы уже установлены
    if (methodsAlreadySet) {
        return;
    }

    updateMethodFilterSelect(probeArray);
    methodsAlreadySet = true;
}

/**
 * Рассчитывает порядок групп по первой пробе в исходной последовательности.
 * ID/название группы нельзя использовать как основной ключ сортировки:
 * это переставляет группы по алфавиту/ID и уводит, например, пробы 75–77 вниз.
 * Группа должна занимать место своей первой пробы, а новые пробы без шифра
 * должны оставаться рядом с уже существующими пробами этой же группы.
 */
function normalizeProbeGroupName(value) {
    return String(value == null ? '' : value)
        .replace(/\u00a0/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .toLocaleLowerCase('ru')
        .replace(/ё/g, 'е');
}

function getProbeGroupSortIdentity(row) {
    // Критерий группировки — именно название, которое видит пользователь в колонке «Группа».
    // Числовой group может различаться у записей с одинаковым отображаемым названием;
    // если ставить ID выше названия, копии «Хим. анализа» снова уедут в конец.
    const groupName = normalizeProbeGroupName(row && row.material_group_name);
    if (groupName) return 'name:' + groupName;

    // ID используем только если название группы не пришло из запроса.
    const groupId = Number(row && row.group || 0);
    if (groupId > 0) return 'id:' + groupId;

    // Пробы без группы не объединяем между собой.
    return 'probe:' + String(row && row.id != null ? row.id : '');
}

function prepareProbeGroupSortKeys(rows) {
    if (!Array.isArray(rows)) return rows;

    // Объект испытаний всегда идёт одним блоком (иначе «Глина» разрывалась на части другими материалами).
    // Порядок блоков — по самой ранней пробе материала.
    const firstPositionByMaterial = new Map();
    // Группа считается ВНУТРИ материала: одноимённые группы разных материалов («хим.анализ» у Глины и у Песка)
    // не объединяем — иначе первая позиция одной тянет за собой другой материал.
    const firstPositionByGroup = new Map();
    const better = function (position, previous) {
        return !previous || position[0] < previous[0] || (position[0] === previous[0] && position[1] < previous[1]);
    };
    rows.forEach(function (row) {
        const materialKey = String(row.material_id == null ? 0 : row.material_id);
        const position = [Number(row.material_number || 0), Number(row.probe_number || 0)];
        if (better(position, firstPositionByMaterial.get(materialKey))) firstPositionByMaterial.set(materialKey, position);

        const groupIdentity = getProbeGroupSortIdentity(row);
        if (groupIdentity.indexOf('probe:') === 0) return;
        const groupKey = materialKey + '|' + groupIdentity;
        if (better(position, firstPositionByGroup.get(groupKey))) firstPositionByGroup.set(groupKey, position);
    });

    rows.forEach(function (row) {
        const materialKey = String(row.material_id == null ? 0 : row.material_id);
        const materialNumber = Number(row.material_number || 0);
        const probeNumber = Number(row.probe_number || 0);
        const groupIdentity = getProbeGroupSortIdentity(row);
        const firstPosition = groupIdentity.indexOf('probe:') === 0
            ? [materialNumber, probeNumber]
            : (firstPositionByGroup.get(materialKey + '|' + groupIdentity) || [materialNumber, probeNumber]);
        const materialFirst = firstPositionByMaterial.get(materialKey) || [materialNumber, probeNumber];

        row.__materialFirstNumber = materialFirst[0];
        row.__materialFirstProbe = materialFirst[1];
        row.__groupFirstMaterialNumber = firstPosition[0];
        row.__groupFirstProbeNumber = firstPosition[1];
        row.__groupSortIdentity = groupIdentity;
    });

    return rows;
}

// Ключ сортировки основной таблицы (вынесен в функцию, чтобы его можно было проверять отдельно).
// Порядок: блок материала -> позиция группы внутри материала -> позиция пробы внутри группы.
function getProbeSortKey(item) {
    const pad = function (value, length) { return String(Math.max(0, Number(value) || 0)).padStart(length, '0'); };
    const materialId = String(item.material_id == null ? 0 : item.material_id).padStart(10, '0');
    const materialFirstNumber = pad(item.__materialFirstNumber != null ? item.__materialFirstNumber : item.material_number, 10);
    const materialFirstProbe = pad(item.__materialFirstProbe != null ? item.__materialFirstProbe : item.probe_number, 10);
    const groupFirstMaterial = pad(item.__groupFirstMaterialNumber != null ? item.__groupFirstMaterialNumber : item.material_number, 10);
    const groupFirstProbe = pad(item.__groupFirstProbeNumber != null ? item.__groupFirstProbeNumber : item.probe_number, 10);
    const groupIdentity = String(item.__groupSortIdentity || getProbeGroupSortIdentity(item));
    return materialFirstNumber + '|' + materialFirstProbe + '|' + materialId + '|'
        + groupFirstMaterial + '|' + groupFirstProbe + '|' + groupIdentity + '|'
        + pad(item.material_number, 10) + '|' + pad(item.probe_number, 10) + '|' + String(item.id == null ? '' : item.id).padStart(12, '0');
}

function getHtmlCharForm(dealTypeId = '', userGroups = []) {
    let optionCondition = getHtmlOptionsTu(conditionList);
    let priceReadonly = ''

    if ( dealTypeId === 'COMPLEX' ) {
        priceReadonly = ''
    }

    if ( dealTypeId === 'SALE' && !userGroups.includes('23') ) {
        priceReadonly = 'readonly'
    }


    return `<div class="row justify-content-between method-block mb-2">
                <div class="col">
                    <label class="form-label mb-1">Нормативная документация</label>
                    <select class="form-control select2 group-tu-select w-100" name="method[tech_condition_id]">
                            <option value="">--</option>
                            ${optionCondition}
                    </select>
                </div>
            </div>
            <div class="row justify-content-between method-block mb-2">
                <div class="col">
                    <label class="form-label mb-1">Исполнители</label>
                    <input type="hidden" name="method[assigned_id][]" value="">
                    <select class="form-control group-user-select select2" name="method[assigned_id][]" multiple data-placeholder="Исполнители">
                    </select>
                </div>
                <div class="col-4">
                    <label class="form-label mb-1">Цена</label>
                    <div class="input-group">
                        <input class="form-control group-price-input" name="method[price]" type="number" min="0" step="0.01" value="0" ${priceReadonly}>
                        <span class="input-group-text">₽</span>
                    </div>
                </div>
            </div>`
}

/**
 * Проверяет, остались ли на странице пробы с каждой из методик, и обновляет фильтр select#filter-group
 */
function refreshMethodFilterAfterProbeDelete() {
    // Получаем все данные, которые сейчас отображаются в таблице
    let allProbes = $('#journal_material_2').DataTable().rows({search: 'applied'}).data().toArray();

    // Собираем id всех проб
    let allProbeIds = allProbes.map(item => item.id);

    if (allProbeIds.length === 0) {
        updateMethodFilterSelect([]);
        return;
    }

    // Запрашиваем актуальный список методик для этих проб
    $.ajax({
        method: 'GET',
        url: '/ulab/requirement/getMethodsByProbeListAjax',
        data: { probe_id_list: allProbeIds },
        dataType: 'json',
        success: function (data) {
            updateMethodFilterSelect(data);
        },
        error: function () {
            updateMethodFilterSelect([]);
        }
    });
}

function loadCharBlock() {
    const $charBlock = $('.method-characteristics-block');
    const $charForm = $charBlock.find('.method-characteristics-form');

    $charBlock.removeClass('d-none');
    const dealTypeId = $('#deal_type_id').val();
    const userGroups = JSON.parse($('#user_groups').val());

    $charForm.html(getHtmlCharForm(dealTypeId, userGroups));

    $charForm.find('.select2').select2({
        theme: 'bootstrap-5',
        width: '100%',
        closeOnSelect: true
    });

    $charForm.find('.method-block:last-child').find('.select2').select2({
        theme: 'bootstrap-5',
        templateResult: formatState,
        templateSelection: formatState,
    })
}

// Собирает legacy-поля формы непосредственно перед финальной отправкой.
// Отдельный jQuery submit-handler здесь не нужен: основную отправку контролирует
// черновой onSubmitCapture, поэтому второй вызов submit() приводил к конфликту.
function appendLegacyRequirementFields(form) {
    const $form = $(form);
    $form.find('input[data-legacy-submit-field="1"]').remove();

    const addHidden = function (name, value) {
        $('<input>', {
            type: 'hidden',
            name: name,
            value: value == null ? '' : value
        }).attr('data-legacy-submit-field', '1').appendTo($form);
    };

    if ($('#filter-group').val() !== '') {
        const probeIdList = $('.filter-probe-id:checked').map(function () {
            return $(this).val();
        }).get();

        probeIdList.forEach(function (probeId) {
            const $group = $('.select_group2').filter(function () {
                return String($(this).data('id')) === String(probeId);
            }).first();

            if (!$group.length) return;

            const id = $group.data('id');
            const name = $('#filter-group option:selected').text();
            const materialId = $group.data('material-id');
            addHidden('groups[' + id + '][name]', name);
            addHidden('groups[' + id + '][materialid]', materialId);
        });
    } else {
        $('.name_for_protocol2').each(function () {
            addHidden('probes[' + this.id + ']', $(this).val());
        });

        $('.select_group2').each(function () {
            const $el = $(this);
            const id = $el.data('id');
            addHidden('groups[' + id + '][name]', $el.val());
            addHidden('groups[' + id + '][materialid]', $el.data('material-id'));
        });
    }
}

function formatState(state) {
    const option = $(state.element)
    const color = option.data("color")

    if (!color) {
        return state.text
    }

    return $(`<span style="color: ${color}">${state.text}</span>`)
}

$(function ($) {
    // подгружаем методики для проб в селект формы замены
    $('.btn-replace-method').on('click', function() {
        let probeIdList = $(".filter-probe-id:checked").map(function(){
            return $(this).val();
        }).get()

        probeIdList.forEach(function(id) {
            $('#probe-ids-container').append(
                $('<input>', {
                    type: 'hidden',
                    name: 'probe_id[]',
                    value: id
                })
            );
        });

        // Делаем AJAX-запрос на сервер
        $.ajax({
            method: 'GET',
            url: '/ulab/requirement/getMethodsByProbeListAjax',
            data: { probe_id_list: probeIdList }, // Передаём массив id проб
            dataType: 'json',
            success: function (serverData) {
                // Список с учётом черновика (удалённые в черновике методики не показываем)
                const fill = function (data) {
                    // Очищаем селект перед добавлением новых опций
                    var $select = $('#old-method');
                    $select.empty();

                    if (Array.isArray(data) && data.length > 0) {
                        data.forEach(function(item) {
                            var $option = $('<option>', {
                                value: item.id,
                                text: item.name
                            });
                            $select.append($option);
                        });
                    } else {
                        // Если данных нет, используем опцию-заглушку
                        $select.append($('<option>', {
                            value: '',
                            text: 'Нет доступных методик'
                        }));
                    }
                };
                if (window.RequirementDraft && window.RequirementDraft.draftMethodOptions) {
                    window.RequirementDraft.draftMethodOptions(probeIdList, serverData).then(fill).catch(function () { fill(serverData); });
                } else {
                    fill(serverData);
                }
            },
            error: function (xhr, status, error) {
                console.error('Ошибка при получении методов:', error);
            }
        });
    })

    $('.btn-delete-method').on('click', function() {
        let probeIdList = $(".filter-probe-id:checked").map(function(){
            return $(this).val();
        }).get()

        probeIdList.forEach(function(id) {
            $('#delete-ids-container').append(
                $('<input>', {
                    type: 'hidden',
                    name: 'probe_id[]',
                    value: id
                })
            );
        });

        // Делаем AJAX-запрос на сервер
        $.ajax({
            method: 'GET',
            url: '/ulab/requirement/getMethodsByProbeListAjax',
            data: { probe_id_list: probeIdList }, // Передаём массив id проб
            dataType: 'json',
            success: function (serverData) {
                // Список с учётом черновика (удалённые в черновике методики не показываем)
                const fill = function (data) {
                    // Очищаем селект перед добавлением новых опций
                    var $select = $('#method-to-delete');
                    $select.empty();

                    if (Array.isArray(data) && data.length > 0) {
                        data.forEach(function(item) {
                            var $option = $('<option>', {
                                value: item.id,
                                text: item.name
                            });
                            $select.append($option);
                        });
                    } else {
                        // Если данных нет, используем опцию-заглушку
                        $select.append($('<option>', {
                            value: '',
                            text: 'Нет доступных методик'
                        }));
                    }
                };
                if (window.RequirementDraft && window.RequirementDraft.draftMethodOptions) {
                    window.RequirementDraft.draftMethodOptions(probeIdList, serverData).then(fill).catch(function () { fill(serverData); });
                } else {
                    fill(serverData);
                }
            },
            error: function (xhr, status, error) {
                console.error('Ошибка при получении методов:', error);
            }
        });
    })

    // При выборе методики — показать форму характеристик
    $('#new-method').on('change', function () {
        const $charBlock = $('.method-characteristics-block');
        const $charForm = $charBlock.find('.method-characteristics-form');
        const methodId = $(this).val();

        if (methodId && methodId !== "") {
            loadCharBlock();

            const id = $(this).val();
            const $parent = $('.method-characteristics-block');

            $.ajax({
                method: 'POST',
                async: false,
                data: {
                    id: id
                },
                url: '/ulab/requirement/getMethodDataAjax',
                dataType: 'json',
                success: function (data) {
                    $parent.find('.group-price-input').val(parseFloat(data.price))

                    let options = ``
                    $.each(data.assigned, function (i, item) {
                        options += `<option value="${item.user_id}">${item.short_name}</option>`
                    })

                    $parent.find('.group-user-select').html(options)
                }
            })
        } else {
            $charBlock.addClass('d-none');
            $charForm.html('');
        }
    });

    const $body = $('body')

    const $journalMaterial = $('#journal_material_2')

    const dealId = $('#deal_id').val()

    $strTotal = $('#str_total')
    $strTotalDns = $('#str_total_nds')
    $inputTotal = $('#price-total')
    $inputDiscount = $('#price_discount')
    dnsMulti = parseFloat($strTotalDns.data('nds-multi'))

    $body.on('change', '.material-check', function () {
        let materialId = $(this).data('material_id')
        $body.find(`.material-id-${materialId}`).prop("checked", $(this).prop("checked"))

        toggleProbe()
    })

    $body.on('change', '.nds', function () {
        if ( $(this).prop('checked') ) {
            $('.is_nds_block').removeClass('d-none').addClass('d-flex')
        } else {
            $('.is_nds_block').removeClass('d-flex').addClass('d-none')
        }
    })

    // Ставка выбирается значением 0/5/7, а не checkbox .nds.
    // Обновляем коэффициент сразу: его используют пересчёт скидки и черновых изменений.
    $body.on('change', '#nds-rate', function () {
        const rate = Number($(this).val() || 0);
        dnsMulti = Number.isFinite(rate) ? rate / 100 : 0;
        $strTotalDns.data('nds-multi', dnsMulti).attr('data-nds-multi', dnsMulti);
        const amount = Number(String($inputDiscount.val() || 0).replace(',', '.')) || 0;
        $strTotalDns.text((amount * dnsMulti).toFixed(2).replace('.', ','));
        $strTotalDns.closest('.is_nds_block')
            .toggleClass('d-none', dnsMulti <= 0)
            .toggleClass('d-flex', dnsMulti > 0);
    });
    $body.on('change', '.probe-check', function () {
        let materialId = $(this).data('material_id')

        let parent = $body.find(`#material_name_${materialId}`),
            all = true,
            curState = $(this).prop("checked")

        $body.find(`.material-id-${materialId}`).each(function () {
            return all = ($(this).prop("checked") === curState)
        })

        if ( all ) {
            parent.prop({
                indeterminate: false,
                checked: curState
            })
        } else {
            parent.prop({
                indeterminate: true,
                checked: false
            })
        }

        toggleProbe()
    })

    let stickyEl2 = new Sticksy('.js-sticky-widget2', {topSpacing: 20, listen: true,})
    stickyEl2.onStateChanged = function (state) {
        if(state === 'fixed') {
            stickyEl2.nodeRef.classList.add('widget--sticky')
        } else {
            stickyEl2.nodeRef.classList.remove('widget--sticky')
        }
    }

    $('.select2').select2({
        theme: 'bootstrap-5',
        templateResult: formatState,
        templateSelection: formatState,
    })

    $('#journal_material_2 tbody').on('click', 'td.act-details-control-2', function () {
        $(this).closest('tr').find('td.act-details-control').trigger('click')
    })

    if ($('#inlineRadio33').prop('checked')) {
        $('#inlineRadio50').prop('checked', false);
        $('#inlineRadio50').prop('disabled', true);
        $('#inlineRadio51').prop('checked', false);
        $('#inlineRadio51').prop('disabled', true);
    } else {
        $('#inlineRadio50').prop('disabled', false);
        $('#inlineRadio51').prop('disabled', false);
    }
    $('#inlineRadio31, #inlineRadio32, #inlineRadio33').change(function () {
        if ($('#inlineRadio33').prop('checked')) {
            $('#inlineRadio50').prop('checked', false);
            $('#inlineRadio50').prop('disabled', true);
            $('#inlineRadio51').prop('checked', false);
            $('#inlineRadio51').prop('disabled', true);
        } else {
            $('#inlineRadio50').prop('disabled', false);
            $('#inlineRadio51').prop('disabled', false);
        }
    });

    $('#journal_material_2 tbody').on('click', 'td.act-details-control', function () {
        let tr = $(this).closest('tr')
        let row = journalDataTable.row(tr)

        if (row.child.isShown()) {
            let table = $("table", row.child())
            table.DataTable().destroy()
            table.detach()

            // Эта строка уже открыта - закрываем
            row.child.hide()
            tr.removeClass('shown')

            $(this).html('<i class="fa-solid fa-chevron-right icon-big"></i>')
        }
        else {
            // Открыть эту строку
            createChild(row)
            tr.addClass('shown')

            $(this).html('<i class="fa-solid fa-chevron-down opacity-30 icon-big"></i>')
        }
    })

    let journalDataTable = $journalMaterial.DataTable({
        bAutoWidth: false,
        autoWidth: false,
        fixedColumns: false,
        processing: true,
        serverSide: false,
        bSortCellsTop: true,
        fixedHeader: false,
        colReorder: true,
        responsive: true,
        stateSave: true,
        stateDuration: -1,
        // Объекты всегда остаются сгруппированы: сохранённая сортировка по шифру
        // иначе перемешивает строки и повторно выводит заголовки одного материала.
        orderFixed: { pre: [[0, 'asc']] },
        order: [[0, 'asc'], [2, 'asc']],
        ajax: {
            type : 'POST',
            data: function ( d ) {
                d.length = -1; d.start = 0;
                d.deal_id = dealId
                const hasPendingMaterialEdit = !!(window.RequirementDraft && window.RequirementDraft.operations.some(op => op.type === 'edit_material'));
                d.material_id = hasPendingMaterialEdit ? '' : $('#filter-material option:selected').val()
                // Фильтры по шифру, группе (колонка и верхний список) и маркировке применяются на клиенте
                // в getEffectiveProbeRows(): так они учитывают и черновые изменения (новые пробы, правку
                // маркировки). Сервер получает пустые значения и отдаёт все пробы. Раньше верхний фильтр
                // группы (group_id) сервер вообще не обрабатывал, а колонки фильтровались ещё и поиском
                // DataTables по HTML ячейки, где значение маркировки лежит в атрибуте и не находится.
                d.cipher = ''
                d.group2 = ''
                d.mark = ''
                d.lab_id = $('#filter-lab').val()
                d.group_id = ''
            },
            url : '/ulab/requirement/getMaterialProbeJournalAjax/',
            dataSrc: function (json) {
                const rows = window.RequirementDraft
                    ? window.RequirementDraft.mergeProbeRows(json.data || [])
                    : (json.data || []);
                prepareProbeGroupSortKeys(rows);
                setGroups(rows);
                return rows;
            }
        },
        columns: [
            {
                // Скрытый ключ группировки должен быть ID материала. Если группировать
                // по названию и сортировать только по шифру, строки разных материалов
                // перемешиваются и один материал визуально появляется несколько раз.
                data: 'material_id',
                orderable: true,
                render: function (data, type, item) {
                    if (type === 'sort' || type === 'type') {
                        // Сначала сохраняем группировку по объекту испытаний.
                        // Внутри объекта группы располагаются по позиции первой пробы
                        // этой группы (material_number/probe_number), а не по ID/названию
                        // группы. Поэтому группы 75, 76, 77 не уезжают после 78 и 79.
                        // Новая проба без шифра получает место рядом со своей группой.
                        const materialName = String(item.material_name || '').toLocaleLowerCase('ru');
                        const materialId = String(item.material_id == null ? 0 : item.material_id).padStart(10, '0');
                        if (testOrderActive()) {
                            // Для тестового ТЗ сохраняем особый порядок из документа.
                            return testProbeSortKey(item) + '|' + materialName + '|' + materialId;
                        }
                        // Материал — одним блоком, внутри него группы по позиции первой пробы (см. getProbeSortKey).
                        return getProbeSortKey(item);
                    }
                    if (type === 'filter') return String(item.material_name || '');
                    return `
                    <div class="form-check">
                        <input class="form-check-input material-check" type="checkbox" data-material_id="${item['material_id']}" id="material_name_${item['material_id']}">
                        <label class="form-check-label" for="material_name_${item['material_id']}">
                            ${item['material_name']}
                        </label>
                    </div>`
                }
            },
            {
                data: 'ewq',
                orderable: false,
                className: 'act-details-control cursor-pointer',
                render: function (data, type, item) {
                    return `<i class="fa-solid fa-chevron-right icon-big"></i>`
                }
            },
            {
                data: 'cipher',
                orderable: false,
                className: 'ps-4',
                render: function (data, type, item) {
                    // Сортировка и фильтр шли по всему HTML ячейки (data-material_id, value=id...), поэтому порядок
                    // получался по id пробы как по строке, а не по шифру. Для сортировки отдаём «натуральный» ключ:
                    // числа дополняются нулями, и 1165.2/26 идёт раньше 1165.10/26.
                    if (type === 'sort' || type === 'type') {
                        // Сортируем по внутренней позиции пробы внутри материала.
                        // Благодаря этому копия получает место сразу после исходной,
                        // а проба без шифра не падает в конец из-за текста-заглушки.
                        const materialNumber = String(Number(item.material_number || 0)).padStart(10, '0');
                        const probeNumber = String(Number(item.probe_number || 0)).padStart(10, '0');
                        const cipherKey = String(item.cipher == null ? '' : item.cipher)
                            .toLocaleLowerCase('ru')
                            .replace(/\d+/g, function (m) { return m.padStart(10, '0'); });
                        return materialNumber + '|' + probeNumber + '|' + cipherKey;
                    }
                    if (type === 'filter') return String(item.cipher == null ? '' : item.cipher);
                    let str = ``
                    if ( item.child_deal_id > 0 ) {
                        str = `(проба перенесена в дочернюю <a target="_blank" href="/ulab/request/card/${item.child_deal_id}">заявку</a>)`
                    }

                    return `
                    <div class="form-check">
                        <input class="form-check-input filter-method filter-probe-id probe-check material-id-${item['material_id']}" data-material_id="${item['material_id']}" type="checkbox" value="${item['id']}" id="proba_name_${item['id']}">
                        <label class="form-check-label" for="proba_name_${item['id']}">
                            ${item['cipher']} ${str}
                        </label>
                    </div>`
                }
            },
            {
                data: 'material_group_name',
                className: 'act-details-control-2',
                render: $.fn.dataTable.render.ellipsis(30, true),
                orderable: false,
            },
            {
                data: 'name_for_protocol',
                orderable: false,
                render: function (data, type, item) {
                    const escapeAttr = (v) => String(v ?? '')
                        .replace(/&/g, '&amp;')
                        .replace(/"/g, '&quot;')
                        .replace(/'/g, '&#39;')
                        .replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;');

                    // Только ТЗ 20763 / заявка 20805 (тест): у «Камня» показываем «Камень известняковый», как в документе.
                    let shown = data;
                    const markingOverride = testMarkingOverride(item);
                    if (markingOverride) shown = markingOverride;
                    return `
    <input type="text"
           name="form[name_for_protocol2]"
           class="form-control name_for_protocol2"
           id="${item.id}"
           value="${escapeAttr(shown)}">
`;
                }
            },
            {
                data: null,
                defaultContent: '',
            },
            {
                data: 'count_methods',
                width: '40px',
                className: 'text-center',
                orderable: false,
                render: function (data, type, row) {
                    const val = Number(data) || 0; // чтобы не было null/undefined/"".
                    return `<span class="count_methods_probe_${row.id}">${val}</span>`;
                }
            },
            {
                data: 'edit',
                width: '70px',
                orderable: false,
                className: 'text-end',
                render: function (data, type, item) {
                    return `<a class="btn btn-primary btn-sm popup-edit-probe-form me-2 btn-square-sm" title="Редактировать"><i class="fa-solid fa-pencil"></i></a>
                            <a class="btn btn-success btn-sm copy_probe btn-square-sm" title="Скопировать" data-umtr_id="${item.id}"><i class="fa-regular fa-copy icon-fix"></i></a>`
                }
            },
        ],
        columnDefs: [{ visible: false, targets: 0 }],
        drawCallback: function (settings) {
            let api = this.api();
            let rows = api.rows({ page: 'current' }).nodes();
            let last = null;
            // Данные строк берём по их узлам, чтобы порядок гарантированно совпадал с отображаемым.
            // Раньше rows.data() мог отдавать другой порядок, и заголовок группы («Арболит»)
            // подписывался названием соседней строки («Камень бортовой»).
            let data = rows.toArray().map(function (node) { return api.row(node).data(); })

            api.column(0, { page: 'current' })
                .data()
                .each(function (group, i) {
                    // Сравниваем как строки: у черновых строк material_id число, у серверных — строка,
                    // из-за строгого !== один и тот же объект рисовался двумя разными группами.
                    if (last === null || String(last) !== String(group)) {
                        $(rows)
                            .eq(i)
                            .before(
                                `<tr>
                                    <td></td>
                                    <td colspan="5">
                                        <div class="form-check">
                                            <input class="form-check-input material-check" type="checkbox" data-material_id="${data[i].material_id}" id="material_name_${data[i].material_id}">
                                            <label class="form-check-label" for="material_name_${data[i].material_id}">
                                                <strong>${data[i].material_name || 'Объект испытаний'}</strong>
                                            </label>
                                        </div>
                                    </td>
                                    <td class="text-end">
                                        <a class="btn btn-primary btn-sm popup-edit-material-form" data-material_id="${data[i].material_id}">
                                            <i class="fa-solid fa-gear"></i>
                                        </a>
                                    </td>
                                </tr>`
                            );

                        last = group;
                    }
                });
        },
        createdRow: function( row, data, dataIndex ) {
            // $(row).addClass("bg-pele-green")
        },
        language: dataTablesSettings.language,
        lengthMenu: [[10, 25, 50, 100, -1], [10,25, 50, 100, "Все"]],
        pageLength: 25,
        order: [[ 0, "asc" ], [ 2, "asc" ]],
        dom: 'frt<"bottom"lip>',
        buttons: dataTablesSettings.buttons,
    })


    // Поиск DataTables по колонкам для шифра/группы/маркировки отключён: фильтры работают через
    // getEffectiveProbeRows() (см. matchProbeListFilters), иначе они накладывались бы дважды.

    $('.filter').on('input', function () {
        journalDataTable.ajax.reload()
        journalDataTable.draw()

        let $btnGroupEdit = $('.btn-group-edit')
        let $btnAddMethods = $('.btn-add-methods')
        let $btnReplaceMethod = $('.btn-replace-method')
        let $btnDeleteMethods = $('.btn-delete-method')
        let $btnImportProbes = $('.btn-import-probes')

        $btnGroupEdit.addClass('disabled')
        $btnAddMethods.addClass('disabled')
        $btnReplaceMethod.addClass('disabled')
        $btnDeleteMethods.addClass('disabled')
        $btnImportProbes.addClass('disabled')
    })


    journalDataTable.on('click', '.copy_probe', function (e) {
        const $btn = $(this)
        const umtrId = $btn.data('umtr_id')

        $('.count_umtr_id').val(umtrId)

        $.magnificPopup.open({
            items: {
                src: '#copy-count-modal-form'
            },
            type: 'inline',
            closeBtnInside: true,
            fixedContentPos: false,
            closeOnBgClick: false,
        })

        // $btn.find('i').removeClass().addClass('fa-solid fa-arrows-rotate spinner-animation')
        // $btn.addClass('disable')
        //
        // $.ajax({
        //     url: "/ulab/requirement/copyProbeAjax/",
        //     method: "POST",
        //     cache: false,
        //     async: false,
        //     dataType: "json",
        //     data: {
        //         umtr_id: umtrId,
        //     },
        //     success: function (json) {
        //         journalDataTable.ajax.reload()
        //         journalDataTable.draw()
        //
        //         $strTotal.text(json.price_discount + ' руб.')
        //         $strTotalDns.text(round(parseFloat(json.price_discount) * dnsMulti, 2))
        //         $inputTotal.val(json.price)
        //         $inputDiscount.val(json.price_discount)
        //     }
        // })


    })


    // применить скидку
    function applyDiscount() {
        let totalPrice = parseFloat($('#price-total').val())
        let discountVal = parseFloat($('.discount-input').val())
        let discountType = $('.discount-type').val()
        let discountPrice = 0

        if (discountType == 'percent') {
            if (discountVal < 0) {
                discountVal = 0
            } else if (discountVal > 100) {
                discountVal = 100
            }
            discountPrice = totalPrice - totalPrice * discountVal / 100
        } else if (discountType == 'rub' && discountVal >= 0) {
            discountPrice = totalPrice - discountVal
        }

        if (discountPrice < 0) {
            discountPrice = 0
        }

        $('#price_discount').val(discountPrice.toFixed(2))
        $strTotalDns.text(round(parseFloat(discountPrice) * dnsMulti, 2))
        $strTotal.text(discountPrice.toFixed(2) + ' руб.')
    }

// Обработчик клика по кнопке
    $body.on('click', '.discount-apply', function () {
        applyDiscount()
    })
    applyDiscount();


    $body.on('click', '.popup-edit-probe-form', function (e) {
        let data = journalDataTable.row(e.target.closest('tr')).data()

        $('#edit-probe-modal-form').find('.probe_id').val(data.id)
        $('#edit-probe-modal-form').find('.name_for_protocol').val(data.name_for_protocol)
        $('#edit-probe-modal-form').find('.is_only_name_for_protocol').prop('checked', (data.is_only_name_for_protocol == 1))
        $('#edit-probe-modal-form').find('.quarry_id').val(data.quarry_id).trigger('change')

        let $selectGroup = $('#edit-probe-modal-form').find('.select_group')

        let htmlOptionsGroup = `<option value="">Без группы</option>`
        $.ajax({
            url: "/ulab/material/getGroupByMaterialAjax/",
            method: "POST",
            cache: false,
            async: false,
            dataType: "json",
            data: {
                material_id: data.material_id,
            },
            success: function (json) {
                htmlOptionsGroup += getHtmlOptions(json, data.group)

                $selectGroup.html(htmlOptionsGroup)

                $selectGroup.select2({
                    theme: 'bootstrap-5'
                })
            }
        })

        $.magnificPopup.open({
            items: {
                src: '#edit-probe-modal-form'
            },
            type: 'inline',
            closeBtnInside: true,
            fixedContentPos: false,
            closeOnBgClick: false,
            focus: '#focus-blur-loop-select',
            midClick: true
        })
    })

    $body.on('click', '.popup-edit-material-form', function (e) {
        let data = journalDataTable.row(e.target.closest('tr')).data()

        let materialId = $(this).data('material_id')

        $('#edit-material-modal-form').find('.material_id').val(materialId).trigger('change')
        $('#edit-material-modal-form').find('.old_material_id').val(materialId)

        $.magnificPopup.open({
            items: {
                src: '#edit-material-modal-form'
            },
            type: 'inline',
            closeBtnInside: true,
            fixedContentPos: false,
            closeOnBgClick: false,
            focus: '#focus-blur-loop-select',
            midClick: true
        })
    })

    $body.on('click', '.delete-probe-btn', function () {
        return confirm(
            "Подтвердите удаление пробы и всех прикрепленных методик.\n" +
            "Пробы, по которым сформирован акт, невозможно удалить.\n" +
            "Пробы, у которых есть результаты испытаний, невозможно удалить.\n" +
            "Удаление последней пробы у материала, удалит материал."
        )
    })

    $body.on('click', '.delete-canceled-lab', function () {
        let tzId = $('#tz_id').val()
        let leaderId = $(this).data('userId')

        $.ajax({
            url: "/ulab/requirement/deleteCanceledLabAjax/",
            method: "POST",
            cache: false,
            async: false,
            dataType: "json",
            data: {
                tzId: tzId,
                leaderId: leaderId
            },
            success: function (json) {
                location.reload()
            },
            error: function (e) {
                location.reload()
            }
        })
    })

    function toggleProbe() {
        let probeIdList = $(".filter-probe-id:checked").map(function(){
            return $(this).val();
        }).get()

        let $btnGroupEdit = $('.btn-group-edit')
        let $btnAddMethods = $('.btn-add-methods')
        let $btnLinkDeal = $('.btn-link-deal')
        let $btnReplaceMethod = $('.btn-replace-method')
        let $btnDeleteMethods = $('.btn-delete-method')
        let $btnDeleteProbes = $('.btn-delete-probes')
        let $btnImportProbes = $('.btn-import-probes')

        if ( probeIdList.length > 0 ) {
            $btnGroupEdit.removeClass('disabled')
            $btnAddMethods.removeClass('disabled')
            $btnLinkDeal.removeClass('disabled')
            $btnReplaceMethod.removeClass('disabled')
            $btnDeleteProbes.removeClass('disabled')
            $btnDeleteMethods.removeClass('disabled')
            $btnImportProbes.removeClass('disabled')
        } else {
            $btnGroupEdit.addClass('disabled')
            $btnAddMethods.addClass('disabled')
            $btnLinkDeal.addClass('disabled')
            $btnReplaceMethod.addClass('disabled')
            $btnDeleteProbes.addClass('disabled')
            $btnDeleteMethods.addClass('disabled')
            $btnImportProbes.addClass('disabled')
        }
    }

    $body.on('click', '.btn-import-probes', function () {
        let form = $('#import-probes-from-xlsx')

        $(".filter-probe-id:checked").map(function(){
            form.append(
                `
                <input type="hidden" name="ugtp[]" value="${$(this).val()}">
                `
            )
        })
    })

    $body.on('click', '.btn-delete-probes', function () {
        let probeIdList = $(".filter-probe-id:checked").map(function(){
            return $(this).val();
        }).get()

        $.ajax({
            url: "/ulab/requirement/deleteMassiveProbesAjax/",
            method: "POST",
            cache: false,
            async: false,
            dataType: "json",
            data: {
                umtr: JSON.stringify(probeIdList),
            },
            success: function (json) {
                location.reload()
            }
        })
    })

    $body.on('click', '.btn-link-deal', function () {
        let probeIdList = $(".filter-probe-id:checked").map(function(){
            return $(this).val();
        }).get()

        $('.count-selected-probe').text(probeIdList.length)
        $('.probe-id-list').val(probeIdList)
    })

    $body.on('click', '.btn-add-methods', function () {
        let probeIdList = $(".filter-probe-id:checked").map(function(){
            return $(this).val();
        }).get()
        let materialId = $(".filter-probe-id:checked").data('material_id')

        $('.count-selected-probe').text(probeIdList.length)
        $('.probe-id-list').val(probeIdList)

        let $selectScheme = $('#add-methods-modal-form').find('#select-scheme')

        let htmlOptionsScheme = `<option value="">Нет схемы / ручной ввод</option>`
        $.ajax({
            url: "/ulab/material/getSchemeByMaterialAjax/",
            method: "POST",
            cache: false,
            async: false,
            dataType: "json",
            data: {
                material_id: materialId,
            },
            success: function (json) {
                htmlOptionsScheme += getHtmlOptions(json)

                $selectScheme.html(htmlOptionsScheme)

                $selectScheme.select2({
                    theme: 'bootstrap-5',
                })
            }
        })
    })


    $body.on('click', '.btn-group-edit', function () {
        let $form = $('#edit-group-probe-modal-form') //block-group-probe-method

        let probeIdList = $(".filter-probe-id:checked").map(function(){
            return $(this).val();
        }).get()

        $('.count-selected-probe').text(probeIdList.length)
        $('.probe-id-list').val(probeIdList)

        $.ajax({
            url: "/ulab/requirement/getGroupProbeMethodAjax/",
            method: "POST",
            cache: false,
            async: false,
            dataType: "json",
            data: {
                probe_id_list: probeIdList,
            },
            success: function (json) {
                let html = ``
                $.each(json, function (i, item) {
                    let options = ``
                    const assignedIds = getAssignedIdList(item.assigned_id)
                    $.each(item.method.assigned, function (j, user) {
                        const selected = assignedIds.includes(String(user.user_id)) ? 'selected' : ''
                        options += `<option value="${user.user_id}" ${selected}>${user.user_name}</option>`
                    })

                    html +=
                        `<div class="row mb-2">
                            <div class="col-8">
                                ${item.method.view_gost}
                            </div>
                            <div class="col-4">
                                <input type="hidden" name="ga[${item.method.id}][]" value="">
                                <select class="form-control group-user-select select2" name="ga[${item.method.id}][]" multiple data-placeholder="Исполнители">
                                    ${options}
                                </select>
                            </div>
                        </div>`
                })

                $form.find('.block-group-probe-method').html(html)
                $form.find('.block-group-probe-method .select2').select2({
                    theme: 'bootstrap-5',
                    width: '100%',
                    closeOnSelect: true,
                    templateResult: formatState,
                    templateSelection: formatState
                })
            }
        })

        $.ajax({
            url: "/ulab/material/getGroupByMaterialByUmtrIdAjax/",
            method: "POST",
            cache: false,
            async: false,
            dataType: "json",
            data: {
                probe_id_list: probeIdList,
            },
            success: function (json) {
                let html = ``
                $.each(json, function (i, item) {
                    let options = ``

                    $.each(item, function (j, group) {
                        if (typeof group === 'object') {
                            options += `<option value="${group.id}" >${group.name}</option>`
                        }
                    })


                    html +=
                        `<div class="row mb-2">
                            <div class="col-8">
                                ${item.material_name}
                            </div>
                            <div class="col-4">
                                <select class="form-control" name="mg[${i}]">
                                    <option value="0">Без группы</option>
                                    ${options}
                                </select>
                            </div>
                        </div>`
                })

                $form.find('.block-group-probe-group').html(html)
            }
        })
    })

    $body.on('click', '#apply-scheme', function () {
        let schemeId = $("#select-scheme").val()
        const $methodContainer = $('.method-container')
        const $methodBlock = $methodContainer.find('.method-block')
        let countMethod = 0
        const dealTypeId = $('#deal_type_id').val()
        const userGroups = JSON.parse($('#user_groups').val())

        if ( $methodBlock.length > 0 ) {
            let num = $methodContainer.find('.method-block').map(function() {
                return $(this).data('gost_number');
            }).get();

            countMethod = Math.max.apply(Math, num) + 1;
        }

        if ( schemeId !== undefined && schemeId > 0 ) {
            $.ajax({
                url: "/ulab/material/getSchemeParamAjax/",
                method: "POST",
                cache: false,
                async: false,
                dataType: "json",
                data: {
                    scheme_id: schemeId,
                },
                success: function (json) {

                    $.each(json, function (i, item) {
                        $methodContainer.append(getHtmlMethod(methodList, conditionList, i + countMethod, item.method_id, item.tu_id, dealTypeId, userGroups))

                        $methodContainer.find('.method-block:last-child').find('.method-select').trigger('change')
                        $methodContainer.find('.method-block:last-child').find('.select2').select2({
                            theme: 'bootstrap-5',
                            templateResult: formatState,
                            templateSelection: formatState,
                        })
                    })

                }
            })
        }
    })

    $body.on('click', '.paginate_button', function () {
        let $btnGroupEdit = $('.btn-group-edit')
        let $btnAddMethods = $('.btn-add-methods')

        $btnGroupEdit.addClass('disabled')
        $btnAddMethods.addClass('disabled')
    })

    // добавляем строчку с методикой в модальном окне добавление методик
    $body.on('click', '.add-new-method', function () {
        const $methodContainer = $('.method-container')
        const $methodBlock = $methodContainer.find('.method-block')
        let countMethod = 0
        const dealTypeId = $('#deal_type_id').val()
        const userGroups = JSON.parse($('#user_groups').val())


        if ( $methodBlock.length > 0 ) {
            let num = $methodContainer.find('.method-block').map(function() {
                return $(this).data('gost_number');
            }).get();

            countMethod = Math.max.apply(Math, num) + 1;
        }

        $methodContainer.append(getHtmlMethod(methodList, conditionList, countMethod, 0, 0, dealTypeId, userGroups))

        $methodContainer.find('.method-block:last-child').find('.select2').select2({
            theme: 'bootstrap-5',
            templateResult: formatState,
            templateSelection: formatState,
        })
        $methodContainer.find('.method-block:last-child').find('.user-select[multiple]').select2({
            theme: 'bootstrap-5',
            closeOnSelect: true,
            templateResult: formatState,
            templateSelection: formatState,
        })
    })

    $body.on('click', '.disabled_name_for_protocol', function () {
        $(this).closest('.input-group').find('.name_for_protocol').prop('disabled', !$(this).prop('checked'))
    })
    $body.on('click', '.disabled_quarry_id', function () {
        $(this).closest('.input-group').find('.quarry_id').prop('disabled', !$(this).prop('checked'))
    })

    // удаляем строчку с методикой в модальном окне добавление методик
    $body.on('click', '.del-new-method', function () {
        $(this).parents('.method-block').remove()
    })

    // выбираем методику в модальном окне добавление методик
    $body.on('change', '.method-select', function () {
        const id = $(this).val()
        const $parent = $(this).parents('.method-block')

        $.ajax({
            method: 'POST',
            async: false,
            data: {
                id: id
            },
            url: '/ulab/requirement/getMethodDataAjax',
            dataType: 'json',
            success: function (data) {
                $parent.find('.price-input').val(parseFloat(data.price))

                let options = ``
                $.each(data.assigned, function (i, item) {
                    options += `<option value="${item.user_id}">${item.short_name}</option>`
                })

                $parent.find('.user-select').html(options)
            }
        })

        $parent.find('.method-link')
            .removeClass('disabled')
            .attr('href', `/ulab/gost/method/${id}`)

    })
    // выбираем ТУ в модальном окне добавление методик
    $body.on('change', '.tu-select', function () {
        const id = $(this).val()
        $(this).parents('.method-block').find('.tu-link')
            .removeClass('disabled')
            .attr('href', `/ulab/techCondition/edit/${id}`)
    })


    $body.on('change', '.clear_confirm_change', function () {
        $('#clear_confirm').val('1')
    })

    // отправить тз на проверку
    $body.on('click', '.sent_tz', function () {
        const delaId = $('#deal_id').val()
        const $block = $('.head-user-block')
        const $btn = $(this)

        $btn.find('i').removeClass().addClass('fa-solid fa-arrows-rotate spinner-animation')
        $btn.addClass('disable')

        $.ajax({
            method: 'POST',
            data: {
                deal_id: delaId
            },
            url: '/ulab/requirement/confirmTzSentAjax',
            dataType: 'json',
        }).always( function (data) {
            $block.find('i').removeClass().addClass('fa-solid fa-hourglass-half').attr('title', 'Ожидание проверки')
            $btn.html(`<i class="fa-regular fa-paper-plane"></i> Передано`)
        })
    })

    // одобрить тз
    $body.on('click', '.approve_tz', function () {
        const tzId = $('#tz_id').val()
        const $block = $('.curr_user')
        const $btn = $(this)
        const dealId = $('#deal_id').val()

        let dateLeader = $('#date-start-leader').val()
        let daysLeader = $('#days-leader').val()
        let leaderId = $('#leader-id').val()

        if (!dateLeader || !daysLeader) {
            showErrorMessage("Заполните ориентировочную дату начала и кол-во рабочий дней!")

            window.scrollTo(0, 0)
        }else {
            $btn.find('i').removeClass().addClass('fa-solid fa-arrows-rotate spinner-animation')
            $btn.addClass('disable')
            $('.not_approve_tz').addClass('disable')

            $.ajax({
                method: 'POST',
                data: {
                    tz_id: tzId,
                    deal_id: dealId,
                    date_leader: dateLeader,
                    days_leader: daysLeader,
                    leader_id: leaderId
                },
                url: '/ulab/requirement/confirmTzApproveAjax',
                dataType: 'json',
            }).always( function (data) {
                $block.find('.icon').addClass('text-green').find('i').removeClass().addClass('fa-regular fa-circle-check').attr('title', 'ТЗ потверждено')
                $btn.find('i').removeClass().addClass('fa-regular fa-circle-check')

                location.reload()
            })
        }
    })

    // отправить и одобрить тз
    $body.on('click', '.sent_approve_tz', function () {
        const tzId = $('#tz_id').val()
        const delaId = $('#deal_id').val()
        const $headBlock = $('.head-user-block')
        const $block = $('.curr_user')
        const $btn = $(this)

        $btn.find('i').removeClass().addClass('fa-solid fa-arrows-rotate spinner-animation')
        $btn.addClass('disable')
        $('.not_approve_tz').addClass('disable')

        $.ajax({
            method: 'POST',
            data: {
                tz_id: tzId,
                deal_id: delaId,
            },
            url: '/ulab/requirement/confirmTzSentApproveAjax',
            dataType: 'json',
        }).always( function (data) {
            $headBlock.find('i').removeClass().addClass('fa-solid fa-hourglass-half').attr('title', 'Ожидание проверки')
            $block.find('.icon').addClass('text-green').find('i').removeClass().addClass('fa-regular fa-circle-check').attr('title', 'ТЗ потверждено')
            $btn.find('i').removeClass().addClass('fa-regular fa-circle-check')
        })
    })

    // не одобрить тз
    $body.on('click', '.not_approve_tz_btn', function () {
        const tzId = $('#tz_id').val()
        const $block = $('.curr_user')
        const $btn = $(this)
        const desc = $('#desc_return').val()

        $btn.find('i').removeClass().addClass('fa-solid fa-arrows-rotate spinner-animation')
        $('.not_approve_tz').addClass('disable')
        $('.approve_tz').addClass('disable')

        $.ajax({
            method: 'POST',
            data: {
                tz_id: tzId,
                desc: desc
            },
            url: '/ulab/requirement/confirmTzNotApproveAjax',
            dataType: 'json',
        }).always( function (data) {
            $block.find('.icon').addClass('text-red').find('i').removeClass().addClass('fa-regular fa-circle-xmark')
            $btn.find('i').removeClass().addClass('fa-regular fa-circle-xmark')
            $.magnificPopup.close()
            location.reload()
        })
    })
    //замена инпута тип окончания срока
    $body.on('change', '.type_of_day', function () {
        let type = $(this).val(),
            inputDTT = $body.find('.day-to-test')

        if (type == 'custom') {
            inputDTT.val('')
            inputDTT.removeClass('number-only')
            inputDTT.prop('type','date')
        } else {
            inputDTT.removeClass('number-only')
            inputDTT.addClass('number-only')
            inputDTT.prop('type','number')
            inputDTT.val(20)
        }
    })


    $body.on('submit', '#add-comment-modal-form', function () {
        let $form = $(this)
        let ugtpId = $form.find('.ugtp_id').val()
        let formData = $form.serialize()

        $.ajax({
            method: 'POST',
            url: '/ulab/requirement/setCommentGtpAjax/',
            data: {
                ugtp_id: ugtpId,
                form: formData
            },
            success: function (data) {

            },
            complete: function(data) {
                $form.find('textarea').text('')
                $form.find('.ugtp_id').val('')

                $.magnificPopup.close()

                journalDataTable.ajax.reload()
                journalDataTable.draw()
            }
        })

        return false
    })

    $body.on('change', '#group-type', function () {
        const tzId = $('#tz_id').val()
        let group_type = $(this).val()

        console.log(tzId)
        console.log(group_type)

        $.ajax({
            url: "/ulab/requirement/updateGroupType/",
            data: {
                "tz_id": tzId,
                "group_type": group_type,
            },
            dataType: "json",
            method: "POST",
            success: function (json) { }
        })
    })

    $body.on('click', '.act-details-control', function () {
        console.log($(this))
    })

    // Фильтр по лабораториям хранится отдельно для каждого ТЗ: раньше ключ был общим, и выбор в одном ТЗ
    // подставлялся во все остальные ТЗ в этом браузере.
    const labFilterKey = function () { return 'filters:filter-lab:tz:' + ($('#tz_id').val() || dealId); };
    $('#filter-lab').each(function () {
        const key = labFilterKey();
        const saved = localStorage.getItem(key);

        if (saved) {
            const values = JSON.parse(saved);
            $(this).val(values).trigger('change'); // важно для select2
            journalDataTable.ajax.reload()
            journalDataTable.draw()
        }
    });

    // 3) Сохранение при изменении
    $('#filter-lab').on('change', function () {
        const key = labFilterKey();
        const values = $(this).val() || [];
        localStorage.setItem(key, JSON.stringify(values));
    });
})


/**
 *
 * @param methodList
 * @param conditionList
 * @param gostNumber
 * @param defaultMethod
 * @param defaultTu
 * @param dealTypeId
 * @returns {string}
 */
function getHtmlMethod(methodList, conditionList, gostNumber = 0, defaultMethod = 0, defaultTu = 0, dealTypeId = '', userGroups = []) {
    let optionMethod = getHtmlOptionsMethod(methodList, defaultMethod)
    let optionCondition = getHtmlOptionsTu(conditionList, defaultTu)
    let priceReadonly = ''

    if ( dealTypeId === 'COMPLEX' ) {
        priceReadonly = ''
    }

    if ( dealTypeId === 'SALE' && !userGroups.includes('23') ) {
        priceReadonly = 'readonly'
    }


    return `<div class="row justify-content-between method-block mb-2" data-gost_number="${gostNumber}">
                <div class="col-4">
                    <div class="input-group">
                        <select class="form-control select2 method-select" name="form[${gostNumber}][new_method_id]" required>
                            <option value=""></option>
                            ${optionMethod}
                        </select>
                        <a class="btn btn-outline-secondary method-link disabled" target="_blank" title="Перейти в методику" href="">
                            <i class="fa-solid fa-right-to-bracket"></i>
                        </a>
                    </div>
                </div>
                <div class="col-4">
                    <div class="input-group">
                        <select class="form-control select2 tu-select" name="form[${gostNumber}][tech_condition_id]">
                            <option value="">--</option>
                            ${optionCondition}
                        </select>
                        <a class="btn btn-outline-secondary tu-link disabled" target="_blank" title="Перейти в ТУ" href="">
                            <i class="fa-solid fa-right-to-bracket"></i>
                        </a>
                    </div>
                </div>
                <div class="col-2">
                    <input type="hidden" name="form[${gostNumber}][assigned_id][]" value="">
                    <select class="form-control user-select select2" name="form[${gostNumber}][assigned_id][]" multiple data-placeholder="Исполнители">
                    </select>
                </div>
                <div class="col">
                    <div class="input-group">
                        <input class="form-control price-input" name="form[${gostNumber}][price]" type="number" min="0" step="0.01" value="0" ${priceReadonly}>
                        <span class="input-group-text">₽</span>
                    </div>
                </div>
                <div class="col-auto">
                    <button
                            class="btn btn-danger mt-0 del-new-method btn-square float-end"
                            type="button"
                    >
                        <i class="fa-solid fa-minus icon-fix"></i>
                    </button>
                </div>
            </div>`
}


/**
 *
 * @param conditionList
 * @param defaultTu
 * @returns {string}
 */
function getHtmlOptionsTu(conditionList, defaultTu = 0) {
    let optionCondition = '<option value="">--/--</option>'

    $.each(conditionList, function (i, item) {
        let selected = ``

        if ( item.id == defaultTu ) {
            selected = 'selected'
        }

        optionCondition += `<option value="${item.id}" ${selected}>${item.view_name}</option>`
    })

    return optionCondition
}


/**
 *
 * @param methodList
 * @param defaultMethod
 * @returns {string}
 */
function getHtmlOptionsMethod(methodList, defaultMethod = 0) {
    let optionMethod = ''

    $.each(methodList, function (i, item) {

        let dataColor = ''
        let selected = ``

        if ( item.is_actual == 0 ) {
            dataColor = `data-color="#F00"`
        } else if ( item.in_field == 0 ) {
            dataColor = `data-color="#060060"`
        } else if ( item.is_confirm == 0 ) {
            dataColor = `data-color="#dfdf11"`
        }

        if ( item.id == defaultMethod ) {
            selected = 'selected'
        }

        optionMethod += `<option value="${item.id}" ${dataColor} ${selected}>${item.view_gost}</option>`
    })

    return optionMethod
}


/**
 *
 * @param list
 * @param id
 * @returns {string}
 */
function getHtmlOptions(list, id = 0) {
    let optionMethod = ''

    $.each(list, function (i, item) {
        let selected = ``

        if ( item.id == id ) {
            selected = 'selected'
        }

        optionMethod += `<option value="${item.id}" ${selected}>${item.name}</option>`
    })

    return optionMethod
}


function getAssignedIdList(value) {
    const rawValues = Array.isArray(value) ? value : [value]
    const result = []

    rawValues.forEach(function (item) {
        String(item ?? '')
            .split(',')
            .map(function (part) {
                return part.trim()
            })
            .filter(function (part) {
                return part !== '' && /^\d+$/.test(part)
            })
            .forEach(function (part) {
                const id = String(parseInt(part, 10))
                if (!result.includes(id)) {
                    result.push(id)
                }
            })
    })

    return result
}

/**
 *
 * @param methodId
 * @param defaultUserId
 * @returns {string}
 */
function getHtmlOptionAssignedByMethod(methodId, defaultUserId = 0) {
    let htmlOption = ''
    const defaultUserIds = getAssignedIdList(defaultUserId)

    $.ajax({
        method: 'POST',
        async: false,
        data: {
            id: methodId
        },
        url: '/ulab/requirement/getMethodDataAjax',
        dataType: 'json',
        success: function (data) {

            $.each(data.assigned, function (i, item) {
                const selected = defaultUserIds.includes(String(item.user_id)) ? 'selected' : ''
                htmlOption += `<option value="${item.user_id}" ${selected}>${item.short_name}</option>`
            })
        }
    })

    return htmlOption
}


/**
 * @param gostList
 * @param defaultId
 * @returns {string}
 */
function getHtmlOptionGost(gostList, defaultId) {
    let option = ''

    $.each(gostList, function (i, item) {
        let selected = ``

        if ( item.id == defaultId ) {
            selected = 'selected'
        }

        option += `<option value="${item.id}" ${selected}>${item.reg_doc}</option>`
    })

    return option
}


function createChild(row) {
    // row — исходный объект данных
    let rowData = row.data()

    let probeId = []
    const dealId = rowData.deal_id
    const $spanMethodCount = $('body').find(`.count_methods_probe_${rowData.id}`)
    probeId.push(rowData.id)

    // Таблица, которую мы преобразуем в DataTable
    let table = $('<table class="table table-striped journal text-start table-hover table-sm" />')
    table.attr('data-probe-id', rowData.id)

    let thead = `
        <thead>
            <tr class="table-light">
                <th scope="col" style="width: 2%">№</th>
                <th scope="col" style="width: 61%">Методика испытаний</th>
                <th scope="col" style="width: 2%"></th>
                <th scope="col" style="width: 16%">Нормативная документация</th>
                <th scope="col" style="width: 9%">Исполнитель</th>
                <th scope="col" style="width: 10%">Цена</th>
                <th scope="col" style="width: 3%"></th>
            </tr>
        </thead>
    `

    table.append(thead)

    // Отобразить дочернюю строку
    row.child(table).show()

    let journal = table.DataTable({
        destroy : true,
        ordering: false,
        serverSide: false,
        rowReorder: true,
        initialValue:true,
        dom: 't<"bottom"lip>',
        bAutoWidth: false,
        autoWidth: false,
        responsive: true,
        pageLength: -1,
        ajax: {
            type : 'POST',
            data: function ( d ) {
                d.length = -1; d.start = 0;
                d.deal_id = dealId
                d.probe_id = probeId
            },
            url : '/ulab/requirement/getMethodJournalAjax/',
            dataSrc: function (json) {
                const merged = window.RequirementDraft
                    ? window.RequirementDraft.mergeMethodRows(rowData.id, json.data || [])
                    : (json.data || []);
                return testSortMethodRows(merged, rowData); // только для ТЗ 20763, см. TEST_ORDER_*
            }
        },
        columns: [
            {
                data: null,
                orderable: false,
                className: 'text-center grabable',
                render: function (data, type, item, meta) {
                    // учитывает пагинацию
                    return meta.row + meta.settings._iDisplayStart + 1;
                }
            },
            {
                data: 'method_view_name',
                orderable: false,
                width: '30%',
                className: 'method_view_name edit-cell cursor-pointer',
                render: function (data, type, item) {
                    if ( item.is_actual == 0 ) {
                        return `<div class="text-danger is-invalid">${item.method_view_name}</div>
                                <div class="invalid-feedback">
                                    <i>Методика не актуальна</i>
                                </div>`
                    } else if ( item.in_field == 0 && item.is_extended_field == 0 ) {
                        return `<div class="text-dark-blue is-invalid">${item.method_view_name}</div>
                                <div class="text-dark-blue invalid-feedback">
                                    <i>Методика не в области аккредитации</i>
                                </div>`
                    } else if ( item.is_confirm == 0 ) {
                        return `<div class="text-yellow is-invalid">${item.method_view_name}</div>
                                <div class="text-yellow invalid-feedback">
                                    <i>Методика не проверена</i>
                                </div>`
                    }

                    return `${item.method_view_name}`
                }
            },
            {
                data: 'comment',
                orderable: false,
                className: 'text-center',
                render: function (data, type, item) {
                    if ( item.comment !== '' && item.comment !== null && item.comment !== undefined ) {
                        return `<a href="#" class="cursor-pointer add_comment_modal_form"><i class="fa-regular fa-message-dots icon-big" style="color: #22c55e;"></i></a>`
                    }

                    return `<a href="#" class="cursor-pointer add_comment_modal_form"><i class="text-black fa-regular fa-message-pen icon-big"></i></a>`
                }
            },
            {
                data: 'nd_list',
                orderable: false,
                width: '50%',
                className: 'tu_view_name cursor-pointer', // без edit-cell
                render: function (data, type, item) {
                    const list = Array.isArray(item.nd_list) ? item.nd_list : [];

                    const ndHtml = list.length
                        ? list.map(nd => `
          <div class="nd-row d-flex align-items-start gap-2 mb-1" data-nd_id="${nd.id}">
            <div class="flex-grow-1">${nd.view_name}</div>
            <button type="button"
                    class="btn btn-sm btn-outline-danger remove-nd"
                    data-journal_row_id="${item.id}"
                    data-nd_id="${nd.id}">
              <i class="fa-solid fa-xmark"></i>
            </button>
          </div>
        `).join('')
                        : `<div class="text-muted">—</div>`;

                    return `
      <div class="nd-cell" data-journal_row_id="${item.id}">
        <div class="nd-list">${ndHtml}</div>

        <div class="nd-actions mt-1">
          <button type="button"
                  class="btn btn-sm btn-outline-primary add-nd"
                  data-journal_row_id="${item.id}">
            <i class="fa-solid fa-plus"></i>
          </button>
        </div>
      </div>
    `;
                }
            },
            {
                data: 'assigned_name',
                orderable: false,
                className: 'assigned_name edit-cell cursor-pointer'

            },
            {
                data: 'price',
                width: "111px",
                orderable: false,
                className: 'price edit-cell cursor-pointer'
            },
            {
                data: 'edit',
                orderable: false,
                className: 'text-end',
                render: function (data, type, item) {
                    return `
                        <button type="button" class="btn btn-danger btn-sm btn-square-sm delete-method" data-gtp_id="${item.id}">
                            <i class="fa-solid fa-xmark"></i>
                        </button>`
                }
            },
        ],
        language: dataTablesSettings.language,
    })

    $(document).on('click', '.add-nd', function (e) {
        e.preventDefault();
        e.stopPropagation();

        const gtpId = $(this).data('journal_row_id');
        const $cell = $(this).closest('td.tu_view_name');

        // если уже добавляем (чтобы не плодить селекты)
        if ($cell.find('select.nd-select').length) return;

        // новая "строка" с селектом
        const html = `
    <div class="nd-new-row d-flex align-items-start gap-2 mb-1">
      <select class="form-control select2 hud nd-select" style="width: 500px">
        ${getHtmlOptionsTu(conditionList, null)}
      </select>

      <button type="button" class="btn btn-sm btn-outline-secondary cancel-add-nd">
        <i class="fa-solid fa-xmark"></i>
      </button>
    </div>
  `;

        $cell.find('.nd-list').append(html);

        const $select = $cell.find('select.nd-select').last();

        // init select2 (как у вас было)
        $select.select2({
            theme: 'bootstrap-5',
            templateResult: formatState,
            templateSelection: formatState,
            dropdownCssClass: 'hud-dropdown'
        });

        // сохраним gtpId прямо на select
        $select.data('journal_row_id', gtpId);

        // можно скрыть плюс пока выбирают
        $cell.find('.add-nd').addClass('disabled');
    });

    $(document).on('click', '.cancel-add-nd', function (e) {
        e.preventDefault();
        e.stopPropagation();

        const $cell = $(this).closest('td.tu_view_name');
        $(this).closest('.nd-new-row').remove();
        $cell.find('.add-nd').removeClass('disabled');
    });

    $(document).on('change', 'select.nd-select', function (e) {
        const gtpId = $(this).data('journal_row_id');
        const ndId = $(this).val();

        const tzId = $('#tz_id').val();

        $.post('/ulab/requirement/addNdToJournalRowAjax/', {
            tz_id: tzId,
            journal_row_id: gtpId,
            nd_id: ndId
        })
            .done(function (resp) {
                journal.ajax.reload(null, false);
            })
            .fail(function (xhr) {
                journal.ajax.reload(null, false);
            });
    });

    $(document).on('click', '.remove-nd', function (e) {
        e.preventDefault();
        e.stopPropagation();
        const gtpId = $(this).data('journal_row_id');
        const ndId = $(this).data('nd_id');

        const tzId = $('#tz_id').val();
        console.log(gtpId, ndId, tzId)
        $.post('/ulab/requirement/removeNdFromJournalRowAjax/', {
            tz_id: tzId,
            journal_row_id: gtpId,
            nd_id: ndId
        })
            .done(function () {
                journal.ajax.reload(null, false);
            })
            .fail(function (xhr) {
                journal.ajax.reload(null, false);
            });
    });

    // Инициализация поиска для каждой колонки
    table.find('.search').each(function (index) {
        $(this).on('keyup', function () {
            journal.column(index + 1).search($(this).val()).draw()
        })
    })

    // двигаем строки
    journal.on('row-reordered', function (e, diff, edit) {
        let dataList = []
        $.each(edit.nodes, function (i, item) {
            let data = journal.row(item).data()
            data.newPosition = diff[i].newPosition

            dataList.push(data)
        })

        if ( dataList.length > 0 ) {
            $.ajax({
                url: "/ulab/requirement/changeGostNumberAjax",
                data: {
                    "data": dataList,
                },
                dataType: "text",
                method: "POST",
                success: function (json) {
                    journal.ajax.reload()
                    journal.draw()
                }
            })
        }
    })


    // удалить методику
    journal.on('click', '.delete-method', function () {
        if ( confirm("Подтвердите удаление методики.\nВнимание, методика, у которой есть результат испытания, не удалится.") ) {
            const id = $(this).data('gtp_id')
            const tzId = $('#tz_id').val()

            $.ajax({
                url: "/ulab/requirement/deleteMethodAjax/",
                data: {
                    "id": id,
                    "tz_id": tzId,
                },
                dataType: "json",
                method: "POST",
                success: function (json) {
                    if ( json.success ) {
                        $spanMethodCount.text(--rowData.count_methods)

                        $strTotal.text(json.data.price_discount + ' руб.')
                        $strTotalDns.text(round(parseFloat(json.data.price_discount) * dnsMulti, 2))
                        $inputTotal.val(json.data.price)
                        $inputDiscount.val(json.data.price_discount)

                        // Навешиваем разовый обработчик
                        journal.one('xhr', function () {
                            refreshMethodFilterAfterProbeDelete();
                        });

                        journal.ajax.reload()
                        journal.draw()
                    } else {
                        alert(`При удалении возникла ошибка: ${json.error}`)
                    }
                }
            })
        }
    })


    journal.on('click', '.add_comment_modal_form', function (e) {
        e.preventDefault();

        let $form = $('#add-comment-modal-form');
        let row = journal.row($(this).closest('tr')).data();

        // очищаем корректно
        $form.find('textarea[name="form[comment]"]').val('');
        $form.find('input[name="form[sequence]"]').val('');

        // обязательно ставим id текущей строки
        $form.find('.ugtp_id').val(row.id);

        $.ajax({
            url: "/ulab/requirement/getCommentGtpAjax/",
            data: { ugtp_id: row.id },
            dataType: "json",
            method: "POST",
            success: function (json) {
                // заполняем ТОЛЬКО нужные поля, а не все input’ы
                $form.find('input[name="form[sequence]"]').val(json?.[0]?.sequence ?? '');
                $form.find('textarea[name="form[comment]"]').val(json?.[0]?.comment ?? '');

                $.magnificPopup.open({
                    items: { src: '#add-comment-modal-form', type: 'inline' },
                    closeBtnInside: true,
                    fixedContentPos: false,
                    closeOnBgClick: false,
                    midClick: true
                });
            }
        });
    });


    // редактируем ячейку
    journal.on('click', 'td.edit-cell', function (e) {

        const $thisCell = $(this)
        const userGroups = JSON.parse($('#user_groups').val())
        let data = journal.row($thisCell.closest('tr')).data()

        let textConfirmTz = $('.confirmed-tz')

        if ( $thisCell.hasClass('assigned_name') ) {
            $thisCell.html(`<select class="form-control select2 assigned-select" multiple data-placeholder="Исполнители">` + getHtmlOptionAssignedByMethod(data.new_method_id, data.assigned_id) + `</select>`)
        } else if ( $thisCell.hasClass('tu_view_name') ) {
            $thisCell.html(`<select class="form-control select2 hud" style="width: 500px">` + getHtmlOptionsTu(conditionList, data.tech_condition_id) + `</select>`)
        } else if ( $thisCell.hasClass('method_view_name') && (userGroups.includes('23') || textConfirmTz.length === 0)) {
            $thisCell.html(`<select class="form-control select2">` + getHtmlOptionsMethod(methodList, data.new_method_id) + `</select>`)
        } else if ( $thisCell.hasClass('price') && userGroups.includes('23') ) {
            $thisCell.html($(`<input type="number" class="form-control" style="min-width: 160px" value="${data.price}">`))
        } else {
            return false
        }

        $thisCell.removeClass('edit-cell')

        $('#save').addClass('disabled')

        $thisCell.addClass('save-cell')

        $thisCell.find('.select2').select2({
            theme: 'bootstrap-5',
            templateResult: formatState,
            templateSelection: formatState,
        })

        if ($thisCell.find('.select2.assigned-select').length > 0) {
            $thisCell.find('.select2.assigned-select').select2({
                theme: 'bootstrap-5',
                width: '100%',
                closeOnSelect: true,
                templateResult: formatState,
                templateSelection: formatState
            })
        }

        if ($thisCell.find('.select2.hud').length > 0) {
            $thisCell.find('.select2.hud').select2({
                theme: 'bootstrap-5',
                templateResult: formatState,
                templateSelection: formatState,
                dropdownCssClass: 'hud-dropdown'
            })
        }
    })


    // Сохраняем исполнителей после закрытия выпадающего списка.
    // Если нужен ещё один исполнитель, пользователь повторно открывает поле и выбирает его.
    journal.on('select2:close', 'td.save-cell .assigned-select', function () {
        const $thisCell = $(this).closest('td')
        const $thisRow = $(this).closest('tr')
        const tzId = $('#tz_id').val()
        const val = $(this).val() || []
        const data = journal.row($thisRow).data()

        $.ajax({
            url: "/ulab/requirement/updateMethodAjax/",
            data: {
                "id": data.id,
                "tz_id": tzId,
                "val": val,
                "lastVal": data.assigned_id,
                "field": 'assigned',
            },
            dataType: "json",
            method: "POST",
            success: function (json) {
                // if (json.success) {
                journal.ajax.reload()
                journal.draw()

                $strTotal.text(json.data.price_discount + ' руб.')
                $strTotalDns.text(round(parseFloat(json.data.price_discount) * dnsMulti, 2))
                $inputTotal.val(json.data.price)
                $inputDiscount.val(json.data.price_discount)

                $('#save').removeClass('disabled')
                // } else {
                //     alert(`При обновлении возникла ошибка: ${json.error}`)
                // }
            }
        })
    })


    // сохраняем изменения в ячейке
    journal.on('change', 'td.save-cell select, td.save-cell input', function () {
        if ($(this).is('[multiple]')) {
            return
        }

        const tzId = $('#tz_id').val()
        let $thisCell = $(this).closest('td')
        let $thisRow = $(this).closest('tr')
        let val = $(this).val()
        let data = journal.row($thisRow.closest('tr')).data()
        let cellName = ''
        let lastVal = ''

        if ( $thisCell.hasClass('assigned_name') ) {
            cellName = 'assigned'
            lastVal = data.assigned_id
        } else if ( $thisCell.hasClass('tu_view_name') ) {
            cellName = 'tu'
            lastVal = data.tech_condition_id
        } else if ( $thisCell.hasClass('method_view_name') ) {
            cellName = 'method'
            lastVal = data.new_method_id
        } else if ( $thisCell.hasClass('price') ) {
            cellName = 'price'
            lastVal = data.price
        } else {
            return false
        }

        $.ajax({
            url: "/ulab/requirement/updateMethodAjax/",
            data: {
                "id": data.id,
                "tz_id": tzId,
                "val": val,
                "lastVal": lastVal,
                "field": cellName,
            },
            dataType: "json",
            method: "POST",
            success: function (json) {
                if ( json.success ) {
                    journal.ajax.reload()
                    journal.draw()

                    $strTotal.text(json.data.price_discount + ' руб.')
                    $strTotalDns.text(round(parseFloat(json.data.price_discount) * dnsMulti, 2))
                    $inputTotal.val(json.data.price)
                    $inputDiscount.val(json.data.price_discount)

                    $('#save').removeClass('disabled')
                } else {
                    alert(`При обновлении возникла ошибка: ${json.error}`)
                }
            }
        })

    })
}


/**
 * Черновой режим редактирования ТЗ.
 * Все изменения структуры пробы/методик накапливаются в браузере и передаются
 * одним запросом только после нажатия основной кнопки «Сохранить».
 * Требует клиентский режим DataTables и вызовы mergeProbeRows/mergeMethodRows
 * в dataSrc обеих таблиц (изменения внесены в этом файле ниже в соответствующих местах).
 */
(function (window, document, $) {
    'use strict';
    if (!$) return;

    const DRAFT = window.RequirementDraft = {
        operations: [],
        baseProbeRows: [],
        // Кэш всех встреченных строк используется для нумерации черновиков даже
        // если пользователь сейчас смотрит отфильтрованный список материалов.
        knownProbeRows: new Map(),
        baseMethodRows: Object.create(null),
        methodList: [],
        conditionList: [],
        nextProbeId: -1,
        pickedMaterialId: '',
        nextGtpId: -100000,
        busy: false,
        allowSubmitOnce: false,
        saving: false,
        initialized: false,
        basePrice: null,
        priceDelta: 0,

        mergeProbeRows: function (rows) {
            const incoming = (Array.isArray(rows) ? rows : []).map(clone);
            incoming.forEach(row => this.knownProbeRows.set(String(row.id), clone(row)));
            // baseProbeRows остаётся набором текущего ответа сервера для отображения
            // с учётом фильтров; knownProbeRows хранит встреченные строки для нумерации.
            this.baseProbeRows = incoming;
            return this.getEffectiveProbeRows();
        },

        mergeMethodRows: function (probeId, rows) {
            const key = String(probeId);
            if (Number(probeId) > 0) {
                this.baseMethodRows[key] = (Array.isArray(rows) ? rows : []).map(clone);
            }
            return this.getEffectiveMethodRows(probeId, rows);
        },

        getEffectiveProbeRows: function (ignoreDisplayFilter) {
            const byId = new Map();
            const sourceRows = this.knownProbeRows.size
                ? Array.from(this.knownProbeRows.values())
                : this.baseProbeRows;
            const displayedServerIds = new Set(this.baseProbeRows.map(row => String(row.id)));
            sourceRows.forEach(row => byId.set(String(row.id), clone(row)));

            this.operations.forEach(op => {
                if (op.type === 'add_material') {
                    (op.rows || []).forEach(row => byId.set(String(row.id), clone(row)));
                } else if (op.type === 'add_probes') {
                    (op.groups || []).forEach(group => (group.rows || []).forEach(row => byId.set(String(row.id), clone(row))));
                } else if (op.type === 'copy_probe') {
                    // Повторяем клиентом ту же вставку, что и сервер: копия сразу после
                    // исходной/предыдущей копии, а номера последующих проб сдвигаются.
                    const afterId = String(op.after_probe_id != null ? op.after_probe_id : op.source_probe_id);
                    const anchor = byId.get(afterId) || byId.get(String(op.source_probe_id));
                    const copiedRow = clone(op.row);
                    if (anchor) {
                        const materialNumber = Number(anchor.material_number || copiedRow.material_number || 1);
                        const insertProbeNumber = Number(anchor.probe_number || 0) + 1;
                        byId.forEach(function (existingRow, existingId) {
                            if (String(existingId) === afterId) return;
                            if (String(existingRow.material_id) === String(anchor.material_id)
                                && Number(existingRow.material_number || 0) === materialNumber
                                && Number(existingRow.probe_number || 0) >= insertProbeNumber) {
                                existingRow.probe_number = Number(existingRow.probe_number || 0) + 1;
                                if (existingRow.probe_rank != null) existingRow.probe_rank = Number(existingRow.probe_rank) + 1;
                            }
                        });
                        copiedRow.material_number = materialNumber;
                        copiedRow.probe_number = insertProbeNumber;
                    }
                    byId.set(String(op.temp_probe_id != null ? op.temp_probe_id : copiedRow.id), copiedRow);
                }
            });

            const deleted = new Set();
            const countDelta = Object.create(null);
            this.operations.forEach(op => {
                if (op.type === 'delete_probes') (op.probe_ids || []).forEach(id => deleted.add(String(id)));
                if (op.type === 'delete_method_row' && op.probe_id != null) {
                    countDelta[String(op.probe_id)] = (countDelta[String(op.probe_id)] || 0) - 1;
                }
                if (op.type === 'add_methods') {
                    (op.probe_ids || []).forEach(id => countDelta[String(id)] = (countDelta[String(id)] || 0) + (op.methods || []).length);
                }
                if (op.type === 'delete_methods') {
                    Object.keys(op.counts || {}).forEach(id => countDelta[String(id)] = (countDelta[String(id)] || 0) - Number(op.counts[id] || 0));
                }
            });

            // Подписи «Не присвоен шифр #N» / «Черновик #N» должны идти подряд с единицы:
            // после удаления пробы номера следующих сдвигаются, после копирования — тоже.
            const deletedRanks = [];
            deleted.forEach(delId => {
                const dr = byId.get(delId);
                if (dr && Number(dr.probe_rank) > 0) deletedRanks.push(dr);
            });
            const draftOrder = Array.from(byId.keys())
                .filter(id => Number(id) < 0 && !deleted.has(id))
                .sort((a, b) => Math.abs(Number(a)) - Math.abs(Number(b)));
            byId.forEach((row, id) => {
                if (deleted.has(id)) return;
                if (Number(id) < 0) {
                    row.cipher = 'Черновик #' + (draftOrder.indexOf(id) + 1);
                } else if (Number(row.probe_rank) > 0 && /^Не присвоен шифр/.test(String(row.cipher || ''))) {
                    const removedBefore = deletedRanks.filter(dr =>
                        String(dr.material_id) === String(row.material_id)
                        && Number(dr.material_number || 0) === Number(row.material_number || 0)
                        && Number(dr.probe_rank) < Number(row.probe_rank)).length;
                    row.cipher = 'Не присвоен шифр #' + (Number(row.probe_rank) - removedBefore);
                }
            });

            const filterMaterial = String($('#filter-material').val() || '');
            const out = [];
            byId.forEach((row, id) => {
                if (deleted.has(id)) return;
                this.operations.forEach(op => {
                    if (op.type === 'edit_material' && String(row.material_id) === String(op.old_material_id)) {
                        row.material_id = Number(op.new_material_id);
                        row.material_name = op.new_material_name || row.material_name;
                        row.__draft = true;
                    }
                    if ((op.type === 'edit_probe' || op.type === 'update_probe') && String(op.probe_id) === String(id)) {
                        Object.keys(op.fields || {}).forEach(key => { row[key] = op.fields[key]; });
                        row.__draft = true;
                    }
                    if (op.type === 'edit_group' && (op.probe_ids || []).some(probeId => String(probeId) === String(id))) {
                        Object.keys(op.fields || {}).forEach(key => { row[key] = op.fields[key]; });
                        row.__draft = true;
                    }
                });
                if (!ignoreDisplayFilter && Number(id) > 0 && !displayedServerIds.has(String(id))) return;
                if (!ignoreDisplayFilter && filterMaterial && String(row.material_id) !== filterMaterial) return;
                if (!ignoreDisplayFilter && !matchProbeListFilters(row)) return;
                if (!ignoreDisplayFilter && Number(id) < 0) {
                    // Локальная проба не может удовлетворять фильтру лаборатории,
                    // пока к ней не назначены методики; фильтр группы проверяем явно.
                    const selectedLabs = $('#filter-lab').val() || [];
                    if (selectedLabs.length) return;
                    const selectedGroup = String($('#filter-group').val() || '');
                    if (selectedGroup && String(row.group || 0) !== selectedGroup) return;
                }
                const delta = countDelta[id] || 0;
                row.count_methods = Math.max(0, Number(row.count_methods || 0) + delta);
                out.push(row);
            });
            return ignoreDisplayFilter ? out : testSplitProbeRows(out);
        },

        getEffectiveMethodRows: function (probeId, providedBase) {
            const probeKey = String(probeId);
            let base;
            if (Number(probeId) > 0) {
                base = Array.isArray(providedBase) ? providedBase.map(clone) : (this.baseMethodRows[probeKey] || []).map(clone);
            } else {
                const copyOp = this.operations.find(op => op.type === 'copy_probe' && String(op.temp_probe_id) === probeKey);
                base = copyOp ? (copyOp.method_snapshot || []).map(clone) : (Array.isArray(providedBase) ? providedBase.map(clone) : []);
            }

            let rows = base;
            this.operations.forEach(op => {
                if (op.type === 'add_methods' && (op.probe_ids || []).some(id => String(id) === probeKey)) {
                    const ids = (op.temp_gtp_ids || {})[probeKey] || [];
                    (op.methods || []).forEach((method, index) => {
                        const methodId = Number(method.new_method_id || method.id || 0);
                        const info = this.methodList.find(item => Number(item.id) === methodId) || {};
                        const condId = Number(method.tech_condition_id || 0);
                        const cond = this.conditionList.find(item => Number(item.id) === condId) || {};
                        const assigned = cleanIds(method.assigned_id || []);
                        rows.push({
                            id: ids[index] != null ? ids[index] : this.nextGtpId--,
                            material_to_request_id: Number(probeId),
                            method_id: methodId,
                            new_method_id: methodId,
                            method_view_name: methodLabel(info),
                            method_name: info.name || info.view_gost || methodLabel(info),
                            price: Number(method.price || 0),
                            assigned_id: assigned.join(','),
                            assigned_name: assignedNames(info, assigned),
                            tech_condition_id: condId,
                            conditions_id: condId,
                            nd_list: condId ? [{ id: condId, view_name: conditionLabel(cond) }] : [],
                            comment: '',
                            is_actual: info.is_actual == null ? 1 : info.is_actual,
                            in_field: info.in_field == null ? 1 : info.in_field,
                            is_extended_field: info.is_extended_field == null ? 0 : info.is_extended_field,
                            is_confirm: info.is_confirm == null ? 1 : info.is_confirm,
                            gost_number: rows.length + 1,
                            __draft: true
                        });
                    });
                } else if (op.type === 'replace_method' && (op.probe_ids || []).some(id => String(id) === probeKey)) {
                    rows.forEach(row => {
                        if (Number(row.new_method_id) !== Number(op.old_method_id)) return;
                        const method = op.method || {};
                        const info = this.methodList.find(item => Number(item.id) === Number(method.id)) || {};
                        const condId = Number(method.tech_condition_id || 0);
                        const cond = this.conditionList.find(item => Number(item.id) === condId) || {};
                        const assigned = cleanIds(method.assigned_id || []);
                        row.method_id = row.new_method_id = Number(method.id);
                        row.method_view_name = methodLabel(info);
                        row.method_name = info.name || info.view_gost || methodLabel(info);
                        row.price = Number(method.price || 0);
                        row.assigned_id = assigned.join(',');
                        row.assigned_name = assignedNames(info, assigned);
                        row.tech_condition_id = row.conditions_id = condId;
                        row.nd_list = condId ? [{ id: condId, view_name: conditionLabel(cond) }] : [];
                        row.__draft = true;
                    });
                } else if (op.type === 'delete_methods' && (op.probe_ids || []).some(id => String(id) === probeKey)) {
                    rows = rows.filter(row => Number(row.new_method_id) !== Number(op.method_id));
                } else if (op.type === 'delete_method_row') {
                    rows = rows.filter(row => String(row.id) !== String(op.gtp_id));
                } else if (op.type === 'update_method' && String(op.probe_id) === probeKey) {
                    rows.forEach(row => {
                        if (String(row.id) !== String(op.gtp_id)) return;
                        const value = op.value;
                        if (op.field === 'method') {
                            const methodId = Number(value || 0);
                            const info = this.methodList.find(item => Number(item.id) === methodId) || {};
                            row.method_id = row.new_method_id = methodId;
                            row.method_view_name = methodLabel(info);
                            row.method_name = info.name || info.view_gost || methodLabel(info);
                            row.price = Number(op.new_price != null ? op.new_price : (info.price || row.price || 0));
                            row.assigned_id = '';
                            row.assigned_name = 'Не назначен';
                        } else if (op.field === 'assigned') {
                            const assigned = cleanIds(value || []);
                            const info = this.methodList.find(item => Number(item.id) === Number(row.new_method_id)) || {};
                            row.assigned_id = assigned.join(',');
                            row.assigned_name = assignedNames(info, assigned);
                        } else if (op.field === 'price') {
                            row.price = Number(value || 0);
                        } else if (op.field === 'tu') {
                            const condId = Number(value || 0);
                            const cond = this.conditionList.find(item => Number(item.id) === condId) || {};
                            row.tech_condition_id = row.conditions_id = condId;
                            row.nd_list = condId ? [{ id: condId, view_name: conditionLabel(cond) }] : [];
                        }
                        row.__draft = true;
                    });
                } else if (op.type === 'edit_group' && (op.probe_ids || []).some(id => String(id) === probeKey)) {
                    rows.forEach(row => {
                        const assigned = (op.assigned_by_method || {})[String(row.new_method_id)];
                        if (assigned === undefined) return;
                        const ids = cleanIds(assigned);
                        const info = this.methodList.find(item => Number(item.id) === Number(row.new_method_id)) || {};
                        row.assigned_id = ids.join(',');
                        row.assigned_name = assignedNames(info, ids);
                        row.__draft = true;
                    });
                }
            });
            return rows;
        }
    };

    function clone(obj) { return JSON.parse(JSON.stringify(obj == null ? {} : obj)); }
    function safeText(value) { return String(value == null ? '' : value).replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch])); }
    function cleanIds(value) {
        const arr = Array.isArray(value) ? value : [value];
        const out = [];
        arr.forEach(item => String(item == null ? '' : item).split(',').forEach(part => {
            part = part.trim();
            if (/^\d+$/.test(part) && Number(part) > 0 && !out.includes(String(Number(part)))) out.push(String(Number(part)));
        }));
        return out;
    }
    function methodLabel(item) { return item.view_gost || item.method_view_name || item.name || ('Методика #' + (item.id || '')); }
    function conditionLabel(item) { return item.view_name || item.reg_doc || ('НД #' + (item.id || '')); }
    // Имена исполнителей («И. Фамилия») по id. methodList не содержит список исполнителей,
    // поэтому раньше после выбора в ячейке показывался голый id до перезагрузки страницы.
    const userNameCache = Object.create(null);
    function rememberUsers(users) {
        (Array.isArray(users) ? users : []).forEach(user => {
            const name = user && (user.short_name || user.user_name);
            if (user && user.user_id != null && name) userNameCache[String(user.user_id)] = String(name);
        });
    }
    function seedUserNamesFromRows() {
        Object.keys(DRAFT.baseMethodRows).forEach(key => {
            (DRAFT.baseMethodRows[key] || []).forEach(row => {
                const ids = cleanIds(row.assigned_id || []);
                const names = String(row.assigned_name || '').split(',').map(v => v.trim()).filter(Boolean);
                if (ids.length && ids.length === names.length) {
                    ids.forEach((id, i) => { if (!userNameCache[id] && names[i] !== 'Не назначен') userNameCache[id] = names[i]; });
                }
            });
        });
    }
    function lookupUserName(id) {
        const key = String(id);
        if (userNameCache[key]) return userNameCache[key];
        // Названия из уже отрисованных списков исполнителей (формы добавления/замены методик).
        const text = $('select.user-select, select.group-user-select, select.assigned-select, select.draft-inline-select')
            .find('option').filter(function () { return String(this.value) === key; }).first().text().trim();
        if (text) { userNameCache[key] = text; return text; }
        seedUserNamesFromRows();
        return userNameCache[key] || '';
    }
    function assignedNames(info, ids) {
        const users = (info && Array.isArray(info.assigned)) ? info.assigned : [];
        rememberUsers(users);
        const names = ids.map(id => {
            const user = users.find(item => String(item.user_id) === String(id));
            return (user && (user.short_name || user.user_name)) || lookupUserName(id) || String(id);
        });
        return names.length ? names.join(', ') : 'Не назначен';
    }
    function ajaxJson(url, data, method) {
        return $.ajax({ url: url, method: method || 'POST', data: data || {}, dataType: 'json', cache: false });
    }
    function dataTable(selector) {
        const $table = $(selector);
        return $table.length && $.fn.DataTable && $.fn.DataTable.isDataTable($table) ? $table.DataTable() : null;
    }
    function getAllProbeRows() {
        const dt = dataTable('#journal_material_2');
        if (dt) return dt.rows().data().toArray();
        return DRAFT.getEffectiveProbeRows();
    }
    function getProbeRow(probeId) {
        const key = String(probeId);
        return getAllProbeRows().find(row => String(row.id) === key) || DRAFT.getEffectiveProbeRows().find(row => String(row.id) === key) || null;
    }
    function selectedProbeIds() {
        return $('.filter-probe-id:checked').map(function () { return String($(this).val()); }).get();
    }
    function formProbeIds(form) {
        const ids = [];
        $(form).find('input[name="probe_id[]"]').each(function () { if (this.value && !ids.includes(String(this.value))) ids.push(String(this.value)); });
        if (!ids.length) return selectedProbeIds();
        return ids;
    }
    function resolveFormValue(form, name) { return $(form).find('[name="' + name.replace(/"/g, '\\"') + '"]').first().val(); }
    function parsedForm(form) {
        const out = {};
        $(form).serializeArray().forEach(item => {
            const key = item.name;
            const value = item.value;
            const match = key.match(/^method\[([^\]]+)\](?:\[\])?$/);
            if (!match) return;
            const field = match[1];
            if (key.endsWith('[]')) {
                if (!Array.isArray(out[field])) out[field] = [];
                if (value !== '') out[field].push(value);
            } else out[field] = value;
        });
        out.id = Number(out.id || 0);
        out.tech_condition_id = Number(out.tech_condition_id || 0);
        out.price = Number(out.price || 0);
        out.assigned_id = cleanIds(out.assigned_id || []);
        return out;
    }
    function parseAddMethodsForm(form) {
        const byIndex = Object.create(null);
        $(form).serializeArray().forEach(item => {
            const match = item.name.match(/^form\[(\d+)\]\[([^\]]+)\](\[\])?$/);
            if (!match) return;
            const index = match[1], field = match[2];
            if (!byIndex[index]) byIndex[index] = {};
            if (match[3]) {
                if (!Array.isArray(byIndex[index][field])) byIndex[index][field] = [];
                if (item.value !== '') byIndex[index][field].push(item.value);
            } else byIndex[index][field] = item.value;
        });
        return Object.keys(byIndex).sort((a, b) => Number(a) - Number(b)).map(index => {
            const item = byIndex[index];
            item.new_method_id = Number(item.new_method_id || 0);
            item.tech_condition_id = Number(item.tech_condition_id || 0);
            item.price = Number(item.price || 0);
            item.assigned_id = cleanIds(item.assigned_id || []);
            return item;
        }).filter(item => item.new_method_id > 0);
    }
    function getMethodsByProbeIds(probeIds) {
        const positive = probeIds.map(String).filter(id => Number(id) > 0);
        if (!positive.length) return Promise.resolve({});
        return ajaxJson('/ulab/requirement/getMethodJournalAjax/', {
            deal_id: $('#deal_id').val(), probe_id: positive, length: -1, start: 0, draw: 1, columns: [], order: []
        }).then(json => {
            const result = Object.create(null);
            (json.data || []).forEach(row => {
                const key = String(row.material_to_request_id);
                if (!result[key]) result[key] = [];
                result[key].push(clone(row));
            });
            positive.forEach(id => { DRAFT.baseMethodRows[id] = (result[id] || []).map(clone); });
            return result;
        });
    }
    function effectiveMethodsForIds(probeIds) {
        return getMethodsByProbeIds(probeIds).then(serverMap => {
            const result = Object.create(null);
            probeIds.forEach(id => {
                const key = String(id);
                const base = Number(id) > 0 ? (serverMap[key] || DRAFT.baseMethodRows[key] || []) : [];
                result[key] = DRAFT.getEffectiveMethodRows(id, base);
            });
            return result;
        });
    }
    // Список методик для окон «Удалить методики» и «Заменить методику»: берётся список с сервера (он знает только
    // сохранённое), но оставляем только методики, которые ещё есть у выбранных проб С УЧЁТОМ черновика, и добавляем
    // методики, добавленные в черновике. Раньше удалённые в черновике методики оставались в списке, и их можно было
    // выбрать снова, хотя в таблице их уже нет.
    DRAFT.draftMethodOptions = async function (probeIds, serverOptions) {
        const ids = Array.from(new Set((probeIds || []).map(String)));
        const current = await effectiveMethodsForIds(ids);
        const present = new Map();
        ids.forEach(function (id) {
            (current[String(id)] || []).forEach(function (row) {
                const methodId = Number(row.new_method_id || 0);
                if (methodId > 0 && !present.has(methodId)) {
                    const label = row.method_name || String(row.method_view_name || '').replace(/<[^>]*>/g, '').trim();
                    present.set(methodId, label || ('Методика #' + methodId));
                }
            });
        });
        const result = [];
        const seen = new Set();
        (Array.isArray(serverOptions) ? serverOptions : []).forEach(function (option) {
            const methodId = Number(option && option.id);
            if (present.has(methodId) && !seen.has(methodId)) { seen.add(methodId); result.push(option); }
        });
        present.forEach(function (label, methodId) {
            if (!seen.has(methodId)) result.push({ id: methodId, name: label });
        });
        return result;
    };
    function createLocalProbeRow(materialId, materialName, reservedRows) {
        const rows = DRAFT.getEffectiveProbeRows(true)
            .concat(Array.isArray(reservedRows) ? reservedRows : []);
        const sameMaterial = rows.filter(row => String(row.material_id) === String(materialId));
        let materialNumber;
        let probeNumber;
        if (sameMaterial.length) {
            // Добавляем в последнюю группу этого материала и нумеруем пробу внутри неё.
            materialNumber = Math.max.apply(Math, sameMaterial.map(row => Number(row.material_number || 0)));
            const currentMaterialGroup = sameMaterial.filter(row => Number(row.material_number || 0) === materialNumber);
            probeNumber = Math.max.apply(Math, currentMaterialGroup.map(row => Number(row.probe_number || 0))) + 1;
        } else {
            // Разные выбранные материалы в одной операции должны получить разные
            // material_number, а не один и тот же MAX()+1.
            materialNumber = Math.max(0, ...rows.map(row => Number(row.material_number || 0))) + 1;
            probeNumber = 0;
        }
        const id = DRAFT.nextProbeId--;
        return {
            id: id,
            deal_id: Number($('#deal_id').val()),
            material_id: Number(materialId),
            material_name: materialName,
            cipher: 'Черновик #' + Math.abs(id),
            material_number: materialNumber,
            probe_number: probeNumber,
            name_for_protocol: '',
            is_only_name_for_protocol: 0,
            group: 0,
            material_group_name: '',
            quarry_id: 0,
            count_methods: 0,
            child_deal_id: 0,
            __draft: true
        };
    }
    function materialNameFromSelect(materialId, preferredSelect) {
        // Ищем option по значению: у мультивыбора option:selected возвращает все выбранные,
        // и название получалось склеенным из нескольких объектов.
        const byValue = function (selector) {
            return $(selector).find('option').filter(function () { return String(this.value) === String(materialId); }).first();
        };
        let $option = byValue(preferredSelect || '#add-material-modal-form select[name="material_id"]');
        if ($option.length && $option.text()) return $option.text().trim();
        $option = $('#add-material-modal-form select[name="material_id"] option[value="' + materialId + '"]');
        if ($option.length) return $option.text().trim();
        $option = $('#add-probe-modal-form select[name="material_id[]"] option[value="' + materialId + '"]');
        return $option.length ? $option.text().trim() : ('Объект #' + materialId);
    }
    function ensureProbeMaterialOptions() {
        const $select = $('#add-probe-modal-form select[name="material_id[]"]');
        if (!$select.length) return;
        DRAFT.getEffectiveProbeRows().forEach(row => {
            const value = String(row.material_id);
            if (!$select.find('option[value="' + value + '"]').length) {
                const name = materialNameFromSelect(value, '#add-material-modal-form select[name="material_id"]');
                $select.append($('<option>', { value: value, text: name }));
            }
        });
        if ($select.hasClass('select2')) $select.trigger('change.select2');
    }
    function refreshMain() {
        const dt = dataTable('#journal_material_2');
        if (!dt) return;

        // Сохраняем раскрытые строки, чтобы при изменении методики пользователь
        // сразу видел обновлённую строку, а не терял раскрытую таблицу.
        const expandedIds = [];
        dt.rows().every(function () {
            const row = this.data();
            const node = this.node();
            if (row && node && $(node).hasClass('shown')) expandedIds.push(String(row.id));
        });

        dt.rows().every(function () {
            const node = this.node();
            if (!node || !$(node).hasClass('shown')) return;
            const child = this.child();
            if (child) {
                $(child).find('table').each(function () {
                    if ($.fn.DataTable && $.fn.DataTable.isDataTable(this)) $(this).DataTable().destroy();
                });
                this.child.hide();
            }
            $(node).removeClass('shown');
        });

        dt.clear();
        const effectiveRows = DRAFT.getEffectiveProbeRows();
        // При локальной перерисовке (до сохранения) тоже обновляем позиции групп.
        prepareProbeGroupSortKeys(effectiveRows);
        dt.rows.add(effectiveRows);
        dt.draw(false);
        dt.rows().every(function () {
            const row = this.data();
            const node = this.node();
            if (!row || !node) return;
            if (Number(row.id) < 0 || row.__draft) $(node).addClass('draft-unsaved');
            if (expandedIds.includes(String(row.id))) {
                createChild(this);
                $(node).addClass('shown');
                $(node).find('td.act-details-control').html('<i class="fa-solid fa-chevron-down opacity-30 icon-big"></i>');
            }
        });
        ensureProbeMaterialOptions();
    }
    function refreshOpenChildren() {
        $('#journal_material_2 table[data-probe-id]').each(function () {
            if ($.fn.DataTable.isDataTable(this)) $(this).DataTable().ajax.reload(null, false);
        });
    }
    function updateTotals() {
        if (DRAFT.basePrice === null) DRAFT.basePrice = Number($('#price-total').val() || 0);
        const gross = Math.max(0, DRAFT.basePrice + DRAFT.priceDelta);
        const discount = Math.max(0, Number($('.discount-input').val() || 0));
        const discountType = $('.discount-type').val();
        let afterDiscount = gross;
        if (discountType === 'percent') afterDiscount = gross - gross * Math.min(100, discount) / 100;
        else if (discountType === 'rub') afterDiscount = gross - discount;
        afterDiscount = Math.max(0, afterDiscount);
        $('#price-total').val(gross.toFixed(2));
        $('#price_discount').val(afterDiscount.toFixed(2));
        $('#str_total').text(afterDiscount.toFixed(2) + ' руб.');
        const selectedNdsRate = $('#nds-rate').length ? Number($('#nds-rate').val() || 0) : null;
        if (selectedNdsRate !== null && Number.isFinite(selectedNdsRate)) {
            dnsMulti = selectedNdsRate / 100;
            $strTotalDns.data('nds-multi', dnsMulti).attr('data-nds-multi', dnsMulti);
        }
        const ndsMultiplier = Number($strTotalDns.data('nds-multi') || 0);
        $strTotalDns.text((afterDiscount * ndsMultiplier).toFixed(2).replace('.', ','));
        $strTotalDns.closest('.is_nds_block')
            .toggleClass('d-none', ndsMultiplier <= 0)
            .toggleClass('d-flex', ndsMultiplier > 0);
    }
    function addPriceDelta(delta) { DRAFT.priceDelta += Number(delta || 0); updateTotals(); }
    function stage(op, silent) {
        DRAFT.operations.push(op);
        $('#clear_confirm').val('1');
        if (!silent) finishStage();
    }
    function finishStage() {
        refreshMain();
        refreshOpenChildren();
        updateTotals();
        markSaveButton();
    }
    function markSaveButton() {
        const $save = $('#save');
        if ($save.length) {
            $save.removeClass('disabled');
            if (!$save.data('draft-label-set')) {
                $save.data('draft-label-set', true);
                $save.after('<div class="text-warning small mt-2 requirement-draft-hint">Есть несохранённые изменения. Они попадут в заявку только после нажатия «Сохранить».</div>');
            }
        }
    }
    function openModal(id) {
        if ($.magnificPopup && $.magnificPopup.open) {
            $.magnificPopup.open({ items: { src: id }, type: 'inline', closeBtnInside: true, fixedContentPos: false, closeOnBgClick: false, midClick: true });
        }
    }
    function closeModal() { if ($.magnificPopup && $.magnificPopup.close) $.magnificPopup.close(); }
    // Magnific Popup после close() ещё какое-то время (removalDelay) убирает старые элементы.
    // Если открыть новое окно в этот момент, оно появляется и тут же исчезает — «окна нет»,
    // и приходилось нажимать «Сохранить» второй раз.
    function popupIsClosing() {
        return !!document.querySelector('.mfp-bg.mfp-removing, .mfp-wrap.mfp-removing');
    }
    function waitPopupClosed(timeoutMs) {
        return new Promise(function (resolve) {
            const started = Date.now();
            (function check() {
                const instance = $.magnificPopup && $.magnificPopup.instance;
                if (!popupIsClosing() && !(instance && instance.isOpen) || Date.now() - started > (timeoutMs || 2000)) { resolve(); return; }
                setTimeout(check, 50);
            })();
        });
    }
    async function openModalSafe(id) {
        const instance = $.magnificPopup && $.magnificPopup.instance;
        if (instance && instance.isOpen) closeModal();
        await waitPopupClosed(2000);
        openModal(id);
        // Проверяем, что окно действительно показалось; если нет — открываем ещё раз.
        await new Promise(function (resolve) { setTimeout(resolve, 200); });
        if (!$(id).is(':visible')) {
            await waitPopupClosed(2000);
            openModal(id);
        }
    }
    function stopEvent(e) { e.preventDefault(); e.stopPropagation(); e.stopImmediatePropagation(); }

    // После добавления сбрасываем форму: раньше в мультивыборе оставались объекты от предыдущего
    // добавления, и следующее добавление захватывало «лишние» (старая страница перезагружалась).
    function resetAddForm(form) {
        const $form = $(form);
        $form.find('select').each(function () {
            $(this).find('option').each(function () { this.selected = this.defaultSelected; });
            $(this).trigger('change');
        });
        $form.find('input[name="number"]').val(1);
    }
    function stageAddMaterial(form) {
        // Приоритет — то, что пользователь выбрал в списке; значение поля — запасной вариант.
        const materialId = Number(DRAFT.pickedMaterialId || resolveFormValue(form, 'material_id') || 0);
        const count = Math.max(1, Number(resolveFormValue(form, 'number') || 1));
        if (!materialId) { alert('Выберите объект испытаний.'); return; }
        const name = materialNameFromSelect(materialId, '#add-material-modal-form select[name="material_id"]');
        const rows = [];
        for (let i = 0; i < count; i++) rows.push(createLocalProbeRow(materialId, name, rows));
        stage({ type: 'add_material', material_id: materialId, rows: rows });
        DRAFT.pickedMaterialId = '';
        resetAddForm(form);
        closeModal();
    }
    function stageAddProbes(form) {
        const values = $(form).find('select[name="material_id[]"]').val() || [];
        const materialIds = values.map(Number).filter(id => id > 0);
        const count = Math.max(1, Number(resolveFormValue(form, 'number') || 1));
        if (!materialIds.length) { alert('Выберите объект испытаний.'); return; }
        const reservedRows = [];
        const groups = materialIds.map(materialId => {
            const name = materialNameFromSelect(materialId, '#add-probe-modal-form select[name="material_id[]"]');
            const rows = [];
            for (let i = 0; i < count; i++) {
                const row = createLocalProbeRow(materialId, name, reservedRows);
                rows.push(row);
                reservedRows.push(row);
            }
            return { material_id: materialId, rows: rows };
        });
        stage({ type: 'add_probes', groups: groups });
        resetAddForm(form);
        closeModal();
    }
    function parseProbeFields(form, groupMode) {
        const fields = {};
        const $form = $(form);
        const $nameToggle = $form.find('.disabled_name_for_protocol');
        if (!groupMode || $nameToggle.is(':checked')) fields.name_for_protocol = $form.find('[name="form[name_for_protocol]"]').val() || '';
        const $onlyName = $form.find('[name="form[is_only_name_for_protocol]"]');
        if ($onlyName.length) fields.is_only_name_for_protocol = $onlyName.is(':checked') ? 1 : 0;
        const $quarryToggle = $form.find('.disabled_quarry_id');
        const $quarry = $form.find('[name="form[quarry_id]"]');
        if ($quarry.length && (!groupMode || $quarryToggle.is(':checked'))) fields.quarry_id = Number($quarry.val() || 0);
        if (!groupMode) fields.group = Number($form.find('[name="form[group]"]').val() || 0);
        return fields;
    }
    function stageEditProbe(form) {
        const probeId = String(resolveFormValue(form, 'probe_id') || '');
        if (!probeId) throw new Error('Не удалось определить пробу.');
        stage({ type: 'edit_probe', probe_id: probeId, fields: parseProbeFields(form, false) });
        closeModal();
    }
    // Редактирование пробы (карандаш) сохраняется сразу по кнопке в окне, отдельно от основного ТЗ.
    // Исключение — черновая проба (её ещё нет в БД): такая правка остаётся в черновике.
    async function saveProbeNow(form) {
        const probeId = String(resolveFormValue(form, 'probe_id') || '');
        if (!probeId) throw new Error('Не удалось определить пробу.');
        if (Number(probeId) < 0) { stageEditProbe(form); return; }
        const fields = parseProbeFields(form, false);
        const response = await ajaxJson('/ulab/requirement/editProbeAjax/', {
            tz_id: $('#tz_id').val(), deal_id: $('#deal_id').val(), probe_id: probeId, form: fields
        });
        if (!response || response.success === false) throw new Error(response && response.error ? response.error : 'Не удалось сохранить пробу.');
        // Обновляем кэш строки: основная таблица собирается из него, перезагрузка страницы не нужна.
        const known = DRAFT.knownProbeRows.get(probeId);
        if (known) Object.keys(fields).forEach(key => { known[key] = fields[key]; });
        refreshMain();
        closeModal();
    }
    function stageEditMaterial(form) {
        const oldId = Number(resolveFormValue(form, 'old_material_id') || 0);
        const newId = Number(resolveFormValue(form, 'material_id') || 0);
        if (!oldId || !newId) throw new Error('Выберите объект испытаний.');
        const newName = $(form).find('.material_id option:selected').text().trim();
        stage({ type: 'edit_material', old_material_id: oldId, new_material_id: newId, new_material_name: newName });
        closeModal();
    }
    function stageEditGroup(form) {
        const probeIds = String(resolveFormValue(form, 'probe_id') || '').split(',').map(s => s.trim()).filter(Boolean);
        if (!probeIds.length) throw new Error('Выберите хотя бы одну пробу.');
        const fields = parseProbeFields(form, true);
        const assignedByMethod = Object.create(null);
        $(form).serializeArray().forEach(item => {
            const match = item.name.match(/^ga\[(\d+)\]\[\]$/);
            if (!match) return;
            const methodId = match[1];
            if (!assignedByMethod[methodId]) assignedByMethod[methodId] = [];
            if (item.value !== '' && !assignedByMethod[methodId].includes(String(item.value))) assignedByMethod[methodId].push(String(item.value));
        });
        stage({ type: 'edit_group', probe_ids: probeIds, fields: fields, assigned_by_method: assignedByMethod });
        closeModal();
    }

    function stageAddMethods(form) {
        const probeIds = String(resolveFormValue(form, 'probe_id_list') || '').split(',').filter(Boolean);
        const methods = parseAddMethodsForm(form);
        if (!probeIds.length) { alert('Выберите хотя бы одну пробу.'); return; }
        if (!methods.length) { alert('Добавьте хотя бы одну методику.'); return; }
        const ids = Object.create(null);
        probeIds.forEach(id => { ids[String(id)] = methods.map(() => DRAFT.nextGtpId--); });
        const price = methods.reduce((sum, item) => sum + Number(item.price || 0), 0) * probeIds.length;
        stage({ type: 'add_methods', probe_ids: probeIds, methods: methods, temp_gtp_ids: ids });
        addPriceDelta(price);
        closeModal();
    }
    async function stageReplaceMethods(form) {
        const probeIds = formProbeIds(form);
        const oldMethodId = Number(resolveFormValue(form, 'old_method') || 0);
        const method = parsedForm(form);
        if (!probeIds.length || !oldMethodId || !method.id) { alert('Выберите пробы, старую и новую методики.'); return; }
        const current = await effectiveMethodsForIds(probeIds);
        let delta = 0;
        const counts = Object.create(null);
        probeIds.forEach(id => {
            const matching = (current[String(id)] || []).filter(row => Number(row.new_method_id) === oldMethodId);
            counts[String(id)] = matching.length;
            matching.forEach(row => delta += Number(method.price || 0) - Number(row.price || 0));
        });
        stage({ type: 'replace_method', probe_ids: probeIds, old_method_id: oldMethodId, method: method, counts: counts });
        addPriceDelta(delta);
        closeModal();
    }
    async function stageDeleteMethods(form) {
        const probeIds = formProbeIds(form);
        const methodId = Number(resolveFormValue(form, 'method_id') || 0);
        if (!probeIds.length || !methodId) { alert('Выберите пробы и методику для удаления.'); return; }
        const current = await effectiveMethodsForIds(probeIds);
        const counts = Object.create(null);
        let delta = 0;
        probeIds.forEach(id => {
            const matching = (current[String(id)] || []).filter(row => Number(row.new_method_id) === methodId);
            counts[String(id)] = matching.length;
            matching.forEach(row => delta -= Number(row.price || 0));
        });
        stage({ type: 'delete_methods', probe_ids: probeIds, method_id: methodId, counts: counts });
        addPriceDelta(delta);
        closeModal();
    }
    async function stageDeleteProbes(probeIds) {
        const uniqueIds = Array.from(new Set(probeIds.map(String)));
        if (!uniqueIds.length) return;
        const current = await effectiveMethodsForIds(uniqueIds);
        let delta = 0;
        uniqueIds.forEach(id => (current[id] || []).forEach(row => delta -= Number(row.price || 0)));
        stage({ type: 'delete_probes', probe_ids: uniqueIds });
        addPriceDelta(delta);
    }
    async function stageCopyProbe(form) {
        const sourceId = String(resolveFormValue(form, 'umtr_id') || '');
        const count = Math.max(1, Math.min(10000, Number(resolveFormValue(form, 'count') || 1)));
        const sourceRow = getProbeRow(sourceId);
        if (!sourceId || !sourceRow) { alert('Не удалось определить исходную пробу.'); return; }
        DRAFT.busy = true;
        try {
            const current = await effectiveMethodsForIds([sourceId]);
            const snapshot = current[sourceId] || [];
            let delta = 0;
            let afterProbeId = sourceId;
            for (let i = 0; i < count; i++) {
                const effectiveRows = DRAFT.getEffectiveProbeRows(true);
                const anchorRow = effectiveRows.find(item => String(item.id) === String(afterProbeId)) || sourceRow;
                const tempId = DRAFT.nextProbeId--;
                const row = clone(sourceRow);
                row.id = tempId;
                row.cipher = 'Черновик #' + Math.abs(tempId);
                row.material_number = Number(anchorRow.material_number || sourceRow.material_number || 1);
                row.probe_number = Number(anchorRow.probe_number || 0) + 1;
                row.count_methods = snapshot.length;
                row.child_deal_id = 0;
                row.__draft = true;
                const methodSnapshot = snapshot.map(methodRow => {
                    const copied = clone(methodRow);
                    copied.id = DRAFT.nextGtpId--;
                    copied.material_to_request_id = tempId;
                    copied.__draft = true;
                    delta += Number(copied.price || 0);
                    return copied;
                });
                // При копировании нескольких экземпляров каждый следующий ставится
                // после предыдущего, сохраняя ожидаемый порядок сразу в черновике.
                stage({
                    type: 'copy_probe',
                    source_probe_id: sourceId,
                    after_probe_id: afterProbeId,
                    temp_probe_id: tempId,
                    row: row,
                    method_snapshot: methodSnapshot
                }, true);
                afterProbeId = String(tempId);
            }
            DRAFT.priceDelta += delta;
            finishStage();
            closeModal();
        } catch (error) {
            alert('Не удалось подготовить копирование пробы: ' + (error.responseJSON?.error || error.message || 'ошибка'));
        } finally { DRAFT.busy = false; }
    }
    async function fetchMethodInfo(methodId) {
        const cached = DRAFT.methodList.find(item => Number(item.id) === Number(methodId));
        const data = await ajaxJson('/ulab/requirement/getMethodDataAjax', { id: methodId });
        if (cached && (data.view_gost == null)) data.view_gost = cached.view_gost;
        if (data) rememberUsers(data.assigned);
        return data || cached || {};
    }
    async function beginInlineEdit(cell) {
        const $cell = $(cell);
        const $table = $cell.closest('table');
        const dt = dataTable($table);
        if (!dt) return;
        const rowApi = dt.row($cell.closest('tr'));
        const row = rowApi.data();
        if (!row) return;
        const userGroups = (() => { try { return JSON.parse($('#user_groups').val() || '[]').map(String); } catch (_) { return []; } })();
        let field = '';
        // В новом черновом режиме смена методики по клику доступна так же,
        // как bulk-замена: она не пишет в БД до основной кнопки «Сохранить».
        if ($cell.hasClass('method_view_name')) field = 'method';
        else if ($cell.hasClass('assigned_name')) field = 'assigned';
        else if ($cell.hasClass('price') && userGroups.includes('23')) field = 'price';
        else return;
        $cell.removeClass('edit-cell').addClass('draft-editing');
        if (field === 'method') {
            let html = '<select class="form-control select2 draft-inline-select" data-field="method">';
            html += DRAFT.methodList.map(item => '<option value="' + safeText(item.id) + '" ' + (Number(item.id) === Number(row.new_method_id) ? 'selected' : '') + '>' + safeText(methodLabel(item)) + '</option>').join('');
            html += '</select>';
            $cell.html(html);
            if ($.fn.select2) $cell.find('select').select2({ theme: 'bootstrap-5', width: '100%', templateResult: window.formatState, templateSelection: window.formatState });
        } else if (field === 'assigned') {
            try {
                const info = await fetchMethodInfo(row.new_method_id);
                const selected = cleanIds(row.assigned_id || []);
                let html = '<select class="form-control select2 draft-inline-select" data-field="assigned" multiple>';
                (info.assigned || []).forEach(user => {
                    html += '<option value="' + safeText(user.user_id) + '" ' + (selected.includes(String(user.user_id)) ? 'selected' : '') + '>' + safeText(user.short_name || user.user_name || user.user_id) + '</option>';
                });
                html += '</select>';
                $cell.html(html);
                if ($.fn.select2) $cell.find('select').select2({ theme: 'bootstrap-5', width: '100%', closeOnSelect: true });
            } catch (_) { $cell.addClass('edit-cell').removeClass('draft-editing'); }
        } else if (field === 'price') {
            $cell.html('<input type="number" min="0" step="0.01" class="form-control draft-inline-price" style="min-width: 160px" data-field="price" value="' + safeText(row.price) + '">');
            $cell.find('input').trigger('focus');
        }
        const $draftControl = $cell.find('.draft-inline-select, .draft-inline-price');
        if (field === 'method' || field === 'price') {
            $draftControl.off('.draftInline').on('change.draftInline', onDraftInlineChange);
            // Закрыли поле, ничего не выбрав: возвращаем обычный вид ячейки, а не оставляем select.
            const unchangedValue = String(field === 'method' ? (row.new_method_id || '') : (row.price == null ? '' : row.price));
            const restoreIfUnchanged = function () {
                setTimeout(function () {
                    if (DRAFT.busy || !document.body.contains($draftControl[0])) return;
                    if (String($draftControl.val()) === unchangedValue) refreshOpenChildren();
                }, 0);
            };
            if (field === 'price') $draftControl.on('blur.draftInline', restoreIfUnchanged);
            else $draftControl.on('select2:close.draftInline', restoreIfUnchanged);
        } else if (field === 'assigned') {
            // Исполнителей в множественном списке фиксируем при закрытии Select2,
            // чтобы меню не перерисовывалось после каждого клика.
            $draftControl.off('.draftInline').on('select2:close.draftInline', onDraftInlineChange);
        }
        $cell.data('draft-row-id', row.id).data('draft-probe-id', $table.data('probe-id')).data('draft-old-price', Number(row.price || 0));
    }
    function onClickCapture(e) {
        const target = e.target;
        if (!target || !target.closest) return;

        const deleteProbesBtn = target.closest('.btn-delete-probes');
        if (deleteProbesBtn) {
            stopEvent(e);
            const ids = selectedProbeIds();
            if (!ids.length) return;
            if (!window.confirm('Удалить выбранные пробы и все прикреплённые методики? Удаление проб с актом или результатами будет запрещено при сохранении.')) return;
            DRAFT.busy = true;
            stageDeleteProbes(ids).catch(error => alert(error.message || 'Не удалось подготовить удаление.')).finally(() => { DRAFT.busy = false; });
            return;
        }

        const deleteMethodBtn = target.closest('.delete-method');
        if (deleteMethodBtn) {
            stopEvent(e);
            if (!window.confirm('Удалить методику? Методика с результатами испытаний не удалится. Изменение будет сохранено после нажатия «Сохранить».')) return;
            const $button = $(deleteMethodBtn);
            const $table = $button.closest('table');
            const dt = dataTable($table);
            if (!dt) return;
            const methodRow = dt.row($button.closest('tr')).data();
            if (!methodRow) return;
            const probeId = String($table.data('probe-id'));
            stage({ type: 'delete_method_row', gtp_id: String(methodRow.id), probe_id: probeId, count_delta: -1 });
            addPriceDelta(-Number(methodRow.price || 0));
            return;
        }

        if (target.closest('.btn-replace-method')) {
            $('#probe-ids-container').empty();
            return;
        }
        if (target.closest('.btn-delete-method')) {
            $('#delete-ids-container').empty();
            return;
        }

        const cell = target.closest('td.method_view_name.edit-cell, td.assigned_name.edit-cell, td.price.edit-cell');
        if (cell) {
            stopEvent(e);
            beginInlineEdit(cell);
        }
    }
    // Правка методики/исполнителя/цены не меняет строки проб в основной таблице (только цену итога),
    // поэтому основной список не перерисовываем — иначе все раскрытые ТЗ схлопываются и открываются заново.
    // Перезагружаем только ту вложенную таблицу, где была правка.
    function stageMethodOp(op, $table) {
        stage(op, true);
        updateTotals();
        markSaveButton();
        const el = $table && $table[0];
        if (el && $.fn.DataTable.isDataTable(el)) $(el).DataTable().ajax.reload(null, false);
        else refreshOpenChildren();
    }
    function onDraftInlineChange(e) {
        const target = e.currentTarget || e.target;
        if (!target || !target.matches || !target.matches('.draft-inline-select, .draft-inline-price')) return;
        stopEvent(e);
        const $cell = $(target).closest('td');
        const $table = $(target).closest('table');
        const dt = dataTable($table);
        if (!dt) return;
        const rowApi = dt.row($cell.closest('tr'));
        const row = clone(rowApi.data() || {});
        const probeId = String($table.data('probe-id'));
        const field = $(target).data('field');
        const value = field === 'assigned' ? ($(target).val() || []) : $(target).val();
        const op = {
            type: 'update_method',
            gtp_id: String(row.id),
            probe_id: probeId,
            method_id: Number(row.new_method_id || row.method_id || 0),
            field: field,
            value: value
        };
        if (field === 'method') {
            const oldPrice = Number(row.price || 0);
            DRAFT.busy = true;
            fetchMethodInfo(value).then(info => {
                op.new_price = Number(info.price || 0);
                addPriceDelta(op.new_price - oldPrice);
                stageMethodOp(op, $table);
            }).catch(error => { alert('Не удалось загрузить информацию о методике: ' + (error.message || 'ошибка')); refreshOpenChildren(); })
                .finally(() => { DRAFT.busy = false; });
        } else if (field === 'price') {
            if (Number(value || 0) === Number(row.price || 0)) { refreshOpenChildren(); return; }
            addPriceDelta(Number(value || 0) - Number(row.price || 0));
            stageMethodOp(op, $table);
        } else {
            // Исполнители не менялись — ничего не делаем.
            const before = cleanIds(row.assigned_id || []).sort().join(',');
            const after = cleanIds(value || []).sort().join(',');
            if (before === after) { refreshOpenChildren(); return; }
            // Исполнители сохраняются сразу, как НД, — отдельно от кнопки «Сохранить».
            // Исключение: проба/методика ещё не в БД или по строке есть несохранённое изменение
            // (например, смена методики — она обнуляет исполнителей), тогда остаётся в черновике.
            if (Number(row.id) > 0 && !row.__draft) {
                saveAssignedNow($table, row, value);
            } else {
                stageMethodOp(op, $table);
            }
        }
    }

    async function saveAssignedNow($table, row, value) {
        DRAFT.busy = true;
        try {
            const response = await ajaxJson('/ulab/requirement/updateMethodAjax/', {
                id: row.id,
                tz_id: $('#tz_id').val(),
                // Пустой массив jQuery не отправляет — передаём пустую строку, чтобы снять всех исполнителей.
                val: cleanIds(value || []).length ? cleanIds(value || []) : '',
                lastVal: cleanIds(row.assigned_id || []).join(','),
                field: 'assigned'
            });
            if (response && response.success === false) throw new Error(response.error || 'ошибка сохранения');
            // Обновляем кэш имён и базовые строки: после перезагрузки таблица возьмёт данные из БД.
            const el = $table && $table[0];
            if (el && $.fn.DataTable.isDataTable(el)) $(el).DataTable().ajax.reload(null, false);
            else refreshOpenChildren();
        } catch (error) {
            alert('Не удалось сохранить исполнителей: ' + (error.responseJSON?.error || error.message || 'ошибка'));
            refreshOpenChildren();
        } finally {
            DRAFT.busy = false;
        }
    }

    function onChangeCapture(e) {
        const target = e.target;
        if (!target || !target.matches) return;
        if (target.matches('.name_for_protocol2')) {
            stopEvent(e);
            const probeId = String(target.id || '');
            if (!probeId) return;
            const row = getProbeRow(probeId);
            const value = String(target.value || '');
            if (row && String(row.name_for_protocol || '') === value) return;
            stage({ type: 'update_probe', probe_id: probeId, fields: { name_for_protocol: value } });
            return;
        }
        if (target.matches('#group-type')) {
            stopEvent(e);
            stage({ type: 'group_type', value: Number(target.value || 1) });
        }
    }
    function onSubmitCapture(e) {
        const form = e.target;
        if (!form || !form.id) return;
        if (form.id === 'form_requirement') {
            if (DRAFT.allowSubmitOnce) { DRAFT.allowSubmitOnce = false; return; }
            stopEvent(e);
            // Повторное нажатие, пока уже идёт проверка руководителей, просто игнорируем:
            // раньше оно показывало предупреждение, и казалось, что сохранение не сработало.
            if (DRAFT.saving) return;
            if (DRAFT.busy) { alert('Дождитесь окончания подготовки операции.'); return; }
            prepareSave(form);
            return;
        }
        const id = form.id;
        if (!['add-material-modal-form', 'add-probe-modal-form', 'add-methods-modal-form', 'replace-method-modal-form', 'delete-method-modal-form', 'copy-count-modal-form', 'edit-probe-modal-form', 'edit-material-modal-form', 'edit-group-probe-modal-form'].includes(id)) return;
        stopEvent(e);
        try {
            if (id === 'add-material-modal-form') stageAddMaterial(form);
            else if (id === 'add-probe-modal-form') stageAddProbes(form);
            else if (id === 'add-methods-modal-form') stageAddMethods(form);
            else if (id === 'replace-method-modal-form') {
                DRAFT.busy = true;
                stageReplaceMethods(form).catch(error => alert('Не удалось подготовить замену: ' + (error.responseJSON?.error || error.message || 'ошибка'))).finally(() => { DRAFT.busy = false; });
            } else if (id === 'delete-method-modal-form') {
                DRAFT.busy = true;
                stageDeleteMethods(form).catch(error => alert('Не удалось подготовить удаление: ' + (error.responseJSON?.error || error.message || 'ошибка'))).finally(() => { DRAFT.busy = false; });
            } else if (id === 'copy-count-modal-form') {
                DRAFT.busy = true;
                stageCopyProbe(form).finally(() => { DRAFT.busy = false; });
            } else if (id === 'edit-probe-modal-form') {
                const submitter = e.submitter;
                if (submitter && submitter.value === 'delete') {
                    const probeId = String(resolveFormValue(form, 'probe_id') || '');
                    if (probeId && window.confirm('Удалить пробу и прикреплённые методики? Изменение будет сохранено только после нажатия основной кнопки «Сохранить».')) stageDeleteProbes([probeId]);
                } else {
                    DRAFT.busy = true;
                    saveProbeNow(form)
                        .catch(error => alert('Не удалось сохранить пробу: ' + (error.responseJSON?.error || error.message || 'ошибка')))
                        .finally(() => { DRAFT.busy = false; });
                }
            } else if (id === 'edit-material-modal-form') {
                stageEditMaterial(form);
            } else if (id === 'edit-group-probe-modal-form') {
                const submitter = e.submitter;
                if (submitter && submitter.value === 'delete') {
                    const probeIds = String(resolveFormValue(form, 'probe_id') || '').split(',').filter(Boolean);
                    if (window.confirm('Удалить выбранные пробы? Изменение будет сохранено только после нажатия основной кнопки «Сохранить».')) stageDeleteProbes(probeIds);
                } else stageEditGroup(form);
            }
        } catch (error) {
            DRAFT.busy = false;
            alert(error.message || 'Не удалось подготовить изменение.');
        }
    }
    function ensureSaveModal() {
        if ($('#draft-leaders-confirm-modal').length) return;
        $('body').append(
            '<div id="draft-leaders-confirm-modal" class="bg-light mfp-hide col-md-6 m-auto p-3 position-relative">' +
            '<div class="title mb-3 h-2">Отправка ТЗ на подтверждение</div>' +
            '<div class="line-dashed-small"></div>' +
            '<p>Изменения затронули методики этих руководителей. Отметьте тех, кому нужно отправить ТЗ на подтверждение: новым — первично, уже подтвердившим — повторно (их подтверждение будет сброшено).</p>' +
            '<div id="draft-leaders-list" class="mb-3"></div>' +
            '<div class="line-dashed-small"></div>' +
            '<div class="d-flex justify-content-between gap-2">' +
            '<button type="button" id="draft-cancel-save" class="btn btn-outline-secondary">Отмена</button>' +
            '<button type="button" id="draft-confirm-save" class="btn btn-primary">Сохранить изменения</button>' +
            '</div>' +
            '</div>'
        );
        $(document).on('click', '#draft-cancel-save', function () { closeModal(); });
        $(document).on('click', '#draft-confirm-save', function () {
            const $container = $('#draft-resend-leaders-container').empty();
            $('#draft-leaders-list input[name="draft_leader_choice[]"]:checked').each(function () {
                $container.append($('<input>', { type: 'hidden', name: 'resend_leaders[]', value: this.value }));
            });
            closeModal();
            submitFormOnce();
        });
    }
    async function prepareSave(form) {
        // Без изменений в черновике руководителей проверять не нужно.
        // submitFormOnce() вызывает form.requestSubmit(), а он ничего не делает, если вызван синхронно
        // внутри обработчика submit (по спецификации форма в этот момент «уже отправляется»).
        // Поэтому при изменении только полей формы (НДС, скидка, комментарий) первое нажатие «Сохранить»
        // молча не срабатывало. Откладываем отправку, чтобы она шла уже после завершения события.
        if (!DRAFT.operations.length) { setTimeout(submitFormOnce, 0); return; }
        const opsJson = JSON.stringify(DRAFT.operations);
        $('#draft_operations').val(opsJson);
        if (!$('#draft-resend-leaders-container').length) $('#form_requirement').append('<div id="draft-resend-leaders-container"></div>');
        $('#draft-resend-leaders-container').empty();
        DRAFT.busy = true;
        DRAFT.saving = true;
        const $save = $('#save');
        $save.prop('disabled', true).addClass('disabled');
        const releaseSave = function () {
            DRAFT.busy = false;
            DRAFT.saving = false;
            $save.prop('disabled', false).removeClass('disabled');
        };
        try {
            const response = await ajaxJson('/ulab/requirement/previewDraftLeaders/', {
                tz_id: $('#tz_id').val(), deal_id: $('#deal_id').val(), draft_operations: opsJson
            });
            if (!response || response.success === false) throw new Error(response && response.error ? response.error : 'Не удалось проверить руководителей.');
            const leaders = Array.isArray(response.leaders) ? response.leaders : [];
            if (leaders.length) {
                ensureSaveModal();
                const $list = $('#draft-leaders-list').empty();
                leaders.forEach(leader => {
                    const id = Number(leader.id || leader.user_id || 0);
                    if (!id) return;
                    const name = leader.name || leader.short_name || ('Пользователь #' + id);
                    const inputId = 'draft_leader_' + id;
                    $list.append('<div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="draft_leader_choice[]" value="' + id + '" id="' + inputId + '" checked><label class="form-check-label" for="' + inputId + '">' + safeText(name) + ' <span class="text-muted small">' + (leader.is_new ? '(новый руководитель)' : '(повторное подтверждение)') + '</span></label></div>');
                });
                // Кнопка остаётся заблокированной, пока окно не откроется (см. openModalSafe).
                await openModalSafe('#draft-leaders-confirm-modal');
                releaseSave();
            } else {
                releaseSave();
                submitFormOnce();
            }
        } catch (error) {
            releaseSave();
            alert('Сохранение отменено: ' + (error.responseJSON?.error || error.message || 'ошибка проверки руководителей'));
        }
    }
    function submitFormOnce() {
        const form = document.getElementById('form_requirement');
        if (!form) return;
        // Проверяем обязательные поля до установки одноразового флага: requestSubmit()
        // не отправляет событие submit, если встроенная валидация не пройдена.
        if (typeof form.reportValidity === 'function' && !form.reportValidity()) {
            DRAFT.allowSubmitOnce = false;
            return;
        }
        // Сохраняем совместимость со старыми полями групп/маркировок, но
        // отправляем форму ровно одним штатным submit-событием.
        appendLegacyRequirementFields(form);

        $('#draft_operations').val(JSON.stringify(DRAFT.operations));
        DRAFT.allowSubmitOnce = true;
        try {
            if (form.requestSubmit) {
                form.requestSubmit();
            } else {
                // Старые браузеры: валидация уже выполнена reportValidity() выше.
                HTMLFormElement.prototype.submit.call(form);
            }
        } finally {
            // Событие submit обрабатывается синхронно внутри requestSubmit(). Если оно не дошло до нашего
            // перехватчика (отменено другим обработчиком), флаг не должен остаться включённым:
            // иначе следующее нажатие «Сохранить» обойдёт проверку руководителей и окно.
            DRAFT.allowSubmitOnce = false;
        }
    }

    function init() {
        if (DRAFT.initialized || !$('#form_requirement').length) return;
        DRAFT.initialized = true;
        // Запоминаем объект именно в момент выбора в списке: значение select при отправке формы
        // у вас отдавало предыдущий выбор (или объект, уже имеющийся в заявке).
        $(document).on('select2:select change', '#add-material-modal-form select[name="material_id"]', function (e) {
            const picked = (e.params && e.params.data && e.params.data.id != null) ? e.params.data.id : this.value;
            DRAFT.pickedMaterialId = String(picked || '');
        });
        DRAFT.basePrice = Number($('#price-total').val() || 0);
        if (!$('#draft_operations').length) $('#form_requirement').append('<input type="hidden" name="draft_operations" id="draft_operations" value="[]">');
        if (!$('#draft-resend-leaders-container').length) $('#form_requirement').append('<div id="draft-resend-leaders-container"></div>');

        // Регистрируем перехватчики сразу, не дожидаясь AJAX-загрузки справочников.
        // Иначе ранний submit формы копирования успевал отправиться на legacy endpoint,
        // который создаёт копию в БД немедленно, минуя основную кнопку «Сохранить».
        document.addEventListener('click', onClickCapture, true);
        document.addEventListener('change', onChangeCapture, true);
        // Обработчики inline-полей навешиваются на сами поля при создании.
        document.addEventListener('submit', onSubmitCapture, true);
        $(document).on('click', '.discount-apply', updateTotals);
        $('.discount-input, .discount-type').on('input change', updateTotals);

        Promise.all([
            ajaxJson('/ulab/requirement/getMethodsAjax', {}, 'POST').then(data => { DRAFT.methodList = Array.isArray(data) ? data : []; }).catch(() => {}),
            ajaxJson('/ulab/requirement/getTechCondListAjax', {}, 'POST').then(data => { DRAFT.conditionList = Array.isArray(data) ? data : []; }).catch(() => {}),
            // Загружаем полный список проб один раз независимо от фильтров таблицы.
            // Это исключает повторные номера у новых проб, когда пользователь открыл
            // карточку с активным фильтром или сохранённым состоянием DataTables.
            ajaxJson('/ulab/requirement/getMaterialProbeJournalAjax/', {
                deal_id: $('#deal_id').val(), length: -1, start: 0, draw: 1,
                columns: [{ data: '', search: { value: '' } }], order: [], material_id: '', group_id: '',
                cipher: '', group2: '', mark: '', lab_id: []
            }, 'POST').then(json => {
                (json && Array.isArray(json.data) ? json.data : []).forEach(row => {
                    DRAFT.knownProbeRows.set(String(row.id), clone(row));
                });
            }).catch(() => {})
        ]);
    }

    $(init);
})(window, document, window.jQuery);