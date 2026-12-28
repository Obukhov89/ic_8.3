<?php

/**
 * Модель для работы с Пробами
 * Class Probe
 */
class Probe extends Model
{
    /** Cached ID of the lab assigned directly to user 156. */
    private ?array $readinessExcludedLabIdsForUser156 = null;

    /**
     * User 156 must not mark readiness for his own assigned lab (ОПП), but
     * other labs must remain available. Do not exclude every lab whose HEAD_ID
     * happens to be 156: that can also hide unrelated labs such as ЛФМИ.
     *
     * The exclusion applies only while user 156 is viewing the readiness list.
     */
    private function getReadinessExcludedLabIdsForUser156(?int $currentUserId = null): array
    {
        if ($currentUserId === null) {
            $currentUserId = (int)($_SESSION['SESS_AUTH']['USER_ID'] ?? 0);
        }

        if ($currentUserId !== 156) {
            return [];
        }

        if ($this->readinessExcludedLabIdsForUser156 !== null) {
            return $this->readinessExcludedLabIdsForUser156;
        }

        // Use the application's existing user -> lab mapping instead of
        // excluding every row sharing HEAD_ID=156.
        $labModel = new Lab();
        $labInfo = $labModel->getLabByUserId(156);
        $labId = (int)($labInfo['ID'] ?? 0);
        $ids = $labId > 0 ? [$labId => true] : [];

        $this->readinessExcludedLabIdsForUser156 = $ids;
        return $ids;
    }

    /**
     * Synthetic readiness row for methodologies assigned directly to user 277.
     * Lab ID 100 is already the dedicated user-277 slot in lab-duration logic;
     * do not translate these methods through the generic method->lab mapping,
     * which incorrectly resolves them to ОПП (headed by user 156).
     */
    private function getUser277ReadinessLab(int $umtrId): array
    {
        $user = new User();
        $user277 = $user->getUserData(277);
        $shortName = trim((string)($user277['short_name'] ?? ''));
        if ($shortName === '') {
            $shortName = 'Пользователь 277';
        }

        $sent = $this->DB->Query(
            "SELECT DATE_FORMAT(MAX(date_send), '%d.%m.%Y %H:%i') AS date_send
             FROM sended_probes
             WHERE probe_id = " . (int)$umtrId . " AND lab_id = 100"
        )->Fetch();

        return [
            'ID' => 100,
            'short_name' => $shortName,
            'date_send' => $sent['date_send'] ?? '',
        ];
    }
    /**
     * @param $probeId
     * @param $action
     */
    public function addHistory($probeId, $action)
    {
        $data = [
            'user_id' => $_SESSION['SESS_AUTH']['USER_ID'],
            'probe_id' => $probeId,
            'date' => date('Y-m-d H:i:s'),
            'action' => $action,
        ];

        $sqlData = $this->prepearTableData('ulab_probe_history', $data);

        $this->DB->Insert('ulab_probe_history', $sqlData);
    }


    /**
     * @param $probeId
     * @return array
     */
    public function getHistory($probeId)
    {
        $userModel = new User();

        $sql = $this->DB->Query("select * from ulab_probe_history where probe_id = {$probeId} order by id asc");

        $result = [];

        while ($row = $sql->Fetch()) {
            $user = $userModel->getUserData($row['user_id']);
            $row['short_name'] =  $user['short_name'];
            $row['date'] = date('d.m.Y H:i:s', strtotime($row['date']));

            $result[] = $row;
        }

        return $result;
    }


    /**
     * редактирует данные пробы
     * @param $id
     * @param $data
     */
    public function edit($id, $data)
    {
        $sqlData = $this->prepearTableData('ulab_material_to_request', $data);

        $this->DB->Update('ulab_material_to_request', $sqlData, "where id = {$id}");
    }


    /**
     * получить одну пробу по ид
     * @param $id
     * @return array|false
     */
    public function get($id)
    {
        return $this->DB->Query("select * from ulab_material_to_request where id = {$id}")->Fetch();
    }


    /**
     * копирует информацию из пробы в пробу
     * @param $probeId
     * @param $sourceProbeId
     */
    public function copyProbeInfo($probeId, $sourceProbeId)
    {
        $sourceProbe = $this->get($sourceProbeId);

        $data = [
            'cipher' => $this->quoteStr($sourceProbe['cipher']),
            'name_for_protocol' => $this->quoteStr($sourceProbe['name_for_protocol']),
            'place' => $this->quoteStr($sourceProbe['place']),
            'date_probe' => $this->quoteStr($sourceProbe['date_probe']),
            'quarry_id' => $sourceProbe['quarry_id'],
        ];

        $this->DB->Update('ulab_material_to_request', $data, "where id = {$probeId}");
    }


    /**
     * получает список проб в акте
     * @param $dealId
     * @return array
     */
    public function getProbeInAct($dealId)
    {
        $sql = $this->DB->Query("select * from ulab_material_to_request where deal_id = {$dealId} and `in_act` = 1");

        $result = [];

        while ($row = $sql->Fetch()) {
            $result[] = $row;
        }

        return $result;
    }

    public function getProbeInAct2($dealId)
    {
        $requirement = new Requirement();
        $sql = $this->DB->Query("select * from ulab_material_to_request where deal_id = {$dealId} and `cipher` = ''");
        $actBase = $requirement->getActBase($dealId);
        $result = [];

        while ($row = $sql->Fetch()) {
            $row['cipher'] = $actBase['ACT_NUM'] . '.' . ($row['probe_number'] + 2) . '/26';
            $result[] = $row;
        }

        return $result;
    }

    public function getCipherAndDateInActGrouped(int $dealId): array
    {
        $sql = $this->DB->Query("
        SELECT cipher, date_probe_ic, protocol_id
        FROM ulab_material_to_request
        WHERE deal_id = " . (int)$dealId . "
          AND cipher <> ''
          AND date_probe_ic IS NOT NULL
          AND date_probe_ic <> '0000-00-00'
        ORDER BY date_probe_ic ASC
    ");

        $groups = [];

        while ($row = $sql->Fetch()) {
            $date   = $row['date_probe_ic'];
            $cipher = trim((string)$row['cipher']);

            // Разбираем шифр: префикс (1224), номер после точки (14), суффикс (/26)
            $prefix = $cipher;
            $n      = 0;
            $suffix = '';
            if (preg_match('~^\s*(\d+)\.(\d+)\s*(/.*)?$~u', $cipher, $m)) {
                $prefix = $m[1];
                $n      = (int)$m[2];
                $suffix = $m[3] ?? '';
            }

            // Группируем по дате и по "серии" (префикс + суффикс), чтобы не смешивать разные заявки
            $seriesKey = $prefix . '|' . $suffix;

            $groups[$date][$seriesKey][] = [
                'cipher'      => $cipher,
                'n'           => $n,
                'protocol_id' => $row['protocol_id'],
            ];
        }

        $result = [];

        foreach ($groups as $date => $series) {
            foreach ($series as $items) {
                usort($items, fn($a, $b) => $a['n'] <=> $b['n']);

                // Разбиваем на непрерывные отрезки: 1,2,3 | 5,6 | 9
                $segments = [];
                $current  = [$items[0]];

                for ($i = 1, $c = count($items); $i < $c; $i++) {
                    if ($items[$i]['n'] === $items[$i - 1]['n'] + 1) {
                        $current[] = $items[$i];
                    } else {
                        $segments[] = $current;
                        $current    = [$items[$i]];
                    }
                }
                $segments[] = $current;

                $parts = [];
                foreach ($segments as $seg) {
                    $from = $seg[0]['cipher'];
                    $to   = $seg[count($seg) - 1]['cipher'];
                    $parts[] = ($from === $to) ? $from : ($from . '-' . $to);
                }

                $result[] = [
                    'date_probe_ic' => $date,
                    'protocol_id'   => $items[0]['protocol_id'],
                    'cipher'        => implode(', ', $parts),
                ];
            }
        }

        return $result;
    }

    public function saveActProbeChanges(int $dealId, array $rows, string $dateProbeIc = ''): int
    {
        $updated = 0;

        // простая валидация YYYY-MM-DD
        if ($dateProbeIc !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateProbeIc)) {
            $dateProbeIc = '';
        }

        foreach ($rows as $umtrId => $fields) {
            $umtrId = (int)$umtrId;
            if ($umtrId <= 0) continue;

            $upd = [];

            $cipherAssigned = (int)($fields['cipher_assigned'] ?? 0);

            if ($cipherAssigned === 1) {
                $cipher = trim((string)($fields['cipher'] ?? ''));
                if ($cipher !== '') {
                    $upd['cipher'] = "'" . $cipher . "'";
                    $upd['in_act'] = 1;

                    // ключевое: фиксируем дату поступления для этих проб
                    if ($dateProbeIc !== '') {
                        $upd['date_probe_ic'] = "'" . $dateProbeIc . "'";
                    }
                }
                $this->addHistory($umtrId, "Пробу принял");
            }

            // остальной ваш код: date_probe/place/quarry_id/update_date ...
            if (array_key_exists('date_probe', $fields)) {
                $dateProbe = trim((string)$fields['date_probe']);
                $upd['date_probe'] = ($dateProbe === '') ? "NULL" : "'" . $dateProbe . "'";
            }

            $upd['update_date'] = "'" . date('Y-m-d H:i:s') . "'";

            if (array_key_exists('place', $fields)) {
                $place = trim((string)$fields['place']);
                $upd['place'] = ($place === '') ? "NULL" : "'" . $place . "'";
            }

            if (array_key_exists('quarry_id', $fields)) {
                $quarryId = (int)($fields['quarry_id'] ?? 0);
                $upd['quarry_id'] = ($quarryId > 0) ? $quarryId : "NULL";
            }

            if (array_key_exists('selection_type', $fields)) {
                $upd['selection_type'] = ((int)$fields['selection_type'] === 1) ? 1 : 0;
            }

            if (empty($upd)) continue;

            $this->DB->Update("ulab_material_to_request", $upd, "WHERE id = {$umtrId} AND deal_id = {$dealId}");
            $updated++;
        }

        return $updated;
    }

    /**
     * Методики, которые по действующим правилам относятся к пользователю 277.
     * Список синхронизирован со специальными выборками в Request::probeInLab().
     *
     * @return int[]
     */
    private function getUser277MethodIds(): array
    {
        return [
            2762, 2366, 1222, 1221, 1223, 1224, 2367, 1409, 1406, 1408,
            2538, 1527, 3260, 3019, 324, 2673, 2923, 3202, 1897, 3258,
            3259, 1961, 1962, 703, 858, 856, 2255, 855, 854, 1912, 3203,
            857, 2477, 1604, 1535, 1538, 3145, 1665,
        ];
    }

    /**
     * Определяет, относится ли методика к специальной очереди пользователя 277.
     * В старых выборках использовался method_id, в новых — new_method_id,
     * поэтому поддерживаем оба поля до завершения миграции старых данных.
     */
    private function isUser277Method(array $row, array $user277MethodIds): bool
    {
        $methodId = (int)($row['method_id'] ?? 0);
        $newMethodId = (int)($row['new_method_id'] ?? 0);
        $assignedId = (int)($row['assigned_id'] ?? 0);

        return $assignedId === 277
            || isset($user277MethodIds[$newMethodId])
            || isset($user277MethodIds[$methodId]);
    }

    /**
     * Руководители, которым по ТЗ пробы реально отправлено ТЗ на согласование (CHECK_TZ).
     * Это тот же набор, что виден в форме ТЗ: у руководителя без записи в CHECK_TZ
     * в ТЗ стоит прочерк («ТЗ не отправлено»), т.е. по его методикам проба к нему
     * не относится (например, методики «не для испытаний» вроде «Отбор проб»).
     *
     * null — для ТЗ вообще нет записей CHECK_TZ (ТЗ не отправлялось / старые данные):
     * в этом случае фильтрацию не применяем, чтобы не потерять прежнее поведение.
     *
     * @param int $umtrId
     * @return int[]|null
     */
    private function getTzCheckLeaderIdsByProbe(int $umtrId): ?array
    {
        $sql = $this->DB->Query(
            "SELECT DISTINCT ct.leader
             FROM ulab_material_to_request umtr
             INNER JOIN ba_tz bt ON bt.ID_Z = umtr.deal_id
             INNER JOIN CHECK_TZ ct ON ct.tz_id = bt.ID
             WHERE umtr.id = {$umtrId}
               AND ct.leader IS NOT NULL AND ct.leader <> ''"
        );

        $leaders = [];
        while ($row = $sql->Fetch()) {
            $leaders[(int)$row['leader']] = true;
        }

        return empty($leaders) ? null : $leaders;
    }

    /**
     * Возвращает лаборатории, относящиеся к обычным методикам пробы.
     * Методики, ответственные за которые закреплены за пользователем 277,
     * не должны добавлять лабораторию только из-за общей таблицы соответствий
     * method -> lab: для них отдельным согласующим является пользователь 277.
     *
     * null означает, что для пробы вообще нет данных о методиках и нужно
     * оставить прежний результат Material::getLabsForProbeWithCheckTz().
     * Пустой массив означает, что методики найдены, но все относятся к 277.
     *
     * @param int $umtrId
     * @return int[]|null
     */
    public function getResponsibleLabIdsByProbe(int $umtrId): ?array
    {
        $umtrId = (int)$umtrId;
        if ($umtrId <= 0) {
            return null;
        }

        $sql = $this->DB->Query(
            "SELECT DISTINCT method_id, new_method_id, assigned_id
             FROM ulab_gost_to_probe
             WHERE material_to_request_id = {$umtrId}"
        );

        $methodModel = new Methods();
        $user277MethodIds = array_fill_keys($this->getUser277MethodIds(), true);
        $normalLabIds = [];
        $user277LabIds = [];
        $foundMethods = false;
        $foundNormalMethod = false;
        $foundNormalMethodMapping = false;

        while ($row = $sql->Fetch()) {
            $foundMethods = true;
            $methodId = (int)($row['method_id'] ?? 0);
            $newMethodId = (int)($row['new_method_id'] ?? 0);
            $methodForLab = $newMethodId > 0 ? $newMethodId : $methodId;
            if ($methodForLab <= 0) {
                continue;
            }

            $labs = $methodModel->getLab($methodForLab);
            $isUser277Method = $this->isUser277Method($row, $user277MethodIds);

            if ($isUser277Method) {
                // Методика относится к специальной очереди пользователя 277,
                // поэтому сохраняем отдельную кнопку Коптеловой.
                $user277LabIds[100] = 100;

                // Но это НЕ отменяет фактическую лабораторную привязку метода.
                // Например, method_id=2366 связан с lab_id=3 (ЛФМИ).
                // Раньше мы делали continue до добавления этой лаборатории,
                // поэтому кнопка «Отметить готовность ЛФМИ» пропадала.
                // Лаборатория пользователя 156 (ОПП) фильтруется ниже отдельно.
                foreach ($labs as $labId) {
                    $labId = (int)$labId;
                    if ($labId > 0) {
                        $normalLabIds[$labId] = $labId;
                        $foundNormalMethodMapping = true;
                    }
                }
                continue;
            }

            $foundNormalMethod = true;
            if (!empty($labs)) {
                $foundNormalMethodMapping = true;
            }

            foreach ($labs as $labId) {
                $labId = (int)$labId;
                if ($labId > 0) {
                    $normalLabIds[$labId] = $labId;
                }
            }
        }

        if (!$foundMethods) {
            return null;
        }

        // Собираем лаборатории обычных методик плюс отдельный слот 277,
        // если в пробе есть методики, закреплённые за этим пользователем.
        // Общие lab->method-сопоставления для методик 277 не используем.
        if (!$foundNormalMethodMapping && empty($normalLabIds) && empty($user277LabIds)) {
            // Если методики есть, но определить лаборатории не удалось,
            // пусть вызывающий код применит прежний helper как fallback.
            return null;
        }

        // Лаборатория участвует в готовности только если её руководителю отправлено
        // ТЗ (есть в CHECK_TZ) — как в форме ТЗ и в Material::getLabsForProbeWithCheckTz.
        // Иначе методика без согласующего (в ТЗ прочерк) давала бы кнопку готовности.
        $tzLeaders = $this->getTzCheckLeaderIdsByProbe($umtrId);
        if ($tzLeaders !== null && !empty($normalLabIds)) {
            $idsSql = implode(',', array_map('intval', $normalLabIds));
            $headByLab = [];
            $headSql = $this->DB->Query("SELECT ID, HEAD_ID FROM ba_laba WHERE ID IN ({$idsSql})");
            while ($headRow = $headSql->Fetch()) {
                $headByLab[(int)$headRow['ID']] = (int)$headRow['HEAD_ID'];
            }
            foreach ($normalLabIds as $labKey => $labId) {
                $headId = $headByLab[(int)$labId] ?? 0;
                $allowed = isset($tzLeaders[$headId])
                    || ((int)$labId === 3 && isset($tzLeaders[277]));
                if (!$allowed) {
                    unset($normalLabIds[$labKey]);
                }
            }
        }

        // Lab 100 — специальный слот user 277, а не обычная лаборатория.
        // User-specific exclusion is applied in getReadinessLabsForProbe().
        $labIds = $normalLabIds + $user277LabIds;
        return array_values(array_unique(array_map('intval', array_values($labIds))));
    }

    /**
     * Возвращает список лабораторий для отметки готовности пробы.
     * Для методик 277 использует отдельный readiness-слот ID 100 вместо общего
     * lab->method-сопоставления, которое ошибочно добавляло ОПП. Для пользователя
     * 156 исключает только лабораторию, назначенную ему напрямую, не все лаборатории
     * с HEAD_ID=156.
     * Если Material-helper не вернул такие лаборатории, достраиваем минимум полей,
     * необходимых UI: ID, short_name и date_send.
     *
     * @param int $umtrId
     * @param Material|null $materialModel
     * @return array
     */
    public function getReadinessLabsForProbe(int $umtrId, ?Material $materialModel = null): array
    {
        $umtrId = (int)$umtrId;
        if ($umtrId <= 0) {
            return [];
        }

        $materialModel = $materialModel ?: new Material();
        $existingLabs = $materialModel->getLabsForProbeWithCheckTz($umtrId);
        $labIds = $this->getResponsibleLabIdsByProbe($umtrId);

        $excludedLabIds = $this->getReadinessExcludedLabIdsForUser156();

        // Если методики не найдены/справочник не позволяет определить набор,
        // сохраняем прежний helper; исключение применяется только для пользователя 156.
        if ($labIds === null) {
            $fallbackLabs = is_array($existingLabs) ? $existingLabs : [];
            return array_values(array_filter($fallbackLabs, static function ($lab) use ($excludedLabIds) {
                $labId = (int)($lab['ID'] ?? 0);
                return $labId > 0 && !isset($excludedLabIds[$labId]);
            }));
        }

        $labIds = array_values(array_unique(array_filter(array_map('intval', $labIds), static function ($id) {
            return $id > 0;
        })));
        // Exclude only the lab assigned to user 156, and only for viewer 156.
        // Lab 100 is the explicitly reserved user-277 slot and stays available.
        $labIds = array_values(array_filter($labIds, static function ($id) use ($excludedLabIds) {
            return $id === 100 || !isset($excludedLabIds[$id]);
        }));
        if (empty($labIds)) {
            return [];
        }

        $wantedIds = array_fill_keys($labIds, true);
        $labsById = [];
        foreach (is_array($existingLabs) ? $existingLabs : [] as $lab) {
            $labId = (int)($lab['ID'] ?? 0);
            if ($labId > 0 && isset($wantedIds[$labId])) {
                $labsById[$labId] = $lab;
            }
        }

        // Never show the generic ba_laba label for ID 100: it represents
        // the special queue for user 277, not an ordinary lab (in particular,
        // not ОПП / user 156).
        if (in_array(100, $labIds, true)) {
            $labsById[100] = $this->getUser277ReadinessLab($umtrId);
        }

        $missingIds = array_values(array_diff($labIds, array_keys($labsById)));
        $missingIds = array_values(array_filter($missingIds, static function ($id) {
            return (int)$id !== 100;
        }));
        if (!empty($missingIds)) {
            $idsSql = implode(',', array_map('intval', $missingIds));
            $sql = $this->DB->Query(
                "SELECT bl.ID, bl.short_name,
                        DATE_FORMAT(MAX(sp.date_send), '%d.%m.%Y %H:%i') AS date_send
                 FROM ba_laba bl
                 LEFT JOIN sended_probes sp
                   ON sp.lab_id = bl.ID AND sp.probe_id = {$umtrId}
                 WHERE bl.ID IN ({$idsSql})
                 GROUP BY bl.ID, bl.short_name"
            );

            while ($row = $sql->Fetch()) {
                $labId = (int)($row['ID'] ?? 0);
                if ($labId > 0) {
                    $labsById[$labId] = [
                        'ID' => $labId,
                        'short_name' => $row['short_name'] ?? '',
                        'date_send' => $row['date_send'] ?? '',
                    ];
                }
            }
        }

        // Возвращаем в порядке списка методик и не теряем формат дат
        // уже полученных от Material-helper записей.
        $result = [];
        foreach ($labIds as $labId) {
            if (isset($labsById[$labId])) {
                $result[] = $labsById[$labId];
            }
        }

        return $result;
    }

    /**
     * Получить всех пользователей, которым необходимо подтвердить пробу.
     * У одной пробы может быть несколько методик и несколько руководителей.
     * Пользователь 277 добавляется для закреплённых за ним методик; руководители
     * лабораторий определяются по new_method_id.
     *
     * @param int $umtrId
     * @return array Массив с ключом user_id
     */
    public function getLabHeadByProbe($umtrId)
    {
        $umtrId = (int)$umtrId;
        if ($umtrId <= 0) {
            return [];
        }

        $sql = $this->DB->Query(
            "SELECT DISTINCT method_id, new_method_id, assigned_id
             FROM ulab_gost_to_probe
             WHERE material_to_request_id = {$umtrId}"
        );

        $methodModel = new Methods();
        $labModel = new Lab();
        $userModel = new User();
        $heads = [];
        $user277MethodIds = array_fill_keys($this->getUser277MethodIds(), true);

        while ($row = $sql->Fetch()) {
            $methodId = (int)($row['method_id'] ?? 0);
            $newMethodId = (int)($row['new_method_id'] ?? 0);

            // Для методик, закреплённых за пользователем 277, ответственным
            // подтверждающим является именно 277. Остальные методики направляем
            // руководителю лаборатории, к которой относится методика.
            $isUser277Method = $this->isUser277Method($row, $user277MethodIds);
            if ($isUser277Method) {
                $heads[277] = ['user_id' => 277];
                continue;
            }

            $methodForLab = $newMethodId > 0 ? $newMethodId : $methodId;
            if ($methodForLab <= 0) {
                continue;
            }

            $labs = $methodModel->getLab($methodForLab);
            foreach ($labs as $lab) {
                $lab = (int)$lab;
                if (in_array($lab, [5, 6], true)) {
                    continue;
                }

                $departmentId = $labModel->getDepartmentIdByLabId($lab);
                $user = $userModel->checkHeader($departmentId);
                if (empty($user) || empty($user['user_id'])) {
                    continue;
                }

                // Один пользователь может руководить несколькими лабораториями;
                // в таком случае ему требуется только одно подтверждение пробы.
                $heads[(int)$user['user_id']] = $user;
            }
        }

        // Согласующими пробы остаются только те руководители, кому отправлено ТЗ
        // (CHECK_TZ). Руководитель с прочерком в ТЗ в акте появляться не должен.
        $tzLeaders = $this->getTzCheckLeaderIdsByProbe($umtrId);
        if ($tzLeaders !== null) {
            foreach ($heads as $headUserId => $headUser) {
                if (!isset($tzLeaders[(int)$headUserId])) {
                    unset($heads[$headUserId]);
                }
            }
        }

        return $heads;
    }

    /**
     * Добавить недостающие записи подтверждения, не сбрасывая уже сохранённые.
     *
     * @param int $umtrId
     * @return int Количество добавленных записей
     */
    public function ensureLabApproversForProbe($umtrId): int
    {
        $umtrId = (int)$umtrId;
        if ($umtrId <= 0) {
            return 0;
        }

        $heads = $this->getLabHeadByProbe($umtrId);
        if (empty($heads)) {
            return 0;
        }

        $existing = [];
        $rows = $this->DB->Query("SELECT user_id FROM probe_to_lab WHERE umtr_id = {$umtrId}");
        while ($row = $rows->Fetch()) {
            $existing[(int)$row['user_id']] = true;
        }

        $inserted = 0;
        foreach ($heads as $userId => $user) {
            $userId = (int)($user['user_id'] ?? $userId);
            if ($userId <= 0 || isset($existing[$userId])) {
                continue;
            }

            $this->DB->Insert(
                'probe_to_lab',
                ['umtr_id' => $umtrId, 'user_id' => $userId, 'accept_probe' => 0],
                '', false, '', true
            );
            $existing[$userId] = true;
            $inserted++;
        }

        // Убираем «лишних» согласующих, которых больше нет в актуальном наборе
        // (раньше записи только добавлялись). Уже принявших (accept_probe = 1) не трогаем.
        $keepIds = [];
        foreach ($heads as $userId => $user) {
            $keepIds[] = (int)($user['user_id'] ?? $userId);
        }
        $keepIds = array_values(array_filter(array_unique($keepIds)));
        if (!empty($keepIds)) {
            $keepSql = implode(',', $keepIds);
            $this->DB->Query(
                "DELETE FROM probe_to_lab
                 WHERE umtr_id = {$umtrId}
                   AND COALESCE(accept_probe, 0) = 0
                   AND user_id NOT IN ({$keepSql})"
            );
        }

        return $inserted;
    }

    /**
     * Восстановить недостающие назначения для уже переданных проб пользователя 277.
     * Не затрагивает пробы, которые ещё не передавались руководителям.
     */
    public function syncExistingProbeApproversForUser277(): void
    {
        $currentYearSuffix = date('y');
        $methodIds = implode(',', array_map('intval', $this->getUser277MethodIds()));
        $sql = $this->DB->Query(
            "SELECT DISTINCT umtr.id
             FROM ulab_material_to_request umtr
             INNER JOIN ulab_gost_to_probe ugtp
                ON ugtp.material_to_request_id = umtr.id
             INNER JOIN probe_to_lab transferred
                ON transferred.umtr_id = umtr.id
             LEFT JOIN probe_to_lab ptl277
                ON ptl277.umtr_id = umtr.id AND ptl277.user_id = 277
             INNER JOIN ba_tz ba ON ba.ID_Z = umtr.deal_id
             WHERE ptl277.id IS NULL
               AND (ugtp.method_id IN ({$methodIds}) OR ugtp.assigned_id = 277)
               AND umtr.cipher <> ''
               AND ba.REQUEST_TITLE LIKE '%/{$currentYearSuffix}'
               AND ba.STAGE_ID NOT IN ('2', '4', 'WON', 'LOSE', '5', '6', '7', '8', '9', '10', '11', '12', '13')
               AND (ba.RESULTS IS NULL OR TRIM(ba.RESULTS) = '')
               AND NOT EXISTS (SELECT 1 FROM PROTOCOLS done_protocol WHERE done_protocol.ID_TZ = ba.ID)"
        );

        while ($row = $sql->Fetch()) {
            $this->ensureLabApproversForProbe((int)$row['id']);
        }
    }

    /**
     * Отправить пробу всем ответственным руководителям лабораторий/методик.
     * @param int $umtrId
     */
    public function transferProbe($umtrId)
    {
        $umtrId = (int)$umtrId;
        if ($umtrId <= 0) {
            return;
        }

        $this->ensureLabApproversForProbe($umtrId);
        $this->addHistory($umtrId, "Передал в пробоподготовку");
    }


    /**
     * пользователь принимает пробу
     * @param $umtrId
     * @param $userId
     */
    public function takeProbe($umtrId, $userId)
    {
        $this->DB->Update("probe_to_lab", ['accept_probe' => 1], "where umtr_id = {$umtrId} and user_id = {$userId}");

        $this->addHistory($umtrId, "Проба принята руководителем лаборатории на испытания");
    }


    /**
     * получить информацию о руководителей, которым отправилась проба
     * @param $umtrId
     * @return array
     */
    public function getAcceptStatus($umtrId)
    {
        $userModel = new User();

        $sql = $this->DB->Query("select * from probe_to_lab where umtr_id = {$umtrId}");

        $result = [];

        while ($row = $sql->Fetch()) {
            $row['user_info'] = $userModel->getUserData($row['user_id']);
            $result[] = $row;
        }

        return $result;
    }


    /**
     * возвращает статус принятой пробы у пользователя. -1 - не отправлено пользователю. 0 - еще не принято. 1 - принято.
     * @param $umtrId
     * @param $userId
     * @return int|mixed
     */
    public function getAcceptStatusUser($umtrId, $userId)
    {
        $umtrId = (int)$umtrId;
        $userId = (int)$userId;
        if ($umtrId <= 0 || $userId <= 0) {
            return -1;
        }

        // Защита от старых дублей: подтверждение пользователя считаем выполненным,
        // если хотя бы одна его запись уже подтверждена.
        $row = $this->DB->Query(
            "SELECT COUNT(*) AS row_count,
                    MAX(COALESCE(accept_probe, 0)) AS accept_probe
             FROM probe_to_lab
             WHERE umtr_id = {$umtrId} AND user_id = {$userId}"
        )->Fetch();

        if ((int)($row['row_count'] ?? 0) > 0) {
            return (int)($row['accept_probe'] ?? 0);
        }

        return -1;
    }


    public function getCipherByMtrID($mtrID) {

        $result = [];

        $res = $this->DB->Query("SELECT ptm.`cipher`, ptm.`id`
										FROM `MATERIALS_TO_REQUESTS` mtr, `probe_to_materials` ptm
										WHERE ptm.`material_request_id` = mtr.`ID` AND mtr.`ID`= {$mtrID}
										");

        while ($row = $res->Fetch()) {

            $rowArr = [
                'cipher' => $row['cipher'],
                'id' => $row['id']
            ];

//			$result[] = $row['cipher'];
            $result[] = $rowArr;

        }

        return $result;

    }


    /**
     * @param $umtrId
     * @return mixed
     */
    public function getDealIdByProbe($umtrId)
    {
        $dealId = $this->DB->Query("select deal_id from ulab_material_to_request where id = {$umtrId}")->Fetch();

        return $dealId['deal_id'];
    }

    /**
     * @param $umtrId
     * @return mixed
     */
    public function getActIdByProbeAndDeal($umtrId, $dealId)
    {
        $act = $this->DB->Query(
            "
            SELECT ab.ID
            FROM ACT_BASE ab
            INNER JOIN ulab_material_to_request umtr ON umtr.id = '{$umtrId}'
            WHERE ab.ID_Z = '{$dealId}' AND umtr.cipher LIKE CONCAT(ab.ACT_NUM, '.%')
        ")->Fetch();

        return $act['ID'];
    }


    public function getProbeByDealId($dealId) : array
    {
        $methodModel = new Methods();
        $userModel = new User();
        $result = [];
        $gosts = [];
        $tester = [];

        $res = $this->DB->Query("SELECT *, umtr.id as umtr_id 
										from ulab_material_to_request as umtr
										left join ulab_gost_to_probe as ugtp ON ugtp.material_to_request_id = umtr.id
										left join MATERIALS m on umtr.material_id = m.ID
								WHERE umtr.deal_id = {$dealId} order by umtr.probe_number, ugtp.gost_number");

        while ($row = $res->Fetch()) {

            $method = $methodModel->get($row['method_id']);
            if (!empty($row['assigned_id'])) {
                //$test = $userModel->getUserShortById($row['assigned_id']);
            }

            $gosts[$row['umtr_id']][] = $method['view_gost'];
            //$tester[$row['umtr_id']][] = $test['short_name'];

            $result[$row['umtr_id']] = [
                'cipher' => !empty($row['cipher']) ? $row['cipher'] : 'Не присвоен шифр',
                'material' => $row['NAME'],
                'gost' => $gosts[$row['umtr_id']],
                //'tester' => $tester[$row['umtr_id']],
                'irrevocable' => $row['irrevocable'],
                'date_probe' => !empty($probe['date_probe']) ? date('d.m.Y', strtotime($probe['date_probe'])) : ''
            ];

        }

        return $result;
    }


    /**
     * Создает или обновляет Акт приемки проб
     * @param $data
     */
    public function insertUpdateActProbe($data)
    {
        $historyModel = new History();
        $userModel = new User();
        $requestModel = new Request();
        $probeModel = new Probe();

//        $requestData = $requestModel->getDealById($data['deal_id']);

        $curYear = date("Y");

        $actData =  [
            'ACT_DATE' => $data['actDate'],
            'ID_Z' => $data['deal_id'],
            'ID_TZ' => $data['tz_id'],
            'PLACE_PROBE' => $data['samplePlace'],
            'DATE_PROBE' => $data['sampleDate'],
            'PROBE_PROIZV' => $data['sampleMaker'],
            'deliveryman' => $data['deliveryman'],
            'act_type' => $data['actType'],
            'SELECTION_TYPE' => isset($data['exampleCheck1'])? 1 : 0,
        ];

        $requestData = [
            'SELECTION_TYPE' => isset($data['exampleCheck1'])? 1 : 0,
            'DESCRIPTION' => $data['description'],
            'QUARRY_ID' => $data['quarry'],
            'DATE_ACT' => $data['actDate'],
            'PROBE_IN_LAB' => 1,
        ];

        if ( !empty($data['act_id']) ) { // обновление
            $historyType = "Обновление АКТа приемки проб";
            $sqlData = $this->prepearTableData('ACT_BASE', $actData);
            $this->DB->Update('ACT_BASE', $sqlData, "where ID = {$data['act_id']}");
        } else { // добавление
            $historyType = "Формирование АКТа приемки проб";
            $maxNumAct = $this->DB->Query(
                "select max(CONVERT(ACT_NUM, UNSIGNED INTEGER )) as max 
                FROM `ACT_BASE` 
                WHERE `act_type` = {$data['actType']} AND `ACT_DATE` > '{$curYear}-01-01'"
            )->Fetch();

            $numAct = $maxNumAct['max'] + 1;

            $actData['ACT_NUM'] = $numAct;

            $sqlData = $this->prepearTableData('ACT_BASE', $actData);
            $this->DB->Insert('ACT_BASE', $sqlData);

            $requestData['ACT_NUM'] = $numAct;
            $requestData['NUM_ACT_TABLE'] = "$numAct/$curYear";
        }

        $requestSqlData = $this->prepearTableData('ba_tz', $requestData);
        $requestModel->updateTz($data['deal_id'], $requestSqlData);

        // TODO: для старой версии
        $where = "mtr.ID_DEAL = {$data['deal_id']}";

        $stmpMtr = $this->DB->Query(
            "SELECT 
				@row_number:=CASE
					WHEN @deal = mtr.ID_DEAL THEN @row_number + 1
					ELSE 1
				END AS num,
				@deal:=mtr.ID_DEAL as ID_DEAL, ptm.id AS ptm_id, mtr.ID mtr_id, mtr.ID_MATERIAL,
				ab.ACT_NUM, ab.ACT_DATE 
			FROM 
				MATERIALS_TO_REQUESTS AS mtr, ACT_BASE AS ab, 
				probe_to_materials as ptm, 
				(SELECT @deal:=0,@row_number:=0) as t
			WHERE 
				mtr.ID_DEAL = ab.ID_Z AND ptm.material_request_id = mtr.ID AND {$where}
			ORDER BY 
				mtr.ID_DEAL, mtr.ID, ptm.id"
        );

        while ($row = $stmpMtr->Fetch()) {
            $date = strtotime($row['ACT_DATE']);
            $year = date("Y", $date) % 10 ? substr(date("Y", $date), -2) : date("Y", $date);

            $cipher = $row['ACT_NUM'] . '.' . $row['num'] . '/' . $year;

            $dateProbe = [
                'cipher' => "'{$cipher}'"
            ];

            $this->DB->Update("probe_to_materials", $dateProbe, "WHERE id = {$row['ptm_id']}");
        }


        // собирает шифры для проб в заявке, для таблицы ulab_material_to_request
        $umtrWhere = "umtr.deal_id = {$data['deal_id']}";

        $umtr = $this->DB->Query(
            "SELECT
               @row_number:=CASE
                WHEN @deal = umtr.deal_id THEN @row_number + 1
                ELSE 1
            END AS num,
              @deal:=umtr.deal_id as deal_id, umtr.id umtr_id, umtr.material_id, umtr.cipher, ab.ACT_NUM, ab.ACT_DATE, @row_number, @deal, umtr.material_number
            FROM 
              ulab_material_to_request AS umtr, 
              ACT_BASE AS ab, 
              (SELECT @deal:=0,@row_number:=0) as t
            WHERE 
              umtr.deal_id = ab.ID_Z AND {$umtrWhere} 
            ORDER BY 
              umtr.material_number, umtr.id"
        );

        $i = 1;
        while ($row = $umtr->Fetch()) {
            $date = strtotime($row['ACT_DATE']);
            $year = date("Y", $date) % 10 ? substr(date("Y", $date), -2) : date("Y", $date);


            $cipher = $row['ACT_NUM'] . '.' . $i . '/' . $year;

            $dateProbe = [
                'cipher' => "'{$cipher}'"
            ];

            $this->DB->Update("ulab_material_to_request", $dateProbe, "WHERE id = {$row['umtr_id']}");
            $i++;

            $probeModel->addHistory($row['umtr_id'], "Пробу принял");
        }


        $currentUser = $userModel->getCurrentUser();
        $history = [
            'DATE' => $date,
            'ASSIGNED' => $currentUser['NAME'] . ' ' . $currentUser['LAST_NAME'],
            'TZ_ID' => $data['tz_id'],
            'USER_ID' => $currentUser['ID'],
            'TYPE' => $historyType,
            'REQUEST' => $requestData['TITLE'],
        ];
        $historyModel->addHistory($history);
    }

    /**
     * Создает или обновляет Акт приемки проб
     * @param $data
     */
    public function insertUpdateActProbeNew($data)
    {
        $historyModel = new History();
        $userModel = new User();
        $requestModel = new Request();
        $requirementModel = new Requirement();

        $tzId = $requirementModel->getTzIdByDealId((int)$data['deal_id']);

        // ids проб, которые добавляются в акт
        $probes = $data['probe']['umtr_id'] ?? [];
        if (!is_array($probes)) $probes = [];

        $curYear = date("Y");
        $curYearCipher = date("y");

        // ===== дата поступления проб в ИЦ (из вашего попапа)
        $dateProbeIc = trim((string)($data['date_probe_ic'] ?? ''));
        if ($dateProbeIc === '' || $dateProbeIc === '0000-00-00' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateProbeIc)) {
            $dateProbeIc = '';
        }

        // ids проб, которым надо проставить date_probe_ic (как вы и просили: "какие выделены — таким дата")
        $probeIdsIc = $data['probe_ids_ic'] ?? $probes;
        if (!is_array($probeIdsIc)) $probeIdsIc = [];

        $probeIdsIc = array_map('intval', $probeIdsIc);
        $probeIdsIc = array_filter($probeIdsIc, fn($v) => $v > 0);

        // чтобы нельзя было прислать чужие id: ограничим только теми, что реально в $probes
        $probesInt = array_map('intval', $probes);
        $probesInt = array_filter($probesInt, fn($v) => $v > 0);

        $probeIdsIc = array_values(array_intersect($probeIdsIc, $probesInt));
        $probeIdsIcFlip = array_flip($probeIdsIc);
        // =====

        $actData = [
            'ACT_DATE' => $data['ACT_DATE'],
            'ACT_NUM' => $data['ACT_NUM'],
            'ID_Z' => $data['deal_id'],
            'ID_TZ' => $tzId,
            'deliveryman' => $data['deliveryman'],
            'act_type' => 1,
            'creater' => $_SESSION['SESS_AUTH']['USER_ID']
        ];

        $requestData = []; // чтобы не было "undefined" в ветке обновления

        if (!empty($data['act_id'])) { // обновление
            $historyType = "Обновление АКТа приемки проб";
            $sqlData = $this->prepearTableData('ACT_BASE', $actData);
            $this->DB->Update('ACT_BASE', $sqlData, "where ID = {$data['act_id']}");

            // если вам нужен TITLE для истории, тут лучше получить его из БД (я не знаю вашу структуру),
            // поэтому оставляю как есть: $requestData может остаться пустым
        } else { // добавление
            $historyType = "Формирование АКТа приемки проб";

            $sqlData = $this->prepearTableData('ACT_BASE', $actData);
            $this->DB->Insert('ACT_BASE', $sqlData);

            $requestData['ACT_NUM'] = $data['ACT_NUM'];
            $requestData['DATE_ACT'] = $data['ACT_DATE'];
            $requestData['NUM_ACT_TABLE'] = $data['ACT_NUM'] . "/$curYear";
            $requestData['PROBE_IN_LAB'] = 1;
            $requestData['SELECTION_TYPE'] = $data['SELECTION_TYPE'];
        }

        // обновляем ТЗ
        if (!empty($requestData)) {
            $requestSqlData = $this->prepearTableData('ba_tz', $requestData);
            $requestModel->updateTz($data['deal_id'], $requestSqlData);
        }

        // проставляем шифры и отметку "в акте"
        $i = 1;
        foreach ($probesInt as $val) {

            $currentVal = [];

            $currentVal['cipher'] = $data['ACT_NUM'] . '.' . $i . "/$curYearCipher";
            $currentVal['in_act'] = 1;
            $currentVal['update_date'] = date('Y-m-d H:i:s');

            if (!empty($data['place_all'])) {
                $currentVal['place'] = $data['place_all'];
            }
            if (!empty($data['date_all']) && $data['date_all'] !== '0000-00-00') {
                $currentVal['date_probe'] = $data['date_all'];
            }
            if (!empty($data['quarry_all'])) {
                $currentVal['quarry_id'] = $data['quarry_all'];
            }

            // ===== ВОТ ТУТ ГЛАВНОЕ: сохраняем date_probe_ic только для выделенных проб
            if ($dateProbeIc !== '' && isset($probeIdsIcFlip[$val])) {
                $currentVal['date_probe_ic'] = $dateProbeIc;
            }
            // =====
            $sel = 0;
            if (isset($data['probe'][$val]['selection_type'])) {
                $sel = (int)$data['probe'][$val]['selection_type']; // 0/1
            }
            $currentVal['selection_type'] = $sel;
            $umtrSqlData = $this->prepearTableData('ulab_material_to_request', $currentVal);

            // обновляем только новые (которые ещё не были в акте)
            $this->DB->Update('ulab_material_to_request', $umtrSqlData, "where id = {$val} AND in_act <> 1");

            $i++;
            $this->addHistory($val, "Пробу принял");
        }

        // история
        $date = date('Y-m-d H:i:s');
        $currentUser = $userModel->getCurrentUser();

        $history = [
            'DATE' => $date,
            'ASSIGNED' => $currentUser['NAME'] . ' ' . $currentUser['LAST_NAME'],
            'TZ_ID' => $data['tz_id'] ?? $tzId,
            'USER_ID' => $currentUser['ID'],
            'TYPE' => $historyType,
            'REQUEST' => $requestData['TITLE'] ?? '',
        ];
        $historyModel->addHistory($history);
    }

    public function getNewActNumber() {

        $curYear = date("Y");

        $maxNumAct = $this->DB->Query(
            "select max(CONVERT(ACT_NUM, UNSIGNED INTEGER )) as max 
                FROM `ACT_BASE` 
                WHERE `act_type` = 1 AND `ACT_DATE` > '{$curYear}-01-01'"
        )->Fetch();

        $num = $maxNumAct['max'] + 1;

        return $num;
    }


    /**
     * @param $umtrId
     * @return array
     */
    public function getProbeLab($umtrId)
    {
        $sql = $this->DB->Query("select * from `probe_to_lab`  WHERE `umtr_id` = {$umtrId}");

        $result = [];
        while ($row = $sql->Fetch()) {
            $result[] = $row;
        }

        return $result;
    }


    /**
     * @param $idReq
     */
    public function acceptProbe($idReq)
    {
        $currentDate = date('Y-m-d H:i:s');
        $this->DB->Query("UPDATE `probe_to_lab` SET `accept_probe` = 1, accept_date = '{$currentDate}' WHERE `id` = {$idReq}");
        $sql = $this->DB->Query("select * from `probe_to_lab`  WHERE `id` = {$idReq}")->Fetch();
        $id = $sql['umtr_id'];
        $this->addHistory($id, "Проба принята руководителем лаборатории на испытания");
    }

    /**
     * @param $idReq
     */
    public function removeAcceptProbe($idReq)
    {
        $this->DB->Query("UPDATE `probe_to_lab` SET `accept_probe` = 0 WHERE `id` = {$idReq}");
        $sql = $this->DB->Query("select * from `probe_to_lab`  WHERE `id` = {$idReq}")->Fetch();
        $id = $sql['umtr_id'];
        $this->DB->Query("DELETE FROM `ulab_probe_history` WHERE `probe_id` = {$id} AND `action` LIKE '%рук%'");
    }

    public function setLabHeaderByUmtrId($umtr_id)
    {
        // Сохраняем совместимость со старыми вызовами и используем общий
        // алгоритм распределения подтверждений.
        $this->ensureLabApproversForProbe((int)$umtr_id);
    }

    public function checkLabHeaderByUmtrId($umtr_id)
    {
        $sql = $this->DB->Query("select * 
							from probe_to_lab as ptl 
							where umtr_id = {$umtr_id}");

        $users = [];

        while ($row = $sql->Fetch()) {
            $users[] = $row['user_id'];
        }

        return $users;
    }

    public function setSelectionType($id, $prop)
    {

        $st = 'NULL';
        if ($prop == 'true') {
            $st = 1;
        }

        $a = $this->DB->Query("update ba_tz set `SELECTION_TYPE` = {$st} WHERE `ID_Z` = {$id}");
    }


    public function getProbeJournal($filter)
    {
        $result = [];

        $where = "";
        $limit = "";
        $order = [
            'by' => 'id',
            'dir' => 'DESC'
        ];
        if ( !empty($filter) ) {
            // из $filter собирать строку $where тут
            // формат такой: $where .= "что-то = чему-то AND ";
            // или такой:    $where .= "что-то LIKE '%чему-то%' AND ";
            // слева без пробела, справа всегда AND пробел

            // работа с фильтрами
            if ( !empty($filter['search']) ) {
                if ( isset($filter['search']['deal_id']) ) {
                    $where .= "umtr.deal_id = {$filter['search']['deal_id']} and ";
                }
                if ( isset($filter['search']['material_id']) ) {
                    $where .= "umtr.material_id = {$filter['search']['material_id']} and ";
                }
                if ( isset($filter['search']['probe_id']) ) {
                    $where .= "umtr.id = {$filter['search']['probe_id']} and ";
                }
            }

            // работа с сортировкой
            if ( !empty($filter['order']) ) {
                if ( $filter['order']['dir'] === 'asc' ) {
                    $order['dir'] = 'ASC';
                }

                switch ($filter['order']['by']) {
                    case 'material_name':
                        $order['by'] = 'mater.NAME';
                        break;
                    case 'name_for_protocol':
                        $order['by'] = 'umtr.name_for_protocol';
                        break;
                }
            }

            // работа с пагинацией
            $offset = 0;
            if ( isset($filter['paginate']) ) {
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
            "select 
                umtr.*,
                mater.NAME material_name, mater.GROUPS,
                ugtp.id as ugtp_id, ugtp.new_method_id as method_id, ugtp.measuring_sheet,  
                ugtp.tech_condition_id as condition_id, ugtp.assigned_id, ugtp.price, ugtp.gost_number, 
                res.actual_value, umtr.id as umtr_id
            from ulab_material_to_request as umtr
            left join MATERIALS as mater on mater.ID = umtr.material_id
            left join ulab_gost_to_probe as ugtp on ugtp.material_to_request_id = umtr.id
            left join ulab_trial_results as res on res.gost_to_probe_id = ugtp.id
            WHERE {$where} AND umtr.in_act <> 1
            group by umtr.id
            ORDER BY umtr.material_number, umtr.probe_number {$limit}"
        );

        $dataTotal = $this->DB->Query(
            "select 
                umtr.id
            from ulab_material_to_request as umtr
            left join MATERIALS as mater on mater.ID = umtr.material_id
            left join ulab_gost_to_probe as ugtp on ugtp.material_to_request_id = umtr.id
            left join ulab_trial_results as res on res.gost_to_probe_id = ugtp.id
            where umtr.deal_id = {$filter['search']['deal_id']} AND umtr.in_act <> 1
            group by umtr.id"
        )->SelectedRowsCount();
        $dataFiltered = $this->DB->Query(
            "select 
                umtr.id
            from ulab_material_to_request as umtr
            left join MATERIALS as mater on mater.ID = umtr.material_id
            left join ulab_gost_to_probe as ugtp on ugtp.material_to_request_id = umtr.id
            left join ulab_trial_results as res on res.gost_to_probe_id = ugtp.id
            WHERE {$where} AND umtr.in_act <> 1
            group by umtr.id"
        )->SelectedRowsCount();

        $i = $offset;
        while ($row = $data->Fetch()) {
            $row['n'] = ++$i;

            if ( $row['date_probe'] == '0000-00-00' ) {
                $row['date_probe'] = '';
            }

            $result[] = $row;
        }

        $result['recordsTotal'] = $dataTotal;
        $result['recordsFiltered'] = $dataFiltered;

        return $result;
    }

    public function getProbeJournal2($filter)
    {
        $materialModel = new Material();
        $requirement = new Requirement();
        $user = new User();
        $probe = new Probe();
        $result = [];

        $where = "";
        $limit = "";
        $order = [
            'by' => 'id',
            'dir' => 'DESC'
        ];
        if ( !empty($filter) ) {
            // из $filter собирать строку $where тут
            // формат такой: $where .= "что-то = чему-то AND ";
            // или такой:    $where .= "что-то LIKE '%чему-то%' AND ";
            // слева без пробела, справа всегда AND пробел

            // работа с фильтрами
            if ( !empty($filter['search']) ) {
                if (isset($filter['search']['cipher'])) {
                    $input = trim((string)$filter['search']['cipher']);

                    if ($input !== '') {
                        $parts = preg_split('/\s*,\s*/', $input, -1, PREG_SPLIT_NO_EMPTY);

                        $exact = [];   // точные шифры '277.1/26'
                        $rangeClauses = [];

                        // парсим "277.1" или "277.1/26"
                        $parse = function(string $s) {
                            $s = trim($s);
                            if (preg_match('~^(\d+)\.(\d+)(?:/26)?$~', $s, $m)) {
                                $num   = (int)$m[1];  // 277
                                $party = (int)$m[2];  // 1,2,3...
                                return [
                                    'num'   => $num,
                                    'party' => $party,
                                    'cipher'=> $num . '.' . $party . '/26',
                                ];
                            }
                            return null;
                        };

                        foreach ($parts as $p) {
                            // диапазон "a-b"
                            if (preg_match('/^(.+?)\s*-\s*(.+)$/u', $p, $m)) {
                                $from = $parse($m[1]);
                                $to   = $parse($m[2]);

                                if ($from && $to) {
                                    // если номер одинаковый (как в вашем примере 277.1-277.11)
                                    if ($from['num'] === $to['num']) {
                                        $num = $from['num'];
                                        $a = $from['party'];
                                        $b = $to['party'];
                                        if ($a > $b) { [$a, $b] = [$b, $a]; }

                                        $rangeClauses[] =
                                            "(SUBSTRING_INDEX(umtr.cipher,'.',1) = '$num'
                              AND CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(umtr.cipher,'/',1),'.',-1) AS UNSIGNED) BETWEEN $a AND $b)";
                                    } else {
                                        // если вдруг когда-нибудь будет диапазон между разными номерами — скажите, допишем логику
                                    }
                                }

                                continue;
                            }

                            // одиночное значение
                            $one = $parse($p);
                            if ($one) {
                                $exact[] = $one['cipher'];
                            }
                        }

                        $clauses = [];

                        if (!empty($exact)) {
                            $exact = array_values(array_unique($exact));
                            $quoted = array_map(fn($v) => "'" . addslashes($v) . "'", $exact);
                            $clauses[] = "umtr.cipher IN (" . implode(',', $quoted) . ")";
                        }

                        if (!empty($rangeClauses)) {
                            $clauses[] = "(" . implode(" OR ", $rangeClauses) . ")";
                        }

                        if (!empty($clauses)) {
                            $where .= "(" . implode(" OR ", $clauses) . ") AND ";
                        }
                    }
                }
                if ( isset($filter['search']['mg_name']) ) {
                    $where .= "mg.name LIKE '%{$filter['search']['mg_name']}%' and ";
                }
                if ( isset($filter['search']['name_for_protocol']) ) {
                    $where .= "umtr.name_for_protocol LIKE '%{$filter['search']['name_for_protocol']}%' and ";
                }
            }

            // работа с сортировкой
            if ( !empty($filter['order']) ) {
                if ( $filter['order']['dir'] === 'asc' ) {
                    $order['dir'] = 'ASC';
                }

                switch ($filter['order']['by']) {
                    case 'material_name':
                        $order['by'] = 'mater.NAME';
                        break;
                    case 'name_for_protocol':
                        $order['by'] = 'umtr.name_for_protocol';
                        break;
                }
            }

            // работа с пагинацией
            $offset = 0;
            if ( isset($filter['paginate']) ) {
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
            "select 
                umtr.*,
                mater.NAME as material_name, mater.GROUPS,
                ugtp.id as ugtp_id, ugtp.new_method_id as method_id, ugtp.measuring_sheet,  
                ugtp.tech_condition_id as condition_id, ugtp.assigned_id, ugtp.price, ugtp.gost_number, 
                res.actual_value, umtr.id as umtr_id, mg.name as mg_name, ptl.id AS ptlid
            from ulab_material_to_request as umtr
            left join MATERIALS as mater on mater.ID = umtr.material_id
            left join ulab_gost_to_probe as ugtp on ugtp.material_to_request_id = umtr.id
            left join ulab_trial_results as res on res.gost_to_probe_id = ugtp.id
            left join materials_groups mg on umtr.group = mg.id
            left join probe_to_lab ptl on ptl.umtr_id = umtr.id
            where umtr.deal_id = {$filter['search']['deal_id']} AND {$where}
            group by umtr.id
            ORDER BY umtr.material_number asc, umtr.probe_number asc {$limit}"
        );

        $dataTotal = $this->DB->Query(
            "select 
                umtr.id
            from ulab_material_to_request as umtr
            left join MATERIALS as mater on mater.ID = umtr.material_id
            left join ulab_gost_to_probe as ugtp on ugtp.material_to_request_id = umtr.id
            left join ulab_trial_results as res on res.gost_to_probe_id = ugtp.id
            left join materials_groups mg on umtr.group = mg.id
            left join probe_to_lab ptl on ptl.umtr_id = umtr.id
            where umtr.deal_id = {$filter['search']['deal_id']} AND {$where}
            group by umtr.id"
        )->SelectedRowsCount();
        $dataFiltered = $this->DB->Query(
            "select 
                umtr.id
            from ulab_material_to_request as umtr
            left join MATERIALS as mater on mater.ID = umtr.material_id
            left join ulab_gost_to_probe as ugtp on ugtp.material_to_request_id = umtr.id
            left join ulab_trial_results as res on res.gost_to_probe_id = ugtp.id
            left join materials_groups mg on umtr.group = mg.id
            left join probe_to_lab ptl on ptl.umtr_id = umtr.id
            where umtr.deal_id = {$filter['search']['deal_id']} AND {$where}
            group by umtr.id"
        )->SelectedRowsCount();

        $i = $offset;
        $result = [];

        while ($row = $data->Fetch()) {
            $row['n'] = ++$i;

            if ($row['date_probe'] == '0000-00-00') {
                $row['date_probe'] = '';
            }

            // Для готовности используем отдельный набор лабораторий:
            // лаборатории только методик 277 тоже должны иметь кнопку отправки,
            // даже если общий helper не включает их в список по умолчанию.
            $labs = $probe->getReadinessLabsForProbe((int)$row['id'], $materialModel);

            $labsArray = [];
            foreach ($labs as $value) {
                $labsArray[] = $value['short_name'];
            }

            $currentProbeState = 'МФЦ';
            $currentProbeToLab = $this->DB->Query("SELECT id FROM probe_to_lab WHERE umtr_id = '{$row['id']}' LIMIT 1")->Fetch()['id'];
            if ($currentProbeToLab) {
                $currentProbeState = '';
                // Для старых переданных проб дозаполняем недостающие записи
                // всех согласующих, чтобы акт показывал реальное число подтверждений.
                $probe->ensureLabApproversForProbe((int)$row['id']);
            }

            $currUser = $user->getCurrentUser();

            $count = ((int)$row['probe_number']) + 1;
            $cipher = empty($row['cipher']) ? ('Не присвоен шифр #' . $count) : $row['cipher'];

            // Статус отражает подтверждение всех ответственных, а не первого,
            // кто нажал «Принять».
            $acceptStatus = $probe->getAcceptStatus($row['id']);
            $statusByUser = [];
            foreach ($acceptStatus as $status) {
                $statusUserId = (int)($status['user_id'] ?? 0);
                if ($statusUserId <= 0) {
                    continue;
                }

                // Если в старых данных есть дубликаты, считаем пользователя
                // подтверждённым, когда хотя бы одна его запись подтверждена.
                if (!isset($statusByUser[$statusUserId]) || (int)($status['accept_probe'] ?? 0) === 1) {
                    $statusByUser[$statusUserId] = $status;
                }
            }

            $acceptedNames = [];
            $pendingNames = [];
            foreach ($statusByUser as $status) {
                $shortName = $status['user_info']['short_name'] ?? ('Пользователь #' . (int)$status['user_id']);
                if ((int)($status['accept_probe'] ?? 0) === 1) {
                    $acceptedNames[] = $shortName;
                } else {
                    $pendingNames[] = $shortName;
                }
            }

            $approversCount = count($statusByUser);
            $acceptedCount = count($acceptedNames);
            if ($approversCount > 0) {
                if ($acceptedCount === $approversCount) {
                    $currentProbeState = 'Проба принята всеми (' . $acceptedCount . '/' . $approversCount . '): ' . implode(', ', $acceptedNames);
                } elseif ($acceptedCount > 0) {
                    $currentProbeState = 'Подтверждено ' . $acceptedCount . ' из ' . $approversCount
                        . ': ' . implode(', ', $acceptedNames)
                        . '; ожидают: ' . implode(', ', $pendingNames);
                } else {
                    $currentProbeState = 'Ожидает подтверждения: ' . implode(', ', $pendingNames);
                }
            }

            // ВАЖНО: пушим ПЛОСКУЮ строку, чтобы порядок SQL сохранился
            $result[] = [
                'id' => (int)$row['id'],                 // DataTables использует item.id
                'material_id' => (int)$row['material_id'],
                'material_name' => $row['material_name'],
                'selection_type' => $row['selection_type'],

                'material_number' => (int)$row['material_number'],
                'probe_number' => (int)$row['probe_number'],

                'cipher' => $cipher,
                'mg_name' => $row['mg_name'],
                'name_for_protocol' => htmlentities($row['name_for_protocol']),
                'group' => $row['group'],
                'place' => htmlentities($row['place']),
                'date_probe' => $row['date_probe'],
                'quarry_id' => $row['quarry_id'],

                'price' => (float)$row['price'],
                'is_send' => $row['is_send'],

                'ptlid' => $row['ptlid'],
                'date_send' => !empty($row['date_send']) ? date('d.m.Y H:i', strtotime($row['date_send'])) : '',

                'is_in_act' => $row['in_act'],
                'lab_info' => $labs,
                'lab_name' => implode(', ', $labsArray),
                'quarry' => $requirement->getQuarry(),

                'is_hand_over' => in_array(GROUP_MANAGER_ID, $currUser['groups']),
                'state' => $currentProbeState,
                'user_status' => $probe->getAcceptStatusUser($row['id'], $_SESSION['SESS_AUTH']['USER_ID']),
            ];
        }

        $result['recordsTotal'] = $dataTotal;
        $result['recordsFiltered'] = $dataFiltered;
        return $result;
    }


    /**
     * @param $probeId
     * @param $data
     */
    public function updateProbeData($probeId, $data)
    {
        $user = new User();
        $request = new Request();
        $requirementModel = new Requirement();

        $dataSql = $this->prepearTableData('ulab_material_to_request', $data);
        $dealId = $this->getDealIdByProbe($probeId);

        $currentUser = $user->getCurrentUser();
        $dealName = $request->getDealById($dealId);
        $tzId = $request->getTzByDealId($dealId)['ID'];
        if (!isset($data['irrevocable'])) {
            $this->pre($data);
        }

        $historyData = [
            'DATE' => date('Y-m-d H:i:s'),
            'ASSIGNED' => "{$currentUser['NAME']} {$currentUser['LAST_NAME']}",
            'TZ_ID' => $tzId,
            'USER_ID' => $currentUser['ID'],
            'TYPE' => "Изменены данные пробы",
            'REQUEST' => $dealName['TITLE']
        ];

        $requirementModel->saveHistory($historyData);

        $this->DB->Update('ulab_material_to_request', $dataSql, "where id = {$probeId}");
    }

    public function sendProbe($probeId, $lab_id)
    {
        $date = date('Y-m-d H:i:s');

        $this->DB->Query("INSERT INTO sended_probes(probe_id, date_send, lab_id) VALUES('{$probeId}', '{$date}', '{$lab_id}')");
        if ((int)$lab_id === 100) {
            $userModel = new User();
            $user277 = $userModel->getUserData(277);
            $name = trim((string)($user277['short_name'] ?? ''));
            if ($name === '') {
                $name = 'Пользователь 277';
            }
        } else {
            $sql = $this->DB->Query("select * from `ba_laba` WHERE `ID` = " . (int)$lab_id)->Fetch();
            $name = $sql['short_name'] ?? '';
        }
        $this->addHistory($probeId, "Проба готова к испытаниям " . $name);
    }

    public function getNextCipherAjax($dealId, $currentMax = 0)
    {
        $data = $this->DB->Query("select cipher from `ulab_material_to_request` WHERE `deal_id` = '{$dealId}'");
        $maxNumber = (int)$currentMax;  // Начинаем с переданного значения

        while ($row = $data->Fetch()) {
            if (preg_match('/\.(\d+)\//', $row['cipher'], $matches)) {
                $number = (int)$matches[1];
                if ($number > $maxNumber) {
                    $maxNumber = $number;
                }
            }
        }
        return $maxNumber + 1;
    }

    public function getProbeNotWorkAjax($dealId)
    {
        global $APPLICATION;
        $APPLICATION->RestartBuffer();

        $dealId = (int)$dealId;

        // Получаем все umtr.id по сделке, которые in_act=1 и ещё НЕ имеют записи в probe_to_lab
        $sql = $this->DB->Query("
        SELECT DISTINCT umtr.id
        FROM ulab_material_to_request umtr
        LEFT JOIN probe_to_lab ptl ON ptl.umtr_id = umtr.id
        WHERE umtr.deal_id = {$dealId}
          AND umtr.in_act = 1
          AND ptl.id IS NULL
    ");

        $probeIds = [];
        while ($row = $sql->Fetch()) {
            $probeIds[] = (int)$row['id'];
        }

        echo json_encode([
            'need_transfer' => !empty($probeIds) ? 'y' : 'n',
            'probe_ids'     => $probeIds,
        ], JSON_UNESCAPED_UNICODE);

        die();
    }


    public function checkActNumber($actNum)
    {
        $result = ['exists' => false];

        if (empty($actNum)) {
            return $result;
        }

        $currentYear = date('Y');

        // Ищем акты с таким номером в текущем году
        // ACT_DATE хранится в формате YYYY-MM-DD, поэтому используем YEAR() или LIKE
        $sql = $this->DB->Query("SELECT COUNT(*) as cnt FROM ACT_BASE WHERE ACT_NUM = '{$actNum}' AND YEAR(ACT_DATE) = '{$currentYear}'");

        $row = $sql->fetch();

        if ($row['cnt'] > 0) {
            $result['exists'] = true;
        }

        return $result;
    }
}
