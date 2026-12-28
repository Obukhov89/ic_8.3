<?php

/**
 * Модель «Согласование счетов».
 * Маршрут собирается при отправке из констант ниже (последовательное согласование).
 * Совместимо с PHP 7.4.
 */
class InvoiceConfirm extends Model
{
    const TYPES = [
        1 => 'Счет',
        2 => 'Счет на поверку',
        3 => 'Счет на обучение',
    ];

    const STATUS_DRAFT    = 'draft';
    const STATUS_REVIEW   = 'review';
    const STATUS_REJECTED = 'rejected';
    const STATUS_APPROVED = 'approved'; // согласован, ждёт исполнения
    const STATUS_DONE     = 'done';

    const STATUSES = [
        self::STATUS_DRAFT    => 'Черновик',
        self::STATUS_REVIEW   => 'На согласовании',
        self::STATUS_REJECTED => 'Отклонён',
        self::STATUS_APPROVED => 'Согласован',
        self::STATUS_DONE     => 'Исполнен',
    ];

    const ROLE_APPROVER = 'approver';
    const ROLE_EXECUTOR = 'executor';
    const ROLE_OBSERVER = 'observer';

    // Пользователи
    const SENDER_ID      = 61;   // от чьего имени уходят уведомления
    const EXECUTOR_ID    = 300;  // гл. бухгалтер: «Исполнено», видит все счета
    const MOLCHANOVA     = 33;
    const ALEKSEEVA      = 222;  // руководитель ОК
    const AKHMEDYANOV    = 53;   // руководитель НИЦ
    const LAVRENTYEVA    = 43;   // руководитель ОСК-О
    const SHISHKINA      = 27;   // руководитель ОСК-Д
    const TORUBAROVA     = 287;
    const AKHTYAMOV      = 8;    // только наблюдатель
    const SAKANTSEV      = 26;   // наблюдатель для ОСК-О и ОСК-Д
    const DUNAEV         = 100;

    /** Доп. согласующие после Молчановой (Ахтямов исключён по договорённости) */
    const EXTRA_APPROVERS = [
        1 => [],
        2 => [],
        3 => [self::TORUBAROVA],
    ];

    /** ИЦ: подразделения (ba_laba.short_name), где «руководителем» выступает Молчанова */
    const IC_HEAD_MOLCHANOVA_DEPS = ['ОПС'];
    /** ИЦ: подразделения с фиксированным руководителем */
    const IC_HEAD_FIXED_DEPS = ['ОК' => self::ALEKSEEVA, 'НИЦ' => self::AKHMEDYANOV];

    const PER_PAGE = 50;

    // ---------------------------------------------------------------- утилиты

    private function sql($value): string
    {
        return $this->DB->ForSql((string)$value);
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    public function getUserName(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }
        $row = $this->DB->Query("SELECT LAST_NAME, NAME FROM b_user WHERE ID = {$userId}")->Fetch();

        return $row ? trim($row['LAST_NAME'] . ' ' . $row['NAME']) : "ID {$userId}";
    }

    public function getUrl(int $id): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';

        return $https . '://' . $_SERVER['HTTP_HOST'] . URI . '/invoiceconfirm/card/' . $id;
    }

    private function notify(int $toUserId, string $message): void
    {
        if ($toUserId <= 0 || $toUserId === self::SENDER_ID) {
            return;
        }
        if (!CModule::IncludeModule('im')) {
            return;
        }
        try {
            CIMMessenger::Add([
                'TO_USER_ID'   => $toUserId,
                'FROM_USER_ID' => self::SENDER_ID,
                'MESSAGE'      => $message,
                'MESSAGE_TYPE' => 'P',
                'SYSTEM'       => 'N',
            ]);
        } catch (\Throwable $e) {
            // уведомление не должно ломать согласование
        }
    }

    private function invoiceLink(array $inv): string
    {
        $type = self::TYPES[(int)$inv['type_id']] ?? '';

        return "{$type} [URL=" . $this->getUrl((int)$inv['id']) . "]{$inv['number']}[/URL]";
    }

    private function addHistory(int $invoiceId, int $userId, string $action, string $comment = ''): void
    {
        $this->DB->Query(
            "INSERT INTO invoice_confirm_history (invoice_id, user_id, action, comment, `date`)
             VALUES ({$invoiceId}, {$userId}, '{$this->sql($action)}', '{$this->sql($comment)}', '{$this->now()}')"
        );
    }

    // ------------------------------------------------- подразделение и маршрут

    private function getUserDepId(int $userId): int
    {
        $res = $this->DB->Query("SELECT `UF_DEPARTMENT` AS depId FROM `b_uts_user` WHERE `VALUE_ID` = {$userId}")->Fetch();
        $tmp = !empty($res['depId']) ? @unserialize($res['depId']) : [];

        return (is_array($tmp) && !empty($tmp[0])) ? (int)$tmp[0] : 0;
    }

    /**
     * Подразделение инициатора, «организация» (IC / OSK_O / OSK_D) и непосредственный руководитель.
     */
    public function getUserContext(int $userId): array
    {
        $depId = $this->getUserDepId($userId);
        $lab = $depId > 0
            ? $this->DB->Query("SELECT ID, short_name, HEAD_ID FROM ba_laba WHERE id_dep = {$depId}")->Fetch()
            : false;

        $name   = $lab ? trim((string)$lab['short_name']) : '';
        $nameUp = mb_strtoupper($name);

        if ($nameUp === 'ОСК-О') {
            $org  = 'OSK_O';
            $head = self::LAVRENTYEVA;
        } elseif ($nameUp === 'ОСК-Д') {
            $org  = 'OSK_D';
            $head = self::SHISHKINA;
        } else {
            $org  = 'IC';
            $head = $lab ? (int)$lab['HEAD_ID'] : 0;

            $isLab = $lab && in_array((int)$lab['ID'], array_values(Requirement::LABS), true);
            $isDunaevDep = $userId === self::DUNAEV
                || ($depId > 0 && $depId === $this->getUserDepId(self::DUNAEV));

            if (isset(self::IC_HEAD_FIXED_DEPS[$nameUp])) {
                $head = self::IC_HEAD_FIXED_DEPS[$nameUp];
            } elseif (in_array($nameUp, self::IC_HEAD_MOLCHANOVA_DEPS, true) || $isLab || $isDunaevDep) {
                $head = self::MOLCHANOVA;
            }
        }

        return ['dep_id' => $depId, 'dep_name' => $name, 'org' => $org, 'head_id' => $head];
    }

    /**
     * @return array список шагов [['role'=>, 'user_id'=>], ...] либо ['error' => '...']
     */
    public function buildRoute(int $typeId, array $ctx, int $initiatorId): array
    {
        if (!isset(self::TYPES[$typeId])) {
            return ['error' => 'Неизвестный тип счета'];
        }
        if ((int)$ctx['head_id'] <= 0) {
            return ['error' => 'Не удалось определить непосредственного руководителя инициатора'];
        }

        $candidates = [(int)$ctx['head_id']];
        if ($ctx['org'] === 'IC') {
            $candidates[] = self::MOLCHANOVA;
        }
        foreach (self::EXTRA_APPROVERS[$typeId] as $uid) {
            $candidates[] = $uid;
        }

        $approvers = [];
        foreach ($candidates as $uid) {
            // инициатор сам себе не согласует; дубли убираем
            if ($uid <= 0 || $uid === $initiatorId || in_array($uid, $approvers, true)) {
                continue;
            }
            $approvers[] = $uid;
        }

        $observers = [self::AKHTYAMOV];
        if ($ctx['org'] !== 'IC') {
            $observers[] = self::SAKANTSEV;
        }

        $steps = [];
        foreach ($approvers as $uid) {
            $steps[] = ['role' => self::ROLE_APPROVER, 'user_id' => $uid];
        }
        $steps[] = ['role' => self::ROLE_EXECUTOR, 'user_id' => self::EXECUTOR_ID];
        foreach ($observers as $uid) {
            if ($uid !== $initiatorId) {
                $steps[] = ['role' => self::ROLE_OBSERVER, 'user_id' => $uid];
            }
        }

        return $steps;
    }

    // ------------------------------------------------------------------ чтение

    public function get(int $id)
    {
        return $this->DB->Query(
            "SELECT i.*, CONCAT(u.LAST_NAME, ' ', u.NAME) AS initiator_name
             FROM invoice_confirm i
             LEFT JOIN b_user u ON u.ID = i.initiator_id
             WHERE i.id = {$id}"
        )->Fetch();
    }

    public function getSteps(int $id): array
    {
        $res = $this->DB->Query(
            "SELECT s.*, CONCAT(u.LAST_NAME, ' ', u.NAME) AS user_name
             FROM invoice_confirm_step s
             LEFT JOIN b_user u ON u.ID = s.user_id
             WHERE s.invoice_id = {$id}
             ORDER BY FIELD(s.role, 'approver', 'executor', 'observer'), s.sort"
        );
        $result = [];
        while ($row = $res->Fetch()) {
            $result[] = $row;
        }

        return $result;
    }

    public function getHistory(int $id): array
    {
        $res = $this->DB->Query(
            "SELECT h.*, CONCAT(u.LAST_NAME, ' ', u.NAME) AS user_name
             FROM invoice_confirm_history h
             LEFT JOIN b_user u ON u.ID = h.user_id
             WHERE h.invoice_id = {$id}
             ORDER BY h.id"
        );
        $result = [];
        while ($row = $res->Fetch()) {
            $result[] = $row;
        }

        return $result;
    }

    public function canView(array $inv, int $userId): bool
    {
        if ((int)$inv['initiator_id'] === $userId) {
            return true;
        }
        if ($inv['status'] === self::STATUS_DRAFT) {
            return false;
        }
        if ($userId === self::EXECUTOR_ID) {
            return true;
        }
        $row = $this->DB->Query(
            "SELECT id FROM invoice_confirm_step WHERE invoice_id = " . (int)$inv['id'] . " AND user_id = {$userId} LIMIT 1"
        )->Fetch();

        return (bool)$row;
    }

    public function canEdit(array $inv, int $userId): bool
    {
        return (int)$inv['initiator_id'] === $userId
            && in_array($inv['status'], [self::STATUS_DRAFT, self::STATUS_REJECTED], true);
    }

    /** Активный шаг текущего пользователя (согласующий или исполнитель) либо null */
    public function getActiveStepFor(int $invoiceId, int $userId)
    {
        $row = $this->DB->Query(
            "SELECT * FROM invoice_confirm_step
             WHERE invoice_id = {$invoiceId} AND user_id = {$userId} AND status = 'active' LIMIT 1"
        )->Fetch();

        return $row ?: null;
    }

    /**
     * Журнал: свои счета + счета, где пользователь в маршруте; гл. бухгалтер видит все (кроме чужих черновиков).
     */
    public function getList(int $userId, array $filter = [], int $page = 1): array
    {
        $isExec = $userId === self::EXECUTOR_ID ? 1 : 0;

        $where = "(i.initiator_id = {$userId} OR (i.status <> 'draft' AND ({$isExec} = 1 OR EXISTS (
                    SELECT 1 FROM invoice_confirm_step s WHERE s.invoice_id = i.id AND s.user_id = {$userId}))))";

        if (!empty($filter['status']) && isset(self::STATUSES[$filter['status']])) {
            $where .= " AND i.status = '{$this->sql($filter['status'])}'";
        }
        if (!empty($filter['type_id']) && isset(self::TYPES[(int)$filter['type_id']])) {
            $where .= " AND i.type_id = " . (int)$filter['type_id'];
        }
        if (!empty($filter['search'])) {
            $where .= " AND i.number LIKE '%{$this->sql(trim($filter['search']))}%'";
        }
        if (!empty($filter['date_from']) && strtotime($filter['date_from'])) {
            $where .= " AND i.date_create >= '" . date('Y-m-d', strtotime($filter['date_from'])) . " 00:00:00'";
        }
        if (!empty($filter['date_to']) && strtotime($filter['date_to'])) {
            $where .= " AND i.date_create <= '" . date('Y-m-d', strtotime($filter['date_to'])) . " 23:59:59'";
        }

        $total  = (int)($this->DB->Query("SELECT COUNT(*) AS cnt FROM invoice_confirm i WHERE {$where}")->Fetch()['cnt'] ?? 0);
        $page   = max(1, $page);
        $offset = ($page - 1) * self::PER_PAGE;
        $perPage = self::PER_PAGE;

        $res = $this->DB->Query(
            "SELECT i.*, CONCAT(u.LAST_NAME, ' ', u.NAME) AS initiator_name,
                    CONCAT(cu.LAST_NAME, ' ', cu.NAME) AS current_user_name
             FROM invoice_confirm i
             LEFT JOIN b_user u ON u.ID = i.initiator_id
             LEFT JOIN invoice_confirm_step cs ON cs.invoice_id = i.id AND cs.status = 'active'
             LEFT JOIN b_user cu ON cu.ID = cs.user_id
             WHERE {$where}
             ORDER BY i.id DESC
             LIMIT {$offset}, {$perPage}"
        );

        $rows = [];
        while ($row = $res->Fetch()) {
            $row['type_name']   = self::TYPES[(int)$row['type_id']] ?? '';
            $row['status_name'] = self::STATUSES[$row['status']] ?? $row['status'];
            $rows[] = $row;
        }

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / self::PER_PAGE))];
    }

    // ------------------------------------------------------------------ запись

    /** @return string текст ошибки или '' */
    public function validate(array $data): string
    {
        if (trim((string)($data['number'] ?? '')) === '') {
            return 'Укажите наименование (номер) счета';
        }
        if (!isset($data['amount']) || (float)$data['amount'] <= 0) {
            return 'Укажите сумму счета';
        }
        if (trim((string)($data['description'] ?? '')) === '') {
            return 'Укажите краткое описание';
        }
        if (!isset(self::TYPES[(int)($data['type_id'] ?? 0)])) {
            return 'Выберите тип счета';
        }

        return '';
    }

    /** Создание или правка (только черновик/отклонённый, только инициатором) */
    public function save(int $id, array $data, int $userId): array
    {
        $error = $this->validate($data);
        if ($error !== '') {
            return ['ok' => false, 'error' => $error];
        }

        $number = $this->sql(trim($data['number']));
        $amount = number_format((float)$data['amount'], 2, '.', '');
        $desc   = $this->sql(trim($data['description']));
        $typeId = (int)$data['type_id'];

        if ($id <= 0) {
            $this->DB->Query(
                "INSERT INTO invoice_confirm (number, amount, description, type_id, initiator_id, status, date_create)
                 VALUES ('{$number}', {$amount}, '{$desc}', {$typeId}, {$userId}, 'draft', '{$this->now()}')"
            );

            return ['ok' => true, 'id' => (int)$this->DB->LastID()];
        }

        $inv = $this->get($id);
        if (!$inv || !$this->canEdit($inv, $userId)) {
            return ['ok' => false, 'error' => 'Редактирование счета недоступно'];
        }

        $this->DB->Query(
            "UPDATE invoice_confirm SET number = '{$number}', amount = {$amount}, description = '{$desc}', type_id = {$typeId}
             WHERE id = {$id}"
        );

        return ['ok' => true, 'id' => $id];
    }

    public function send(int $id, int $userId): array
    {
        $inv = $this->get($id);
        if (!$inv || (int)$inv['initiator_id'] !== $userId) {
            return ['ok' => false, 'error' => 'Счет не найден или нет прав'];
        }
        if (!$this->canEdit($inv, $userId)) {
            return ['ok' => false, 'error' => 'Счет уже отправлен на согласование'];
        }
        $error = $this->validate($inv);
        if ($error !== '') {
            return ['ok' => false, 'error' => $error];
        }

        $ctx   = $this->getUserContext($userId);
        $steps = $this->buildRoute((int)$inv['type_id'], $ctx, $userId);
        if (isset($steps['error'])) {
            return ['ok' => false, 'error' => $steps['error']];
        }

        $this->DB->Query("DELETE FROM invoice_confirm_step WHERE invoice_id = {$id}");

        $sort = 0;
        foreach ($steps as $step) {
            $sort++;
            $status = $step['role'] === self::ROLE_OBSERVER ? 'observer' : 'wait';
            $this->DB->Query(
                "INSERT INTO invoice_confirm_step (invoice_id, sort, role, user_id, status)
                 VALUES ({$id}, {$sort}, '{$step['role']}', " . (int)$step['user_id'] . ", '{$status}')"
            );
        }

        $depName = $this->sql($ctx['dep_name']);
        $this->DB->Query(
            "UPDATE invoice_confirm
             SET status = 'review', dep_id = " . (int)$ctx['dep_id'] . ", dep_name = '{$depName}',
                 date_send = '{$this->now()}', reject_reason = NULL
             WHERE id = {$id}"
        );
        $this->addHistory($id, $userId, 'send');

        $text = "Вам поступил счет (" . $this->invoiceLink($inv) . ") на согласование";

        // наблюдатели — сразу
        foreach ($steps as $step) {
            if ($step['role'] === self::ROLE_OBSERVER) {
                $this->DB->Query(
                    "UPDATE invoice_confirm_step SET date_notify = '{$this->now()}'
                     WHERE invoice_id = {$id} AND user_id = " . (int)$step['user_id'] . " AND role = 'observer'"
                );
                $this->notify((int)$step['user_id'], $text);
            }
        }

        $this->activateNext($id, $inv);

        return ['ok' => true];
    }

    /** Активирует следующий шаг (согласующий/исполнитель) и уведомляет его */
    private function activateNext(int $id, array $inv): void
    {
        $next = $this->DB->Query(
            "SELECT * FROM invoice_confirm_step
             WHERE invoice_id = {$id} AND role IN ('approver', 'executor') AND status = 'wait'
             ORDER BY sort LIMIT 1"
        )->Fetch();

        if (!$next) {
            return;
        }

        $this->DB->Query(
            "UPDATE invoice_confirm_step SET status = 'active', date_notify = '{$this->now()}' WHERE id = " . (int)$next['id']
        );
        $this->notify((int)$next['user_id'], "Вам поступил счет (" . $this->invoiceLink($inv) . ") на согласование");
    }

    public function approve(int $id, int $userId): array
    {
        $inv  = $this->get($id);
        $step = $inv ? $this->getActiveStepFor($id, $userId) : null;

        if (!$step || $step['role'] !== self::ROLE_APPROVER) {
            return ['ok' => false, 'error' => 'Согласование недоступно'];
        }

        $this->DB->Query(
            "UPDATE invoice_confirm_step SET status = 'approved', date_reply = '{$this->now()}' WHERE id = " . (int)$step['id']
        );
        $this->addHistory($id, $userId, 'approve');

        $left = $this->DB->Query(
            "SELECT id FROM invoice_confirm_step WHERE invoice_id = {$id} AND role = 'approver' AND status <> 'approved' LIMIT 1"
        )->Fetch();

        if (!$left) {
            $this->DB->Query("UPDATE invoice_confirm SET status = 'approved' WHERE id = {$id}");
        }

        $this->activateNext($id, $inv);

        return ['ok' => true];
    }

    public function reject(int $id, int $userId, string $comment): array
    {
        $comment = trim($comment);
        if ($comment === '') {
            return ['ok' => false, 'error' => 'Укажите причину отклонения'];
        }

        $inv  = $this->get($id);
        $step = $inv ? $this->getActiveStepFor($id, $userId) : null;

        if (!$step || $step['role'] !== self::ROLE_APPROVER) {
            return ['ok' => false, 'error' => 'Отклонение недоступно'];
        }

        $c = $this->sql($comment);
        $this->DB->Query(
            "UPDATE invoice_confirm_step SET status = 'rejected', date_reply = '{$this->now()}', comment = '{$c}'
             WHERE id = " . (int)$step['id']
        );
        $this->DB->Query("UPDATE invoice_confirm SET status = 'rejected', reject_reason = '{$c}' WHERE id = {$id}");
        $this->addHistory($id, $userId, 'reject', $comment);

        $this->notify(
            (int)$inv['initiator_id'],
            "Счет (" . $this->invoiceLink($inv) . ") отклонен пользователем " . $this->getUserName($userId) . ". Причина: {$comment}"
        );

        return ['ok' => true];
    }

    public function done(int $id, int $userId): array
    {
        $inv  = $this->get($id);
        $step = $inv ? $this->getActiveStepFor($id, $userId) : null;

        if (!$step || $step['role'] !== self::ROLE_EXECUTOR || $userId !== self::EXECUTOR_ID) {
            return ['ok' => false, 'error' => 'Действие «Исполнено» недоступно'];
        }

        $this->DB->Query(
            "UPDATE invoice_confirm_step SET status = 'done', date_reply = '{$this->now()}' WHERE id = " . (int)$step['id']
        );
        $this->DB->Query("UPDATE invoice_confirm SET status = 'done', date_done = '{$this->now()}' WHERE id = {$id}");
        $this->addHistory($id, $userId, 'done');

        return ['ok' => true];
    }
}