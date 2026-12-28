<?php

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Класс модель техзадания
 * Class Requirement
 */
class Requirement extends Model
{
    const LABS = [
        'LFHI' => 54,
        'LFMI' => 56,
        'DSL' => 55,
        'LSM' => 57,
        'OSK' => 58
    ];


    /**
     * Приводит значение исполнителей к массиву ID.
     *
     * Поддерживает старый формат (один ID), CSV и новый формат массива
     * из множественного select.
     *
     * @param mixed $value
     * @return array
     */
    private function normalizeAssignedIds($value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $values = is_array($value)
            ? $value
            : preg_split('/\s*,\s*/', (string)$value, -1, PREG_SPLIT_NO_EMPTY);

        $ids = [];
        foreach ($values as $item) {
            if (is_string($item) && strpos($item, ',') !== false) {
                $parts = preg_split('/\s*,\s*/', $item, -1, PREG_SPLIT_NO_EMPTY);
            } else {
                $parts = [$item];
            }

            foreach ($parts as $part) {
                $id = (int)$part;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * Сохраняет исполнителей в существующем поле assigned_id.
     *
     * Одиночный исполнитель сохраняется как обычный ID,
     * несколько — как CSV со значениями ID.
     *
     * @param mixed $value
     * @return string
     */
    private function serializeAssignedIds($value): string
    {
        return implode(',', $this->normalizeAssignedIds($value));
    }

    /**
     * @param int $dealId
     * @return array
     */
    public function getMaterialFromTz($dealId = 0)
    {
        $where = "umtr.deal_id >" . DEAL_NEW_RESULT;
        if ( !empty($dealId) ) {
            $where = "umtr.deal_id = {$dealId}";
        }

        $result = [];

        $sql = $this->DB->Query(
            "select distinct m.ID as id, m.NAME as name 
                    from ulab_material_to_request as umtr
                    inner join MATERIALS as m on m.ID = umtr.material_id
                    where {$where}
                    order by m.NAME"
        );

        while ($row = $sql->Fetch()) {
            $result[] = $row;
        }

        return $result;
    }


    /**
     * @param int $dealId
     * @return array
     */
    public function getProbeFromTz(int $dealId)
    {
        if ( empty($dealId) ) {
            return [];
        }

        $result = [];

        $sql = $this->DB->Query(
            "select distinct umtr.id, umtr.cipher, m.ID as material_id, m.NAME as material_name, umtr.place, umtr.date_probe
                from ulab_material_to_request as umtr
                inner join MATERIALS as m on m.ID = umtr.material_id
                where umtr.deal_id = {$dealId}
                order by umtr.material_number, umtr.probe_number"
        );

        while ($row = $sql->Fetch()) {
            if ( empty($row['cipher']) ) {
                $number = $row['probe_number'] + 1;
                $row['cipher'] = "Не присвоен шифр #{$number}";
            }

            $result[] = $row;
        }

        return $result;
    }


    /**
     * @param int $dealId
     * @return array
     */
    public function getLabFromTz(int $dealId)
    {
        if ( empty($dealId) ) {
            return [];
        }

        $result = [];

        $sql = $this->DB->Query(
            "select distinct bl.short_name, bl.ID
                from ulab_material_to_request as umtr
                inner join ulab_gost_to_probe as ugtp on ugtp.material_to_request_id = umtr.id
                inner join ulab_methods_lab as uml on uml.method_id = ugtp.method_id
                inner join ba_laba as bl on bl.ID = uml.lab_id
                where umtr.deal_id = {$dealId}
                order by umtr.material_number, umtr.probe_number"
        );

        while ($row = $sql->Fetch()) {
            $result[] = $row;
        }

        return $result;
    }

    /**
     * @param int $dealId
     * @return array
     */
    public function getProbeFromTzWithoutAct(int $dealId)
    {
        if ( empty($dealId) ) {
            return [];
        }

        $result = [];

        $sql = $this->DB->Query(
            "select distinct umtr.id, umtr.cipher, m.ID as material_id, m.NAME as material_name, umtr.place, umtr.date_probe
                from ulab_material_to_request as umtr
                inner join MATERIALS as m on m.ID = umtr.material_id
                where umtr.deal_id = {$dealId} AND umtr.in_act <> 1
                order by umtr.material_number, umtr.probe_number"
        );

        while ($row = $sql->Fetch()) {
            if ( empty($row['cipher']) ) {
                $number = $row['probe_number'] + 1;
                $row['cipher'] = "Не присвоен шифр #{$number}";
            }

            $result[] = $row;
        }

        return $result;
    }


    /**
     * @param int $dealId
     * @return array
     */
    public function getMethodsFromTz($dealId = 0)
    {
        $where = "umtr.deal_id >" . DEAL_NEW_RESULT;
        if ( !empty($dealId) ) {
            $where = "umtr.deal_id = {$dealId}";
        }

        $methodsModel = new Methods();

        $result = [];

        $sql = $this->DB->Query(
            "select distinct ugtp.method_id 
                    from ulab_material_to_request as umtr
                    inner join ulab_gost_to_probe as ugtp on ugtp.material_to_request_id = umtr.id
                    where {$where}"
        );

        while ($row = $sql->Fetch()) {
            $result[] = $methodsModel->get($row['method_id']);
        }

        return $result;
    }


    /**
     * @param int $dealId
     * @return array
     */
    public function getAssignedFromTz($dealId = 0)
    {
        $where = "umtr.deal_id >" . DEAL_NEW_RESULT;
        if ( !empty($dealId) ) {
            $where = "umtr.deal_id = {$dealId}";
        }

        $userModel = new User();

        $result = [];
        $seenAssigned = [];

        $sql = $this->DB->Query(
            "select distinct ugtp.assigned_id 
                    from ulab_material_to_request as umtr
                    inner join ulab_gost_to_probe as ugtp on ugtp.material_to_request_id = umtr.id
                    where {$where}"
        );

        while ($row = $sql->Fetch()) {
            foreach ($this->normalizeAssignedIds($row['assigned_id']) as $assignedId) {
                if (isset($seenAssigned[$assignedId])) {
                    continue;
                }

                $seenAssigned[$assignedId] = true;
                $userData = $userModel->getUserData($assignedId);

                if (!empty($userData)) {
                    $result[] = $userData;
                }
            }
        }

        return $result;
    }


    /**
     * получает сумму цен методик
     * @param $dealId
     * @return int|float
     */
    public function getPrice($dealId)
    {
        if (empty($dealId)) {
            return 0;
        }

        $sql = $this->DB->Query("
            select sum(gost.price) as price 
            from ulab_gost_to_probe as gost
            inner join ulab_material_to_request as material on material.id = gost.material_to_request_id
            where material.deal_id = {$dealId}
        ")->Fetch();

        if ( isset($sql['price']) ) {
            return (float) $sql['price'];
        } else {
            return 0;
        }
    }


    /**
     * обновляем цену, учитываем скидку
     * @param $dealId
     * @return array
     */
    public function updatePrice($dealId)
    {
        $requestModel = new Request();

        $price = $this->getPrice($dealId);
        $priceDiscount = $price;

        $tzData = $requestModel->getTzByDealId($dealId);

        if ( $tzData['discount_type'] == 'percent' ) {
            $priceDiscount -= $price * $tzData['DISCOUNT'] / 100;
        } elseif ( $tzData['discount_type'] == 'rub' ) {
            $priceDiscount -= $tzData['DISCOUNT'];
        }

        if ( $priceDiscount < 0 ) {
            $priceDiscount = 0;
        }

        $requestModel->updateTz($dealId, ['PRICE' => $price, 'price_discount' => $priceDiscount]);

        return [
            'price' => $price,
            'price_discount' => $priceDiscount,
            'price_ru' => StringHelper::priceFormatRus($priceDiscount),
        ];
    }

    public function checkDogovorPrice($dealId)
    {
        $priceArray = $this->DB->Query("SELECT PRICE, price_discount FROM ba_tz WHERE ID_Z = '{$dealId}'")->Fetch();
        $dogovorPrice = $this->DB->Query(
            "
            SELECT d.dogovor_price
            FROM DEALS_TO_CONTRACTS dtc
            LEFT JOIN DOGOVOR d ON d.ID = dtc.ID_CONTRACT
            WHERE dtc.ID_DEAL = '{$dealId}'
            "
        )->Fetch()['dogovor_price'];

        if(!$dogovorPrice || $dogovorPrice == '0.00') return false;

        $checkPrice = $priceArray['PRICE'];

        if($priceArray['price_discrount']) $checkPrice = $priceArray['price_discrount'];

        return $checkPrice > $dogovorPrice;
    }

    public function getTzIdByDealId(int $dealId)
    {
        $result = $this->DB->Query("SELECT ID FROM `ba_tz` WHERE ID_Z = {$dealId}")->Fetch();

        if ($result === false) {
            return 0;
        }

        return $result['ID'];
    }

    public function getTzIdByActId(int $actId)
    {
        $result = $this->DB->Query("SELECT ID_TZ FROM ACT_BASE WHERE ID = '{$actId}'")->Fetch();

        if ($result === false) {
            return 0;
        }

        return $result['ID_TZ'];
    }

    public function getDealIdByActId(int $actId)
    {
        $result = $this->DB->Query("SELECT ID_Z FROM ACT_BASE WHERE ID = '{$actId}'")->Fetch();

        if ($result === false) {
            return 0;
        }

        return $result['ID_Z'];
    }

    public function getDealIdByTzId(int $tzId): int
    {
        $result = $this->DB->Query("SELECT ID_Z FROM `ba_tz` WHERE ID = {$tzId}")->Fetch();

        if ($result === false) {
            return 0;
        }

        return (int)$result['ID_Z'];
    }

    public function getKP($tzId)
    {
        return $this->DB->Query("SELECT * FROM `KP` WHERE `TZ_ID` = {$tzId}")->Fetch();
    }

    public function getContracts($dealId)
    {
        return $this->DB->Query("SELECT * FROM `DEALS_TO_CONTRACTS` WHERE `ID_DEAL` = {$dealId}")->Fetch();
    }


    /**
     * Порядковые номера проб внутри группы (объект + экземпляр объекта) по сделке.
     * Нужны для подписи «Не присвоен шифр #N»: probe_number после удаления/копирования
     * может содержать дыры, а подпись должна идти подряд с единицы.
     * @param int $dealId
     * @return array [probe_id => rank (с 1)]
     */
    public function getProbeRankMap($dealId)
    {
        $dealId = (int)$dealId;
        $map = [];
        if ($dealId <= 0) {
            return $map;
        }

        $sql = $this->DB->Query(
            "SELECT id, material_id, material_number
             FROM ulab_material_to_request
             WHERE deal_id = {$dealId}
             ORDER BY material_id ASC, material_number ASC, probe_number ASC, id ASC"
        );

        $counters = [];
        while ($row = $sql->Fetch()) {
            $key = $row['material_id'] . '|' . $row['material_number'];
            $counters[$key] = ($counters[$key] ?? 0) + 1;
            $map[(int)$row['id']] = $counters[$key];
        }

        return $map;
    }

    /**
     * @param $dealId
     * @param $filter
     * @return array
     */
    public function getMaterialProbeJournal($dealId, $filter)
    {
        $where = "";
        $limit = "";
        $order = [
            'by' => 'b.ID',
            'dir' => 'DESC'
        ];

        if ( !empty($filter) ) {
            // из $filter собирать строку $where тут
            // формат такой: $where .= "что-то = чему-то AND ";
            // или такой:    $where .= "что-то LIKE '%чему-то%' AND ";
            // слева без пробела, справа всегда AND пробел

            // работа с фильтрами
            if ( !empty($filter['search']) ) {
                // ид материалов из таблицы materials
                if ( isset($filter['search']['material_id']) ) {
                    $where .= "mtr.material_id = '{$filter['search']['material_id']}' AND ";
                }
                // шифр пробы №акт.поряд_номер/год
                if (isset($filter['search']['cipher'])) {
                    $input = trim((string)$filter['search']['cipher']);

                    if ($input !== '') {
                        $parts = preg_split('/\s*,\s*/', $input, -1, PREG_SPLIT_NO_EMPTY);

                        $exactClauses = [];   // условия для точных совпадений
                        $rangeClauses = [];   // условия для диапазонов

                        // Парсим шифр: "277.1", "277.1/26", "277.1/25" и т.д.
                        $parse = function(string $s): ?array {
                            $s = trim($s);
                            if ($s === '') return null;

                            // Поддерживаем форматы: "277.1", "277.1/26", "277.1/25" и т.д.
                            if (preg_match('~^(\d+)\.(\d+)(?:/(\d+))?$~', $s, $m)) {
                                $num   = (int)$m[1];  // 277
                                $party = (int)$m[2];  // 1,2,3...
                                $suffix = isset($m[3]) ? (int)$m[3] : null; // 26, 25, 24 или null

                                return [
                                    'num'    => $num,
                                    'party'  => $party,
                                    'suffix' => $suffix,
                                    'cipher' => $num . '.' . $party . ($suffix ? '/' . $suffix : ''),
                                ];
                            }
                            return null;
                        };

                        foreach ($parts as $p) {
                            $p = trim($p);
                            if ($p === '') continue;

                            // Проверяем, является ли это диапазоном "a-b"
                            if (preg_match('/^(.+?)\s*-\s*(.+)$/u', $p, $m)) {
                                $from = $parse($m[1]);
                                $to   = $parse($m[2]);

                                if ($from && $to) {
                                    // Если номер одинаковый (например, 277.1-277.11)
                                    if ($from['num'] === $to['num']) {
                                        $num = $from['num'];
                                        $a = $from['party'];
                                        $b = $to['party'];
                                        if ($a > $b) {
                                            [$a, $b] = [$b, $a];
                                        }

                                        // Извлекаем номер и party из шифра, игнорируя суффикс
                                        $rangeClauses[] =
                                            "CAST(SUBSTRING_INDEX(mtr.cipher, '.', 1) AS UNSIGNED) = $num 
                             AND CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(mtr.cipher, '/', 1), '.', -1), ' ', 1) AS UNSIGNED) BETWEEN $a AND $b";
                                    } else {
                                        // Диапазон между разными номерами (например, 277.1-278.5)
                                        // Создаём условие: номер и party в заданных пределах
                                        $rangeClauses[] =
                                            "(CAST(SUBSTRING_INDEX(mtr.cipher, '.', 1) AS UNSIGNED) > {$from['num']} 
                              OR (CAST(SUBSTRING_INDEX(mtr.cipher, '.', 1) AS UNSIGNED) = {$from['num']} 
                                  AND CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(mtr.cipher, '/', 1), '.', -1), ' ', 1) AS UNSIGNED) >= {$from['party']}))
                             AND
                             (CAST(SUBSTRING_INDEX(mtr.cipher, '.', 1) AS UNSIGNED) < {$to['num']} 
                              OR (CAST(SUBSTRING_INDEX(mtr.cipher, '.', 1) AS UNSIGNED) = {$to['num']} 
                                  AND CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(mtr.cipher, '/', 1), '.', -1), ' ', 1) AS UNSIGNED) <= {$to['party']}))";
                                    }
                                }
                                continue;
                            }

                            // Одиночное значение
                            $one = $parse($p);
                            if ($one) {
                                // Создаём условие, которое ищет шифр независимо от суффикса
                                $num = $one['num'];
                                $party = $one['party'];

                                if ($one['suffix'] !== null) {
                                    // Если указан конкретный суффикс (например, /26), ищем точное совпадение
                                    $exactClauses[] = "(CAST(SUBSTRING_INDEX(mtr.cipher, '.', 1) AS UNSIGNED) = $num 
                                       AND CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(mtr.cipher, '/', 1), '.', -1), ' ', 1) AS UNSIGNED) = $party 
                                       AND SUBSTRING_INDEX(mtr.cipher, '/', -1) = '{$one['suffix']}')";
                                } else {
                                    // Если суффикс не указан, ищем по номеру и party, игнорируя суффикс
                                    $exactClauses[] = "(CAST(SUBSTRING_INDEX(mtr.cipher, '.', 1) AS UNSIGNED) = $num 
                                       AND CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(mtr.cipher, '/', 1), '.', -1), ' ', 1) AS UNSIGNED) = $party)";
                                }
                            }
                        }

                        $clauses = [];

                        // Добавляем условия для точных совпадений
                        if (!empty($exactClauses)) {
                            $clauses[] = "(" . implode(" OR ", $exactClauses) . ")";
                        }

                        // Добавляем условия для диапазонов
                        if (!empty($rangeClauses)) {
                            $clauses[] = "(" . implode(" OR ", $rangeClauses) . ")";
                        }

                        if (!empty($clauses)) {
                            $where .= "(" . implode(" OR ", $clauses) . ") AND ";
                        }
                    }
                }

                if ( isset($filter['search']['group2']) ) {
                    $where .= "mg.name LIKE '%{$filter['search']['group2']}%' and ";
                }
                if ( isset($filter['search']['mark']) ) {
                    $where .= "mtr.name_for_protocol LIKE '%{$filter['search']['mark']}%' and ";
                }
                if ( isset($filter['search']['lab_id']) ) {
                    $str = implode(',', $filter['search']['lab_id']);
                    $where .= "uml.lab_id in ({$str}) AND ";
                }
            }

            // работа с пагинацией
            if ( isset($filter['paginate']) ) {
                $offset = 0;
                // количество строк на страницу
                if ( isset($filter['paginate']['length']) && $filter['paginate']['length'] > 0 ) {
                    $length = $filter['paginate']['length'];

                    if ( isset($filter['paginate']['start']) && $filter['paginate']['start'] > 0 ) {
                        $offset = $filter['paginate']['start'];
                    }
                    $limit = "LIMIT {$offset}, {$length}";
                }
            }
        }
        $where .= "1 ";

        $data = $this->DB->Query(
            "SELECT 
                        mtr.*, m.NAME as material_name, COUNT(DISTINCT gtp.id) as count_methods, mg.name as material_group_name
                    FROM ulab_material_to_request as mtr
                    inner join MATERIALS as m ON m.ID = mtr.material_id
                    left join materials_groups as mg ON mtr.group = mg.id
                    left join ulab_gost_to_probe as gtp on gtp.material_to_request_id = mtr.id
                    left join ulab_methods as method on method.id = gtp.method_id
                    left join ulab_methods_lab as uml on uml.method_id = method.id
                    WHERE mtr.deal_id = {$dealId} and {$where}
                    group by mtr.id
                    ORDER BY mtr.material_number asc, mtr.probe_number asc {$limit}"
        );

        $dataTotal = $this->DB->Query(
            "SELECT DISTINCT 
                        mtr.id
                    FROM ulab_material_to_request as mtr
                    inner join MATERIALS as m ON m.ID = mtr.material_id
                    left join materials_groups as mg ON mtr.group = mg.id
                    left join ulab_gost_to_probe as gtp on gtp.material_to_request_id = mtr.id
                    left join ulab_methods as method on method.id = gtp.method_id
                    left join ulab_methods_lab as uml on uml.method_id = method.id
                    WHERE mtr.deal_id = {$dealId}"
        )->SelectedRowsCount();

        $dataFiltered = $this->DB->Query(
            "SELECT DISTINCT 
                        mtr.id
                    FROM ulab_material_to_request as mtr
                    inner join MATERIALS as m ON m.ID = mtr.material_id
                    left join materials_groups as mg ON mtr.group = mg.id
                    left join ulab_gost_to_probe as gtp on gtp.material_to_request_id = mtr.id
                    left join ulab_methods as method on method.id = gtp.method_id
                    left join ulab_methods_lab as uml on uml.method_id = method.id
                    WHERE mtr.deal_id = {$dealId} and {$where}"
        )->SelectedRowsCount();

        $result = [];
        $rankMap = $this->getProbeRankMap($dealId);

        while ($row = $data->Fetch()) {

            $row['probe_rank'] = $rankMap[(int)$row['id']] ?? ((int)$row['probe_number'] + 1);
            if ( empty($row['cipher']) ) {
                $row['cipher'] = "Не присвоен шифр #{$row['probe_rank']}";
            }

            $result[] = $row;
        }

        $result['recordsTotal'] = $dataTotal;
        $result['recordsFiltered'] = $dataFiltered;

        return $result;
    }


    /**
     * @param $dealId
     * @param $filter
     * @return array
     */
    public function getMethodJournal($dealId, $filter)
    {
        $userModel = new User();

        $where = "";
        $limit = "";
        $order = [
            'by' => 'b.ID',
            'dir' => 'DESC'
        ];

        if ( !empty($filter) ) {
            // из $filter собирать строку $where тут
            // формат такой: $where .= "что-то = чему-то AND ";
            // или такой:    $where .= "что-то LIKE '%чему-то%' AND ";
            // слева без пробела, справа всегда AND пробел

            // работа с фильтрами
            if ( !empty($filter['search']) ) {
                // ид материалов из таблицы materials
                if ( isset($filter['search']['probe_id']) ) {
                    $in = implode(', ', $filter['search']['probe_id']);
                    $where .= "mtr.id in ({$in}) AND ";
                }
            }

            // работа с пагинацией
            if ( isset($filter['paginate']) ) {
                $offset = 0;
                // количество строк на страницу
                if ( isset($filter['paginate']['length']) && $filter['paginate']['length'] > 0 ) {
                    $length = $filter['paginate']['length'];

                    if ( isset($filter['paginate']['start']) && $filter['paginate']['start'] > 0 ) {
                        $offset = $filter['paginate']['start'];
                    }
                    $limit = "LIMIT {$offset}, {$length}";
                }
            }
        }
        $where .= "1 ";

        $data = $this->DB->Query(
            "
    SELECT
        mtr.cipher,
        mtr.material_number,
        mtr.probe_number,

        m.NAME AS material_name,

        gtp.*,

        methods.id AS method_id,
        methods.name AS method_name,
        methods.clause,
        methods.in_field,
        methods.is_extended_field,
        methods.is_confirm,
        methods.is_actual,

        gost.reg_doc,
        gost.year,

        (
            SELECT JSON_ARRAYAGG(
                JSON_OBJECT(
                    'id', tu.id,
                    'reg_doc', tu.reg_doc,
                    'year', tu.year,
                    'clause', tu.clause,
                    'measured_properties_name', tu.measured_properties_name
                )
            )
            FROM ulab_gost_to_probe_nd AS l
            INNER JOIN ulab_tech_condition AS tu
                ON tu.id = l.tech_condition_id
            WHERE l.gtp_id = gtp.id
        ) AS nd_json

    FROM ulab_material_to_request AS mtr

    INNER JOIN MATERIALS AS m
        ON m.ID = mtr.material_id

    INNER JOIN ulab_gost_to_probe AS gtp
        ON gtp.material_to_request_id = mtr.id

    INNER JOIN ulab_methods AS methods
        ON gtp.new_method_id = methods.id

    INNER JOIN ulab_gost AS gost
        ON gost.id = methods.gost_id

    WHERE
        mtr.deal_id = {$dealId}
        AND {$where}

    ORDER BY
        mtr.material_number ASC,
        mtr.probe_number ASC,
        gtp.gost_number ASC

    {$limit}
    "
        );


        /**
         * Общее количество строк
         */
        $dataTotal = $this->DB->Query(
            "
    SELECT
        gtp.id

    FROM ulab_material_to_request AS mtr

    INNER JOIN MATERIALS AS m
        ON m.ID = mtr.material_id

    INNER JOIN ulab_gost_to_probe AS gtp
        ON gtp.material_to_request_id = mtr.id

    INNER JOIN ulab_methods AS methods
        ON gtp.new_method_id = methods.id

    INNER JOIN ulab_gost AS gost
        ON gost.id = methods.gost_id

    WHERE
        mtr.deal_id = {$dealId}
    "
        )->SelectedRowsCount();


        /**
         * Количество строк после фильтрации
         */
        $dataFiltered = $this->DB->Query(
            "
    SELECT
        gtp.id

    FROM ulab_material_to_request AS mtr

    INNER JOIN MATERIALS AS m
        ON m.ID = mtr.material_id

    INNER JOIN ulab_gost_to_probe AS gtp
        ON gtp.material_to_request_id = mtr.id

    INNER JOIN ulab_methods AS methods
        ON gtp.new_method_id = methods.id

    INNER JOIN ulab_gost AS gost
        ON gost.id = methods.gost_id

    WHERE
        mtr.deal_id = {$dealId}
        AND {$where}
    "
        )->SelectedRowsCount();

        $result = [];
        $rankMap = $this->getProbeRankMap($dealId);

        while ($row = $data->Fetch()) {

            if ( empty($row['cipher']) ) {
                $number = $rankMap[(int)$row['material_to_request_id']] ?? ((int)$row['probe_number'] + 1);
                $row['cipher'] = "Не присвоен шифр #{$number}";
            }

            $row['material_probe'] = "{$row['material_name']} | {$row['cipher']}";

            $strMpName = StringHelper::removeSpace($row['method_name']);
            $clause = StringHelper::removeSpace($row['clause']);
            $strYear = !empty($row['year']) ? "-{$row['year']}" : '';
            $strClause = !empty($clause) ? " {$clause}" : '';
            $row['method_view_name'] = "{$row['reg_doc']}{$strYear}{$strClause} | {$strMpName}";

//            if ( !empty($row['tu_reg_doc']) ) {
//                $strMpName = StringHelper::removeSpace($row['measured_properties_name']);
//                $clause = StringHelper::removeSpace($row['tu_clause']);
//                $strYear = !empty($row['tu_year']) ? "-{$row['tu_year']}" : '';
//                $strClause = !empty($clause) ? " {$clause}" : '';
//                $row['tu_view_name'] = "{$row['tu_reg_doc']}{$strYear}{$strClause} | {$strMpName}";
//            } else {
//                $row['tu_view_name'] = "--/--";
//            }
            $row['nd_list'] = [];

            if (!empty($row['nd_json'])) {
                $nds = json_decode($row['nd_json'], true);

                if (is_array($nds)) {
                    foreach ($nds as $tu) {
                        $strMpName = StringHelper::removeSpace($tu['measured_properties_name'] ?? '');
                        $clause = StringHelper::removeSpace($tu['clause'] ?? '');
                        $strYear = !empty($tu['year']) ? "-{$tu['year']}" : '';
                        $strClause = !empty($clause) ? " {$clause}" : '';

                        $view = "{$tu['reg_doc']}{$strYear}{$strClause}";
                        if (!empty($strMpName)) {
                            $view .= " | {$strMpName}";
                        }

                        $row['nd_list'][] = [
                            'id' => (int)($tu['id'] ?? 0),
                            'view_name' => $view
                        ];
                    }
                }
            }

            $row['gost_number']++;

            $row['assigned_name'] = 'Не назначен';

            $assignedNames = [];
            foreach ($this->normalizeAssignedIds($row['assigned_id']) as $assignedId) {
                $user = $userModel->getUserData($assignedId);

                if (!empty($user['short_name'])) {
                    $assignedNames[] = $user['short_name'];
                }
            }

            if (!empty($assignedNames)) {
                $row['assigned_name'] = implode(', ', $assignedNames);
            }

            $result[] = $row;
        }

        $result['recordsTotal'] = $dataTotal;
        $result['recordsFiltered'] = $dataFiltered;

        return $result;
    }


    /**
     * @param int $dealId
     * @return array
     */
    public function getContractByDealId(int $dealId): array
    {
        $result = [];

        $contract = $this->DB->Query(
            "SELECT d_c.*, d_c.ID d_c_id, d.*, d.ID d_id 
                    FROM DEALS_TO_CONTRACTS d_c 
                    INNER JOIN DOGOVOR d ON d_c.ID_CONTRACT=d.ID 
                    WHERE d_c.ID_DEAL = {$dealId}")->Fetch();

        if (is_array($contract) && count($contract) > 0) {
            if (!empty($contract['DATE'])) {
                $ts = strtotime($contract['DATE']);
                if ($ts !== false) {
                    $contract['DATE'] = date("d.m.Y", $ts);
                }
            }
            $result = $contract;
        }

        return $result;
    }


    /**
     * @param $dealId
     * @return array|false
     */
    public function getDogovor($dealId)
    {
        $result = $this->DB->Query("SELECT DOGOVOR_NUM FROM `ba_tz` WHERE ID_Z = {$dealId} ")->Fetch();

        if ( !empty($result) ) {
            $idDogovorArr = explode('ID', $result['DOGOVOR_NUM']);

            if (isset($idDogovorArr[1])) {
                $idDogovor = $idDogovorArr[1];
            } else {
                $idDogovor = $idDogovorArr[0];
            }
        } else {
            return [];
        }

        return $this->DB->Query("SELECT * FROM `DOGOVOR` WHERE ID = '{$idDogovor}'")->Fetch();
    }

    public function getActBase($dealId)
    {
        $result = $this->DB->Query("SELECT * FROM `ACT_BASE` WHERE `ID_Z` = {$dealId} order by id desc ")->Fetch();
        $date = strtotime($result['ACT_DATE']);
        $result['date_ru'] = StringHelper::dateRu($result['ACT_DATE']);
        $result['year'] = (int)date("Y", $date)%10 ? substr(date("Y", $date), -2) : date("Y", $date);

        return $result;
    }

    public function getActBaseWithActId($actId)
    {
        $result = $this->DB->Query("SELECT * FROM `ACT_BASE` WHERE `ID` = {$actId} order by id desc ")->Fetch();
        $date = strtotime($result['ACT_DATE']);
        $result['date_ru'] = StringHelper::dateRu($result['ACT_DATE']);
        $result['year'] = (int)date("Y", $date)%10 ? substr(date("Y", $date), -2) : date("Y", $date);

        return $result;
    }

    public function getAct($tzId)
    {
        return $this->DB->Query("SELECT * FROM `ACT` WHERE `TZ_ID` = {$tzId}")->Fetch();
    }

    public function getActVr($tzId)
    {
        return $this->DB->Query("SELECT * FROM `AKT_VR` WHERE `TZ_ID`= {$tzId}")->Fetch();
    }

    public function getProtocols($tzId)
    {

        $result = $this->DB->Query("SELECT * FROM `PROTOCOLS` WHERE `ID_TZ` = {$tzId}");

        $return = [];

        while ($row = $result->Fetch()) {
            $return[] = $row;
        }

        return $return;
    }

    public function getTzDoc($tzId)
    {
        return $this->DB->Query("SELECT *, year(`DATE`) as `year` FROM `TZ_DOC` WHERE `TZ_ID` = {$tzId}")->Fetch();
    }

    /**
     * @deprecated
     *@return array
     */
    public function getQuarry(): array
    {
        $result = [];

        $quarry = $this->DB->Query("SELECT * FROM `Quarry` ORDER BY name");

        while ($row = $quarry->Fetch()) {
            $result[] = $row;
        }

        return $result;
    }

    public function getTzByDealId(int $dealId)
    {
        $result = [];

        $baTz = $this->DB->Query("SELECT * FROM `ba_tz` WHERE `ID_Z` = {$dealId} ");

        while ($row = $baTz->Fetch()) {
            //TODO: deserialize
            $addMails = unserialize($row['SAVE_MAIL']);

            $row['addMail'] = [];
            foreach ($addMails as $mail) {
                if ( !empty($mail) ) {
                    $row['addMail'][] = $mail;
                }
            }

            $tz = unserialize($row['TZ']);
            $row['TZ'] = $tz;

            $probe = unserialize($row['PROBE']);
            $row['PROBE'] = $probe;

            $row['add_info'] = json_decode((string)($row['add_info'] ?? ''), true);
            $row['add_info'] = is_array($row['add_info']) ? $row['add_info'] : [];

            $regx = "/(\d+)$/";
            preg_match($regx, $row['DOGOVOR_NUM'], $match);
            $row['DOGOVOR_NUM'] = $match[1] ?? '';

            if ( !empty($row['PRICE']) ) {
                $row['PRICE'] = StringHelper::priceFormatRus($row['PRICE']);
            } else {
                $row['PRICE'] = '--';
            }

            $result = $row;
        }

        return $result;
    }


    /**
     * @param int $tzId
     * @return array
     */
    public function getTzByTzId(int $tzId): array
    {
        $result = [];

        $baTz = $this->DB->Query("SELECT * FROM `ba_tz` WHERE `ID` = {$tzId} ");

        while ($row = $baTz->Fetch()) {
            //TODO: deserialize
            $addMails = unserialize($row['SAVE_MAIL']);

            $row['addMail'] = [];
            foreach ($addMails as $mail) {
                if ( !empty($mail) ) {
                    $row['addMail'][] = $mail;
                }
            }

            $tz = unserialize($row['TZ']);
            $row['TZ'] = $tz;

            $probe = unserialize($row['PROBE']);
            $row['PROBE'] = $probe;

            $row['add_info'] = json_decode((string)($row['add_info'] ?? ''), true);
            $row['add_info'] = is_array($row['add_info']) ? $row['add_info'] : [];

            $regx = "/(\d+)$/";
            preg_match($regx, $row['DOGOVOR_NUM'], $match);
            $row['DOGOVOR_NUM'] = $match[1] ?? '';

            $price = 0;
            if ( !empty($row['PRICE']) ) {
                $price = (float)$row['PRICE'];

                if ( $row['discount_type'] == 'percent' ) {
                    $price = (float)$row['PRICE'];
                    $discount = (float)str_replace(',', '.', (string)$row['DISCOUNT']);

                    $price = round($price - $price * $discount / 100, 2);
                    $price -= $price * $row['DISCOUNT'] / 100;
                } elseif ( $row['discount_type'] == 'rub' ) {
                    $price -= $row['DISCOUNT'];
                }
            }

            if ( $price < 0 ) {
                $price = 0;
            }

            $row['price_discount'] = $price;
            $row['price_ru'] = StringHelper::priceFormatRus($price);

            $result = $row;
        }

        return $result;
    }


    /**
     * @deprecated
     * @param int $dealId
     * @param array $materialDataList
     * @param array $probeDataList
     * @return bool[]|string[]
     */
    public function setMaterialProbeGostToRequest(int $dealId, array $materialDataList, array $probeDataList): array
    {
        $this->DB->Query("DELETE FROM `MATERIALS_TO_REQUESTS` WHERE ID_DEAL = {$dealId}");

        $this->DB->Query("DELETE FROM `ulab_material_to_request` WHERE deal_id = {$dealId}");

        $m_number = 1;
        foreach ($materialDataList as $keyMaterial => $material) {
            $k = 1;

            $materialData = [
                'ID_DEAL' => $dealId,
                'ID_MATERIAL' => $material['id'],
                'NAME_MATERIAL' => $this->quoteStr($this->DB->ForSql($material['name'])),
                'OBIEM' => $probeDataList[$keyMaterial]
            ];

            $materialToRequestId = $this->DB->Insert('MATERIALS_TO_REQUESTS', $materialData);

            if (empty($materialToRequestId)) {
                return [
                    'error' => "Не удалось создать материал '{$material['name']}'",
                ];
            }

            $dataProbe = [
                'deal_id' => $dealId,
                'material_id' => $material['id'],
                'material_number' => $m_number
            ];

            for ($i = 0; $i < $probeDataList[$keyMaterial]; $i++) {
                $key_g = 1;

                $dataProbe['probe_number'] = $k;
                $ulabMaterialToRequest = $this->DB->Insert('ulab_material_to_request', $dataProbe);
                $k++;


                $probeData = [
                    'material_request_id' => (int)$materialToRequestId
                ];

                $probeToMaterials = $this->DB->Insert('probe_to_materials', $probeData);

                if (empty($probeToMaterials)) {
                    return [
                        'error' => "Не удалось создать пробу для материала '{$material['name']}'",
                    ];
                }

                foreach ($material['gosts']['gost_method'] as $key => $item) {

                    $gostToProbeData = [
                        'method_id' => (int)$item['id'],
                        'new_method_id' => (int)$item['id'],
                        'conditions_id' => (int)$material['gosts']['gost_conditions'][$key]['id'],
                        'tech_condition_id' => (int)$material['gosts']['gost_conditions'][$key]['id'],
                        'price' => $this->quoteStr($this->DB->ForSql($material['gosts']['price'][$key])),
                        'material_to_request_id' => $ulabMaterialToRequest,
                        'assigned_id' => $this->quoteStr($this->DB->ForSql($material['gosts']['assigned'][$key])),
                        'gost_number' => $key_g
                    ];

                    $ulabGostToProbe = $this->DB->Insert('ulab_gost_to_probe', $gostToProbeData);


                    $gostData = [
                        'probe_id' => (int)$probeToMaterials,
                        'gost_method' => (int)$item['id'],
                        'new_method_id' => (int)$item['id'],
                        'gost_conditions' => (int)$material['gosts']['gost_conditions'][$key]['id'],
                        'tech_condition_id' => (int)$material['gosts']['gost_conditions'][$key]['id'],
                        'price' => $this->quoteStr($this->DB->ForSql($material['gosts']['price'][$key])),
                        'assigned' => $this->quoteStr($this->DB->ForSql($material['gosts']['assigned'][$key]))
                    ];

                    $gostToProbe = $this->DB->Insert('gost_to_probe', $gostData);

                    if (empty($gostToProbe)) {
                        return [
                            'error' => "Не удалось создать ГОСТ для материала '{$material['name']}'",
                        ];
                    }
                    $key_g++;
                }
            }
            $m_number++;
        }

        return [
            'success' => true
        ];
    }


    /**
     * Обновить материал и госты
     * @param array $materialDataList
     * @param array $probeDataList
     * @return bool[]|string[]
     */
    public function updateMaterialProbeGostToRequest($dealId, $materialDataList, $probeDataList)
    {
        $m_number = 1;
        foreach ($materialDataList as $keyMaterial => $material) {
            $k = 1;

            $materialData = [
                'ID_DEAL' => $dealId,
                'ID_MATERIAL' => $material['id'],
                'NAME_MATERIAL' => $this->quoteStr($this->DB->ForSql($material['name'])),
                'OBIEM' => $probeDataList[$keyMaterial]
            ];

            if ( !empty($material['mtr_id']) ) {
                $this->DB->Update('MATERIALS_TO_REQUESTS', $materialData, "WHERE ID = {$material['mtr_id']}");
            } else {
                $material['mtr_id'] = $this->DB->Insert('MATERIALS_TO_REQUESTS', $materialData);
            }


            $dataProbe = [
                'deal_id' => $dealId,
                'material_id' => $material['id'],
                'material_number' => $m_number,
                'mtr_id' => $material['mtr_id'],
            ];

            $this->DB->Query("DELETE FROM `probe_to_materials` WHERE material_request_id = {$material['mtr_id']}");
            $this->DB->Query("DELETE FROM `ulab_material_to_request` WHERE probe_number > {$probeDataList[$keyMaterial]} and mtr_id = {$material['mtr_id']}");
            for ($i = 0; $i < $probeDataList[$keyMaterial]; $i++) {
                $key_g = 1;

                $dataProbe['probe_number'] = $k;

                $c = $this->DB->Query("select id from ulab_material_to_request where mtr_id = {$material['mtr_id']} and probe_number = {$k}")->Fetch();

                if ( isset($c['id']) ) {
                    $this->DB->Update('ulab_material_to_request', $dataProbe, "WHERE mtr_id = {$material['mtr_id']} and probe_number = {$k}");
                    $ulabMaterialToRequest = $c['id'];
                } else {
                    $ulabMaterialToRequest = $this->DB->Insert('ulab_material_to_request', $dataProbe);
                }

                $k++;


                $probeData = [
                    'material_request_id' => (int)$material['mtr_id']
                ];

                $probeToMaterials = $this->DB->Insert('probe_to_materials', $probeData);

                foreach ($material['gosts']['gost_method'] as $key => $item) {

                    $gostToProbeData = [
                        'method_id' => (int)$item['id'],
                        'new_method_id' => (int)$item['id'],
                        'conditions_id' => (int)$material['gosts']['gost_conditions'][$key]['id'],
                        'tech_condition_id' => (int)$material['gosts']['gost_conditions'][$key]['id'],
                        'price' => $this->quoteStr($this->DB->ForSql($material['gosts']['price'][$key])),
                        'gost_number' => $key_g,
                        'assigned_id' => $this->quoteStr($this->DB->ForSql($material['gosts']['assigned'][$key]))
                    ];

                    $c2 = $this->DB->Query("select * from ulab_gost_to_probe where material_to_request_id = {$ulabMaterialToRequest} and gost_number = {$key_g}")->SelectedRowsCount();

                    if ( $c2 ) {
                        $this->DB->Update('ulab_gost_to_probe', $gostToProbeData, "WHERE material_to_request_id = {$ulabMaterialToRequest} and gost_number = {$key_g}");
                    } else {
                        $gostToProbeData['material_to_request_id'] = $ulabMaterialToRequest;
                        $this->DB->Insert('ulab_gost_to_probe', $gostToProbeData);
                    }

                    $gostData = [
                        'probe_id' => (int)$probeToMaterials,
                        'gost_method' => (int)$item['id'],
                        'new_method_id' => (int)$item['id'],
                        'gost_conditions' => (int)$material['gosts']['gost_conditions'][$key]['id'],
                        'tech_condition_id' => (int)$material['gosts']['gost_conditions'][$key]['id'],
                        'price' => $this->quoteStr($this->DB->ForSql($material['gosts']['price'][$key])),
                        'assigned' => $this->quoteStr($this->DB->ForSql($material['gosts']['assigned'][$key]))
                    ];

                    $this->DB->Insert('gost_to_probe', $gostData);

                    $key_g++;
                }
            }
            $m_number++;
        }

        return [
            'success' => true
        ];
    }


    /**
     * @param $dealId
     * @return bool
     */
    public function isExistTz($dealId)
    {
        $sql = $this->DB->Query(
            "select 
                        ugtp.id 
                    from ulab_material_to_request as umtr
                    inner join ulab_gost_to_probe as ugtp on ugtp.material_to_request_id = umtr.id
                    where umtr.deal_id = {$dealId}"
        )->Fetch();

        return !empty($sql);
    }


    /**
     * Удаляет материал из заявки
     * @deprecated
     * @param $dealId
     * @param $materialId
     * @param $mtrId
     * @param $number
     */
    public function deleteMaterial($dealId, $materialId, $mtrId, $number)
    {
        $sql = $this->DB->Query("select * from probe_to_materials where material_request_id = {$mtrId}");

        while ($row = $sql->Fetch()) {
            $this->DB->Query("delete from gost_to_probe where probe_id = {$row['id']}");
        }

        $sql2 = $this->DB->Query("select * from ulab_material_to_request where deal_id = {$dealId} and material_id = {$materialId} and material_number = {$number}");

        while ($row = $sql2->Fetch()) {
            $this->DB->Query("delete from ulab_gost_to_probe where material_to_request_id = {$row['id']}");
        }

        $this->DB->Query("delete from probe_to_materials where material_request_id = {$mtrId}");

        $this->DB->Query("delete from ulab_material_to_request where deal_id = {$dealId} and material_id = {$materialId} and material_number = {$number}");

        $this->DB->Query("delete from MATERIALS_TO_REQUESTS where ID = {$mtrId}");
    }


    /**
     * Удаляет методику из материала
     * @param $gtpId
     * @param $dealId
     * @param $materialId
     * @param $numberGost
     * @param $number
     */
    public function deleteMaterialGost($gtpId, $dealId, $materialId, $numberGost, $number)
    {
        $sql2 = $this->DB->Query("select * from ulab_material_to_request where deal_id = {$dealId} and material_id = {$materialId} and material_number = {$number}");

        while ($row = $sql2->Fetch()) {
            $this->DB->Query("delete from ulab_gost_to_probe where material_to_request_id = {$row['id']} and gost_number = {$numberGost}");

            $sql3 = $this->DB->Query("select * from ulab_gost_to_probe where material_to_request_id = {$row['id']}");

            $i = 1;
            while ($row2 = $sql3->Fetch()) {
                $this->DB->Update('ulab_gost_to_probe', ['gost_number' => $i++], "where id = {$row2['id']}");
            }
        }

        $this->DB->Query("delete from gost_to_probe where id = {$gtpId}");
    }


    /**
     * удаляет испытание из пробы по ид
     * @param $tzId
     * @param $ugtpId
     * @return array
     */
    public function deleteProbeMethod($tzId, $ugtpId, bool $resetConfirm = true)
    {
        if ( empty($ugtpId) ) {
            return [
                'success' => false,
                'error' => "Нечего удалять"
            ];
        }

        $userModel = new User();
        $methodModel = new Methods();
        $labModel = new Lab();

        $results = $this->DB->Query(
            "select 
                ugtp.new_method_id, ugtp.measuring_sheet, ugtp.material_to_request_id, ugtp.gost_number, ugtp.actual_value as ugtp_actual_value, 
                utr.actual_value as utr_actual_value, 
                umtr.deal_id 
            from ulab_gost_to_probe as ugtp
            inner join ulab_material_to_request as umtr on umtr.id = ugtp.material_to_request_id 
            left join ulab_trial_results as utr on utr.gost_to_probe_id = ugtp.id 
            where ugtp.id = {$ugtpId}"
        )->Fetch();

        $value = json_decode($results['utr_actual_value'], true);
        $sheet = json_decode($results['measuring_sheet'], true);
        $actualValue = $results['deal_id'] >= DEAL_NEW_RESULT ? $results['ugtp_actual_value'] : $value[0];

        if ( $actualValue != '' || $sheet ) {
            return [
                'success' => false,
                'error' => "Невозможно удалить испытание, по которому уже внесены результаты"
            ];
        }

        if ( empty($results) ) {
            return [
                'success' => false,
                'error' => "Нечего удалять"
            ];
        }
        $ID_Z = $this->DB->Query("SELECT ID_Z FROM ba_tz WHERE ID = '{$tzId}'")->Fetch()['ID_Z'];

        $methodId = $this->DB->Query("SELECT method_id FROM ulab_gost_to_probe WHERE id = '{$ugtpId}'")->Fetch()['method_id'];
        $labs = $methodModel->getLab($methodId);
        foreach ((array)$labs as $lab) {
            // getLab() отдаёт id лабораторий (строки), а не строки таблицы: обращение $lab['lab_id']
            // давало «Cannot access offset of type string on string» при удалении методики.
            $l = is_array($lab) ? (int)($lab['lab_id'] ?? $lab['id'] ?? 0) : (int)$lab;
            if ($l <= 0) {
                continue;
            }
            $user222 = $userModel->checkHeader($labModel->getDepartmentIdByLabId($l));
            $user2222 = (int)($user222['user_id'] ?? 0);
            $info = $this->DB->Query("select * from ulab_tz_lab_duration where deal_id = {$ID_Z} and lab_id = {$l}")->Fetch();
            if (!empty($info)) {
                $info3 = $this->DB->Query("select date_reply from CHECK_TZ where tz_id = {$tzId} and leader = {$user2222}")->Fetch();
                $info['date_start'] = $info['date_start'] . '. (Утверждено: ' . date('Y-m-d H:i:s', strtotime($info3['date_reply'] ?? '')) . ')';
                $this->DB->Query("INSERT INTO ulab_tz_lab_duration_history(deal_id, lab_id, date_start, days) VALUES('{$info['deal_id']}', '{$info['lab_id']}', '{$info['date_start']}', '{$info['days']}')");
            }
            $this->DB->Query("delete from ulab_tz_lab_duration where deal_id = {$ID_Z} and lab_id = {$l}");
        }
        $this->DB->Query("delete from ulab_gost_to_probe where id = {$ugtpId}");

        $sql = $this->DB->Query(
            "select id 
                    from ulab_gost_to_probe 
                    where material_to_request_id = {$results['material_to_request_id']} and gost_number > {$results['gost_number']} 
                    order by gost_number asc"
        );

        $i = $results['gost_number'];
        while ($row = $sql->Fetch()) {
            $this->DB->Update('ulab_gost_to_probe', ['gost_number' => $i++], "where id = {$row['id']}");
        }

        // обновляем цены у заявки
        $price = $this->updatePrice($results['deal_id']);
        // обновляем материалы в ba_tz
        $this->updateMaterialInDeal($results['deal_id']);

        // обновляем подтверждение
        $sql2 = $this->DB->Query(
            "select new_method_id 
                from ulab_gost_to_probe 
                where material_to_request_id = {$results['material_to_request_id']}"
        );

        $labs = $methodModel->getLab($results['new_method_id']);

        $arrLabs = [];
        while ($row = $sql2->Fetch()) {
            $currentLabs = $methodModel->getLab($row['new_method_id']);

            foreach ($currentLabs as $value) {
                $arrLabs[] = $value;
            }

//            $arrLabs[] = $methodModel->getLab($row['new_method_id']);
        }

        foreach ($labs as $lab) {
            $user = $userModel->checkHeader($labModel->getDepartmentIdByLabId($lab));

            if ( !empty($arrLabs) && !in_array($lab, $arrLabs) ) {
                // В заявке не осталось методик этой лаборатории — руководитель больше не нужен.
                $this->deleteConfirmForUser($tzId, $user['user_id']);
            } elseif ($resetConfirm) {
                $this->clearConfirmForUser($tzId, $user['user_id']);
            }
        }

        return [
            'success' => true,
            'data' => $price,
        ];
    }


    /**
     * @param $data
     */
    public function changeGostNumber($data)
    {
        foreach ($data as $row) {
            $this->DB->Update('ulab_gost_to_probe', ['gost_number' => $row['newPosition']], "where id = {$row['id']}");
        }
    }


    /**
     * @param $tzId
     * @param $ugtpId
     * @param $data - ['key' => val]
     * @return array
     */
    public function updateProbeGost($tzId, $ugtpId, $data, bool $resetConfirm = true)
    {
        if ( empty($data) ) {
            return [
                'success' => false,
                'error' => "Невозможно обновить"
            ];
        }

        if ( empty($ugtpId) ) {
            return [
                'success' => false,
                'error' => "Нечего обновлять"
            ];
        }

        $requestModel = new Request();
        $userModel = new User();
        $labModel = new Lab();
        $methodModel = new Methods();

        $userData = $userModel->getUserData($_SESSION['SESS_AUTH']['USER_ID']);

        $dealId = $requestModel->getDealIdByTzId($tzId);

        if ( isset($data['price']) && !in_array(23, $userData['groups'])/* && $_SESSION['SESS_AUTH']['USER_ID'] != 60*/ ) {
            $info = $requestModel->getTzByDealId($dealId);
            if ($info['TYPE_ID'] == 'SALE') {
                return [
                    'success' => false,
                    'error' => "Нет прав для изменения цены"
                ];
            }
        }

        if ( isset($data['new_method_id']) ) {
            $method = $methodModel->get($data['new_method_id']);

            $data['price'] = $method['price'];
            $data['assigned_id'] = '';
        }

        if ( $resetConfirm && (isset($data['new_method_id']) || isset($data['tech_condition_id'])) ) {
            $ugtpInfo = $this->getGostToProbe($ugtpId);

            $methodIdList[] = $ugtpInfo['method_id'];

            if ( isset($data['new_method_id']) && $ugtpInfo['method_id'] !== $data['new_method_id'] ) {
                $methodIdList[] = $data['new_method_id'];
            }

            foreach ($methodIdList as $methodId) {
                $labs = $methodModel->getLab($methodId);


                foreach ($labs as $lab) {
                    $user = $userModel->checkHeader($labModel->getDepartmentIdByLabId($lab));

                    if (empty($user) || in_array($lab, [5, 6])) {
                        continue;
                    }

                    $this->clearConfirmForUser($tzId, $user['user_id']);
                }
            }
        }

        $dealId = $requestModel->getDealIdByTzId($tzId);

        if (isset($data['assigned_id'])) {
            $data['assigned_id'] = $this->serializeAssignedIds($data['assigned_id']);
            $data['assigned_id'] = "'" . $data['assigned_id'] . "'";
        }

        $this->DB->Update('ulab_gost_to_probe', $data, "where id = {$ugtpId}");


        // обновляем цены у заявки
        $price = $this->updatePrice($dealId);

        $this->updateAssigned($dealId);

        return [
            'success' => true,
            'data' => $price,
        ];
    }


    /**
     * @param $dealId
     * @param $oldMaterial
     * @param $newMaterialId
     */
    public function updateMaterialTz($dealId, $oldMaterial, $newMaterialId)
    {
        $dealId = (int)$dealId;
        $oldMaterial = (int)$oldMaterial;
        $newMaterialId = (int)$newMaterialId;
        if ($dealId <= 0 || $oldMaterial <= 0 || $newMaterialId <= 0 || $oldMaterial === $newMaterialId) {
            return;
        }

        // Сохраняем номер исходной группы и, если целевой материал уже есть в заявке,
        // берём номер его группы. Без этого после объединения материалов строки с
        // одинаковыми probe_number показывались как повторные «Не присвоен шифр #1».
        $source = $this->DB->Query(
            "SELECT MIN(material_number) AS material_number
             FROM ulab_material_to_request
             WHERE deal_id = {$dealId} AND material_id = {$oldMaterial}"
        )->Fetch();
        if (empty($source) || $source['material_number'] === null) {
            return;
        }

        $target = $this->DB->Query(
            "SELECT MIN(material_number) AS material_number
             FROM ulab_material_to_request
             WHERE deal_id = {$dealId} AND material_id = {$newMaterialId}"
        )->Fetch();

        $this->DB->Update(
            'ulab_material_to_request',
            ['material_id' => $newMaterialId],
            "where deal_id = {$dealId} and material_id = {$oldMaterial}"
        );

        $materialNumber = ($target && $target['material_number'] !== null)
            ? (int)$target['material_number']
            : (int)$source['material_number'];
        $this->DB->Query(
            "UPDATE ulab_material_to_request
             SET material_number = {$materialNumber}
             WHERE deal_id = {$dealId} AND material_id = {$newMaterialId}"
        );

        // Объединённая группа получает непрерывные номера проб. Сначала сохраняем
        // прежний порядок (номер группы/пробы), затем ID — для стабильного результата.
        $rows = $this->DB->Query(
            "SELECT id
             FROM ulab_material_to_request
             WHERE deal_id = {$dealId} AND material_id = {$newMaterialId}
             ORDER BY probe_number ASC, id ASC"
        );
        $probeNumber = 0;
        while ($row = $rows->Fetch()) {
            $probeId = (int)$row['id'];
            $this->DB->Query(
                "UPDATE ulab_material_to_request
                 SET material_number = {$materialNumber}, probe_number = {$probeNumber}
                 WHERE id = {$probeId} AND deal_id = {$dealId}"
            );
            $probeNumber++;
        }

        // обновляем материалы в ba_tz
        $this->updateMaterialInDeal($dealId);
    }


    /**
     * @param $umtrId
     * @param $data
     */
    public function updateProbeInfo($umtrId, $data)
    {
        // Обновляем флаг только если он явно передан. Это важно для частичных
        // черновых операций, например inline-редактирования маркировки.
        if (array_key_exists('is_only_name_for_protocol', $data)) {
            $data['is_only_name_for_protocol'] = (int)((bool)$data['is_only_name_for_protocol']);
        }

        $sqlData = $this->prepearTableData('ulab_material_to_request', $data);

        $this->DB->Update('ulab_material_to_request', $sqlData, "where id = {$umtrId}");
    }


    /**
     * @param $dealId
     */
    public function updateMaterialInDeal($dealId)
    {
        $select = $this->DB->Query(
            "select GROUP_CONCAT(distinct m.`name` SEPARATOR ', ') as material 
            from ulab_material_to_request as umtr
            inner join MATERIALS as m on m.ID = umtr.material_id
            where umtr.deal_id = {$dealId}"
        )->Fetch();

        $this->DB->Update("ba_tz", ['MATERIAL' => "'{$select['material']}'"], "where ID_Z = {$dealId}");
    }


    /**
     * удаляет пробу и испытания
     * @param $probeId
     * @return array
     */
    public function deleteProbe($dealId, $probeId)
    {
        $probeData = $this->DB->Query(
            "select *
            from ulab_material_to_request 
            where id = {$probeId}"
        )->Fetch();

        if ( !empty($probeData['in_act']) ) {
            return [
                'success' => false,
                'error' => "Невозможно удалить пробу, по которой сформирован акт."
            ];
        }

        $sql = $this->DB->Query(
            "select ugtp.id, ugtp.measuring_sheet, 
                utr.actual_value utr_actual_value, ugtp.actual_value ugtp_actual_value, 
                umtr.deal_id 
            from ulab_gost_to_probe ugtp
            left join ulab_trial_results utr on utr.gost_to_probe_id = ugtp.id 
            left join ulab_material_to_request umtr on umtr.id = ugtp.material_to_request_id 
            where ugtp.material_to_request_id = {$probeId}"
        );

        $gtpIds = [];
        while ($row = $sql->Fetch()) {
            $value = json_decode($row['utr_actual_value'], true);
            $sheet = json_decode($row['measuring_sheet'], true);
            $gtpIds[] = $row['id'];
            $actualValue = $row['deal_id'] >= DEAL_NEW_RESULT ? $row['ugtp_actual_value'] : $value[0];

            if ( $actualValue != '' || $sheet ) {
                return [
                    'success' => false,
                    'error' => "Невозможно удалить пробу. Есть испытания, у которых внесены результаты."
                ];
            }
        }

        if ( !empty($gtpIds) ) {
            $strId = implode(',', $gtpIds);

            $this->DB->Query("delete from ulab_trial_results where gost_to_probe_id in ({$strId})");
        }

        $this->DB->Query("delete from ulab_gost_to_probe where material_to_request_id = {$probeId}");

        $this->DB->Query("delete from ulab_material_to_request where id = {$probeId}");

//        $this->DB->Update('ulab_material_to_request', ['child_deal_id' => 'NULL'], "where child_deal_id = {$dealId}");

        $requestModel = new Request();

        $tzId = $requestModel->getTzIdByDealId($dealId)['ID'];

        // обновляем цены у заявки
        $price = $this->updatePrice($dealId);
        // обновляем материалы в ba_tz
        $this->updateMaterialInDeal($dealId);

        //$this->confirmTzClear($tzId);

        return [
            'success' => true,
            'data' => $price,
        ];
    }


    /**
     * @param $dealId
     * @param $materialId
     * @return array
     */
    public function deleteMaterialNew($dealId, $materialId)
    {
        $sql = $this->DB->Query(
            "select mtr.id, mtr.cipher, ugtp.measuring_sheet, 
                utr.actual_value utr_actual_value, ugtp.actual_value ugtp_actual_value 
            from ulab_material_to_request mtr
            inner join ulab_gost_to_probe ugtp on ugtp.material_to_request_id = mtr.id
            left join ulab_trial_results utr on utr.gost_to_probe_id = ugtp.id
            where mtr.material_id = {$materialId} and mtr.deal_id = {$dealId}"
        );

        $mtrIds = [];
        while ($row = $sql->Fetch()) {
            $value = json_decode($row['utr_actual_value'], true);
            $sheet = json_decode($row['measuring_sheet'], true);
            $mtrIds[] = $row['id'];
            $actualValue = $dealId >= DEAL_NEW_RESULT ? $row['ugtp_actual_value'] : $value[0];

            if ( !empty($row['cipher']) ) {
                return [
                    'success' => false,
                    'error' => "Невозможно удалить материал. Есть пробы, по которым сформирован акт."
                ];
            }

            if ( $actualValue != '' || $sheet ) {
                return [
                    'success' => false,
                    'error' => "Невозможно удалить материал. Есть испытания, у которых внесены результаты."
                ];
            }
        }

        if ( !empty($mtrIds) ) {
            $strId = implode(',', $mtrIds);

            $this->DB->Query("delete from ulab_gost_to_probe where material_to_request_id in ({$strId})");
        }

        $this->DB->Query("delete from ulab_material_to_request where material_id = {$materialId} and deal_id = {$dealId}");

        $requestModel = new Request();

        $tzId = $requestModel->getTzIdByDealId($dealId)['ID'];

        // обновляем цены у заявки
        $price = $this->updatePrice($dealId);
        // обновляем материалы в ba_tz
        $this->updateMaterialInDeal($dealId);

        //$this->confirmTzClear($tzId);

        return [
            'success' => true,
            'data' => $price,
        ];
    }


    /**
     * меняет материал
     * @param $dealId
     * @param $data
     */
    public function updateMaterial($dealId, $data)
    {
        foreach ($data as $materialId => $newMaterialId) {
            if ( $materialId != $newMaterialId ) {
                $this->DB->Update('ulab_material_to_request', ['material_id' => $newMaterialId], "WHERE deal_id = {$dealId} and material_id = {$materialId}");
            }
        }

        // обновляем материалы в ba_tz
        $this->updateMaterialInDeal($dealId);
    }


    /**
     * обновляет информацию по пробам и методам
     * @param $dealId
     * @param $data
     */
    public function updateProbeMethod($dealId, $data)
    {
        $materialModel = new Material();
        $requestModel = new Request();
        $probeModel = new Probe();
        $arrMaterial = [];

        foreach ($data as $materialId => $materialData) {

            $materialId = (int)$materialId;

            if ( !empty($materialId) ) {
                $arrMaterial[$materialId] = $materialModel->getById($materialId)['NAME'];
            }

            foreach ($materialData['probe'] as $probeId => $probeData) {

                $sqlProbeData = $this->prepearTableData('ulab_material_to_request', $probeData);

                if ( stripos($probeId, 'new') === false ) {
                    $this->DB->Update('ulab_material_to_request', $sqlProbeData, "WHERE id = {$probeId}");
                } else {
                    $sqlProbeData['material_id'] = $materialId;
                    $sqlProbeData['deal_id'] = $dealId;
                    $probeId = $this->DB->Insert('ulab_material_to_request', $sqlProbeData);
                }

                $probeModel->setLabHeaderByUmtrId($probeId);

                // обновляет методы
                foreach ($probeData['method'] as $ugtpId => $methodData) {
                    if ( empty($methodData['new_method_id']) ) { continue; }
                    $methodData['method_id'] = $methodData['new_method_id'];
                    $methodData['conditions_id'] = $methodData['tech_condition_id'];

                    $sqlMethodData = $this->prepearTableData('ulab_gost_to_probe', $methodData);

                    if ( stripos($ugtpId, 'new') === false ) {
                        $this->DB->Update('ulab_gost_to_probe', $sqlMethodData, "WHERE id = {$ugtpId}");
                    } else {
                        $sqlMethodData['material_to_request_id'] = $probeId;
                        $this->DB->Insert('ulab_gost_to_probe', $sqlMethodData);
                    }
                }
            }
        }

        if ( !empty($arrMaterial) ) {
            $strMaterial = implode(', ', $arrMaterial);
            $requestModel->updateTz($dealId, ['MATERIAL' => "'{$strMaterial}'"]);
        }
    }

    public function updateProbeMethodTest($dealId, $data)
    {
        foreach ($data as $key => $val) {
            $this->DB->Query("UPDATE `ulab_material_to_request` SET `name_for_protocol` = '{$val}' WHERE `id` = {$key}");
        }
    }

    /**
     * получение рук лабораторий и статуса тз
     * @param $dealId
     * @return array
     */
    public function getLabHead($dealId)
    {
        $sql = $this->DB->Query(
            "select distinct 
                        ugtp.new_method_id as method_id 
                    from ulab_material_to_request as umtr
                    left join ulab_gost_to_probe as ugtp on ugtp.material_to_request_id = umtr.id
                    where umtr.deal_id = {$dealId}"
        );

        $methodModel = new Methods();
        $labModel = new Lab();
        $userModel = new User();

        $labDuration = $this->getTzLabDurationList($dealId);

        $labsId = [
            'user' => [],
            'is_curr_user' => 0,
            'curr_user_status' => 0,
            'check_state' => CHECK_TZ_NOT_SENT,
        ];
        $state = [];
        while ($row = $sql->Fetch()) {
            $labs = $methodModel->getLab($row['method_id']);
            foreach ($labs as $lab) {
                $user = $userModel->checkHeader($labModel->getDepartmentIdByLabId($lab));
                if ( empty($user) || in_array($lab, [5]) ) { continue; }
                $only277Methods = [
                    2762, 1409, 1406, 1408, 2538, 2673, 2923, 3202,
                    1897, 3258, 3259, 1961, 1962, 858, 856, 2255, 857, 1912, 3203, 1604, 1535, 1538, 3145, 1665
                ];
//                if (in_array($row['method_id'], $only277Methods)) {
//                    continue;
//                }
                $user['is_confirm'] = $this->getHasConfirmUser($dealId, $user['user_id']);
                $user['date_reply'] = $this->getDateReplyUser($dealId, $user['user_id']);
                $state[] = $user['is_confirm'];

                if ( $_SESSION['SESS_AUTH']['USER_ID'] == $user['user_id'] ) {
                    $labsId['is_curr_user'] = 1;
                    $labsId['curr_user_status'] = $user['is_confirm'];
                }

                if ( !empty($labDuration[$lab]) ) {
                    $user['duration_str'] = "{$labDuration[$lab]['date_start']}; {$labDuration[$lab]['days']} д.";
                } else {
                    $user['duration_str'] = '';
                }

                $labsId['user'][$lab] = $user;
            }
            $user2 = $userModel->getUserShortById(277);
            $specialMethods = [
                2762, 2366, 1222, 1221, 1223, 1224, 2367, 1409, 1406, 1408,
                2538, 1527, 3260, 3019, 324, 2673, 2923, 3202, 1897, 3258,
                3259, 1961, 1962, 703, 858, 856, 2255, 855, 854, 1912, 3203, 857, 2477, 1604, 1535, 1538, 3145, 1665
            ];
            if (in_array($row['method_id'], $specialMethods)) {
                $user2['is_confirm'] = $this->getHasConfirmUser($dealId, 277);
                $user2['date_reply'] = $this->getDateReplyUser($dealId, $user2['user_id']);
                $state[] = $user2['is_confirm'];

                if ( $_SESSION['SESS_AUTH']['USER_ID'] == 277) {
                    $labsId['is_curr_user'] = 1;
                    $labsId['curr_user_status'] = $user2['is_confirm'];
                }

                if ( !empty($labDuration[100]) ) {
                    $user2['duration_str'] = "{$labDuration[100]['date_start']}; {$labDuration[100]['days']} д.";
                } else {
                    $user2['duration_str'] = '';
                }

                $labsId['user'][100] = $user2;
            }
        }

        // Скопина
//        $tmpUser = $userModel->getUserData(156);
//        $tmpUser['user_id'] = 156;
//        $tmpUser['is_confirm'] = $this->getHasConfirmUser($dealId, 156);
//        $tmpUser['date_reply'] = $this->getDateReplyUser($dealId, $tmpUser['user_id']);
//        $state[] = $tmpUser['is_confirm'];
//        if ( $_SESSION['SESS_AUTH']['USER_ID'] == 156 ) {
//            $labsId['is_curr_user'] = 1;
//            $labsId['curr_user_status'] = $tmpUser['is_confirm'];
//        }
//        if ( !empty($labDuration[6]) ) {
//            $tmpUser['duration_str'] = "{$labDuration[6]['date_start']}; {$labDuration[6]['days']} д.";
//        } else {
//            $tmpUser['duration_str'] = '';
//        }
//        $labsId['user'][6] = $tmpUser;

        if($dealId == 20862) {
            $tmpUser87 = $userModel->getUserData(87);
            $tmpUser87['user_id'] = 87;
            $tmpUser87['is_confirm'] = $this->getHasConfirmUser($dealId, 87);
            $tmpUser87['date_reply'] = $this->getDateReplyUser($dealId, $tmpUser87['user_id']);
            $state[] = $tmpUser87['is_confirm'];
            if ( $_SESSION['SESS_AUTH']['USER_ID'] == 87 ) {
                $labsId['is_curr_user'] = 1;
                $labsId['curr_user_status'] = $tmpUser87['is_confirm'];
            }
            if ( !empty($labDuration[2]) ) {
                $tmpUser87['duration_str'] = "{$labDuration[2]['date_start']}; {$labDuration[2]['days']} д.";
            } else {
                $tmpUser87['duration_str'] = '';
            }
            $labsId['user'][2] = $tmpUser87;
        }

        if ( empty($state) || array_search(CHECK_TZ_NOT_SENT, $state) !== false ) {
            $labsId['check_state'] = CHECK_TZ_NOT_SENT;
        } elseif ( array_search(CHECK_TZ_NOT_APPROVE, $state) !== false ) {
            $labsId['check_state'] = CHECK_TZ_NOT_APPROVE;
        } elseif ( array_search(CHECK_TZ_WAIT, $state) !== false ) {
            $labsId['check_state'] = CHECK_TZ_WAIT;
        } else {
            $labsId['check_state'] = CHECK_TZ_APPROVE;
        }

        // Апаноич
        $sertificationResponse = $this->DB->Query("SELECT tests_for FROM ba_tz WHERE ID_Z = '{$dealId}'")->Fetch()['tests_for'];

        $isSertification = ($sertificationResponse == 'certification' || $sertificationResponse == 'declaration');
        if($isSertification) {
            $userData = $userModel->getUserData(10);
            $userData['user_id'] = 10;
            $userData['is_confirm'] = $this->getHasConfirmUser($dealId, 10);
            $userData['date_reply'] = $this->getDateReplyUser($dealId, $userData['user_id']);
            $state[] = $userData['is_confirm'];
            if ( $_SESSION['SESS_AUTH']['USER_ID'] == 10 ) {
                $labsId['is_curr_user'] = 1;
                $labsId['curr_user_status'] = $userData['is_confirm'];
            }
            if ( !empty($labDuration[7]) ) {
                $userData['duration_str'] = "{$labDuration[7]['date_start']}; {$labDuration[7]['days']} д.";
            } else {
                $userData['duration_str'] = '';
            }
            $labsId['user'][7] = $userData;
        }

        if ( empty($state) || array_search(CHECK_TZ_NOT_SENT, $state) !== false ) {
            $labsId['check_state'] = CHECK_TZ_NOT_SENT;
        } elseif ( array_search(CHECK_TZ_NOT_APPROVE, $state) !== false ) {
            $labsId['check_state'] = CHECK_TZ_NOT_APPROVE;
        } elseif ( array_search(CHECK_TZ_WAIT, $state) !== false ) {
            $labsId['check_state'] = CHECK_TZ_WAIT;
        } else {
            $labsId['check_state'] = CHECK_TZ_APPROVE;
        }

        return $labsId;
    }

    /**
     * получение рук лабораторий и статуса тз
     * @param $dealId
     * @return array
     */
    public function getCancelLabHead($dealId)
    {
        $userModel = new User();

        $result = [];

        $sql = $this->DB->Query(
            "
            SELECT ct.id as 'ct_id', ct.*
            FROM ba_tz bt
            INNER JOIN check_tz_return ctr ON ctr.tz_id = bt.ID
            INNER JOIN CHECK_TZ ct ON ct.tz_id = ctr.tz_id AND ct.leader = ctr.user_return AND ct.date_return IS NOT NULL AND IFNULL(ct.date_return, '') <> ''
            WHERE bt.ID_Z = '{$dealId}'
            GROUP BY ct.leader
            "
        );

        while($row = $sql->Fetch()) {
            $result[] = $userModel->getUserData($row['leader']);
        }

        return $result;
    }

    public function getSentUser($id) {
        $response = [];

        if (empty($id) || $id < 0) {
            return $response;
        }

        $results = $this->DB->Query("SELECT DISTINCT user_sent_id, date_submission FROM `CHECK_TZ` WHERE tz_id = {$id}");

        while ($result = $results->Fetch()) {
            if (!empty($result)) {
                $gostData = $this->DB->Query("SELECT * FROM `b_user` WHERE ID = {$result['user_sent_id']}")->Fetch();
                if (!empty($gostData)) {
                    // Форматируем дату из 2026-08-20 11:46:43 в 20.08.2026 11:46:43
                    $date = new DateTime($result['date_submission']);
                    $formattedDate = $date->format('d.m.Y H:i:s');

                    $result['name'] = '(Направлено: ' . $gostData['LAST_NAME'] . ' ' . $gostData['NAME'] . ' ' . $gostData['SECOND_NAME'] . ' ' . $formattedDate . ')';
                }
                $response[] = $result;
            }
        }

        return $response;
    }


    public function updateAssigned($dealId)
    {
        $this->DB->Query("delete from assigned_to_request where deal_id = {$dealId} and is_creator = 0");

        $sql = $this->DB->Query(
            "select distinct 
                        ugtp.new_method_id as method_id, ugtp.assigned_id 
                    from ulab_material_to_request as umtr
                    left join ulab_gost_to_probe as ugtp on ugtp.material_to_request_id = umtr.id
                    where umtr.deal_id = {$dealId}"
        );

        $methodModel = new Methods();
        $labModel = new Lab();
        $userModel = new User();

        $users = [];
        $labList = [];
        while ($row = $sql->Fetch()) {
            foreach ($this->normalizeAssignedIds($row['assigned_id']) as $assignedId) {
                $users[$assignedId] = $assignedId;
            }

            $labs = $methodModel->getLab($row['method_id']);
            foreach ($labs as $lab) {
                $depId = $labModel->getDepartmentIdByLabId($lab);
                $labList[$lab] = $depId;
                $user = $userModel->checkHeader($depId);
                if ( empty($user) || in_array($lab, [5, 6]) ) { continue; }

                $users[$user['user_id']] = $user['user_id'];
            }
        }

        if ( !empty($labList) ) {
            $labStr = implode(',', $labList);
            $this->DB->Update("ba_tz", ['LABA_ID' => "'{$labStr}'"], "where ID_Z = {$dealId}");
        }

        foreach ($users as $id) {
            $ass = [
                'deal_id' => $dealId,
                'user_id' => $id,
            ];

            $this->DB->Insert('assigned_to_request', $ass);
        }
    }


    /**
     * возвращает статус тз (подтвержден, не подтвержден, в ожидании, не отправлено на рассмотрение)
     * @param $dealId
     * @return int
     */
    public function getStateConfirm($dealId)
    {
        $requestModel = new Request();

        $tzId = $requestModel->getTzIdByDealId($dealId)['ID'];

        $isSertificationDeal = false;

        $dealSertification = $this->DB->Query("SELECT tests_for FROM ba_tz WHERE ID_Z = '{$dealId}'")->Fetch()['tests_for'];

        if($dealSertification == "certification") {
            $checkCount = $this->DB->Query("SELECT id FROM CHECK_TZ WHERE tz_id = '{$tzId}'")->SelectedRowsCount();

            if($checkCount == 1) {
                $isSertificationDeal = true;
            }
        }

        $sql = $this->DB->Query("select * from CHECK_TZ where tz_id = {$tzId}");

        $stateList = [];
        while ($row = $sql->Fetch()) {
            if ($row['confirm'] == 1) {
                $stateList[] = CHECK_TZ_APPROVE;
            } elseif (!empty($row['date_return'])) {
                $stateList[] = CHECK_TZ_NOT_APPROVE;
            } else {
                $stateList[] = CHECK_TZ_WAIT;
            }
        }

        if ( empty($stateList)) {
            return CHECK_TZ_NOT_SENT;
        }


        if($isSertificationDeal) {
            return CHECK_TZ_NOT_SENT;
        }



        if ( array_search(CHECK_TZ_NOT_APPROVE, $stateList) !== false ) {
            $state = CHECK_TZ_NOT_APPROVE;
        } else if ( array_search(CHECK_TZ_WAIT, $stateList) !== false ) {
            $state = CHECK_TZ_WAIT;
        } else {
            $state = CHECK_TZ_APPROVE;
        }

        return $state;
    }


    /**
     * отправка тз на проверку
     * @param $dealId
     */
    public function confirmTzSent($dealId)
    {
        $labHead = $this->getLabHead($dealId);

        $requestModel = new Request();

        $tzId = $requestModel->getTzIdByDealId($dealId)['ID'];

        //$this->confirmTzClear($tzId);

        foreach ($labHead['user'] as $user) {
            $data = [
                'tz_id' => $tzId,
                'user_sent_id' => $_SESSION['SESS_AUTH']['USER_ID'],
                'date_submission' => date('Y-m-d H:i:s'),
                'leader' => $user['user_id'],
            ];

            $sqlData = $this->prepearTableData('CHECK_TZ', $data);

            $this->DB->Insert('CHECK_TZ', $sqlData);
        }
    }


    /**
     * отправка тз на проверку конкретным пользователям
     * @param $dealId
     * @param $userList
     */
    public function confirmTzSentUsers($dealId, $userList, $replies = [])
    {
        $requestModel = new Request();

        $tzId = $requestModel->getTzIdByDealId($dealId)['ID'];

        // Сообщения менеджера руководителям, вернувшим ТЗ (необязательные). Сохраняем до сброса возврата.
        $this->saveReturnReplies((int)$tzId, (array)$userList, (array)$replies);

        //$this->confirmTzClear($tzId);

        foreach ($userList as $userId) {
            $userId = (int)$userId;
            // Руководитель уже может быть в списке (например, Апанович при сертификации) — не дублируем строку.
            $exists = $this->DB->Query("SELECT id FROM CHECK_TZ WHERE tz_id = {$tzId} AND leader = {$userId}")->Fetch();
            if ($exists) {
                $this->DB->Query(
                    "UPDATE CHECK_TZ SET confirm = 0, date_submission = '" . date('Y-m-d H:i:s') . "', user_sent_id = " . (int)$_SESSION['SESS_AUTH']['USER_ID'] . ", date_reply = NULL, date_return = NULL, desc_return = NULL
                     WHERE tz_id = {$tzId} AND leader = {$userId}"
                );
                continue;
            }
            $data = [
                'tz_id' => $tzId,
                'user_sent_id' => $_SESSION['SESS_AUTH']['USER_ID'],
                'date_submission' => date('Y-m-d H:i:s'),
                'leader' => $userId,
            ];

            $sqlData = $this->prepearTableData('CHECK_TZ', $data);

            $this->DB->Insert('CHECK_TZ', $sqlData);
        }
    }

    /**
     * отправка тз на проверку конкретным пользователям
     * @param $dealId
     * @param $userList
     */
    public function confirmTzSentUsersForCanceled($dealId, $userList, $replies = [])
    {
        $requestModel = new Request();

        $tzId = $requestModel->getTzIdByDealId($dealId)['ID'];

        $this->saveReturnReplies((int)$tzId, (array)$userList, (array)$replies);

        foreach ($userList as $value) {
            $this->DB->Query("UPDATE CHECK_TZ SET date_return = NULL, desc_return = NULL WHERE tz_id = '{$tzId}' AND leader = '{$value}'");
        }
    }


    /**
     * очистить отправку на подтверждение тз
     * @param $tzId
     */
    public function confirmTzClear($tzId)
    {
//        $this->DB->Query("delete from CHECK_TZ where tz_id = {$tzId}");
    }


    /**
     * @param $tzId
     * @param $userId
     */
    public function clearConfirmForUser($tzId, $userId)
    {
        $data = [
            'confirm' => 0,
            'date_reply' => 'NULL',
            'desc_return' => 'NULL',
            'date_return' => 'NULL',
        ];

        $this->DB->Update('CHECK_TZ', $data, "where tz_id = {$tzId} and leader = {$userId}");
    }


    /**
     * @param $tzId
     * @param $userId
     */
    public function deleteConfirmForUser($tzId, $userId) // delete first
    {
        $this->DB->Query("delete from CHECK_TZ where tz_id = {$tzId} and leader = {$userId}");
    }


    /**
     * рук лаб подтверждает ТЗ
     * @param $tzId
     * @param $userId
     */
    public function confirmTzApprove($tzId, $userId, $dataForLabDuration = [])
    {
        $tzId   = (int)$tzId;
        $userId = (int)$userId;

        $data = [
            'confirm'    => 1,
            'date_reply' => date('Y-m-d H:i:s'),
        ];

        $sqlData = $this->prepearTableData('CHECK_TZ', $data);

        // подтверждаем текущего руководителя (в т.ч. 277, если он есть в CHECK_TZ)
        $this->DB->Update('CHECK_TZ', $sqlData, "where tz_id = {$tzId} and leader = {$userId}");

        /**
         * ulab_tz_lab_duration:
         * - для обычных руководителей lab_id берём из ba_laba по HEAD_ID
         * - для пользователя 277 lab_id должен быть 100
         */
        if (!empty($dataForLabDuration)) {

            $leaderId = (int)($dataForLabDuration['leaderId'] ?? $userId);
            $dealId   = (int)($dataForLabDuration['dealId'] ?? 0);

            if ($dealId > 0) {

                // определяем lab_id
                if ($leaderId === 277) {
                    $labId = 100;
                } else {
                    $labRow = $this->DB->Query("SELECT ID FROM ba_laba WHERE HEAD_ID = '{$leaderId}'")->Fetch();
                    $labId  = (int)($labRow['ID'] ?? 0);
                }

                if ($labId > 0) {
                    $days      = (int)($dataForLabDuration['daysLeader'] ?? 0);
                    $dateStart = date('Y-m-d', strtotime($dataForLabDuration['dateLeader'] ?? 'now'));

                    $info = $this->DB->Query("
                    SELECT id
                    FROM ulab_tz_lab_duration
                    WHERE deal_id = {$dealId} AND lab_id = {$labId}
                ")->Fetch();

                    if (!empty($info['id'])) {
                        $this->DB->Query("DELETE FROM ulab_tz_lab_duration WHERE id = " . (int)$info['id']);
                    }

                    $this->DB->Query("
                    INSERT INTO ulab_tz_lab_duration(deal_id, lab_id, date_start, days)
                    VALUES('{$dealId}', '{$labId}', '{$dateStart}', '{$days}')
                ");
                }
            }
        }

        // Проверка подтверждений (как у тебя сейчас): 277 не учитываем в общем списке лаб
        $cntLabLeaders = $this->DB->Query("
        SELECT COUNT(*) AS cnt
        FROM CHECK_TZ
        WHERE tz_id = '{$tzId}' AND leader <> 277
    ")->Fetch();
        $cntLabLeaders = (int)($cntLabLeaders['cnt'] ?? 0);

        if ($cntLabLeaders > 0) {
            $notConfirmed = $this->DB->Query("
            SELECT COUNT(*) AS cnt
            FROM CHECK_TZ
            WHERE tz_id = '{$tzId}' AND leader <> 277 AND confirm <> 1
        ")->Fetch();

            if ((int)($notConfirmed['cnt'] ?? 0) === 0) {
                $this->DB->Query("UPDATE ba_tz SET not_need_send2 = 0 WHERE ID = '{$tzId}'");
            }
        } else {
            $notConfirmedAll = $this->DB->Query("
            SELECT COUNT(*) AS cnt
            FROM CHECK_TZ
            WHERE tz_id = '{$tzId}' AND confirm <> 1
        ")->Fetch();

            if ((int)($notConfirmedAll['cnt'] ?? 0) === 0) {
                $this->DB->Query("UPDATE ba_tz SET not_need_send2 = 0 WHERE ID = '{$tzId}'");
            }
        }
    }


    /**
     * рук лаб возвращает ТЗ
     * @param $tzId
     * @param $userId
     * @param string $desc
     */
    public function confirmTzNotApprove($tzId, $userId, $desc = "") {
        $data = [
            'confirm' => 0,
            'date_return' => date('Y-m-d H:i:s'),
            'desc_return' => $desc,
            'tz_id' => $tzId,
            'user_return' => $userId,
        ];

        $sqlData = $this->prepearTableData('CHECK_TZ', $data);

        $this->DB->Update('CHECK_TZ', $sqlData, "where tz_id = {$tzId} and leader = {$userId}");

        $sqlData = $this->prepearTableData('check_tz_return', $data);

        $this->DB->Insert('check_tz_return', $sqlData);
    }


    /**
     * @param $tzId
     * @return array
     */
    public function getDescConfirmTzNotApprove($tzId)
    {
        $userModel = new User();

        $sql = $this->DB->Query("select * from check_tz_return where tz_id = {$tzId} and is_fixed = 0 and date_return is not null");

        $result = [];

        while ($row = $sql->Fetch()) {
            $userInfo = $userModel->getUserShortById($row['user_return']);

            $row['user_name'] = $userInfo['short_name'];
            $row['date_return'] = date('d.m.Y H:i:s', strtotime($row['date_return']));

            $result[] = $row;
        }

        return $result;
    }


    /**
     * @param $tzId
     * @return array
     */
    public function getConfirmTzNotApproveHistory($tzId)
    {
        $userModel = new User();

        $sql = $this->DB->Query("select * from check_tz_return where tz_id = {$tzId}");

        $result = [];

        $repliesByReturn = $this->getReturnRepliesByTz((int)$tzId);

        while ($row = $sql->Fetch()) {
            // Сообщения менеджера руководителю в ответ на этот возврат (вся цепочка).
            $row['replies'] = $repliesByReturn[(int)$row['id']] ?? [];

            $userReturnInfo = $userModel->getUserShortById($row['user_return']);
            $userFixInfo = $userModel->getUserShortById($row['user_fixed']);

            $row['user_return_name'] = $userReturnInfo['short_name'];
            $row['user_fix_name'] = $userFixInfo['short_name'];

            $row['date_return'] = date('d.m.Y H:i:s', strtotime($row['date_return']));
            $row['date_fixed'] = date('d.m.Y H:i:s', strtotime($row['date_fixed']));

            $result[] = $row;
        }

        return $result;
    }


    // ------------------------------------------------------------------------
    // Ответы менеджера на возврат ТЗ руководителем (таблица check_tz_return_reply, см. SQL-миграцию).
    // Если таблицы ещё нет — функции тихо ничего не делают, остальной код работает как раньше.
    // ------------------------------------------------------------------------

    private function returnReplyTableExists(): bool
    {
        static $exists = null;
        if ($exists === null) {
            $row = $this->DB->Query("SHOW TABLES LIKE 'check_tz_return_reply'")->Fetch();
            $exists = !empty($row);
        }
        return $exists;
    }

    /**
     * Сохраняет сообщения менеджера руководителям, которые вернули ТЗ.
     * Принимаются только для руководителей из списка отправки и только если у них есть возврат.
     *
     * @param int   $tzId
     * @param array $userList id руководителей, которым отправляется ТЗ
     * @param array $replies  [id руководителя => текст сообщения]
     */
    public function saveReturnReplies(int $tzId, array $userList, array $replies): void
    {
        if (!$replies || !$this->returnReplyTableExists()) {
            return;
        }

        $currentUserId = (int)($_SESSION['SESS_AUTH']['USER_ID'] ?? 0);
        $allowed = array_map('intval', $userList);

        foreach ($replies as $leaderId => $text) {
            $leaderId = (int)$leaderId;
            $text = trim((string)$text);
            if ($leaderId <= 0 || $text === '' || !in_array($leaderId, $allowed, true)) {
                continue;
            }

            // Ответ привязываем к последнему возврату этого руководителя. Нет возврата — нет и ответа.
            $return = $this->DB->Query(
                "SELECT id FROM check_tz_return WHERE tz_id = {$tzId} AND user_return = {$leaderId} ORDER BY id DESC LIMIT 1"
            )->Fetch();
            if (empty($return)) {
                continue;
            }

            $data = [
                'return_id' => (int)$return['id'],
                'tz_id' => $tzId,
                'leader_id' => $leaderId,
                'user_id' => $currentUserId,
                'date_reply' => date('Y-m-d H:i:s'),
                'text' => mb_substr($text, 0, 5000),
            ];
            $sqlData = $this->prepearTableData('check_tz_return_reply', $data);
            $this->DB->Insert('check_tz_return_reply', $sqlData);
        }
    }

    /**
     * Все ответы по ТЗ, сгруппированные по id возврата.
     * @return array [return_id => [ ['text','date','user_name', ...], ... ]]
     */
    public function getReturnRepliesByTz(int $tzId): array
    {
        $result = [];
        if ($tzId <= 0 || !$this->returnReplyTableExists()) {
            return $result;
        }

        $userModel = new User();
        $sql = $this->DB->Query("SELECT * FROM check_tz_return_reply WHERE tz_id = {$tzId} ORDER BY id ASC");
        while ($row = $sql->Fetch()) {
            $userInfo = $userModel->getUserShortById($row['user_id']);
            $result[(int)$row['return_id']][] = [
                'id' => (int)$row['id'],
                'leader_id' => (int)$row['leader_id'],
                'user_name' => $userInfo['short_name'] ?? '',
                'date' => date('d.m.Y H:i:s', strtotime($row['date_reply'])),
                'text' => $row['text'],
            ];
        }

        return $result;
    }

    /**
     * Возврат руководителя и ответы менеджера на него, пока ТЗ снова ждёт решения именно этого руководителя.
     * Форма та же, что у плашки в списке заявок: причина возврата и под ней ответы.
     * @return array|null ['desc','return_date','replies'=>[['user_name','date','text'],...]]
     */
    public function getPendingReplyForLeader(int $tzId, int $leaderId): ?array
    {
        if ($tzId <= 0 || $leaderId <= 0 || !$this->returnReplyTableExists()) {
            return null;
        }

        $check = $this->DB->Query("SELECT confirm, date_return FROM CHECK_TZ WHERE tz_id = {$tzId} AND leader = {$leaderId}")->Fetch();
        // Показываем, только пока ТЗ ждёт решения именно этого руководителя.
        if (empty($check) || (int)$check['confirm'] !== 0 || !empty($check['date_return'])) {
            return null;
        }

        // Только последний возврат этого руководителя: если он вернул ТЗ ещё раз, старые ответы уже неактуальны.
        $return = $this->DB->Query(
            "SELECT id, desc_return, date_return FROM check_tz_return
             WHERE tz_id = {$tzId} AND user_return = {$leaderId} ORDER BY id DESC LIMIT 1"
        )->Fetch();
        if (empty($return)) {
            return null;
        }

        $userModel = new User();
        $replies = [];
        $sql = $this->DB->Query(
            "SELECT * FROM check_tz_return_reply
             WHERE tz_id = {$tzId} AND leader_id = {$leaderId} AND return_id = " . (int)$return['id'] . "
             ORDER BY id ASC"
        );
        while ($row = $sql->Fetch()) {
            $userInfo = $userModel->getUserShortById($row['user_id']);
            $replies[] = [
                'user_name' => $userInfo['short_name'] ?? '',
                'date' => date('d.m.Y H:i', strtotime($row['date_reply'])),
                'text' => $row['text'],
            ];
        }
        if (!$replies) {
            return null;
        }

        return [
            'desc' => $return['desc_return'] ? $return['desc_return'] : '--',
            'return_date' => $return['date_return'] ? date('d.m.Y H:i', strtotime($return['date_return'])) : '',
            'replies' => $replies,
        ];
    }

    public function setConfirmTzFix($id, $tzId, $leaderId)
    {
        $userModel = new User();
        $userFixInfo = $userModel->getUserShortById($_SESSION['SESS_AUTH']['USER_ID']);

        $this->DB->Update('CHECK_TZ', ['date_return' => 'NULL', 'desc_return' => ''], "where tz_id = {$tzId} and leader = {$leaderId}");

        $curTime = date('Y-m-d H:i:s');

        $data = [
            'is_fixed' => 1,
            'date_fixed' => $curTime,
            'user_fixed' => $_SESSION['SESS_AUTH']['USER_ID'],
        ];

        $sqlData = $this->prepearTableData('check_tz_return', $data);

        $this->DB->Update('check_tz_return', $sqlData, "where id = {$id}");

        $this->DB->Query("UPDATE CHECK_TZ SET confirm = 0 WHERE tz_id = '{$tzId}' AND leader = '{$leaderId}'");

        return [
            'success' => true,
            'data' => [
                'user_name' => $userFixInfo['short_name'],
                'date_fixed' => $curTime
            ]
        ];
    }


    /**
     * проверил юзер тз
     * @param $dealId
     * @param $userId
     * @return int
     */
    public function getHasConfirmUser($dealId, $userId)
    {
        if ( empty($userId) ) {
            return CHECK_TZ_NOT_SENT;
        }

        $requestModel = new Request();

        $tzId = $requestModel->getTzIdByDealId($dealId)['ID'];

        $check = $this->DB->Query("select * from CHECK_TZ where tz_id = {$tzId} and leader = {$userId}")->Fetch();

        if ( empty($check) ) {
            return CHECK_TZ_NOT_SENT;
        } elseif ($check['confirm'] == 0 && !empty($check['date_return'])) {
            return CHECK_TZ_NOT_APPROVE;
        } else {
            return $check['confirm'];
        }
    }

    public function getDateReplyUser($dealId, $userId)
    {
        if ( empty($userId) ) {
            return null;
        }

        $requestModel = new Request();
        $tzId = $requestModel->getTzIdByDealId($dealId)['ID'];

        $check = $this->DB->Query("select * from CHECK_TZ where tz_id = {$tzId} and leader = {$userId}")->Fetch();

        if ( empty($check) ) {
            return null;
        } else {
            return date("d.m.Y H:i:s", strtotime($check['date_reply']));
        }
    }


    /**
     * @param $dealId
     * @param $data
     */
    public function setTzLabDuration($dealId, $data)
    {
        $dealId = (int)$dealId;
        if (empty($data) || empty($data['user_id'])) {
            return;
        }

        $userId = (int)$data['user_id'];

        // поддержим оба варианта ключей (чтобы точно работало)
        $dateRaw = $data['date_start'] ?? ($data['dateLeader'] ?? null);
        $daysRaw = $data['days'] ?? ($data['daysLeader'] ?? null);

        if (empty($dateRaw) || $daysRaw === null) {
            return;
        }

        $dateStart = date('Y-m-d', strtotime($dateRaw));
        $days      = (int)$daysRaw;

        $requestModel = new Request();
        $tzRow = $requestModel->getTzIdByDealId($dealId);
        $tzId  = (int)($tzRow['ID'] ?? 0);
        if ($tzId <= 0) {
            return;
        }

        // разрешаем менять длительность только если confirm = 1 (как в старой логике)
        $check = $this->DB->Query("
        SELECT date_reply, confirm
        FROM CHECK_TZ
        WHERE tz_id = {$tzId} AND leader = {$userId}
        LIMIT 1
    ")->Fetch();

        if (empty($check) || (int)$check['confirm'] !== 1) {
            return;
        }

        // lab_id: для 277 фиксированный 100, иначе — лаба по пользователю
        if ($userId === 277) {
            $labId = 100;
        } else {
            $labModel = new Lab();
            $labInfo  = $labModel->getLabByUserId($userId);
            $labId    = (int)($labInfo['ID'] ?? 0);
            if ($labId <= 0) {
                return;
            }
        }

        // есть ли уже запись по deal_id + lab_id
        $current = $this->DB->Query("
        SELECT id, deal_id, lab_id, date_start, days
        FROM ulab_tz_lab_duration
        WHERE deal_id = {$dealId} AND lab_id = {$labId}
        LIMIT 1
    ")->Fetch();

        // данные для вставки/обновления (только нужные поля таблицы)
        $durationData = [
            'deal_id'    => $dealId,
            'lab_id'     => $labId,
            'date_start' => $dateStart,
            'days'       => $days,
        ];
        $dataSql = $this->prepearTableData('ulab_tz_lab_duration', $durationData);

        if (!empty($current)) {
            // история
            $current['date_start'] = $current['date_start'] . '. (Утверждено: ' . $check['date_reply']  . ')';
            $this->DB->Query("
            INSERT INTO ulab_tz_lab_duration_history(deal_id, lab_id, date_start, days)
            VALUES('{$current['deal_id']}', '{$current['lab_id']}', '{$current['date_start']}', '{$current['days']}')
        ");

            // update существующей строки
            $this->DB->Update('ulab_tz_lab_duration', $dataSql, "WHERE id = " . (int)$current['id']);
        } else {
            // insert новой строки
            $this->DB->Insert('ulab_tz_lab_duration', $dataSql);
        }

        // пересчёт общей длительности
        $duration = $this->getTzDuration($dealId);
        $this->DB->Update('ba_tz', ['DAY_TO_TEST' => $duration], "where ID_Z = {$dealId}");
    }

    /**
     * @param $dealId
     * @return array
     */
    public function getTzLabDuration($dealId)
    {
        $labModel = new Lab();

        $labInfo = $labModel->getLabByUserId($_SESSION['SESS_AUTH']['USER_ID']);

        if ( empty($labInfo) ) {
            return [];
        }

        return $this->DB->Query("select * from ulab_tz_lab_duration where deal_id = {$dealId} and lab_id = {$labInfo['ID']}")->Fetch();
    }


    /**
     * @param $dealId
     * @return array
     */
    public function getTzLabDurationList($dealId)
    {
        $sql = $this->DB->Query("select * from ulab_tz_lab_duration where deal_id = {$dealId}");

        $result = [];

        while ($row = $sql->Fetch()) {
            $row['date_start'] = StringHelper::dateRu($row['date_start']);
            $result[$row['lab_id']] = $row;
        }

        return $result;
    }


    /**
     * @param $dealId
     * @return mixed
     */
    public function getTzDuration($dealId)
    {
        if (empty($dealId)) {
            return 0;
        }

        $sql = $this->DB->Query(
            "SELECT date_start, days 
         FROM ulab_tz_lab_duration 
         WHERE deal_id = {$dealId}
         ORDER BY date_start"
        );

        $intervals = [];
        while ($row = $sql->Fetch()) {
            $intervals[] = [
                'date_start' => $row['date_start'],
                'days' => $row['days']
            ];
        }

        if (empty($intervals)) {
            return 0;
        }

        $minStartDate = $intervals[0]['date_start'];
        foreach ($intervals as $interval) {
            if ($interval['date_start'] < $minStartDate) {
                $minStartDate = $interval['date_start'];
            }
        }

        $maxEndDate = null;
        foreach ($intervals as $interval) {
            $endDate = $this->addWorkingDays($interval['date_start'], $interval['days']);
            if ($maxEndDate === null || $endDate > $maxEndDate) {
                $maxEndDate = $endDate;
            }
        }

        $workingDays = $this->calculateWorkingDaysBetween($minStartDate, $maxEndDate);

        return $workingDays + 3;
    }

    private function addWorkingDays($startDate, $workingDaysToAdd)
    {
        $holidays = [
            // 2026 — КонсультантПлюс (118 дней)
            "2026-01-01",
            "2026-01-02",
            "2026-01-03",
            "2026-01-04",
            "2026-01-05",
            "2026-01-06",
            "2026-01-07",
            "2026-01-08",
            "2026-01-09",
            "2026-01-10",
            "2026-01-11",
            "2026-01-17",
            "2026-01-18",
            "2026-01-24",
            "2026-01-25",
            "2026-01-31",
            "2026-02-01",
            "2026-02-07",
            "2026-02-08",
            "2026-02-14",
            "2026-02-15",
            "2026-02-21",
            "2026-02-22",
            "2026-02-23",
            "2026-02-28",
            "2026-03-01",
            "2026-03-07",
            "2026-03-08",
            "2026-03-09",
            "2026-03-14",
            "2026-03-15",
            "2026-03-21",
            "2026-03-22",
            "2026-03-28",
            "2026-03-29",
            "2026-04-04",
            "2026-04-05",
            "2026-04-11",
            "2026-04-12",
            "2026-04-18",
            "2026-04-19",
            "2026-04-25",
            "2026-04-26",
            "2026-05-01",
            "2026-05-02",
            "2026-05-03",
            "2026-05-09",
            "2026-05-10",
            "2026-05-11",
            "2026-05-16",
            "2026-05-17",
            "2026-05-23",
            "2026-05-24",
            "2026-05-30",
            "2026-05-31",
            "2026-06-06",
            "2026-06-07",
            "2026-06-12",
            "2026-06-13",
            "2026-06-14",
            "2026-06-20",
            "2026-06-21",
            "2026-06-27",
            "2026-06-28",
            "2026-07-04",
            "2026-07-05",
            "2026-07-11",
            "2026-07-12",
            "2026-07-18",
            "2026-07-19",
            "2026-07-25",
            "2026-07-26",
            "2026-08-01",
            "2026-08-02",
            "2026-08-08",
            "2026-08-09",
            "2026-08-15",
            "2026-08-16",
            "2026-08-22",
            "2026-08-23",
            "2026-08-29",
            "2026-08-30",
            "2026-09-05",
            "2026-09-06",
            "2026-09-12",
            "2026-09-13",
            "2026-09-19",
            "2026-09-20",
            "2026-09-26",
            "2026-09-27",
            "2026-10-03",
            "2026-10-04",
            "2026-10-10",
            "2026-10-11",
            "2026-10-17",
            "2026-10-18",
            "2026-10-24",
            "2026-10-25",
            "2026-10-31",
            "2026-11-01",
            "2026-11-04",
            "2026-11-07",
            "2026-11-08",
            "2026-11-14",
            "2026-11-15",
            "2026-11-21",
            "2026-11-22",
            "2026-11-28",
            "2026-11-29",
            "2026-12-05",
            "2026-12-06",
            "2026-12-12",
            "2026-12-13",
            "2026-12-19",
            "2026-12-20",
            "2026-12-26",
            "2026-12-27",
            "2026-12-31",

            // 2027 — КонсультантПлюс (118 дней)
            "2027-01-01",
            "2027-01-02",
            "2027-01-03",
            "2027-01-04",
            "2027-01-05",
            "2027-01-06",
            "2027-01-07",
            "2027-01-08",
            "2027-01-09",
            "2027-01-10",
            "2027-01-16",
            "2027-01-17",
            "2027-01-23",
            "2027-01-24",
            "2027-01-30",
            "2027-01-31",
            "2027-02-06",
            "2027-02-07",
            "2027-02-13",
            "2027-02-14",
            "2027-02-21",
            "2027-02-22",
            "2027-02-23",
            "2027-02-27",
            "2027-02-28",
            "2027-03-06",
            "2027-03-07",
            "2027-03-08",
            "2027-03-13",
            "2027-03-14",
            "2027-03-20",
            "2027-03-21",
            "2027-03-27",
            "2027-03-28",
            "2027-04-03",
            "2027-04-04",
            "2027-04-10",
            "2027-04-11",
            "2027-04-17",
            "2027-04-18",
            "2027-04-24",
            "2027-04-25",
            "2027-05-01",
            "2027-05-02",
            "2027-05-03",
            "2027-05-08",
            "2027-05-09",
            "2027-05-10",
            "2027-05-15",
            "2027-05-16",
            "2027-05-22",
            "2027-05-23",
            "2027-05-29",
            "2027-05-30",
            "2027-06-05",
            "2027-06-06",
            "2027-06-12",
            "2027-06-13",
            "2027-06-14",
            "2027-06-19",
            "2027-06-20",
            "2027-06-26",
            "2027-06-27",
            "2027-07-03",
            "2027-07-04",
            "2027-07-10",
            "2027-07-11",
            "2027-07-17",
            "2027-07-18",
            "2027-07-24",
            "2027-07-25",
            "2027-07-31",
            "2027-08-01",
            "2027-08-07",
            "2027-08-08",
            "2027-08-14",
            "2027-08-15",
            "2027-08-21",
            "2027-08-22",
            "2027-08-28",
            "2027-08-29",
            "2027-09-04",
            "2027-09-05",
            "2027-09-11",
            "2027-09-12",
            "2027-09-18",
            "2027-09-19",
            "2027-09-25",
            "2027-09-26",
            "2027-10-02",
            "2027-10-03",
            "2027-10-09",
            "2027-10-10",
            "2027-10-16",
            "2027-10-17",
            "2027-10-23",
            "2027-10-24",
            "2027-10-30",
            "2027-10-31",
            "2027-11-04",
            "2027-11-05",
            "2027-11-06",
            "2027-11-07",
            "2027-11-13",
            "2027-11-14",
            "2027-11-20",
            "2027-11-21",
            "2027-11-27",
            "2027-11-28",
            "2027-12-04",
            "2027-12-05",
            "2027-12-11",
            "2027-12-12",
            "2027-12-18",
            "2027-12-19",
            "2027-12-25",
            "2027-12-26",
            "2027-12-31",

            // 2028 — предварительный расчет
            "2028-01-01",
            "2028-01-02",
            "2028-01-03",
            "2028-01-04",
            "2028-01-05",
            "2028-01-06",
            "2028-01-07",
            "2028-01-08",
            "2028-01-09",
            "2028-01-15",
            "2028-01-16",
            "2028-01-22",
            "2028-01-23",
            "2028-01-29",
            "2028-01-30",
            "2028-02-05",
            "2028-02-06",
            "2028-02-12",
            "2028-02-13",
            "2028-02-19",
            "2028-02-20",
            "2028-02-23",
            "2028-02-26",
            "2028-02-27",
            "2028-03-04",
            "2028-03-05",
            "2028-03-08",
            "2028-03-11",
            "2028-03-12",
            "2028-03-18",
            "2028-03-19",
            "2028-03-25",
            "2028-03-26",
            "2028-04-01",
            "2028-04-02",
            "2028-04-08",
            "2028-04-09",
            "2028-04-15",
            "2028-04-16",
            "2028-04-22",
            "2028-04-23",
            "2028-04-29",
            "2028-04-30",
            "2028-05-01",
            "2028-05-06",
            "2028-05-07",
            "2028-05-09",
            "2028-05-13",
            "2028-05-14",
            "2028-05-20",
            "2028-05-21",
            "2028-05-27",
            "2028-05-28",
            "2028-06-03",
            "2028-06-04",
            "2028-06-10",
            "2028-06-11",
            "2028-06-12",
            "2028-06-17",
            "2028-06-18",
            "2028-06-24",
            "2028-06-25",
            "2028-07-01",
            "2028-07-02",
            "2028-07-08",
            "2028-07-09",
            "2028-07-15",
            "2028-07-16",
            "2028-07-22",
            "2028-07-23",
            "2028-07-29",
            "2028-07-30",
            "2028-08-05",
            "2028-08-06",
            "2028-08-12",
            "2028-08-13",
            "2028-08-19",
            "2028-08-20",
            "2028-08-26",
            "2028-08-27",
            "2028-09-02",
            "2028-09-03",
            "2028-09-09",
            "2028-09-10",
            "2028-09-16",
            "2028-09-17",
            "2028-09-23",
            "2028-09-24",
            "2028-09-30",
            "2028-10-01",
            "2028-10-07",
            "2028-10-08",
            "2028-10-14",
            "2028-10-15",
            "2028-10-21",
            "2028-10-22",
            "2028-10-28",
            "2028-10-29",
            "2028-11-04",
            "2028-11-05",
            "2028-11-06",
            "2028-11-11",
            "2028-11-12",
            "2028-11-18",
            "2028-11-19",
            "2028-11-25",
            "2028-11-26",
            "2028-12-02",
            "2028-12-03",
            "2028-12-09",
            "2028-12-10",
            "2028-12-16",
            "2028-12-17",
            "2028-12-23",
            "2028-12-24",
            "2028-12-30",
            "2028-12-31",

            // 2029 — предварительный расчет
            "2029-01-01",
            "2029-01-02",
            "2029-01-03",
            "2029-01-04",
            "2029-01-05",
            "2029-01-06",
            "2029-01-07",
            "2029-01-08",
            "2029-01-13",
            "2029-01-14",
            "2029-01-20",
            "2029-01-21",
            "2029-01-27",
            "2029-01-28",
            "2029-02-03",
            "2029-02-04",
            "2029-02-10",
            "2029-02-11",
            "2029-02-17",
            "2029-02-18",
            "2029-02-23",
            "2029-02-24",
            "2029-02-25",
            "2029-03-03",
            "2029-03-04",
            "2029-03-08",
            "2029-03-10",
            "2029-03-11",
            "2029-03-17",
            "2029-03-18",
            "2029-03-24",
            "2029-03-25",
            "2029-03-31",
            "2029-04-01",
            "2029-04-07",
            "2029-04-08",
            "2029-04-14",
            "2029-04-15",
            "2029-04-21",
            "2029-04-22",
            "2029-04-28",
            "2029-04-29",
            "2029-05-01",
            "2029-05-05",
            "2029-05-06",
            "2029-05-09",
            "2029-05-12",
            "2029-05-13",
            "2029-05-19",
            "2029-05-20",
            "2029-05-26",
            "2029-05-27",
            "2029-06-02",
            "2029-06-03",
            "2029-06-09",
            "2029-06-10",
            "2029-06-12",
            "2029-06-16",
            "2029-06-17",
            "2029-06-23",
            "2029-06-24",
            "2029-06-30",
            "2029-07-01",
            "2029-07-07",
            "2029-07-08",
            "2029-07-14",
            "2029-07-15",
            "2029-07-21",
            "2029-07-22",
            "2029-07-28",
            "2029-07-29",
            "2029-08-04",
            "2029-08-05",
            "2029-08-11",
            "2029-08-12",
            "2029-08-18",
            "2029-08-19",
            "2029-08-25",
            "2029-08-26",
            "2029-09-01",
            "2029-09-02",
            "2029-09-08",
            "2029-09-09",
            "2029-09-15",
            "2029-09-16",
            "2029-09-22",
            "2029-09-23",
            "2029-09-29",
            "2029-09-30",
            "2029-10-06",
            "2029-10-07",
            "2029-10-13",
            "2029-10-14",
            "2029-10-20",
            "2029-10-21",
            "2029-10-27",
            "2029-10-28",
            "2029-11-03",
            "2029-11-04",
            "2029-11-05",
            "2029-11-10",
            "2029-11-11",
            "2029-11-17",
            "2029-11-18",
            "2029-11-24",
            "2029-11-25",
            "2029-12-01",
            "2029-12-02",
            "2029-12-08",
            "2029-12-09",
            "2029-12-15",
            "2029-12-16",
            "2029-12-22",
            "2029-12-23",
            "2029-12-29",
            "2029-12-30",

            // 2030 — предварительный расчет
            "2030-01-01",
            "2030-01-02",
            "2030-01-03",
            "2030-01-04",
            "2030-01-05",
            "2030-01-06",
            "2030-01-07",
            "2030-01-08",
            "2030-01-12",
            "2030-01-13",
            "2030-01-19",
            "2030-01-20",
            "2030-01-26",
            "2030-01-27",
            "2030-02-02",
            "2030-02-03",
            "2030-02-09",
            "2030-02-10",
            "2030-02-16",
            "2030-02-17",
            "2030-02-23",
            "2030-02-24",
            "2030-02-25",
            "2030-03-02",
            "2030-03-03",
            "2030-03-08",
            "2030-03-09",
            "2030-03-10",
            "2030-03-16",
            "2030-03-17",
            "2030-03-23",
            "2030-03-24",
            "2030-03-30",
            "2030-03-31",
            "2030-04-06",
            "2030-04-07",
            "2030-04-13",
            "2030-04-14",
            "2030-04-20",
            "2030-04-21",
            "2030-04-27",
            "2030-04-28",
            "2030-05-01",
            "2030-05-04",
            "2030-05-05",
            "2030-05-09",
            "2030-05-11",
            "2030-05-12",
            "2030-05-18",
            "2030-05-19",
            "2030-05-25",
            "2030-05-26",
            "2030-06-01",
            "2030-06-02",
            "2030-06-08",
            "2030-06-09",
            "2030-06-12",
            "2030-06-15",
            "2030-06-16",
            "2030-06-22",
            "2030-06-23",
            "2030-06-29",
            "2030-06-30",
            "2030-07-06",
            "2030-07-07",
            "2030-07-13",
            "2030-07-14",
            "2030-07-20",
            "2030-07-21",
            "2030-07-27",
            "2030-07-28",
            "2030-08-03",
            "2030-08-04",
            "2030-08-10",
            "2030-08-11",
            "2030-08-17",
            "2030-08-18",
            "2030-08-24",
            "2030-08-25",
            "2030-08-31",
            "2030-09-01",
            "2030-09-07",
            "2030-09-08",
            "2030-09-14",
            "2030-09-15",
            "2030-09-21",
            "2030-09-22",
            "2030-09-28",
            "2030-09-29",
            "2030-10-05",
            "2030-10-06",
            "2030-10-12",
            "2030-10-13",
            "2030-10-19",
            "2030-10-20",
            "2030-10-26",
            "2030-10-27",
            "2030-11-02",
            "2030-11-03",
            "2030-11-04",
            "2030-11-09",
            "2030-11-10",
            "2030-11-16",
            "2030-11-17",
            "2030-11-23",
            "2030-11-24",
            "2030-11-30",
            "2030-12-01",
            "2030-12-07",
            "2030-12-08",
            "2030-12-14",
            "2030-12-15",
            "2030-12-21",
            "2030-12-22",
            "2030-12-28",
            "2030-12-29"
        ];

        $currentDate = strtotime($startDate);
        $daysAdded = 0;

        while ($daysAdded < $workingDaysToAdd) {
            $currentDate = strtotime('+1 day', $currentDate);
            $currentDateStr = date('Y-m-d', $currentDate);

            if (!in_array($currentDateStr, $holidays)) {
                $daysAdded++;
            }
        }

        return date('Y-m-d', $currentDate);
    }
    private function calculateWorkingDaysBetween($startDate, $endDate)
    {
        $holidays = [
            // 2026 — КонсультантПлюс (118 дней)
            "2026-01-01",
            "2026-01-02",
            "2026-01-03",
            "2026-01-04",
            "2026-01-05",
            "2026-01-06",
            "2026-01-07",
            "2026-01-08",
            "2026-01-09",
            "2026-01-10",
            "2026-01-11",
            "2026-01-17",
            "2026-01-18",
            "2026-01-24",
            "2026-01-25",
            "2026-01-31",
            "2026-02-01",
            "2026-02-07",
            "2026-02-08",
            "2026-02-14",
            "2026-02-15",
            "2026-02-21",
            "2026-02-22",
            "2026-02-23",
            "2026-02-28",
            "2026-03-01",
            "2026-03-07",
            "2026-03-08",
            "2026-03-09",
            "2026-03-14",
            "2026-03-15",
            "2026-03-21",
            "2026-03-22",
            "2026-03-28",
            "2026-03-29",
            "2026-04-04",
            "2026-04-05",
            "2026-04-11",
            "2026-04-12",
            "2026-04-18",
            "2026-04-19",
            "2026-04-25",
            "2026-04-26",
            "2026-05-01",
            "2026-05-02",
            "2026-05-03",
            "2026-05-09",
            "2026-05-10",
            "2026-05-11",
            "2026-05-16",
            "2026-05-17",
            "2026-05-23",
            "2026-05-24",
            "2026-05-30",
            "2026-05-31",
            "2026-06-06",
            "2026-06-07",
            "2026-06-12",
            "2026-06-13",
            "2026-06-14",
            "2026-06-20",
            "2026-06-21",
            "2026-06-27",
            "2026-06-28",
            "2026-07-04",
            "2026-07-05",
            "2026-07-11",
            "2026-07-12",
            "2026-07-18",
            "2026-07-19",
            "2026-07-25",
            "2026-07-26",
            "2026-08-01",
            "2026-08-02",
            "2026-08-08",
            "2026-08-09",
            "2026-08-15",
            "2026-08-16",
            "2026-08-22",
            "2026-08-23",
            "2026-08-29",
            "2026-08-30",
            "2026-09-05",
            "2026-09-06",
            "2026-09-12",
            "2026-09-13",
            "2026-09-19",
            "2026-09-20",
            "2026-09-26",
            "2026-09-27",
            "2026-10-03",
            "2026-10-04",
            "2026-10-10",
            "2026-10-11",
            "2026-10-17",
            "2026-10-18",
            "2026-10-24",
            "2026-10-25",
            "2026-10-31",
            "2026-11-01",
            "2026-11-04",
            "2026-11-07",
            "2026-11-08",
            "2026-11-14",
            "2026-11-15",
            "2026-11-21",
            "2026-11-22",
            "2026-11-28",
            "2026-11-29",
            "2026-12-05",
            "2026-12-06",
            "2026-12-12",
            "2026-12-13",
            "2026-12-19",
            "2026-12-20",
            "2026-12-26",
            "2026-12-27",
            "2026-12-31",

            // 2027 — КонсультантПлюс (118 дней)
            "2027-01-01",
            "2027-01-02",
            "2027-01-03",
            "2027-01-04",
            "2027-01-05",
            "2027-01-06",
            "2027-01-07",
            "2027-01-08",
            "2027-01-09",
            "2027-01-10",
            "2027-01-16",
            "2027-01-17",
            "2027-01-23",
            "2027-01-24",
            "2027-01-30",
            "2027-01-31",
            "2027-02-06",
            "2027-02-07",
            "2027-02-13",
            "2027-02-14",
            "2027-02-21",
            "2027-02-22",
            "2027-02-23",
            "2027-02-27",
            "2027-02-28",
            "2027-03-06",
            "2027-03-07",
            "2027-03-08",
            "2027-03-13",
            "2027-03-14",
            "2027-03-20",
            "2027-03-21",
            "2027-03-27",
            "2027-03-28",
            "2027-04-03",
            "2027-04-04",
            "2027-04-10",
            "2027-04-11",
            "2027-04-17",
            "2027-04-18",
            "2027-04-24",
            "2027-04-25",
            "2027-05-01",
            "2027-05-02",
            "2027-05-03",
            "2027-05-08",
            "2027-05-09",
            "2027-05-10",
            "2027-05-15",
            "2027-05-16",
            "2027-05-22",
            "2027-05-23",
            "2027-05-29",
            "2027-05-30",
            "2027-06-05",
            "2027-06-06",
            "2027-06-12",
            "2027-06-13",
            "2027-06-14",
            "2027-06-19",
            "2027-06-20",
            "2027-06-26",
            "2027-06-27",
            "2027-07-03",
            "2027-07-04",
            "2027-07-10",
            "2027-07-11",
            "2027-07-17",
            "2027-07-18",
            "2027-07-24",
            "2027-07-25",
            "2027-07-31",
            "2027-08-01",
            "2027-08-07",
            "2027-08-08",
            "2027-08-14",
            "2027-08-15",
            "2027-08-21",
            "2027-08-22",
            "2027-08-28",
            "2027-08-29",
            "2027-09-04",
            "2027-09-05",
            "2027-09-11",
            "2027-09-12",
            "2027-09-18",
            "2027-09-19",
            "2027-09-25",
            "2027-09-26",
            "2027-10-02",
            "2027-10-03",
            "2027-10-09",
            "2027-10-10",
            "2027-10-16",
            "2027-10-17",
            "2027-10-23",
            "2027-10-24",
            "2027-10-30",
            "2027-10-31",
            "2027-11-04",
            "2027-11-05",
            "2027-11-06",
            "2027-11-07",
            "2027-11-13",
            "2027-11-14",
            "2027-11-20",
            "2027-11-21",
            "2027-11-27",
            "2027-11-28",
            "2027-12-04",
            "2027-12-05",
            "2027-12-11",
            "2027-12-12",
            "2027-12-18",
            "2027-12-19",
            "2027-12-25",
            "2027-12-26",
            "2027-12-31",

            // 2028 — предварительный расчет
            "2028-01-01",
            "2028-01-02",
            "2028-01-03",
            "2028-01-04",
            "2028-01-05",
            "2028-01-06",
            "2028-01-07",
            "2028-01-08",
            "2028-01-09",
            "2028-01-15",
            "2028-01-16",
            "2028-01-22",
            "2028-01-23",
            "2028-01-29",
            "2028-01-30",
            "2028-02-05",
            "2028-02-06",
            "2028-02-12",
            "2028-02-13",
            "2028-02-19",
            "2028-02-20",
            "2028-02-23",
            "2028-02-26",
            "2028-02-27",
            "2028-03-04",
            "2028-03-05",
            "2028-03-08",
            "2028-03-11",
            "2028-03-12",
            "2028-03-18",
            "2028-03-19",
            "2028-03-25",
            "2028-03-26",
            "2028-04-01",
            "2028-04-02",
            "2028-04-08",
            "2028-04-09",
            "2028-04-15",
            "2028-04-16",
            "2028-04-22",
            "2028-04-23",
            "2028-04-29",
            "2028-04-30",
            "2028-05-01",
            "2028-05-06",
            "2028-05-07",
            "2028-05-09",
            "2028-05-13",
            "2028-05-14",
            "2028-05-20",
            "2028-05-21",
            "2028-05-27",
            "2028-05-28",
            "2028-06-03",
            "2028-06-04",
            "2028-06-10",
            "2028-06-11",
            "2028-06-12",
            "2028-06-17",
            "2028-06-18",
            "2028-06-24",
            "2028-06-25",
            "2028-07-01",
            "2028-07-02",
            "2028-07-08",
            "2028-07-09",
            "2028-07-15",
            "2028-07-16",
            "2028-07-22",
            "2028-07-23",
            "2028-07-29",
            "2028-07-30",
            "2028-08-05",
            "2028-08-06",
            "2028-08-12",
            "2028-08-13",
            "2028-08-19",
            "2028-08-20",
            "2028-08-26",
            "2028-08-27",
            "2028-09-02",
            "2028-09-03",
            "2028-09-09",
            "2028-09-10",
            "2028-09-16",
            "2028-09-17",
            "2028-09-23",
            "2028-09-24",
            "2028-09-30",
            "2028-10-01",
            "2028-10-07",
            "2028-10-08",
            "2028-10-14",
            "2028-10-15",
            "2028-10-21",
            "2028-10-22",
            "2028-10-28",
            "2028-10-29",
            "2028-11-04",
            "2028-11-05",
            "2028-11-06",
            "2028-11-11",
            "2028-11-12",
            "2028-11-18",
            "2028-11-19",
            "2028-11-25",
            "2028-11-26",
            "2028-12-02",
            "2028-12-03",
            "2028-12-09",
            "2028-12-10",
            "2028-12-16",
            "2028-12-17",
            "2028-12-23",
            "2028-12-24",
            "2028-12-30",
            "2028-12-31",

            // 2029 — предварительный расчет
            "2029-01-01",
            "2029-01-02",
            "2029-01-03",
            "2029-01-04",
            "2029-01-05",
            "2029-01-06",
            "2029-01-07",
            "2029-01-08",
            "2029-01-13",
            "2029-01-14",
            "2029-01-20",
            "2029-01-21",
            "2029-01-27",
            "2029-01-28",
            "2029-02-03",
            "2029-02-04",
            "2029-02-10",
            "2029-02-11",
            "2029-02-17",
            "2029-02-18",
            "2029-02-23",
            "2029-02-24",
            "2029-02-25",
            "2029-03-03",
            "2029-03-04",
            "2029-03-08",
            "2029-03-10",
            "2029-03-11",
            "2029-03-17",
            "2029-03-18",
            "2029-03-24",
            "2029-03-25",
            "2029-03-31",
            "2029-04-01",
            "2029-04-07",
            "2029-04-08",
            "2029-04-14",
            "2029-04-15",
            "2029-04-21",
            "2029-04-22",
            "2029-04-28",
            "2029-04-29",
            "2029-05-01",
            "2029-05-05",
            "2029-05-06",
            "2029-05-09",
            "2029-05-12",
            "2029-05-13",
            "2029-05-19",
            "2029-05-20",
            "2029-05-26",
            "2029-05-27",
            "2029-06-02",
            "2029-06-03",
            "2029-06-09",
            "2029-06-10",
            "2029-06-12",
            "2029-06-16",
            "2029-06-17",
            "2029-06-23",
            "2029-06-24",
            "2029-06-30",
            "2029-07-01",
            "2029-07-07",
            "2029-07-08",
            "2029-07-14",
            "2029-07-15",
            "2029-07-21",
            "2029-07-22",
            "2029-07-28",
            "2029-07-29",
            "2029-08-04",
            "2029-08-05",
            "2029-08-11",
            "2029-08-12",
            "2029-08-18",
            "2029-08-19",
            "2029-08-25",
            "2029-08-26",
            "2029-09-01",
            "2029-09-02",
            "2029-09-08",
            "2029-09-09",
            "2029-09-15",
            "2029-09-16",
            "2029-09-22",
            "2029-09-23",
            "2029-09-29",
            "2029-09-30",
            "2029-10-06",
            "2029-10-07",
            "2029-10-13",
            "2029-10-14",
            "2029-10-20",
            "2029-10-21",
            "2029-10-27",
            "2029-10-28",
            "2029-11-03",
            "2029-11-04",
            "2029-11-05",
            "2029-11-10",
            "2029-11-11",
            "2029-11-17",
            "2029-11-18",
            "2029-11-24",
            "2029-11-25",
            "2029-12-01",
            "2029-12-02",
            "2029-12-08",
            "2029-12-09",
            "2029-12-15",
            "2029-12-16",
            "2029-12-22",
            "2029-12-23",
            "2029-12-29",
            "2029-12-30",

            // 2030 — предварительный расчет
            "2030-01-01",
            "2030-01-02",
            "2030-01-03",
            "2030-01-04",
            "2030-01-05",
            "2030-01-06",
            "2030-01-07",
            "2030-01-08",
            "2030-01-12",
            "2030-01-13",
            "2030-01-19",
            "2030-01-20",
            "2030-01-26",
            "2030-01-27",
            "2030-02-02",
            "2030-02-03",
            "2030-02-09",
            "2030-02-10",
            "2030-02-16",
            "2030-02-17",
            "2030-02-23",
            "2030-02-24",
            "2030-02-25",
            "2030-03-02",
            "2030-03-03",
            "2030-03-08",
            "2030-03-09",
            "2030-03-10",
            "2030-03-16",
            "2030-03-17",
            "2030-03-23",
            "2030-03-24",
            "2030-03-30",
            "2030-03-31",
            "2030-04-06",
            "2030-04-07",
            "2030-04-13",
            "2030-04-14",
            "2030-04-20",
            "2030-04-21",
            "2030-04-27",
            "2030-04-28",
            "2030-05-01",
            "2030-05-04",
            "2030-05-05",
            "2030-05-09",
            "2030-05-11",
            "2030-05-12",
            "2030-05-18",
            "2030-05-19",
            "2030-05-25",
            "2030-05-26",
            "2030-06-01",
            "2030-06-02",
            "2030-06-08",
            "2030-06-09",
            "2030-06-12",
            "2030-06-15",
            "2030-06-16",
            "2030-06-22",
            "2030-06-23",
            "2030-06-29",
            "2030-06-30",
            "2030-07-06",
            "2030-07-07",
            "2030-07-13",
            "2030-07-14",
            "2030-07-20",
            "2030-07-21",
            "2030-07-27",
            "2030-07-28",
            "2030-08-03",
            "2030-08-04",
            "2030-08-10",
            "2030-08-11",
            "2030-08-17",
            "2030-08-18",
            "2030-08-24",
            "2030-08-25",
            "2030-08-31",
            "2030-09-01",
            "2030-09-07",
            "2030-09-08",
            "2030-09-14",
            "2030-09-15",
            "2030-09-21",
            "2030-09-22",
            "2030-09-28",
            "2030-09-29",
            "2030-10-05",
            "2030-10-06",
            "2030-10-12",
            "2030-10-13",
            "2030-10-19",
            "2030-10-20",
            "2030-10-26",
            "2030-10-27",
            "2030-11-02",
            "2030-11-03",
            "2030-11-04",
            "2030-11-09",
            "2030-11-10",
            "2030-11-16",
            "2030-11-17",
            "2030-11-23",
            "2030-11-24",
            "2030-11-30",
            "2030-12-01",
            "2030-12-07",
            "2030-12-08",
            "2030-12-14",
            "2030-12-15",
            "2030-12-21",
            "2030-12-22",
            "2030-12-28",
            "2030-12-29"
        ];

        $workingDays = 0;
        $currentDate = strtotime($startDate);
        $endTimestamp = strtotime($endDate);

        while ($currentDate < $endTimestamp) {
            $currentDateStr = date('Y-m-d', $currentDate);

            if (!in_array($currentDateStr, $holidays)) {
                $workingDays++;
            }

            $currentDate = strtotime('+1 day', $currentDate);
        }

        return $workingDays;
    }

    /**
     * @deprecated
     * @param string $gostName
     * @param int $dealId
     * @return array
     */
    public function getGostsByName(string $gostName, int $dealId): array
    {
        $result = [];

        if (empty($gostName)) {
            return $result;
        }

        $baGost = $this->DB->Query("SELECT * FROM ba_gost WHERE NUM_OA_NEW <> 0 AND NON_ACTUAL <> 1 AND GOST = {$this->quoteStr($this->DB->ForSql($gostName))}");

        $contract = $this->DB->Query("
            SELECT d_c.*, d_c.ID d_c_id, d.*, d.ID d_id
                FROM `DEALS_TO_CONTRACTS` d_c
                INNER JOIN `DOGOVOR` d ON d_c.ID_CONTRACT=d.ID
                WHERE `ID_DEAL` = {$dealId}
        ")->Fetch();

        while ($row = $baGost->Fetch()) {
            if (!empty($contract['ID']) && !empty($contract['LONGTERM']) && $row['ID']) {
                $priceForContracts = $this->DB->Query("
                    SELECT * FROM `PRICE_FOR_CONTRACTS`
                        WHERE `ID_CONTRACT` = {$contract['d_id']} AND `ID_GOST` = {$row['ID']}
                ")->Fetch();

                $row['PRICE'] = $priceForContracts['PRICE'] ?? $row['PRICE'];
            }

            $gostName = !empty($row['GOST']) ? trim($row['GOST']) : '';
            $gostYear = !empty($row['GOST_YEAR']) ? '-' . trim($row['GOST_YEAR']) : '';
            $gostPunkt = !empty($row['GOST_PUNKT']) ? ' ' . trim($row['GOST_PUNKT']) : '';
            $gostSpecification = !empty($row['SPECIFICATION']) ? ' | ' . trim($row['SPECIFICATION']) : '';

            $row['view_gost'] = $gostName . $gostYear . $gostPunkt . $gostSpecification;

            $result[] = $row;
        }

        return $result;
    }


    /**
     * @deprecated
     * @param int $gostId
     * @return array
     */
    public function getGostById(int $gostId): array
    {
        $result = [];

        $gost = $this->DB->Query("SELECT * FROM ba_gost WHERE ID = {$gostId}")->Fetch();

        if ($gost) {
            $gostName = !empty($gost['GOST']) ? trim($gost['GOST']) : '';
            $gostYear = !empty($gost['GOST_YEAR']) ? '-' . trim($gost['GOST_YEAR']) : '';
            $gostPunkt = !empty($gost['GOST_PUNKT']) ? ' ' . trim($gost['GOST_PUNKT']) : '';
            $gostSpecification = !empty($gost['SPECIFICATION']) ? ' | ' . trim($gost['SPECIFICATION']) : '';
            $gost['is_old'] = empty($gost['ulab_method_id']) && $gost['IN_OA'] == 1;
            $gost['view_gost'] = $gostName . $gostYear . $gostPunkt . $gostSpecification;

            $result = $gost;
        }

        return $result;
    }


    /**
     * @deprecated
     * @param int $probeId
     * @return array
     */
    public function getGostsToProbe(int $probeId): array
    {
        $methodModel = new Methods();
        $tcModel = new TechCondition();
        $result = [];

        $gostToProbe = $this->DB->Query(
            "SELECT *, id as gtp_id FROM gost_to_probe WHERE probe_id = {$probeId}"
        );

        while ($row = $gostToProbe->Fetch()) {
            $method = [];
            $conditions = [];

            /*if ($row['new_method_id']) {
                $method = $methodModel->get($row['new_method_id']);
            } else */if ($row['gost_method']) {
                $method = $this->getGostById($row['gost_method']);
            }

            /*if ($row['tech_condition_id']) {
                $conditions = $tcModel->get($row['tech_condition_id']);
            } else */if ($row['gost_conditions']) {
                $conditions = $this->getGostById($row['gost_conditions']);
            }

            $row['method'] = $method;
            $row['conditions'] = $conditions;

            $result[] = $row;
        }

        return $result;
    }


    /**
     * @deprecated
     * @param int $probeId
     * @return array
     */
    public function getUlabGostsToProbe(int $probeId): array
    {
        $methodModel = new Methods();
        $tcModel = new TechCondition();

        $result = [];

        $gostToProbe = $this->DB->Query(
            "SELECT * FROM gost_to_probe WHERE probe_id = {$probeId}"
        );

        while ($row = $gostToProbe->Fetch()) {
            $method = [];
            $conditions = [];

            $assignedIdList = [];
            if ($row['new_method_id']) {
                $method = $methodModel->get($row['new_method_id']);
                $assignedIdList = $methodModel->getAssigned($row['new_method_id']);
            }

            if ($row['tech_condition_id']) {
                $conditions = $tcModel->get($row['tech_condition_id']);
            } else if ($row['gost_conditions']) {
                $conditions = $this->getGostById($row['gost_conditions']);
            }

            $row['method'] = $method;
            $row['assigned_list'] = $assignedIdList;
            $row['conditions'] = $conditions;

            $result[] = $row;
        }

        return $result;
    }

    public function getFirstProbeToMaterials(int $materialToRequestId): array
    {
        $result = [];

        $probeToMaterials = $this->DB->Query(
            "SELECT *, COUNT(id) counts FROM probe_to_materials WHERE material_request_id = {$materialToRequestId}"
        )->Fetch();

        if (count($probeToMaterials) > 0) {
            $result = $probeToMaterials;
        }

        return $result;
    }

    public function getGostsByMaterialId(int $materialId): array
    {
        $result = [];

        $gosts = $this->DB->Query("SELECT DISTINCT GOST FROM ba_gost WHERE NUM_OA_NEW > 0 AND NON_ACTUAL <> 1 AND DOP = {$materialId} ORDER BY GOST");

        while ($row = $gosts->Fetch()) {
            $result[] = $row;
        }

        return $result;
    }


    public function getMaterialProbeGostToRequest(int $dealId): array
    {
        $result = [];

        $materials = $this->DB->Query(
            "SELECT m.ID id, m.NAME name, mtr.ID mtr_id, mtr.OBIEM amount 
                    FROM MATERIALS_TO_REQUESTS mtr, MATERIALS m 
                    WHERE mtr.ID_DEAL = {$dealId} AND mtr.ID_MATERIAL <> 0 AND m.ID = mtr.ID_MATERIAL"
        );

        $key = 0;

        while ($row = $materials->Fetch()) {
            $row['name'] = !empty($row['name']) ? $row['name'] : 'Материал не выбран';

            $result['material'][] = $row;

            $probe = $this->getFirstProbeToMaterials($row['mtr_id']);

            $result['amount'][] = $row['amount']; //TODO: Почему сделали в MATERIALS_TO_REQUESTS поле OBIEM?

            if (!empty($probe['id'])) {
                //$result['amount'][] = $probe['counts'];

                $gosts = $this->getGostsToProbe($probe['id']);

                foreach ($gosts as $k => $i) {
                    $result['methods'][$key][$k]['name'] = $i['method']['view_gost'];
                    $result['methods'][$key][$k]['id'] = $i['method']['ID']?? $i['method']['id'];
                    $result['methods'][$key][$k]['gtp_id'] = $i['gtp_id'];
                    $result['methods'][$key][$k]['is_old'] = $i['method']['is_old'];

                    $result['conditions'][$key][$k]['name'] = $i['conditions']['view_gost'];
                    $result['conditions'][$key][$k]['id'] = $i['conditions']['ID']?? $i['conditions']['id'];

                    //$result['price'][$key][$k] = $i['method']['PRICE'];
                    $result['price'][$key][$k] = (float)$i['price'];
                    $result['assigned'][$key][$k] = $i['assigned'];
                }
            }

            $gostsGroup = $this->getGostsByMaterialId($row['id']);

            if (!empty($gostsGroup)) {
                $result['gosts_group'][$key] = $gostsGroup;
            }

            $key++;
        }

        return $result;
    }


    /**
     * @param int $dealId
     * @return array
     */
    public function getUlabMaterialProbeGostToRequest(int $dealId): array
    {
        $result = [];

        $materials = $this->DB->Query(
            "SELECT m.ID id, m.NAME name, mtr.ID mtr_id, mtr.OBIEM amount 
                    FROM MATERIALS_TO_REQUESTS mtr, MATERIALS m 
                    WHERE mtr.ID_DEAL = {$dealId} AND mtr.ID_MATERIAL <> 0 AND m.ID = mtr.ID_MATERIAL"
        );

        $key = 0;

        while ($row = $materials->Fetch()) {
            $row['name'] = !empty($row['name']) ? $row['name'] : 'Материал не выбран';

            $result['material'][] = $row;

            $probe = $this->getFirstProbeToMaterials($row['mtr_id']);

            $result['amount'][] = $row['amount']; //TODO: Почему сделали в MATERIALS_TO_REQUESTS поле OBIEM?

            if (!empty($probe['id'])) {
                //$result['amount'][] = $probe['counts'];

                $gosts = $this->getUlabGostsToProbe($probe['id']);

                foreach ($gosts as $k => $i) {
                    $result['methods'][$key][$k]['name'] = $i['method']['view_gost'];
                    $result['methods'][$key][$k]['id'] = $i['method']['id'];
                    $result['methods'][$key][$k]['assigned_list'] = $i['assigned_list'];

                    $result['conditions'][$key][$k]['name'] = $i['conditions']['view_name'];
                    $result['conditions'][$key][$k]['id'] = $i['conditions']['ID']?? $i['conditions']['id'];

                    $result['price'][$key][$k] = (float)$i['price'];
                    $result['assigned'][$key][$k] = $i['assigned'];
                }
            }

            $key++;
        }

        return $result;
    }


    /**
     * @param int $tzId
     * @param array $data
     */
    public function updateTzByIdTz(int $tzId, array $data)
    {
        $data['TAKEN_SERT_ISP'] = ($data['tests_for'] == 'certification' || $data['tests_for'] == 'declaration') ? 1 : 0;
        $data['add_info'] = json_encode($data['add_info']);
        if(empty($data['TAKEN_ID_DEAL'])) {
            $data['TAKEN_ID_DEAL'] = 0;
        }
        $sqlData = $this->prepearTableData('ba_tz', $data);

        //$this->pre($data, true);

        // Сертификация/декларирование: Апанович (id 10) показывается в списке ответственных и уходит
        // на согласование обычной формой «Передать» (автоматически её не добавляем).
        // Тип заявки сменили с сертификации — её строка согласования больше не нужна.
        if (isset($data['tests_for']) && $data['tests_for'] != 'certification' && $data['tests_for'] != 'declaration') {
            $tzIdInt = (int)$tzId;
            $this->DB->Query("DELETE FROM CHECK_TZ WHERE tz_id = {$tzIdInt} AND leader = 10");
        }

        $where = "WHERE ID = {$tzId}";
        $this->DB->Update('ba_tz', $sqlData, $where);
    }


    /**
     * @param $dealId
     * @param $materialId
     * @param $number
     */
    public function addMaterialToTz($dealId, $materialId, $number)
    {
        $data = [
            'deal_id' => $dealId,
            'material_id' => $materialId,
        ];

        $sql = $this->DB->Query("select max(probe_number) as probe_number, material_number from ulab_material_to_request where deal_id = {$dealId} and material_id = {$materialId}")->Fetch();
        $probeNumber = $sql['probe_number'];
        $data['material_number'] = $sql['material_number'];

        if ( !is_numeric($probeNumber) ) {
            $probeNumber = -1;

            $sql = $this->DB->Query("select max(material_number) as material_number from ulab_material_to_request where deal_id = {$dealId}")->Fetch();
            $materialNumber = $sql['material_number'];
            $data['material_number'] = ++$materialNumber;
        }

        for ($i = 0; $i < $number; $i++) {
            $data['probe_number'] = ++$probeNumber;

            $this->DB->Insert('ulab_material_to_request', $data);
        }
    }
    public function getMaterialNameById(int $materialId): string
    {
        $row = $this->DB->Query("SELECT NAME FROM MATERIALS WHERE ID = {$materialId}")->Fetch();
        return $row['NAME'] ?? '';
    }

    public function addTzChange(int $tzId, int $dealId, int $userId, string $text): void
    {
        $sql = "
        INSERT INTO TZ_CHANGES (`TZ_ID`, `DEAL_ID`, `USER_ID`, `CHANGE_TEXT`, `CREATED_AT`)
        VALUES ({$tzId}, {$dealId}, {$userId}, '{$text}', NOW())
    ";

        $this->DB->Query($sql);
    }
    /**
     * @param $ugtpId
     * @param $data
     */
    public function setCommentGtp($ugtpId, $data)
    {
        if ( empty($ugtpId) ) {
            return;
        }

        $sqlData = $this->prepearTableData('ulab_gost_to_probe', $data);

        $this->DB->Update('ulab_gost_to_probe', $sqlData, "where id = {$ugtpId}");
    }


    /**
     * @param $dealId
     * @param $arrMaterialId
     * @param $number
     */
    public function addProbeToMaterial($dealId, $arrMaterialId, $number)
    {
        foreach ($arrMaterialId as $materialId) {
            $sql = $this->DB->Query("select max(probe_number) as probe_number, material_number from ulab_material_to_request where deal_id = {$dealId} and material_id = {$materialId}")->Fetch();
            $probeNumber = $sql['probe_number'];

            $data = [
                'deal_id' => $dealId,
                'material_id' => $materialId,
                'material_number' => $sql['material_number'],
            ];

            for ($i = 0; $i < $number; $i++) {
                $data['probe_number'] = ++$probeNumber;

                $this->DB->Insert('ulab_material_to_request', $data);
            }
        }
    }


    /**
     * @param $probeIdList - material_to_request_id
     * @param $data
     */
    public function addMethodsToProbe($probeIdList, $data)
    {
        $createdIds = [];
        foreach ($probeIdList as $probeId) {
            $sql = $this->DB->Query("select max(gost_number) as gost_number from ulab_gost_to_probe where material_to_request_id = {$probeId}")->Fetch();
            $gostNumber = $sql['gost_number'];
            if ( !is_numeric($gostNumber) ) {
                $gostNumber = -1;
            }

            foreach ($data as $item) {
                $sqlData = [
                    'material_to_request_id' => $probeId,
                    'method_id' => $item['new_method_id'],
                    'new_method_id' => $item['new_method_id'],
                    'conditions_id' => $item['tech_condition_id'],
                    'tech_condition_id' => $item['tech_condition_id'],
                    'price' => $item['price'],
                    'assigned_id' => $this->serializeAssignedIds($item['assigned_id'] ?? null),
                    'gost_number' => ++$gostNumber,
                ];
                $ndId = $item['tech_condition_id'] ?? '';
                $gtpId = $this->DB->Insert('ulab_gost_to_probe', $sqlData);
                $createdIds[] = (int)$gtpId;
                if($ndId) {
                    $this->DB->Query("
        INSERT INTO ulab_gost_to_probe_nd (gtp_id, tech_condition_id) VALUES ({$gtpId}, {$ndId})
    ");
                }
            }
        }
        return $createdIds;
    }

    /**
     * @param $dealId
     * @param $probesArray
     * @return void
     * При добавлении методик проверяет, учавствуют ли уже лаборатории, относящиеся к добавленным методикам
     */
    public function checkHaveLeader($dealId, $probesArray) : void
    {
        $idTz = (int)$this->getTzIdByDealId($dealId);

        $checkRows = $this->DB->Query("SELECT id FROM CHECK_TZ WHERE tz_id = '{$idTz}'")->Fetch();
        if (!$checkRows) return;

        $currentDate = date('Y-m-d H:i:s');
        $userId = (int)$_SESSION['SESS_AUTH']['USER_ID'];

        // 1) Методики, по которым отправляем ТОЛЬКО на 277 (никаких HEAD_ID)
        $only277Methods = [
            2762, 1409, 1406, 1408, 2538, 2673, 2923, 3202,
            1897, 3258, 3259, 1961, 1962, 858, 856, 2255, 857, 1912, 3203, 1604, 1535, 1538, 3145, 1665
        ];

        // 2) Методики, по которым нужно ДОБАВИТЬ 277 к обычным руководителям (старая логика)
        $also277Methods = [
            2366, 1222, 1221, 1223, 1224, 2367, 1527, 3260, 3019, 324, 703, 855, 854, 2477
        ];

        // локальная "вставить или обновить"
        $upsertLeader = function (int $leaderId) use ($idTz, $currentDate, $userId) {

            $checkLeaderRow = $this->DB->Query("
            SELECT id, confirm
            FROM CHECK_TZ
            WHERE tz_id = '{$idTz}' AND leader = '{$leaderId}'
        ")->Fetch();

            if ($checkLeaderRow) {
                if ((int)$checkLeaderRow['confirm'] === 1) {
                    $this->DB->Query("
                    UPDATE CHECK_TZ
                    SET confirm = 0,
                        date_submission = '{$currentDate}',
                        user_sent_id = '{$userId}'
                    WHERE id = '{$checkLeaderRow['id']}'
                ");
                }
                return;
            }

            $this->DB->Query("
            INSERT INTO CHECK_TZ (tz_id, user_sent_id, date_submission, leader, confirm)
            VALUES ('{$idTz}', '{$userId}', '{$currentDate}', '{$leaderId}', 0)
        ");
        };

        foreach ($probesArray as $value) {

            $methodId = (int)$value['new_method_id'];

            // НОВОЕ: если методика из списка "только 277" — вообще не ищем HEAD_ID, работаем только с 277
            if (in_array($methodId, $only277Methods, true)) {
                $upsertLeader(277);
                continue;
            }

            $leadersResponse = $this->DB->Query("
            SELECT bl.HEAD_ID
            FROM ulab_methods_lab uml
            INNER JOIN ba_laba bl ON bl.ID = uml.lab_id
            WHERE uml.method_id = '{$methodId}'
        ");

            while ($row = $leadersResponse->Fetch()) {

                $headId = (int)$row['HEAD_ID'];

                $leadersToProcess = [$headId];

                // если лидер = 15 => дополнительно 277
                if ($headId === 15) {
                    $leadersToProcess[] = 277;
                }

                // старая логика по методикам: добавить 277 (но НЕ "only 277", их мы обработали выше)
                if (in_array($methodId, $also277Methods, true)) {
                    $leadersToProcess[] = 277;
                }

                $leadersToProcess = array_values(array_unique($leadersToProcess));

                foreach ($leadersToProcess as $leaderId) {
                    $upsertLeader((int)$leaderId);
                }
            }
        }
    }

    /**
     * @param $umtrId
     * @param $newDealId
     * @return array|bool[]
     */
    public function copyProbeToDeal($umtrId, $newDealId)
    {
        $mtr = $this->DB->Query("select * from ulab_material_to_request where id = {$umtrId} /*and (child_deal_id is null or child_deal_id = 0)*/")->Fetch();
        $sql = $this->DB->Query("select * from ulab_gost_to_probe where material_to_request_id = {$umtrId}");

        if ( empty($mtr) ) {
            return [
                'success' => false,
                'error' => "Проба уже перенесена"
            ];
        }

        unset($mtr['id']);
        unset($mtr['child_deal_id']);
        $mtr['deal_id'] = $newDealId;
        $sqlData = $this->prepearTableData('ulab_material_to_request', $mtr);

        $newMtrId = $this->DB->Insert('ulab_material_to_request', $sqlData);
        $this->DB->Update('ulab_material_to_request', ['child_deal_id' => $newDealId], "where id = {$umtrId}");

        while ($row = $sql->Fetch()) {

            unset($row['id']);
            $row['material_to_request_id'] = $newMtrId;

            $sqlData2 = $this->prepearTableData('ulab_gost_to_probe', $row);

            $this->DB->Insert('ulab_gost_to_probe', $sqlData2);
        }

        return [
            'success' => true,
        ];
    }


    /**
     * @return array
     */
    public function getObjects(): array
    {
        $result = [];
        $materials = $this->DB->Query("SELECT * FROM DEV_OBJECTS");

        while ($row = $materials->Fetch()) {
            $row['COORD'] = unserialize($row['COORD']);;

            $result[] = $row;
        }

        return $result;
    }


    /**
     * @param int $dealId
     * @param int $companyId
     * @return array
     */
    public function getRequestsToCompany(int $dealId, int $companyId): array
    {
        $results = [];

        if (empty($companyId)) {
            return $results;
        }

        $deals = CCrmDeal::GetListEx(['DATE_CREATE' => 'DESC'], ['COMPANY_ID' => $companyId, '!=ID' => $dealId]);

        while ($deal = $deals->Fetch()) {
            $request = $this->getTzByDealId($deal['ID']);

//            if (empty($request['PRICE']) || $request['PRICE'] === '--') {
//                continue;
//            }

            $request['DATE_CREATE'] = !empty($request['DATE_CREATE']) && $request['DATE_CREATE'] !== '' ?
                StringHelper::dateRu($request['DATE_CREATE']) : '';

            $results[] = $request;
        }

        return $results;
    }


    public function getTakenRequest($takenTzId): array
    {
        $results = [];

        if (empty($takenTzId) || !is_numeric($takenTzId)) {
            return $results;
        }

        $request = $this->getTzByTzId($takenTzId);

        if (count($request) > 0) {
            $request['DATE_CREATE'] = !empty($request['DATE_CREATE']) && $request['DATE_CREATE'] !== '' ?
                StringHelper::dateRu($request['DATE_CREATE']) : '';

            $results = $request;
        }

        return $results;
    }


    /**
     * @param $takenDealId
     * @return array
     */
    public function getDealByTakenDeal($takenDealId)
    {
        $sql = $this->DB->Query("SELECT ID_Z, REQUEST_TITLE FROM ba_tz WHERE TAKEN_ID_DEAL = {$takenDealId}");

        $result = [];

        while ($row = $sql->Fetch()) {
            $result[] = [
                'id' =>   $row['ID_Z'],
                'title' =>   $row['REQUEST_TITLE'],
            ];
        }

        return $result;
    }


    /**
     * @param array $methodsId
     * @return array
     */
    public function getLabsByMethodsId(array $methodsId): array
    {
        $response = [];
        $strMethodsId = implode(', ', $methodsId);

        var_dump($strMethodsId);
        exit();

        $gosts = $this->DB->Query("SELECT * FROM ba_gost WHERE ID IN ({$strMethodsId})");

        while ($row = $gosts->Fetch()) {
            if ($row['LFHI']) $response[$row['ID']][] = self::LABS['LFHI'];
            if ($row['LFMI']) $response[$row['ID']][] = self::LABS['LFMI'];
            if ($row['DSL'])  $response[$row['ID']][] = self::LABS['DSL'];
            if ($row['LSM'])  $response[$row['ID']][] = self::LABS['LSM'];
            if ($row['OSK'])  $response[$row['ID']][] = self::LABS['OSK'];

            if (empty($row['LFHI']) && empty($row['LFMI']) && empty($row['DSL']) && empty($row['LSM']) && empty($row['OSK'])) {
                $response[$row['ID']] = [];
            }
        }

        return $response;
    }

    /**
     * @param array $labsId
     * @return array
     */
    public function getUserByLabId(array $labsId):array
    {
        $response = [];

        if (empty($labsId)) {
            return $response;
        }

        $by = 'ID';
        $order = 'asc';

        $dbUsers = CUser::GetList(
            $by,
            $order,
            ['ACTIVE' => 'Y', 'UF_DEPARTMENT' => $labsId],
            ['SELECT' => array('UF_*')]
        );

        $num = 0;
        while ($row = $dbUsers->Fetch()) {
            $shortName = StringHelper::shortName($row['NAME']);
            $departmentsData = CIntranetUtils::GetDepartmentsData($row["UF_DEPARTMENT"]);

            $keyLab = current($row["UF_DEPARTMENT"]);

            $response[$keyLab][$num]['department_name'] = current($departmentsData);
            $response[$keyLab][$num]['user_id'] = $row['ID'];
            $response[$keyLab][$num]['name'] = $row['NAME'];
            $response[$keyLab][$num]['last_name'] = $row['LAST_NAME'];
            $response[$keyLab][$num]['second_name'] = $row['SECOND_NAME'];
            $response[$keyLab][$num]['user_name'] = "{$row['LAST_NAME']} {$row['NAME']}";
            $response[$keyLab][$num]['short_name'] = "{$shortName}. {$row['LAST_NAME']}";
            $response[$keyLab][$num]['department'] = $row['UF_DEPARTMENT'];

            $num++;
        }

        return $response;
    }

    /**
     * @param int $tzId
     * @return array
     */
    public function getUnconfirmedTz(int $tzId): array
    {
        $response = [];

        if (empty($tzId)) {
            return $response;
        }

        $result = $this->DB->Query("SELECT * FROM `CHECK_TZ` WHERE `tz_id`={$tzId} AND confirm = 0 AND `date_return` IS NULL");

        while ($row = $result->Fetch()) {
            $response[] = $row;
        }

        return $response;
    }

    /**
     * @param int $tzId
     * @return bool
     */
    public function isConfirm(int $tzId)
    {
        $result = $this->DB->Query("SELECT count(*) c FROM `CHECK_TZ` WHERE `tz_id`={$tzId} AND confirm = 0 AND `date_return` IS NULL")->Fetch();
        if ($result['c'] > 0) {
            return false;
        }

        return true;
    }


    /**
     * @param int $tzId
     * @return array
     */
    public function getConfirmedTz(int $tzId): array
    {
        $response = [];

        if (empty($tzId)) {
            return $response;
        }

        $result = $this->DB->Query("SELECT * FROM `CHECK_TZ` WHERE `tz_id`={$tzId} AND confirm = 1 AND `date_return` IS NULL");

        while ($row = $result->Fetch()) {
            $response[] = $row;
        }

        return $response;
    }

    //TODO: Костыль для утверждения заявки

    /**
     * @param int $tzId
     * @return bool
     */
    public function isConfirmTz(int $tzId)
    {
        $result = $this->DB->Query("SELECT * FROM `CHECK_TZ` WHERE `tz_id`={$tzId}");

        if ($result->SelectedRowsCount() > 0) {
            while ($row = $result->Fetch()) {
                if (empty($row['confirm'])) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }


    /**
     * @param int $tzId
     * @return array
     */
    public function getLabLeadersTZ(int $tzId): array
    {
        $response = [];

        if (empty($tzId)) {
            return $response;
        }

        $result = $this->DB->Query("SELECT * FROM CHECK_TZ WHERE tz_id={$tzId} AND leader IS NOT NULL AND leader <> '' AND date_return IS NULL");

        while ($row = $result->Fetch()) {
            $response[] = $row['leader'];
        }

        return $response;
    }

    /**
     * @param int $tzId
     * @return array
     */
    public function getCheckTzByIdTz(int $tzId): array
    {
        $response = [];

        if (empty($tzId)) {
            return $response;
        }

        $result = $this->DB->Query("SELECT * FROM CHECK_TZ WHERE tz_id={$tzId} AND `date_return` IS NULL");

        while ($row = $result->Fetch()) {
            $response[$row['leader']] = $row;
        }

        return $response;
    }

    /**
     * @param array $methodsId
     * @return array
     */
    public function getMethodsNotInOA(array $methodsId): array
    {
        $response = [];

        if (empty($methodsId)) {
            return $response;
        }

        $strMethodsId = implode(', ', $methodsId);

        $result = $this->DB->Query("SELECT * FROM ba_gost WHERE IN_OA <> 1 AND ID IN ({$strMethodsId}) AND ID NOT IN (2875, 5962) AND GOST_TYPE <> 'metodic_otbor'");

        while ($row = $result->Fetch()) {
            $response[] = $row;
        }

        return $response;
    }

    /**
     * @param int $tzId
     * @return array
     */
    public function getInvoice(int $tzId): array
    {
        $response = [];

        if (empty($tzId)) {
            return $response;
        }

        $result = $this->DB->Query("SELECT * FROM INVOICE WHERE TZ_ID = {$tzId}")->Fetch();

        if (!empty($result)) {
            $response = $result;
        }

        return $response;
    }

    /**
     * @param int $dealId
     * @return array
     */
    public function getActBaseByDealId(int $dealId): array
    {
        $response = [];

        if (empty($dealId)) {
            return $response;
        }

        $result = $this->DB->Query("SELECT * FROM `ACT_BASE` WHERE `ID_Z`={$dealId}")->Fetch();

        if (!empty($result)) {
            $response = $result;
        }

        return $response;
    }

    /**
     * @param array $data
     */
    public function saveHistory(array $data)
    {
        foreach ($data as $key => $item) {
            if (is_string($item)) {
                $data[$key] = $this->quoteStr($this->DB->ForSql(trim($item)));
            }
        }

        $this->DB->Insert('HISTORY', $data);
    }

    /**
     * @param int $tzId
     * @return array
     */
    public function getLastHistory(int $tzId): array
    {
        $response = [];

        if (empty($tzId)) {
            return $response;
        }

        $result = $this->DB->Query("SELECT * FROM HISTORY WHERE TZ_ID = {$tzId} ORDER BY DATE DESC LIMIT 1")->Fetch();

        if (!empty($result)) {
            $response = $result;
        }

        return $response;
    }


    //TODO: Временное сохранение данных, сохраняет сериализованные данные, для работы остальных скриптов до их рефакторинга
    public function savingSerializedData(int $tzId, array $arrData, array $probe)
    {
        $arr = [];
        $i = 0;
        foreach ($arrData as $keys => $arrDatums) {
            foreach ($arrDatums as $key => $arrDatum) {
                foreach ($arrDatum as $item) {
                    $i++;
                    $arr[$i]['mater'] = $key;
                    $arr[$i]['gost'] = $item['gost'];
                    $arr[$i]['obiem'] = $item['obiem'];
                    $arr[$i]['gost_new'] = $item['gost_new'];
                    $arr[$i]['price'] = $item['price'];
                    //TODO: ДИЧАЙШИЙ КОСТЫЛЬ ДЛЯ ВЫВОДА МАТЕРИАЛОВ ИЗ КОПИРОВАННЫХ ЗАЯВОК! До рефакторинга копирования
                    $mater[] = $arr[$i]['mater'];
                }
            }
        }

        $dataTz = [
            'TZ' => serialize($arr),
            'PROBE' => serialize($probe),
            'MATERIAL' => implode(', ', $mater) //переделать
        ];

        $this->updateTzByIdTz($tzId, $dataTz);
    }

    //TODO: Сохранение измененных шифров в ACT_BASE и probe_to_materials
    public function savingShNumbersToActBase(int $dealId, int $actNum) {

        $y_date = $this->getActBase($dealId);

        $sh = 1;
        $probe_arr = [];
        $res_sh_num = $this->DB->Query("SELECT * FROM `MATERIALS_TO_REQUESTS` WHERE `ID_DEAL`= {$dealId}");
        $h = 0;
        while ($probeinform = $res_sh_num->Fetch()) {
            $z = 0;
            $NumProbe = [];
            for ($z = 0; $z < $probeinform['OBIEM']; $z++) {
                $NumProbe[$z] = $actNum . '.' . $sh . '/' . $y_date['year'];
                $sh++;
                $probe_arr[$h] = $NumProbe;
            }
            $h++;
        }
        $probe_arr = json_encode($probe_arr);
        $this->DB->Query("UPDATE `ACT_BASE` SET `PROBE` = '{$probe_arr}' WHERE ID_Z={$dealId}");
    }

    /**
     * @param int $dealId
     * @return array
     */
    public function getCountMaterials(int $dealId): array
    {
        $response = [];

        $result = $this->DB->Query("SELECT count(DISTINCT(umtr.material_id)) count_material 
            FROM ulab_material_to_request umtr WHERE umtr.deal_id = {$dealId} AND umtr.mtr_id <> 0")->Fetch();

        if (!empty($result)) {
            $response = $result;
        }

        return $response;
    }

    /**
     * TODO: временный метод пока не будет сделано редактирование ТЗ с заполнеными данными результатов испытаний
     * получить кол-во заполненных данных в результатах испытаний
     * @param int $dealId
     * @return array
     */
    public function getCountFilledResultData(int $dealId): array
    {
        $response = [];

        if (empty($dealId)) {
            return $response;
        }

        $result = $this->DB->Query("SELECT COUNT(*) count_umtr     
            FROM ulab_material_to_request umtr 
            INNER JOIN ulab_gost_to_probe ugtp ON ugtp.material_to_request_id = umtr.id 
            LEFT JOIN ulab_trial_results utr ON utr.gost_to_probe_id = ugtp.id 
            LEFT JOIN PROTOCOLS p ON p.ID = umtr.protocol_id 
            WHERE umtr.deal_id = {$dealId} AND (utr.id IS NOT NULL OR p.ID IS NOT NULL)")->Fetch();

        if (!empty($result)) {
            $response = $result;
        }

        return $response;
    }


    /**
     * @param int $ugtpId
     * @return array
     */
    public function getGostToProbe(int $ugtpId): array
    {
        $response = [];

        if (empty($ugtpId)) {
            return $response;
        }

        $result = $this->DB->Query(
            "SELECT ugtp.*, umtr.probe_number, umtr.material_number, umtr.cipher, umtr.name_for_protocol, umtr.id as umtr_id, umtr.material_id
                    FROM ulab_gost_to_probe as ugtp 
                    inner join ulab_material_to_request as umtr on umtr.id = ugtp.material_to_request_id
                    WHERE ugtp.id = {$ugtpId}"
        )->Fetch();

        if (!empty($result)) {
            $result['measuring_sheet'] = json_decode($result['measuring_sheet'], true);
            if ( empty($result['cipher']) ) {
                $number = $result['probe_number'] + 1;
                $result['cipher'] = "Не присвоен шифр #{$number}";
            }

            $response = $result;
        }

        return $response;
    }

    public function getGostToProbe2(int $ugtpId): array
    {
        $response = [];

        if (empty($ugtpId)) {
            return $response;
        }

        $result = $this->DB->Query(
            "SELECT ugtp.*, umtr.probe_number, umtr.material_number, umtr.cipher, umtr.name_for_protocol, umtr.id as umtr_id, umtr.material_id
                    FROM ulab_gost_to_probe as ugtp 
                    inner join ulab_material_to_request as umtr on umtr.id = ugtp.material_to_request_id
                    WHERE ugtp.protocol_id = {$ugtpId}"
        )->Fetch();

        if (!empty($result)) {
            $result['measuring_sheet'] = json_decode($result['measuring_sheet'], true);
            if ( empty($result['cipher']) ) {
                $number = $result['probe_number'] + 1;
                $result['cipher'] = "Не присвоен шифр #{$number}";
            }

            $response = $result;
        }

        return $response;
    }


    public function getAssignedGostToProbe($dealId)
    {
        $result = [];

        $response = $this->DB->Query("
            SELECT ugtp.assigned_id
            FROM ulab_material_to_request umtr
            LEFT JOIN  ulab_gost_to_probe ugtp ON ugtp.material_to_request_id = umtr.id
            WHERE deal_id = {$dealId}
        ");

        while($row = $response->Fetch()) {
            foreach ($this->normalizeAssignedIds($row['assigned_id']) as $assignedId) {
                $result[$assignedId] = $assignedId;
            }
        }

        return array_values($result);
    }

    public function getMtrToDeal($dealId)
    {
        $result = [];

        $response = $this->DB->Query("
            SELECT umtr.id
            FROM ulab_material_to_request umtr
            INNER JOIN ulab_gost_to_probe ugtp ON ugtp.material_to_request_id = umtr.id
            WHERE deal_id = '{$dealId}'
        ");

        while($row = $response->Fetch()) {
            $result[] = $row;
        }

        return $result;
    }


    /**
     * @param $umtrIdList
     * @return array
     */
    public function getGroupProbeMethod($umtrIdList)
    {
        $methodModel = new Methods();

        $strUmtr = implode(',', $umtrIdList);

        $sql = $this->DB->Query(
            "select distinct ugtp.method_id, ugtp.assigned_id from ulab_material_to_request as umtr
                    inner join ulab_gost_to_probe as ugtp on umtr.id = ugtp.material_to_request_id
                    where umtr.id in ({$strUmtr})"
        );

        $result = [];

        while ($row = $sql->Fetch()) {
            $row['method'] = $methodModel->get($row['method_id']);
            $result[] = $row;
        }

        return $result;
    }

    /**
     * Обновляет методику для одной пробы (material_to_request_id).
     * Если $methodId пустой или null — методика будет удалена (удаляются все записи ulab_gost_to_probe для этой пробы).
     * Если $methodId задан — обновляет существующую методику или добавляет новую, если её нет.
     *
     * @param int $probeId ID пробы (material_to_request_id)
     * @param array $formData
     * @return void
     */
    public function setProbeMethod($probeId, $dealId, $formData)
    {
        // 1. Методика не выбрана на форме массового редактирования - ничего не делаем
        if (!isset($formData['method_id'])) {
            return;
        }

        $methodId = (int)$formData['method_id'];
        $probeId = (int)$probeId;
        $dealId = (int)$dealId;



        // 2. Выбрана опция "Нет методики" - удаляем все методики у этой пробы
        if ($methodId === 0) {
            $this->DB->Query("DELETE FROM ulab_gost_to_probe WHERE material_to_request_id = {$probeId}");

            return;
        }

        // 3. Проверяем, есть ли уже такая методика у этой пробы
        $exists = $this->DB->Query("SELECT id FROM ulab_gost_to_probe WHERE material_to_request_id = {$probeId} AND new_method_id = {$methodId}")->Fetch();
        if ($exists) {
            return;
        }

        // 4. Добавляем новую методику к пробе
        $sql = $this->DB->Query("SELECT max(gost_number) as gost_number FROM ulab_gost_to_probe WHERE material_to_request_id = {$probeId}")->Fetch();
        $gostNumber = $sql['gost_number'];

        if (!is_numeric($gostNumber)) {
            $gostNumber = -1;
        }

        $sqlData = [
            'material_to_request_id' => $probeId,
            'method_id'             => $methodId,
            'new_method_id'         => $methodId,
            'conditions_id'         => $formData['tech_condition_id'] ?? null,
            'tech_condition_id'     => $formData['tech_condition_id'] ?? null,
            'price'                 => $formData['price'] ?? null,
            'assigned_id'           => $this->serializeAssignedIds($formData['assigned_id'] ?? null),
            'gost_number'           => ++$gostNumber,
        ];

        $this->DB->Insert('ulab_gost_to_probe', $sqlData);

        // обновляем цены у заявки
        $this->updatePrice($dealId);
    }


    /**
     * @param $umtrId
     * @param $infoList
     */
    public function setGroupAssignedProbeMethod($umtrId, $infoList)
    {
        foreach ($infoList as $methodId => $userIds) {
            $assignedIds = $this->serializeAssignedIds($userIds);

            $this->DB->Update(
                'ulab_gost_to_probe',
                ['assigned_id' => $assignedIds],
                "where method_id = {$methodId} and material_to_request_id = {$umtrId}"
            );
        }
    }

    /**
     * @param $umtrId
     * @param $infoList
     */
    public function setGroupMaterialGroup($umtrId, $infoList)
    {
        foreach ($infoList as $materialId => $groupId) {
            $this->DB->Update('ulab_material_to_request', ['group' => $groupId], "where material_id = {$materialId} and id = {$umtrId}");
        }
    }




    /**
     * @param $umtrId
     */
    public function copyProbe($umtrId)
    {
        if ( empty($umtrId) ) {
            return [];
        }

        $umtr = $this->DB->Query("select * from ulab_material_to_request where id = {$umtrId}")->Fetch();

        if ( empty($umtr) ) {
            return [];
        }

        $maxNumber = $this->DB->Query("select max(probe_number) as max_number from ulab_material_to_request where deal_id = {$umtr['deal_id']} and material_id = {$umtr['material_id']}")->Fetch();

        $sql = $this->DB->Query("select * from ulab_gost_to_probe where material_to_request_id = {$umtrId}");

        unset($umtr['id']);
        unset($umtr['state']);
        unset($umtr['child_deal_id']);
        unset($umtr['protocol_id']);
        unset($umtr['in_act']);
        unset($umtr['cipher']);
        $umtr['probe_number'] = $maxNumber['max_number'] + 1;

        $sqlData = $this->prepearTableData('ulab_material_to_request', $umtr);

        $newUmtrId = $this->DB->Insert("ulab_material_to_request", $sqlData);

        while ($row = $sql->Fetch()) {
            unset($row['id']);
            unset($row['protocol_id']);
            $row['material_to_request_id'] = $newUmtrId;

            $sqlData = $this->prepearTableData('ulab_gost_to_probe', $row);

            $this->DB->Insert("ulab_gost_to_probe", $sqlData);
        }

        return $this->updatePrice($umtr['deal_id']);
    }

    /**
     * @param $umtrId
     */
    public function copyMassiveProbe($umtrId, $count)
    {
        if ( empty($umtrId) ) {
            return [];
        }

        $umtr = $this->DB->Query("select * from ulab_material_to_request where id = {$umtrId}")->Fetch();

        if ( empty($umtr) ) {
            return [];
        }

        $additionalSumToDeal = 0;

        $this->DB->Query("UPDATE ulab_material_to_request SET probe_number = probe_number + {$count} 
                                WHERE deal_id = '{$umtr['deal_id']}' 
                                  AND probe_number > {$umtr['probe_number']} AND material_number >= {$umtr['material_number']}");

        $ugtpResponse = $this->DB->Query("SELECT * FROM ulab_gost_to_probe WHERE material_to_request_id = '{$umtr['id']}'");

        $ugtpResult = [];

        while ($row = $ugtpResponse->Fetch()) {
            $ugtpResult[] = $row;
        }

        for($i = 1; $i <= $count; $i++) {
            $currentProbeNumber = $umtr['probe_number'] + $i;

            $this->DB->Query(
                "
                INSERT INTO ulab_material_to_request(mtr_id, deal_id, material_id, probe_number, material_number, name_for_protocol
                , is_only_name_for_protocol, `group`, place, date_probe, quarry_id) 
                VALUES('{$umtr['mtr_id']}', '{$umtr['deal_id']}', '{$umtr['material_id']}', '{$currentProbeNumber}', '{$umtr['material_number']}'
                , '{$umtr['name_for_protocol']}', '{$umtr['is_only_name_for_protocol']}', '{$umtr['group']}', '{$umtr['place']}'
                , '{$umtr['date_probe']}', '{$umtr['quarry_id']}')
                "
            );

            $currentUmtrId = $this->DB->Query("SELECT id FROM ulab_material_to_request ORDER BY id DESC LIMIT 1")->Fetch()['id'];

            foreach ($ugtpResult as $value) {
                $json = json_encode(json_decode($value['measuring_sheet']));

                $this->DB->Query(
                    "
                    INSERT INTO ulab_gost_to_probe(method_id, new_method_id, conditions_id, tech_condition_id, price
                    , material_to_request_id, gost_number, measuring_sheet, assigned_id, normative_val, actual_value
                    , `match`, is_confirm_oa, protocol_id, comment, `sequence`, description) 
                    VALUES ('{$value['method_id']}', '{$value['new_method_id']}', '{$value['conditions_id']}', '{$value['tech_condition_id']}'
                    , '{$value['price']}', '{$currentUmtrId}', '{$value['gost_number']}', '{$json}'
                    , '{$value['assigned_id']}', '{$value['normative_val']}', '{$value['actual_value']}', '{$value['match']}'
                    , '{$value['is_confirm_oa']}', '{$value['protocol_id']}', '{$value['comment']}', '{$value['sequence']}'
                    , '{$value['description']}')
                    "
                );

                $additionalSumToDeal += $value['price'];
            }
        }

        $dealArray = $this->DB->Query("SELECT ID, DISCOUNT, price_discount, PRICE FROM ba_tz WHERE ID_Z = '{$umtr['deal_id']}'")->Fetch();

        $dealArray['PRICE'] += $additionalSumToDeal;
        $chi = $dealArray['price_discount'] * (1 + NDS_MULTIPLIER);
        $this->DB->Query("UPDATE ba_tz SET PRICE = {$dealArray['PRICE']} WHERE ID = '{$dealArray['ID']}'");
        $this->DB->Query("UPDATE ba_tz SET price_discount = {$chi} WHERE ID = '{$dealArray['ID']}'");

        return $dealArray['ID'];
    }

    public function getCommentGtp($ugtp_id)
    {
        $result = [];

        $response = $this->DB->Query(
            "
            SELECT comment, sequence
            FROM ulab_gost_to_probe
            WHERE id = '{$ugtp_id}'
            "
        );

        while($row = $response->Fetch()) {
            $result[] = $row;
        }

        return $result;
    }

    public function updateGroupType($data)
    {
        $this->DB->Query("UPDATE ba_tz SET group_type = '{$data['group_type']}' WHERE ID = '{$data['tz_id']}'");
    }

    /**
     * Заменяет методику для существующей пробы (material_to_request_id).
     *
     * @param int $probeId ID пробы (material_to_request_id)
     * @param int $oldMethodId ID метода для замены
     * @param array $newMethodData Параметры нового метода
     * @return void
     */
    /**
     * Вычисляет новых руководителей по итоговому состоянию изменённых методик.
     * Использует ту же бизнес-логику, что Request::getLabHeadByProbe():
     * специальные методики направляются пользователю 277, обычные — руководителю
     * лаборатории по связке Methods::getLab() -> Lab::getDepartmentIdByLabId() -> User::checkHeader().
     */
    public function getDraftLeaderCandidates(int $tzId, int $dealId, array $operations): array
    {
        $tzId = (int)$tzId;
        $dealId = (int)$dealId;
        if ($tzId <= 0 || $dealId <= 0 || (int)$this->getDealIdByTzId($tzId) !== $dealId) {
            throw new RuntimeException('Заявка или техническое задание не найдены.');
        }

        // Если ТЗ ещё ни разу не отправлялось на подтверждение, порядок согласования
        // при его первом сохранении остаётся штатным.
        $hasCheckRows = $this->DB->Query("SELECT id FROM CHECK_TZ WHERE tz_id = {$tzId} LIMIT 1")->Fetch();
        if (empty($hasCheckRows)) {
            return [];
        }

        $replacedMethodRows = [];
        $deletedMethodRows = [];
        $remainingMethodRows = [];
        $changedMethodRows = $this->getDraftChangedMethodRows($dealId, $operations, $replacedMethodRows, $deletedMethodRows, $remainingMethodRows);
        // Пользователь 156 (Скопин) есть во всех заявках: при любом изменении проб/методик
        // ей должна быть доступна повторная отправка, даже если её методики не затронуты.
        $alwaysLeaders = $this->getDraftAlwaysNotifiedLeaderIds();
        $hasAnyChange = false;
        foreach ($operations as $op) {
            if (is_array($op) && (string)($op['type'] ?? '') !== '' && (string)$op['type'] !== 'group_type') {
                $hasAnyChange = true;
                break;
            }
        }
        if (!$changedMethodRows && !$replacedMethodRows && !$deletedMethodRows && !$hasAnyChange) {
            return [];
        }

        // Затронуты руководители итоговых методик и руководители прежних методик,
        // которые были заменены (их часть ТЗ тоже изменилась).
        $required = array_merge(
            $this->getDraftLeaderIdsForMethodRows($changedMethodRows),
            $this->getDraftLeaderIdsForMethodRows($replacedMethodRows)
        );
        // Удалили методику: её руководителю нужно переотправить ТЗ, если в заявке остались
        // другие методики его лаборатории (иначе он просто пропадёт из согласования).
        if ($deletedMethodRows) {
            $remainingLeaders = $this->getDraftLeaderIdsForMethodRows($remainingMethodRows);
            $required = array_merge(
                $required,
                array_intersect($this->getDraftLeaderIdsForMethodRows($deletedMethodRows), $remainingLeaders)
            );
        }
        if ($hasAnyChange) {
            $required = array_merge($required, $alwaysLeaders);
        }
        $required = array_values(array_unique(array_filter(array_map('intval', $required))));
        if (!$required) {
            return [];
        }

        // $existing[leader] = true, если подтверждение уже дано и его нужно сбросить;
        // false — руководитель уже в списке, но ждёт ответа/вернул ТЗ (повторно слать нечего).
        $existing = [];
        $res = $this->DB->Query("SELECT leader, confirm, date_return FROM CHECK_TZ WHERE tz_id = {$tzId}");
        while ($row = $res->Fetch()) {
            $leaderId = (int)$row['leader'];
            $needsReset = ((int)$row['confirm'] === 1 && empty($row['date_return']));
            // Для «постоянных» руководителей предлагаем переотправку и после возврата ТЗ.
            if (in_array($leaderId, $alwaysLeaders, true) && !empty($row['date_return'])) {
                $needsReset = true;
            }
            $existing[$leaderId] = !empty($existing[$leaderId]) || $needsReset;
        }

        $isNew = [];
        $newIds = [];
        foreach ($required as $id) {
            if ($id <= 0) {
                continue;
            }
            if (!array_key_exists($id, $existing)) {
                $isNew[$id] = true;
                $newIds[] = $id;
            } elseif ($existing[$id]) {
                $isNew[$id] = false;
                $newIds[] = $id;
            }
        }
        if (!$newIds) {
            return [];
        }

        $idSql = implode(',', array_map('intval', $newIds));
        $names = [];
        $users = $this->DB->Query("SELECT ID, NAME, LAST_NAME, SECOND_NAME FROM b_user WHERE ID IN ({$idSql})");
        while ($user = $users->Fetch()) {
            $id = (int)$user['ID'];
            $last = trim((string)($user['LAST_NAME'] ?? ''));
            $first = trim((string)($user['NAME'] ?? ''));
            $second = trim((string)($user['SECOND_NAME'] ?? ''));
            $initials = ($first !== '' ? mb_substr($first, 0, 1, 'UTF-8') . '.' : '')
                . ($second !== '' ? mb_substr($second, 0, 1, 'UTF-8') . '.' : '');
            $label = trim($last . ' ' . $initials);
            if ($label === '') {
                $label = trim($last . ' ' . $first . ' ' . $second);
            }
            $names[$id] = $label !== '' ? $label : ('Пользователь #' . $id);
        }

        $result = [];
        foreach ($newIds as $id) {
            $result[] = [
                'id' => $id,
                'name' => $names[$id] ?? ('Пользователь #' . $id),
                'is_new' => !empty($isNew[$id]),
            ];
        }
        return $result;
    }

    /**
     * Строит итоговый набор методик, затронутых черновиком. Операции применяются
     * по порядку, поэтому промежуточная методика, которую затем ещё раз заменили
     * или удалили, не добавит ошибочного руководителя в окно подтверждения.
     */
    private function getDraftChangedMethodRows(int $dealId, array $operations, array &$replacedRows = [], array &$deletedRows = [], array &$remainingRows = []): array
    {
        $byProbe = [];
        $baseByMethodRowId = [];
        $baseRows = $this->DB->Query(
            "SELECT gtp.id, gtp.material_to_request_id, gtp.method_id, gtp.new_method_id, gtp.assigned_id
             FROM ulab_gost_to_probe gtp
             INNER JOIN ulab_material_to_request umtr ON umtr.id = gtp.material_to_request_id
             WHERE umtr.deal_id = {$dealId}"
        );
        while ($row = $baseRows->Fetch()) {
            $probeKey = (string)$row['material_to_request_id'];
            $rowId = (string)$row['id'];
            $item = [
                'id' => $rowId,
                'probe_id' => $probeKey,
                'method_id' => (int)($row['method_id'] ?? 0),
                'new_method_id' => (int)($row['new_method_id'] ?? 0),
                'assigned_id' => (string)($row['assigned_id'] ?? ''),
                '_draft_candidate' => false,
            ];
            $byProbe[$probeKey][$rowId] = $item;
            $baseByMethodRowId[$rowId] = $item;
        }

        $syntheticId = 0;
        $user277MethodIds = $this->getDraftUser277MethodIds();
        foreach ($operations as $op) {
            if (!is_array($op)) {
                continue;
            }
            $type = (string)($op['type'] ?? '');

            if ($type === 'copy_probe') {
                $probeKey = (string)($op['temp_probe_id'] ?? ($op['row']['id'] ?? ''));
                if ($probeKey === '') {
                    continue;
                }
                $byProbe[$probeKey] = [];
                foreach (($op['method_snapshot'] ?? []) as $index => $method) {
                    if (!is_array($method)) {
                        continue;
                    }
                    $rowId = (string)($method['id'] ?? ('draft_copy_' . $probeKey . '_' . $index));
                    $methodId = (int)($method['new_method_id'] ?? $method['method_id'] ?? 0);
                    $byProbe[$probeKey][$rowId] = [
                        'id' => $rowId,
                        'probe_id' => $probeKey,
                        'method_id' => $methodId,
                        'new_method_id' => $methodId,
                        'assigned_id' => $method['assigned_id'] ?? '',
                        '_draft_candidate' => true,
                    ];
                }
                continue;
            }

            if ($type === 'add_material' || $type === 'add_probes') {
                // У новых проб пока нет методик. Создаём контейнер, чтобы последующие
                // операции (например добавление испытаний к свежей пробе) могли их найти.
                $newRows = $type === 'add_material'
                    ? [['rows' => ($op['rows'] ?? [])]]
                    : ($op['groups'] ?? []);
                foreach ($newRows as $group) {
                    foreach (($group['rows'] ?? []) as $probe) {
                        if (isset($probe['id'])) {
                            $probeKey = (string)$probe['id'];
                            if (!isset($byProbe[$probeKey])) {
                                $byProbe[$probeKey] = [];
                            }
                        }
                    }
                }
                continue;
            }

            if ($type === 'add_methods') {
                foreach (($op['probe_ids'] ?? []) as $originalProbeId) {
                    $probeKey = (string)$originalProbeId;
                    if (!isset($byProbe[$probeKey])) {
                        $byProbe[$probeKey] = [];
                    }
                    $temporaryIds = $op['temp_gtp_ids'][$probeKey] ?? [];
                    foreach (($op['methods'] ?? []) as $index => $method) {
                        if (!is_array($method)) {
                            continue;
                        }
                        $methodId = (int)($method['new_method_id'] ?? $method['id'] ?? 0);
                        if ($methodId <= 0) {
                            continue;
                        }
                        $rowId = (string)($temporaryIds[$index] ?? ('draft_add_' . (++$syntheticId)));
                        $byProbe[$probeKey][$rowId] = [
                            'id' => $rowId,
                            'probe_id' => $probeKey,
                            'method_id' => $methodId,
                            'new_method_id' => $methodId,
                            'assigned_id' => $method['assigned_id'] ?? [],
                            '_draft_candidate' => true,
                        ];
                    }
                }
                continue;
            }

            if ($type === 'replace_method') {
                $oldId = (int)($op['old_method_id'] ?? 0);
                $method = $op['method'] ?? [];
                $newId = (int)($method['id'] ?? 0);
                if ($oldId <= 0 || $newId <= 0) {
                    continue;
                }
                foreach (($op['probe_ids'] ?? []) as $originalProbeId) {
                    $probeKey = (string)$originalProbeId;
                    foreach (($byProbe[$probeKey] ?? []) as $rowId => $row) {
                        if ((int)($row['new_method_id'] ?? 0) !== $oldId) {
                            continue;
                        }
                        $byProbe[$probeKey][$rowId]['method_id'] = $newId;
                        $byProbe[$probeKey][$rowId]['new_method_id'] = $newId;
                        $byProbe[$probeKey][$rowId]['assigned_id'] = $method['assigned_id'] ?? [];
                        $byProbe[$probeKey][$rowId]['_draft_candidate'] = true;
                    }
                }
                continue;
            }

            if ($type === 'delete_methods') {
                $methodId = (int)($op['method_id'] ?? 0);
                foreach (($op['probe_ids'] ?? []) as $originalProbeId) {
                    $probeKey = (string)$originalProbeId;
                    foreach (($byProbe[$probeKey] ?? []) as $rowId => $row) {
                        if ((int)($row['new_method_id'] ?? 0) === $methodId) {
                            if (isset($baseByMethodRowId[(string)$rowId])) {
                                $deletedRows[] = $baseByMethodRowId[(string)$rowId];
                            }
                            unset($byProbe[$probeKey][$rowId]);
                        }
                    }
                }
                continue;
            }

            if ($type === 'delete_method_row') {
                $gtpId = (string)($op['gtp_id'] ?? '');
                foreach ($byProbe as $probeKey => $rows) {
                    if (isset($byProbe[$probeKey][$gtpId])) {
                        if (isset($baseByMethodRowId[$gtpId])) {
                            $deletedRows[] = $baseByMethodRowId[$gtpId];
                        }
                        unset($byProbe[$probeKey][$gtpId]);
                    }
                }
                continue;
            }

            if ($type === 'delete_probes') {
                foreach (($op['probe_ids'] ?? []) as $probeId) {
                    foreach (($byProbe[(string)$probeId] ?? []) as $rowId => $row) {
                        if (isset($baseByMethodRowId[(string)$rowId])) {
                            $deletedRows[] = $baseByMethodRowId[(string)$rowId];
                        }
                    }
                    unset($byProbe[(string)$probeId]);
                }
                continue;
            }

            if ($type === 'update_method') {
                $probeKey = (string)($op['probe_id'] ?? '');
                $rowId = (string)($op['gtp_id'] ?? '');
                $field = (string)($op['field'] ?? '');
                if (!isset($byProbe[$probeKey][$rowId])) {
                    continue;
                }
                if ($field === 'method') {
                    $methodId = (int)($op['value'] ?? 0);
                    $byProbe[$probeKey][$rowId]['method_id'] = $methodId;
                    $byProbe[$probeKey][$rowId]['new_method_id'] = $methodId;
                    $byProbe[$probeKey][$rowId]['assigned_id'] = [];
                    $byProbe[$probeKey][$rowId]['_draft_candidate'] = true;
                } elseif ($field === 'assigned') {
                    $newAssigned = $op['value'] ?? [];
                    $rowForRouting = $byProbe[$probeKey][$rowId];
                    $oldRoutesTo277 = $this->isDraftUser277Method($rowForRouting, $user277MethodIds);
                    $rowForRouting['assigned_id'] = $newAssigned;
                    $newRoutesTo277 = $this->isDraftUser277Method($rowForRouting, $user277MethodIds);
                    $byProbe[$probeKey][$rowId]['assigned_id'] = $newAssigned;
                    // Изменение обычных исполнителей не создаёт нового согласующего.
                    // Отслеживаем только переключение специальной очереди пользователя 277.
                    if ($oldRoutesTo277 !== $newRoutesTo277) {
                        $byProbe[$probeKey][$rowId]['_draft_candidate'] = true;
                    }
                }
                continue;
            }

            if ($type === 'edit_group') {
                foreach (($op['probe_ids'] ?? []) as $originalProbeId) {
                    $probeKey = (string)$originalProbeId;
                    foreach (($op['assigned_by_method'] ?? []) as $methodId => $assignedIds) {
                        $methodId = (int)$methodId;
                        foreach (($byProbe[$probeKey] ?? []) as $rowId => $row) {
                            if ((int)($row['new_method_id'] ?? 0) === $methodId) {
                                $rowForRouting = $row;
                                $oldRoutesTo277 = $this->isDraftUser277Method($rowForRouting, $user277MethodIds);
                                $rowForRouting['assigned_id'] = $assignedIds;
                                $newRoutesTo277 = $this->isDraftUser277Method($rowForRouting, $user277MethodIds);
                                $byProbe[$probeKey][$rowId]['assigned_id'] = $assignedIds;
                                if ($oldRoutesTo277 !== $newRoutesTo277) {
                                    $byProbe[$probeKey][$rowId]['_draft_candidate'] = true;
                                }
                            }
                        }
                    }
                }
            }
        }

        $result = [];
        foreach ($byProbe as $rows) {
            foreach ($rows as $rowId => $row) {
                $remainingRows[] = $row;
                if (empty($row['_draft_candidate'])) {
                    continue;
                }
                // Сравниваем эффективную методику так же, как Request::getLabHeadByProbe():
                // new_method_id имеет приоритет, а если он пуст, используется method_id.
                // Нельзя считать изменением переход (method_id=123,new_method_id=0) ->
                // (method_id=123,new_method_id=123): фактическая методика осталась прежней.
                if (isset($baseByMethodRowId[(string)$rowId])) {
                    $base = $baseByMethodRowId[(string)$rowId];
                    $baseEffectiveMethod = (int)($base['new_method_id'] ?? 0) > 0
                        ? (int)$base['new_method_id'] : (int)($base['method_id'] ?? 0);
                    $currentEffectiveMethod = (int)($row['new_method_id'] ?? 0) > 0
                        ? (int)$row['new_method_id'] : (int)($row['method_id'] ?? 0);
                    $methodChanged = $baseEffectiveMethod !== $currentEffectiveMethod;
                    $routeChanged = $this->isDraftUser277Method($base, $user277MethodIds)
                        !== $this->isDraftUser277Method($row, $user277MethodIds);
                    // Только смена исполнителей, цены и т.п. руководителей не затрагивает.
                    if (!$methodChanged && !$routeChanged) {
                        continue;
                    }
                    $replacedRows[] = $base;
                }
                unset($row['_draft_candidate']);
                $result[] = $row;
            }
        }
        return $result;
    }

    /** Руководители, которым можно переотправить ТЗ при любом изменении проб/методик. */
    private function getDraftAlwaysNotifiedLeaderIds(): array
    {
        return [156];
    }

    /** Методики из специальной очереди пользователя 277 — ровно по правилам Request::getLabHeadByProbe(). */
    private function getDraftUser277MethodIds(): array
    {
        return [
            2762, 2366, 1222, 1221, 1223, 1224, 2367, 1409, 1406, 1408,
            2538, 1527, 3260, 3019, 324, 2673, 2923, 3202, 1897, 3258,
            3259, 1961, 1962, 703, 858, 856, 2255, 855, 854, 1912, 3203,
            857, 2477, 1604, 1535, 1538, 3145, 1665,
        ];
    }

    private function isDraftUser277Method(array $row, array $user277MethodIds): bool
    {
        $methodId = (int)($row['method_id'] ?? 0);
        $newMethodId = (int)($row['new_method_id'] ?? 0);
        if (in_array(277, $this->normalizeAssignedIds($row['assigned_id'] ?? []), true)) {
            return true;
        }
        return in_array($methodId, $user277MethodIds, true)
            || in_array($newMethodId, $user277MethodIds, true);
    }

    /**
     * Возвращает руководителей по той же схеме, что и Request::getLabHeadByProbe().
     * Не использует ba_laba.HEAD_ID напрямую: в системе ответственный руководитель
     * определяется через ID подразделения и поле UF_HEAD в Bitrix.
     */
    private function getDraftLeaderIdsForMethodRows(array $methodRows): array
    {
        $methodModel = new Methods();
        $labModel = new Lab();
        $userModel = new User();
        $specialIds = $this->getDraftUser277MethodIds();
        $leaders = [];
        $methodLeadersCache = [];

        foreach ($methodRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($this->isDraftUser277Method($row, $specialIds)) {
                $leaders[277] = 277;
                continue;
            }

            $methodId = (int)($row['new_method_id'] ?? 0);
            if ($methodId <= 0) {
                $methodId = (int)($row['method_id'] ?? 0);
            }
            if ($methodId <= 0) {
                continue;
            }

            if (!isset($methodLeadersCache[$methodId])) {
                $methodLeadersCache[$methodId] = [];
                $labs = $methodModel->getLab($methodId);
                foreach ((array)$labs as $labId) {
                    $labId = (int)$labId;
                    if ($labId <= 0 || in_array($labId, [5, 6], true)) {
                        continue;
                    }
                    $departmentId = (int)$labModel->getDepartmentIdByLabId($labId);
                    if ($departmentId <= 0) {
                        continue;
                    }
                    $user = $userModel->checkHeader($departmentId);
                    $userId = (int)($user['user_id'] ?? 0);
                    if ($userId > 0) {
                        $methodLeadersCache[$methodId][$userId] = $userId;
                    }
                }
            }
            foreach ($methodLeadersCache[$methodId] as $userId) {
                $leaders[$userId] = $userId;
            }
        }
        return array_values($leaders);
    }

    /** Совместимость с кодом повторного подтверждения, принимающим список ID методик. */
    private function getDraftLeaderIdsForMethods(array $methodIds): array
    {
        $rows = [];
        foreach ($methodIds as $methodId) {
            $methodId = (int)$methodId;
            if ($methodId > 0) {
                $rows[] = ['method_id' => $methodId, 'new_method_id' => $methodId, 'assigned_id' => ''];
            }
        }
        return $this->getDraftLeaderIdsForMethodRows($rows);
    }

    private function createDraftProbe(int $dealId, int $materialId): int
    {
        $material = $this->DB->Query("SELECT ID FROM MATERIALS WHERE ID = {$materialId}")->Fetch();
        if (empty($material)) throw new RuntimeException('Выбранный объект испытаний не найден.');

        // material_number — номер экземпляра объекта, а probe_number — номер пробы
        // внутри этого экземпляра. Нельзя брать MAX(probe_number) и MAX(material_number)
        // одним запросом: эти два максимума могут относиться к разным группам.
        $existing = $this->DB->Query(
            "SELECT MAX(material_number) AS max_material
             FROM ulab_material_to_request
             WHERE deal_id = {$dealId} AND material_id = {$materialId}"
        )->Fetch();
        if ($existing && $existing['max_material'] !== null) {
            $materialNumber = (int)$existing['max_material'];
            $lastProbe = $this->DB->Query(
                "SELECT MAX(probe_number) AS max_probe
                 FROM ulab_material_to_request
                 WHERE deal_id = {$dealId}
                   AND material_id = {$materialId}
                   AND material_number = {$materialNumber}"
            )->Fetch();
            $probeNumber = ($lastProbe['max_probe'] === null || $lastProbe['max_probe'] === '')
                ? 0
                : ((int)$lastProbe['max_probe'] + 1);
        } else {
            $maxMaterial = $this->DB->Query(
                "SELECT MAX(material_number) AS max_material
                 FROM ulab_material_to_request WHERE deal_id = {$dealId}"
            )->Fetch();
            $materialNumber = (int)($maxMaterial['max_material'] ?? 0) + 1;
            $probeNumber = 0;
        }

        $id = $this->DB->Insert('ulab_material_to_request', [
            'deal_id' => $dealId,
            'material_id' => $materialId,
            'material_number' => $materialNumber,
            'probe_number' => $probeNumber,
        ]);
        if (!$id) throw new RuntimeException('Не удалось добавить пробу.');
        return (int)$id;
    }

    private function copyProbeForDraft(int $sourceProbeId, int $dealId, ?int $afterProbeId = null): array
    {
        $source = $this->DB->Query("SELECT * FROM ulab_material_to_request WHERE id = {$sourceProbeId} AND deal_id = {$dealId} LIMIT 1")->Fetch();
        if (empty($source)) throw new RuntimeException('Исходная проба не найдена в этой заявке.');
        $sourceMethods = [];
        $methodsRes = $this->DB->Query("SELECT * FROM ulab_gost_to_probe WHERE material_to_request_id = {$sourceProbeId} ORDER BY gost_number ASC, id ASC");
        while ($method = $methodsRes->Fetch()) $sourceMethods[] = $method;

        // Вставляем копию сразу после исходной (или предыдущей копии при массовом
        // копировании), а не в последнюю группу материала. Все следующие номера
        // сдвигаем с конца, чтобы не нарушить порядок и не получить одинаковые позиции.
        $anchorId = (int)($afterProbeId ?: $sourceProbeId);
        $anchor = $this->DB->Query(
            "SELECT id, material_id, material_number, probe_number
             FROM ulab_material_to_request
             WHERE id = {$anchorId} AND deal_id = {$dealId}
             LIMIT 1"
        )->Fetch();
        if (empty($anchor)) throw new RuntimeException('Не найдена проба, после которой нужно вставить копию.');
        if ((int)$anchor['material_id'] !== (int)$source['material_id']) {
            throw new RuntimeException('Копию можно вставить только рядом с пробой того же объекта испытаний.');
        }

        $insertMaterialNumber = (int)$anchor['material_number'];
        $insertProbeNumber = (int)$anchor['probe_number'] + 1;
        $rowsToShift = [];
        $shiftResult = $this->DB->Query(
            "SELECT id, probe_number
             FROM ulab_material_to_request
             WHERE deal_id = {$dealId}
               AND material_id = " . (int)$source['material_id'] . "
               AND material_number = {$insertMaterialNumber}
               AND probe_number >= {$insertProbeNumber}
             ORDER BY probe_number DESC, id DESC"
        );
        while ($shiftRow = $shiftResult->Fetch()) $rowsToShift[] = $shiftRow;
        foreach ($rowsToShift as $shiftRow) {
            $shiftId = (int)$shiftRow['id'];
            $shiftedNumber = (int)$shiftRow['probe_number'] + 1;
            $this->DB->Query(
                "UPDATE ulab_material_to_request
                 SET probe_number = {$shiftedNumber}
                 WHERE id = {$shiftId} AND deal_id = {$dealId}"
            );
        }

        $source['material_number'] = $insertMaterialNumber;
        $source['probe_number'] = $insertProbeNumber;
        foreach (['id', 'state', 'child_deal_id', 'protocol_id', 'in_act', 'cipher'] as $field) unset($source[$field]);
        $newProbeId = (int)$this->DB->Insert('ulab_material_to_request', $this->prepearTableData('ulab_material_to_request', $source));
        if (!$newProbeId) throw new RuntimeException('Не удалось скопировать пробу.');

        $newMethodIds = [];
        foreach ($sourceMethods as $method) {
            $oldGtpId = (int)$method['id'];
            $method['material_to_request_id'] = $newProbeId;
            foreach (['id', 'protocol_id', 'actual_value', 'measuring_sheet'] as $field) unset($method[$field]);
            $newGtpId = (int)$this->DB->Insert('ulab_gost_to_probe', $this->prepearTableData('ulab_gost_to_probe', $method));
            if (!$newGtpId) throw new RuntimeException('Не удалось скопировать методику пробы.');
            $newMethodIds[] = $newGtpId;

            $ndRes = $this->DB->Query("SELECT tech_condition_id FROM ulab_gost_to_probe_nd WHERE gtp_id = {$oldGtpId}");
            while ($nd = $ndRes->Fetch()) {
                $ndId = (int)$nd['tech_condition_id'];
                if ($ndId > 0) $this->DB->Query("INSERT INTO ulab_gost_to_probe_nd (gtp_id, tech_condition_id) VALUES ({$newGtpId}, {$ndId})");
            }
        }
        return ['probe_id' => $newProbeId, 'method_ids' => $newMethodIds];
    }

    /**
     * Сразу сохраняет данные пробы (кнопка-карандаш), независимо от черновика основного ТЗ.
     * Правит только поля самой пробы: маркировка, группа, карьер, «только маркировка».
     */
    public function saveProbeInfoNow(int $dealId, int $probeId, array $fields): void
    {
        $this->assertDraftProbeBelongsToDeal($probeId, $dealId);
        $data = [];
        if (array_key_exists('name_for_protocol', $fields)) {
            $data['name_for_protocol'] = (string)$fields['name_for_protocol'];
        }
        foreach (['group', 'quarry_id'] as $key) {
            if (array_key_exists($key, $fields)) {
                $data[$key] = (int)$fields[$key];
            }
        }
        if (array_key_exists('is_only_name_for_protocol', $fields)) {
            $data['is_only_name_for_protocol'] = (int)(!!$fields['is_only_name_for_protocol']);
        }
        if ($data) {
            $this->updateProbeInfo($probeId, $data);
        }
    }

    private function assertDraftProbeBelongsToDeal(int $probeId, int $dealId): array
    {
        if ($probeId <= 0) throw new RuntimeException('Не удалось определить пробу для операции.');
        $row = $this->DB->Query("SELECT * FROM ulab_material_to_request WHERE id = {$probeId} AND deal_id = {$dealId} LIMIT 1")->Fetch();
        if (empty($row)) throw new RuntimeException('Проба не найдена в этой заявке. Обновите страницу и повторите попытку.');
        return $row;
    }

    /**
     * @param bool $checkResults false — не проверять наличие результатов испытаний
     *                           (для правок, не влияющих на результаты, например цены)
     */
    private function assertDraftMethodEditable(int $gtpId, int $dealId, bool $checkResults = true): array
    {
        $row = $this->DB->Query("SELECT gtp.*, mtr.deal_id FROM ulab_gost_to_probe gtp INNER JOIN ulab_material_to_request mtr ON mtr.id = gtp.material_to_request_id WHERE gtp.id = {$gtpId} AND mtr.deal_id = {$dealId} LIMIT 1")->Fetch();
        if (empty($row)) throw new RuntimeException('Методика не найдена в этой заявке. Обновите страницу.');
        if (!$checkResults) return $row;
        $trial = $this->DB->Query("SELECT actual_value FROM ulab_trial_results WHERE gost_to_probe_id = {$gtpId} LIMIT 1")->Fetch();
        $actual = json_decode((string)($trial['actual_value'] ?? ''), true);
        $sheet = json_decode((string)($row['measuring_sheet'] ?? ''), true);
        $actualValue = ((int)$row['deal_id'] >= DEAL_NEW_RESULT) ? ($row['actual_value'] ?? '') : (is_array($actual) ? ($actual[0] ?? '') : '');
        if ($actualValue != '' || !empty($sheet)) throw new RuntimeException('Нельзя изменить или удалить методику с внесёнными результатами испытаний.');
        return $row;
    }

    /**
     * Сбрасывает подтверждение у выбранных пользователем руководителей, которые уже
     * подтверждали ТЗ: ТЗ снова уходит им на согласование (как при старом сохранении).
     */
    private function resetSelectedDraftLeaders(int $tzId, array $leaderIds): void
    {
        $date = date('Y-m-d H:i:s');
        $userId = (int)($_SESSION['SESS_AUTH']['USER_ID'] ?? 0);
        foreach (array_values(array_unique(array_filter(array_map('intval', $leaderIds)))) as $leaderId) {
            $this->DB->Query(
                "UPDATE CHECK_TZ SET confirm = 0, date_submission = '{$date}', user_sent_id = {$userId}, date_reply = NULL, date_return = NULL, desc_return = NULL
                 WHERE tz_id = {$tzId} AND leader = {$leaderId}"
            );
        }
    }

    private function insertSelectedDraftLeaders(int $tzId, array $leaderIds): void
    {
        $date = date('Y-m-d H:i:s');
        $userId = (int)($_SESSION['SESS_AUTH']['USER_ID'] ?? 0);
        foreach (array_values(array_unique(array_filter(array_map('intval', $leaderIds)))) as $leaderId) {
            $exists = $this->DB->Query("SELECT id FROM CHECK_TZ WHERE tz_id = {$tzId} AND leader = {$leaderId} LIMIT 1")->Fetch();
            if (!empty($exists)) continue;
            $this->DB->Query("INSERT INTO CHECK_TZ (tz_id, user_sent_id, date_submission, leader, confirm) VALUES ({$tzId}, {$userId}, '{$date}', {$leaderId}, 0)");
        }
    }

    /**
     * Сохраняет все структурные операции черновика одной транзакцией.
     */
    public function applyDraftOperations(int $tzId, int $dealId, array $operations, array $resendLeaderIds = []): array
    {
        $tzId = (int)$tzId;
        $dealId = (int)$dealId;
        if ((int)$this->getDealIdByTzId($tzId) !== $dealId) return ['success' => false, 'error' => 'Заявка и техническое задание не совпадают.'];
        try {
            $candidates = $this->getDraftLeaderCandidates($tzId, $dealId, $operations);
        } catch (Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
        $allowedLeaderIds = array_map(function ($item) { return (int)$item['id']; }, $candidates);
        // Руководителей выбирает пользователь в окне перед сохранением: новые добавляются в CHECK_TZ,
        // подтвердившие затронутые — получают ТЗ повторно (подтверждение сбрасывается).
        $selectedLeaders = array_values(array_unique(array_map('intval', $resendLeaderIds)));
        foreach ($selectedLeaders as $leaderId) {
            if ($leaderId <= 0 || !in_array($leaderId, $allowedLeaderIds, true)) {
                return ['success' => false, 'error' => 'Список руководителей изменился. Обновите страницу и сохраните изменения ещё раз.'];
            }
        }

        $probeMap = [];
        $gtpMap = [];
        $affectedMethodIds = [];
        $transactionStarted = false;
        try {
            $this->DB->Query('START TRANSACTION');
            $transactionStarted = true;
            foreach ($operations as $op) {
                if (!is_array($op)) continue;
                $type = (string)($op['type'] ?? '');
                if ($type === 'add_material') {
                    $materialId = (int)($op['material_id'] ?? 0);
                    foreach (($op['rows'] ?? []) as $localRow) {
                        $id = $this->createDraftProbe($dealId, $materialId);
                        $probeMap[(string)($localRow['id'] ?? '')] = $id;
                    }
                } elseif ($type === 'add_probes') {
                    foreach (($op['groups'] ?? []) as $group) {
                        $materialId = (int)($group['material_id'] ?? 0);
                        foreach (($group['rows'] ?? []) as $localRow) {
                            $id = $this->createDraftProbe($dealId, $materialId);
                            $probeMap[(string)($localRow['id'] ?? '')] = $id;
                        }
                    }
                } elseif ($type === 'copy_probe') {
                    $sourceOriginalId = (string)($op['source_probe_id'] ?? '');
                    $sourceId = (int)($probeMap[$sourceOriginalId] ?? $sourceOriginalId);
                    $this->assertDraftProbeBelongsToDeal($sourceId, $dealId);

                    $afterOriginalId = (string)($op['after_probe_id'] ?? $sourceOriginalId);
                    $afterProbeId = (int)($probeMap[$afterOriginalId] ?? $afterOriginalId);
                    $this->assertDraftProbeBelongsToDeal($afterProbeId, $dealId);

                    $copy = $this->copyProbeForDraft($sourceId, $dealId, $afterProbeId);
                    $tempId = (string)($op['temp_probe_id'] ?? ($op['row']['id'] ?? ''));
                    $probeMap[$tempId] = $copy['probe_id'];
                    $tempMethods = $op['method_snapshot'] ?? [];
                    foreach ($tempMethods as $index => $methodRow) {
                        if (isset($methodRow['id'], $copy['method_ids'][$index])) $gtpMap[(string)$methodRow['id']] = $copy['method_ids'][$index];
                    }
                } elseif ($type === 'add_methods') {
                    $tempIdsByProbe = $op['temp_gtp_ids'] ?? [];
                    foreach (($op['probe_ids'] ?? []) as $originalProbeId) {
                        $probeId = (int)($probeMap[(string)$originalProbeId] ?? $originalProbeId);
                        $this->assertDraftProbeBelongsToDeal($probeId, $dealId);
                        $methodItems = $op['methods'] ?? [];
                        foreach ($methodItems as $methodItem) {
                            $methodId = (int)($methodItem['new_method_id'] ?? 0);
                            if ($methodId <= 0 || empty($this->DB->Query("SELECT id FROM ulab_methods WHERE id = {$methodId} LIMIT 1")->Fetch())) throw new RuntimeException('Выбрана неизвестная методика.');
                        }
                        $newIds = $this->addMethodsToProbe([$probeId], $methodItems);
                        $tempGtpIds = $tempIdsByProbe[(string)$originalProbeId] ?? [];
                        foreach ($tempGtpIds as $index => $tempGtpId) {
                            if (isset($newIds[$index])) $gtpMap[(string)$tempGtpId] = (int)$newIds[$index];
                        }
                        foreach ($methodItems as $item) $affectedMethodIds[] = (int)($item['new_method_id'] ?? 0);
                    }
                } elseif ($type === 'replace_method') {
                    $oldMethodId = (int)($op['old_method_id'] ?? 0);
                    $newData = $op['method'] ?? [];
                    $newMethodId = (int)($newData['id'] ?? 0);
                    if ($oldMethodId <= 0 || $newMethodId <= 0) throw new RuntimeException('Не выбрана методика для замены.');
                    $affectedMethodIds[] = $oldMethodId;
                    $affectedMethodIds[] = $newMethodId;
                    $newData['id'] = $newMethodId;
                    $newData['assigned_id'] = $this->serializeAssignedIds($newData['assigned_id'] ?? []);
                    foreach (($op['probe_ids'] ?? []) as $originalProbeId) {
                        $probeId = (int)($probeMap[(string)$originalProbeId] ?? $originalProbeId);
                        $this->assertDraftProbeBelongsToDeal($probeId, $dealId);
                        $rows = $this->DB->Query("SELECT id FROM ulab_gost_to_probe WHERE material_to_request_id = {$probeId} AND new_method_id = {$oldMethodId}");
                        while ($row = $rows->Fetch()) $this->assertDraftMethodEditable((int)$row['id'], $dealId);
                        $this->replaceMethodForProbe($probeId, $oldMethodId, $newData);
                    }
                } elseif ($type === 'delete_methods') {
                    $methodId = (int)($op['method_id'] ?? 0);
                    foreach (($op['probe_ids'] ?? []) as $originalProbeId) {
                        $probeId = (int)($probeMap[(string)$originalProbeId] ?? $originalProbeId);
                        $this->assertDraftProbeBelongsToDeal($probeId, $dealId);
                        $rows = $this->DB->Query("SELECT id FROM ulab_gost_to_probe WHERE material_to_request_id = {$probeId} AND new_method_id = {$methodId}");
                        while ($row = $rows->Fetch()) {
                            $gtpId = (int)$row['id'];
                            $current = $this->assertDraftMethodEditable($gtpId, $dealId);
                            $affectedMethodIds[] = (int)$current['new_method_id'];
                            $result = $this->deleteProbeMethod($tzId, $gtpId, false);
                            if (empty($result['success'])) throw new RuntimeException($result['error'] ?? 'Не удалось удалить методику.');
                        }
                    }
                } elseif ($type === 'delete_method_row') {
                    $originalGtpId = (string)($op['gtp_id'] ?? '');
                    $gtpId = (int)($gtpMap[$originalGtpId] ?? $originalGtpId);
                    $current = $this->assertDraftMethodEditable($gtpId, $dealId);
                    $affectedMethodIds[] = (int)$current['new_method_id'];
                    $result = $this->deleteProbeMethod($tzId, $gtpId, false);
                    if (empty($result['success'])) throw new RuntimeException($result['error'] ?? 'Не удалось удалить методику.');
                } elseif ($type === 'delete_probes') {
                    foreach (($op['probe_ids'] ?? []) as $originalProbeId) {
                        $probeId = (int)($probeMap[(string)$originalProbeId] ?? $originalProbeId);
                        $this->assertDraftProbeBelongsToDeal($probeId, $dealId);
                        $result = $this->deleteProbe($dealId, $probeId);
                        if (empty($result['success'])) throw new RuntimeException($result['error'] ?? 'Не удалось удалить пробу.');
                    }
                } elseif ($type === 'update_method') {
                    $originalGtpId = (string)($op['gtp_id'] ?? '');
                    $gtpId = (int)($gtpMap[$originalGtpId] ?? $originalGtpId);
                    $field = (string)($op['field'] ?? '');
                    // Цену можно менять даже при наличии результатов испытаний — проверку результатов пропускаем.
                    $current = $this->assertDraftMethodEditable($gtpId, $dealId, $field !== 'price');
                    $value = $op['value'] ?? null;
                    if ($field === 'method') {
                        $newMethodId = (int)$value;
                        if ($newMethodId <= 0 || empty($this->DB->Query("SELECT id FROM ulab_methods WHERE id = {$newMethodId} LIMIT 1")->Fetch())) {
                            throw new RuntimeException('Выбрана неизвестная методика.');
                        }
                        $oldEffectiveMethodId = (int)($current['new_method_id'] ?? 0) > 0
                            ? (int)$current['new_method_id'] : (int)($current['method_id'] ?? 0);
                        $affectedMethodIds[] = $oldEffectiveMethodId;
                        $affectedMethodIds[] = $newMethodId;
                        $data = ['new_method_id' => $newMethodId, 'method_id' => $newMethodId];
                    } elseif ($field === 'assigned') {
                        $data = ['assigned_id' => $this->normalizeAssignedIds($value)];
                    } elseif ($field === 'price') {
                        $data = ['price' => (float)$value];
                    } elseif ($field === 'tu') {
                        $data = ['tech_condition_id' => (int)$value, 'conditions_id' => (int)$value];
                    } else {
                        throw new RuntimeException('Неизвестное поле редактирования методики.');
                    }
                    // Подтверждение руководителей обрабатывается отдельно (автоматически при сохранении).
                    $result = $this->updateProbeGost($tzId, $gtpId, $data, false);
                    if (empty($result['success'])) throw new RuntimeException($result['error'] ?? 'Не удалось изменить методику.');
                } elseif ($type === 'edit_probe' || $type === 'update_probe') {
                    $originalProbeId = (string)($op['probe_id'] ?? '');
                    $probeId = (int)($probeMap[$originalProbeId] ?? $originalProbeId);
                    $this->assertDraftProbeBelongsToDeal($probeId, $dealId);
                    $fields = $op['fields'] ?? [];
                    $data = [];
                    foreach (['name_for_protocol', 'group', 'quarry_id'] as $key) if (array_key_exists($key, $fields)) $data[$key] = ($key === 'name_for_protocol') ? (string)$fields[$key] : (int)$fields[$key];
                    if (array_key_exists('is_only_name_for_protocol', $fields)) $data['is_only_name_for_protocol'] = (int)(!!$fields['is_only_name_for_protocol']);
                    if ($data) $this->updateProbeInfo($probeId, $data);
                } elseif ($type === 'edit_material') {
                    $oldMaterialId = (int)($op['old_material_id'] ?? 0);
                    $newMaterialId = (int)($op['new_material_id'] ?? 0);
                    if ($oldMaterialId <= 0 || $newMaterialId <= 0 || empty($this->DB->Query("SELECT ID FROM MATERIALS WHERE ID = {$newMaterialId} LIMIT 1")->Fetch())) throw new RuntimeException('Объект испытаний не найден.');
                    $this->updateMaterialTz($dealId, $oldMaterialId, $newMaterialId);
                } elseif ($type === 'edit_group') {
                    $fields = $op['fields'] ?? [];
                    foreach (($op['probe_ids'] ?? []) as $originalProbeId) {
                        $probeId = (int)($probeMap[(string)$originalProbeId] ?? $originalProbeId);
                        $this->assertDraftProbeBelongsToDeal($probeId, $dealId);
                        $data = [];
                        foreach (['name_for_protocol', 'quarry_id'] as $key) if (array_key_exists($key, $fields)) $data[$key] = ($key === 'name_for_protocol') ? (string)$fields[$key] : (int)$fields[$key];
                        if (array_key_exists('is_only_name_for_protocol', $fields)) $data['is_only_name_for_protocol'] = (int)(!!$fields['is_only_name_for_protocol']);
                        if ($data) $this->updateProbeInfo($probeId, $data);
                        foreach (($op['assigned_by_method'] ?? []) as $methodId => $assignedIds) {
                            $methodId = (int)$methodId;
                            $rows = $this->DB->Query("SELECT id FROM ulab_gost_to_probe WHERE material_to_request_id = {$probeId} AND new_method_id = {$methodId}");
                            while ($gtp = $rows->Fetch()) {
                                $result = $this->updateProbeGost($tzId, (int)$gtp['id'], ['assigned_id' => $assignedIds], false);
                                if (empty($result['success'])) throw new RuntimeException($result['error'] ?? 'Не удалось изменить исполнителей.');
                            }
                        }
                    }
                } elseif ($type === 'group_type') {
                    $this->updateGroupType(['tz_id' => $tzId, 'group_type' => max(1, min(5, (int)($op['value'] ?? 1)))]);
                } else {
                    throw new RuntimeException('Неизвестная операция черновика: ' . $type);
                }
            }

            $affectedMethodIds = array_values(array_unique(array_filter(array_map('intval', $affectedMethodIds))));
            // Повторно отправляем только тех новых руководителей, которых пользователь
            // отметил в предварительном окне. Существующие подтверждения не сбрасываем
            // скрыто — это исключает отправку руководителям, снятым пользователем с галочки.
            $this->insertSelectedDraftLeaders($tzId, $selectedLeaders);
            $this->resetSelectedDraftLeaders($tzId, $selectedLeaders);
            $this->updatePrice($dealId);
            $this->updateMaterialInDeal($dealId);
            $this->updateAssigned($dealId);
            $this->DB->Query('COMMIT');
            $transactionStarted = false;
            return ['success' => true];
        } catch (Throwable $e) {
            if ($transactionStarted) $this->DB->Query('ROLLBACK');
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function replaceMethodForProbe($probeId, $oldMethodId, $newMethodData)
    {
        $probeId = (int) $probeId;
        $oldMethodId = (int) $oldMethodId;
        $newMethodId = (int) $newMethodData['id'];

        // Получаем все записи с этой пробой и старой методикой
        $ugtpRes = $this->DB->Query(
            "SELECT * FROM ulab_gost_to_probe WHERE material_to_request_id = {$probeId} AND new_method_id = {$oldMethodId}"
        );

        $updated = false;
        $dealId = null;

        while ($ugtp = $ugtpRes->Fetch()) {
            // Проверка: есть ли результаты испытаний
            $trial = $this->DB->Query(
                "SELECT utr.actual_value, ugtp.measuring_sheet
             FROM ulab_gost_to_probe ugtp
             LEFT JOIN ulab_trial_results utr ON utr.gost_to_probe_id = ugtp.id
             WHERE ugtp.id = {$ugtp['id']}"
            )->Fetch();

            $hasResults = false;
            if (!empty($trial)) {
                $actualValue = json_decode($trial['actual_value'], true);
                $sheet = json_decode($trial['measuring_sheet'], true);
                if (!empty($trial['actual_value']) || !empty($trial['measuring_sheet']) || !empty($actualValue) || !empty($sheet)) {
                    $hasResults = true;
                }
            }

            // Если есть результаты испытаний — пропускаем эту запись
            if ($hasResults) {
                continue;
            }

            // Получаем dealId только один раз (он одинаковый для всех записей этой пробы)
            if ($dealId === null) {
                $umtr = $this->DB->Query("SELECT deal_id FROM ulab_material_to_request WHERE id = {$probeId}")->Fetch();
                $dealId = $umtr['deal_id'] ?? null;
            }

            // Если новая методика совпадает со старой — обновить параметры
            if ($newMethodId === $oldMethodId) {
                $updateData = [
                    'conditions_id'         => $newMethodData['tech_condition_id'] ?? null,
                    'tech_condition_id'     => $newMethodData['tech_condition_id'] ?? null,
                    'price'                 => $newMethodData['price'] ?? null,
                    'assigned_id'           => $this->serializeAssignedIds($newMethodData['assigned_id'] ?? null),
                ];

                $this->DB->Update('ulab_gost_to_probe', $updateData, "where id = {$ugtp['id']}");
                $updated = true;
                continue;
            }

            // Если новая методика отличается — заменить method_id, new_method_id и параметры
            $updateData = [
                'method_id'             => $newMethodId,
                'new_method_id'         => $newMethodId,
                'conditions_id'         => $newMethodData['tech_condition_id'] ?? null,
                'tech_condition_id'     => $newMethodData['tech_condition_id'] ?? null,
                'price'                 => $newMethodData['price'] ?? null,
                'assigned_id'           => $this->serializeAssignedIds($newMethodData['assigned_id'] ?? null),
            ];

            $this->DB->Update('ulab_gost_to_probe', $updateData, "where id = {$ugtp['id']}");
            $updated = true;
        }

        // Если были изменения — обновляем цену
        if ($updated && $dealId) {
            $this->updatePrice($dealId);
        }
    }

    public function replaceMethodListNew($probeId, $oldMethodId, $newMethodData)
    {
        $newMethodData['assigned_id'] = $this->serializeAssignedIds($newMethodData['assigned_id'] ?? null);

        $ugtpResponse = $this->DB->Query("SELECT * FROM ulab_gost_to_probe WHERE material_to_request_id = '{$probeId}' AND method_id = {$oldMethodId}");

        while ($value = $ugtpResponse->Fetch()) {
            $this->DB->Query(
                "
                            UPDATE ulab_gost_to_probe 
                            SET method_id = '{$newMethodData['id']}'
                            , new_method_id = '{$newMethodData['id']}'
                            , conditions_id = '{$newMethodData['tech_condition_id']}'
                            , tech_condition_id = '{$newMethodData['tech_condition_id']}'
                            , price = '{$newMethodData['price']}'
                            , assigned_id = '{$newMethodData['assigned_id']}'
                            WHERE id = '{$value['id']}'
                            ");
        }
    }

    /**
     * Удаляет методику у переданной пробы.
     *
     * @param int $probeId ID пробы (material_to_request_id)
     * @param int $methodId ID методики (new_method_id)
     */
    public function deleteMethodsFromProbe($probeId, $methodId)
    {
        $probeId = (int)$probeId;
        $methodId = (int)$methodId;

        // Получаем все записи с этой пробой и методикой
        $sql = $this->DB->Query(
            "SELECT id FROM ulab_gost_to_probe WHERE material_to_request_id = {$probeId} AND new_method_id = {$methodId}"
        );

        $idsToDelete = [];

        while ($row = $sql->Fetch()) {
            // Проверяем, есть ли результаты испытаний
            $trial = $this->DB->Query(
                "SELECT utr.actual_value, ugtp.measuring_sheet
                 FROM ulab_gost_to_probe ugtp
                 LEFT JOIN ulab_trial_results utr ON utr.gost_to_probe_id = ugtp.id
                 WHERE ugtp.id = {$row['id']}"
            )->Fetch();

            $hasResults = false;
            if (!empty($trial)) {
                $actualValue = json_decode($trial['actual_value'], true);
                $sheet = json_decode($trial['measuring_sheet'], true);
                if (!empty($trial['actual_value']) || (!empty($trial['measuring_sheet']) && $trial['measuring_sheet'] != 0) || !empty($actualValue) || !empty($sheet)) {
                    $hasResults = true;
                }
            }

            // Невозможно удалить методику: по ней уже внесены результаты испытаний
            if ($hasResults) {
                return;
            }

            $idsToDelete[] = $row['id'];
        }

        // Нет методик для удаления или все имеют результаты испытаний
        if (empty($idsToDelete)) {
            return;
        }

        // Удаляем найденные методики
        $idsStr = implode(',', $idsToDelete);
        $this->DB->Query("DELETE FROM ulab_gost_to_probe WHERE id IN ({$idsStr})");

        // Обновляем цену у заявки
        $umtr = $this->DB->Query("SELECT deal_id FROM ulab_material_to_request WHERE id = {$probeId}")->Fetch();

        if (!empty($umtr['deal_id'])) {
            $this->updatePrice($umtr['deal_id']);
        }
    }

    /**
     * Обновляет поле sent_out_lims, сигнализирующее о том, что подтверждение было отправлено вне ЛИМС
     *
     * @param int $dealId
     * @param array $tzData
     * @return void
     */
    public function updateSentOutLims(int $dealId, array $tzData)
    {
        $sentOutLims = isset($tzData['sent_out_lims']) ? 1 : 0;

        // Обновляем поле sent_out_lims в таблице ba_tz для соответствующего ID_Z
        $sql = "UPDATE `ba_tz` SET `sent_out_lims` = {$sentOutLims} WHERE `ID_Z` = {$dealId}";
        $this->DB->Query($sql);
    }

    public function deleteMassiveProbes($data)
    {
        $dealId = $this->DB->Query("SELECT deal_id FROM ulab_material_to_request WHERE id = '{$data[0]}'")->Fetch()['deal_id'];
        $currentDeal = $this->DB->Query("SELECT * FROM ba_tz WHERE ID_Z = '{$dealId}'")->Fetch();

        $price = 0;

        foreach ($data as $key => $value) {
            $currentUmtr = $this->DB->Query("SELECT * FROM ulab_material_to_request WHERE id = '{$value}'")->Fetch();

            $currentUmtrPrice = $this->DB->Query(
                "
                SELECT SUM(price) as 'price'
                FROM ulab_gost_to_probe
                WHERE material_to_request_id = '{$value}'  
                "
            )->Fetch()['price'];
            $price += $currentUmtrPrice;

            $this->DB->Query("DELETE FROM ulab_gost_to_probe WHERE material_to_request_id = '{$currentUmtr['id']}'");

            $this->DB->Query("DELETE FROM ulab_material_to_request WHERE id = '{$currentUmtr['id']}'");
        }

        $newDealPrice = $currentDeal['PRICE'] - $price;

        $this->DB->Query("UPDATE ba_tz SET PRICE = {$newDealPrice} WHERE ID_Z = '{$dealId}'");

        $sortedUmtr = $this->DB->Query("SELECT * FROM ulab_material_to_request WHERE deal_id = '{$dealId}' ORDER BY material_number, probe_number");

        $currentIndex = 0;

        while ($row = $sortedUmtr->Fetch()) {
            $this->DB->Query("UPDATE ulab_material_to_request SET probe_number = '{$currentIndex}' WHERE id = '{$row['id']}'");

            $currentIndex++;
        }
    }

    public function deleteCanceledLab($tzId, $leaderId)
    {
        $this->DB->Query("DELETE FROM CHECK_TZ WHERE tz_id = '{$tzId}' AND leader = '{$leaderId}'");
    }

    public function checkSendedDogovor($dogovorId)
    {
        $response = $this->DB->Query("SELECT id FROM dogovor_documents WHERE dogovor_id = '{$dogovorId}' AND type_id = 3 AND is_scan = 0")->Fetch()['id'];

        if($response) {
            return true;
        }else {
            return false;
        }
    }

    public function importProbesFromExcel($data)
    {
        $reader = new Xlsx();

        $uploadDir = "/home/bitrix/www/ulab/upload/excelprobes/" . basename($_FILES['file']['name']);

        move_uploaded_file($_FILES['file']['tmp_name'], $uploadDir);

        $file = $uploadDir;

        $spreadsheet = $reader->load($file);
        $worksheet = $spreadsheet->setActiveSheetIndex(0);

        $infoByTableReviews = $worksheet->rangeToArray("{$data['from']}:{$data['to']}", null, true, false, false);

        $dataArray = [];

        foreach ($infoByTableReviews as $method) {
            $currentString = $data['formatCipher'];

            for($i = 1; $i <= 8; $i++) {
                if(stripos($currentString, "{{$i}}") || stripos($currentString, "{{$i}}") == 0) {
                    $currentString = str_replace("{{$i}}", $method[$i - 1], $currentString);
                }
            }

            $dataArray[] = $currentString;
        }



        foreach ($data['ugtpId'] as $key => $value) {
            $this->DB->Query("UPDATE ulab_material_to_request SET name_for_protocol = '{$dataArray[$key]}' WHERE id = '{$value}'");
        }

        unlink($uploadDir);
    }

    public function getTzInformationDataByDealId($dealId)
    {
        $response = $this->DB->Query(
            "
            SELECT tests_for, is_indicate_compliance, compliance, presented_as, protocol_given, add_info, req_inf
            , probes_to_ic, additional_services, location, tu_sto
            FROM ba_tz 
            WHERE ID_Z = '{$dealId}'  
            "
        )->Fetch();

        $addInfoArray = json_decode((string)($response['add_info'] ?? ''), true);
        $addInfoArray = is_array($addInfoArray) ? $addInfoArray : [];
        $addInfoResultArray = [];

        $addInfoArray = is_array($addInfoArray) ? $addInfoArray : [];

        if (in_array('passport', $addInfoArray, true)) {
            $addInfoResultArray[] = 'особые сведения о физических, химических характеристиках продукции (состав, направления формования и т.д.)';
        }

        if (in_array('tu', $addInfoArray, true)) {
            $addInfoResultArray[] = 'ТУ на производство продукции';
        }

        if (in_array('consist', $addInfoArray, true)) {
            $addInfoResultArray[] = 'документ о качестве продукции';
        }

        if ($response['req_inf']) {
            $addInfoResultArray[] = 'иное: ' . $response['req_inf'];
        }

        $addInfoResult = implode(', ', $addInfoResultArray);

        $testsFor = '';
        if($response['tests_for'] == 'own' || empty($response['tests_for'])) {
            $testsFor = 'для собственных нужд';
        }else if($response['tests_for'] == 'certification') {
            $testsFor = 'для сертификации';
        }else if($response['tests_for'] == 'declaration') {
            $testsFor = 'для декларации';
        }else if($response['tests_for'] == 'forensic') {
            $testsFor = 'для проведения судебной экспертизы';
        }else {
            $testsFor = '-';
        }

        $norm = 'нет';
        if(strval($response['is_indicate_compliance']) == '0') {
            $norm = 'нет';
        }else if ($response['is_indicate_compliance'] == 1) {
            $norm = 'ГОСТ ТУ: ' . ($response['compliance'] ?? '-');
        }else if ($response['is_indicate_compliance'] == 2) {
            $norm = 'ТУ СТО: ' . ($response['tu_sto'] ?? '-');
        }
        $presented_as = '';
        if($response['presented_as'] == 'protocol' || empty($response['presented_as'])) {
            $presented_as = 'ПИ с ЭЦП';
        } elseif($response['presented_as'] == 'no') {
            $presented_as = 'Без выдачи протокола';
        } else {
            $presented_as = 'ПИ на бумажном носителе';
        }
        $result =
            [
                'tests_for' => $testsFor,
                'is_indicate_compliance' => $norm,
                'presented_as' => $presented_as,
                'protocol_given' => $response['protocol_given'] == 'fact' || empty($response['protocol_given']) ? 'по факту завершения испытаний в лаборатории (поэтапно)' : 'по окончанию всего комплекса испытаний (КПИ)',
                'add_info' => $addInfoResult,
                'probes_to_ic' => $response['probes_to_ic'] ? $response['probes_to_ic'] : '-',
                'additional_services' => $response['additional_services'] ? $response['additional_services'] : '-',
                'location' => $response['location'] ? $response['location'] : '-',
            ];

        return $result;
    }

    public function addNdToProbeMethod(int $tzId, int $gtpId, int $ndId): array
    {
        if ($tzId <= 0 || $gtpId <= 0 || $ndId <= 0) {
            return ['success' => false, 'error' => 'Некорректные параметры'];
        }

        $dealId = (int)$this->getDealIdByTzId($tzId);

        // проверяем, что строка gtp относится к этому deal/ТЗ
        $exists = $this->DB->Query("
        SELECT gtp.id
        FROM ulab_gost_to_probe gtp
        INNER JOIN ulab_material_to_request mtr ON mtr.id = gtp.material_to_request_id
        WHERE gtp.id = {$gtpId} AND mtr.deal_id = {$dealId}
        LIMIT 1
    ")->Fetch();

        if (empty($exists)) {
            return ['success' => false, 'error' => 'Строка испытания не найдена'];
        }

        // важно: сделайте UNIQUE(gtp_id, tech_condition_id), тогда можно IGNORE
        $this->DB->Query("
        INSERT INTO ulab_gost_to_probe_nd (gtp_id, tech_condition_id) VALUES ({$gtpId}, {$ndId})
    ");

        return ['success' => true];
    }

    public function removeNdFromProbeMethod(int $tzId, int $gtpId, int $ndId): array
    {
        if ($tzId <= 0 || $gtpId <= 0 || $ndId <= 0) {
            return ['success' => false, 'error' => 'Некорректные параметры'];
        }

        $dealId = (int)$this->getDealIdByTzId($tzId);

        $exists = $this->DB->Query("
        SELECT gtp.id
        FROM ulab_gost_to_probe gtp
        INNER JOIN ulab_material_to_request mtr ON mtr.id = gtp.material_to_request_id
        WHERE gtp.id = {$gtpId} AND mtr.deal_id = {$dealId}
        LIMIT 1
    ")->Fetch();

        if (empty($exists)) {
            return ['success' => false, 'error' => 'Строка испытания не найдена'];
        }

        $this->DB->Query("
        DELETE FROM ulab_gost_to_probe_nd
        WHERE gtp_id = {$gtpId} AND tech_condition_id = {$ndId}
        LIMIT 1
    ");

        return ['success' => true];
    }
}