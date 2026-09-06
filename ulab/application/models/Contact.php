<?php

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;

class Contact
{
    protected function conn()
    {
        return Application::getConnection();
    }

    private function normEmail(string $email): string
    {
        $email = trim($email);
        $email = mb_strtolower($email);
        return $email;
    }

    /**
     * Собирает контакты для формы:
     *  - 1-я строка: ФИО/телефон из requisites, email из SAVE_MAIL[0] (или RQ_EMAIL как fallback)
     *  - должность/коммент/галочка первой строки + все остальные строки из ba_tz_contacts
     *  - emails из SAVE_MAIL (ba_tz->addMail) подтягиваются как строки, если в таблице их нет
     */
    public function loadForTz(int $tzIdZ, array $clientCompany, array $baTz): array
    {
        $conn = $this->conn();

        // emails из ba_tz.SAVE_MAIL (у вас это уже подготовлено как $baTz['addMail'])
        $mails = $baTz['addMail'] ?? [];
        if (!is_array($mails)) $mails = [];

        // fallback для старых записей (если SAVE_MAIL пустой, но в requisites есть email)
        $rqEmail = (string)($clientCompany['RQ_EMAIL'] ?? '');
        if (empty($mails) && trim($rqEmail) !== '') {
            $mails = [trim($rqEmail)];
        }

        $mainEmail = (string)($mails[0] ?? '');
        if ($mainEmail === '' && trim($rqEmail) !== '') {
            $mainEmail = trim($rqEmail);
        }

        // main meta (POSITION/COMMENT/IN_DOC) из новой таблицы
        $mainMeta = $conn->query("
            SELECT ID, POSITION, COMMENT, IN_DOC
            FROM ba_tz_contacts
            WHERE TZ_ID_Z = ".(int)$tzIdZ." AND IS_MAIN = 'Y'
            LIMIT 1
        ")->fetch() ?: [];

        $result = [];

        // 1-я строка (legacy)
        $result[] = [
            'id'       => (int)($mainMeta['ID'] ?? 0),
            'is_main'  => 1,
            'name'     => (string)($clientCompany['RQ_NAME'] ?? ''),
            'position' => (string)($mainMeta['POSITION'] ?? ''),
            'phone'    => (string)($clientCompany['RQ_PHONE'] ?? ''),
            'email'    => $mainEmail,
            'comment'  => (string)($mainMeta['COMMENT'] ?? ''),
            'in_doc'   => (($mainMeta['IN_DOC'] ?? 'N') === 'Y') ? 1 : 0,
        ];

        // non-main rows из таблицы
        $rows = [];
        $rs = $conn->query("
            SELECT ID, SORT, CONTACT_NAME, POSITION, PHONE, EMAIL, COMMENT, IN_DOC
            FROM ba_tz_contacts
            WHERE TZ_ID_Z = ".(int)$tzIdZ." AND IS_MAIN = 'N'
            ORDER BY SORT ASC, ID ASC
        ");
        while ($r = $rs->fetch()) {
            $rows[] = $r;
        }

        // сгруппируем строки таблицы по email, чтобы восстановить порядок как в SAVE_MAIL
        $rowsByEmail = [];
        foreach ($rows as $r) {
            $e = $this->normEmail((string)$r['EMAIL']);
            if ($e === '') continue;
            if (!isset($rowsByEmail[$e])) $rowsByEmail[$e] = [];
            $rowsByEmail[$e][] = $r;
        }

        $usedRowIds = [];

        // Сначала добавим строки в порядке email'ов из SAVE_MAIL (начиная со 2-го)
        for ($i = 1; $i < count($mails); $i++) {
            $email = trim((string)$mails[$i]);
            if ($email === '') continue;

            $key = $this->normEmail($email);

            if (isset($rowsByEmail[$key]) && !empty($rowsByEmail[$key])) {
                // возьмём первую неиспользованную строку с таким email
                $r = array_shift($rowsByEmail[$key]);
                $usedRowIds[(int)$r['ID']] = true;

                $result[] = [
                    'id'       => (int)$r['ID'],
                    'is_main'  => 0,
                    'name'     => (string)$r['CONTACT_NAME'],
                    'position' => (string)$r['POSITION'],
                    'phone'    => (string)$r['PHONE'],
                    'email'    => (string)$r['EMAIL'],
                    'comment'  => (string)$r['COMMENT'],
                    'in_doc'   => ((string)$r['IN_DOC'] === 'Y') ? 1 : 0,
                ];
            } else {
                // строки в таблице нет — покажем виртуальную (после сохранения станет реальной)
                $result[] = [
                    'id' => 0,
                    'is_main' => 0,
                    'name' => '',
                    'position' => '',
                    'phone' => '',
                    'email' => $email,
                    'comment' => '',
                    'in_doc' => 0,
                ];
            }
        }

        // Потом добавим оставшиеся строки из таблицы, которые не попали через SAVE_MAIL
        foreach ($rows as $r) {
            $id = (int)$r['ID'];
            if (isset($usedRowIds[$id])) continue;

            $result[] = [
                'id'       => $id,
                'is_main'  => 0,
                'name'     => (string)$r['CONTACT_NAME'],
                'position' => (string)$r['POSITION'],
                'phone'    => (string)$r['PHONE'],
                'email'    => (string)$r['EMAIL'],
                'comment'  => (string)$r['COMMENT'],
                'in_doc'   => ((string)$r['IN_DOC'] === 'Y') ? 1 : 0,
            ];
        }

        return $result;
    }

    /**
     * Сохранение строк в ba_tz_contacts (main meta + CRUD non-main).
     * Этот метод используйте в insertUpdate() после updateTz/addTz.
     */
    public function saveForTz(int $tzIdZ, array $contacts): void
    {
        $conn = $this->conn();
        $sqlHelper = $conn->getSqlHelper();

        $main = $contacts[0] ?? [];
        $mainPos   = trim((string)($main['position'] ?? ''));
        $mainComm  = trim((string)($main['comment'] ?? ''));
        $mainInDoc = !empty($main['in_doc']) ? 'Y' : 'N';

        $now = (new DateTime())->format('Y-m-d H:i:s');

        $mainRow = $conn->query("
            SELECT ID FROM ba_tz_contacts
            WHERE TZ_ID_Z = ".(int)$tzIdZ." AND IS_MAIN = 'Y'
            LIMIT 1
        ")->fetch();

        if ($mainRow) {
            $conn->queryExecute("
                UPDATE ba_tz_contacts SET
                    POSITION = '".$sqlHelper->forSql($mainPos, 255)."',
                    COMMENT  = '".$sqlHelper->forSql($mainComm)."',
                    IN_DOC   = '".$sqlHelper->forSql($mainInDoc, 1)."',
                    DATE_UPDATE = '".$now."'
                WHERE ID = ".(int)$mainRow['ID']."
                LIMIT 1
            ");
        } else {
            $conn->queryExecute("
                INSERT INTO ba_tz_contacts
                    (TZ_ID_Z, IS_MAIN, SORT, POSITION, COMMENT, IN_DOC, DATE_CREATE, DATE_UPDATE)
                VALUES
                    (".(int)$tzIdZ.", 'Y', 0,
                     '".$sqlHelper->forSql($mainPos, 255)."',
                     '".$sqlHelper->forSql($mainComm)."',
                     '".$sqlHelper->forSql($mainInDoc, 1)."',
                     '".$now."', '".$now."')
            ");
        }

        // existing non-main ids
        $existingIds = [];
        $rs = $conn->query("
            SELECT ID FROM ba_tz_contacts
            WHERE TZ_ID_Z = ".(int)$tzIdZ." AND IS_MAIN = 'N'
        ");
        while ($r = $rs->fetch()) $existingIds[] = (int)$r['ID'];

        $keepIds = [];
        $sort = 10;

        for ($i = 1; $i < count($contacts); $i++) {
            $c = $contacts[$i];

            $id    = (int)($c['id'] ?? 0);
            $name  = trim((string)($c['name'] ?? ''));
            $pos   = trim((string)($c['position'] ?? ''));
            $phone = trim((string)($c['phone'] ?? ''));
            $email = trim((string)($c['email'] ?? ''));
            $comm  = trim((string)($c['comment'] ?? ''));
            $inDoc = !empty($c['in_doc']) ? 'Y' : 'N';

            if ($name === '' && $pos === '' && $phone === '' && $email === '' && $comm === '') {
                continue;
            }

            if ($id > 0 && in_array($id, $existingIds, true)) {
                $conn->queryExecute("
                    UPDATE ba_tz_contacts SET
                        SORT = ".(int)$sort.",
                        CONTACT_NAME = '".$sqlHelper->forSql($name, 255)."',
                        POSITION     = '".$sqlHelper->forSql($pos, 255)."',
                        PHONE        = '".$sqlHelper->forSql($phone, 50)."',
                        EMAIL        = '".$sqlHelper->forSql($email, 255)."',
                        COMMENT      = '".$sqlHelper->forSql($comm)."',
                        IN_DOC       = '".$sqlHelper->forSql($inDoc, 1)."',
                        DATE_UPDATE  = '".$now."'
                    WHERE ID = ".(int)$id."
                    LIMIT 1
                ");
                $keepIds[] = $id;
            } else {
                $conn->queryExecute("
                    INSERT INTO ba_tz_contacts
                        (TZ_ID_Z, IS_MAIN, SORT, CONTACT_NAME, POSITION, PHONE, EMAIL, COMMENT, IN_DOC, DATE_CREATE, DATE_UPDATE)
                    VALUES
                        (".(int)$tzIdZ.", 'N', ".(int)$sort.",
                         '".$sqlHelper->forSql($name, 255)."',
                         '".$sqlHelper->forSql($pos, 255)."',
                         '".$sqlHelper->forSql($phone, 50)."',
                         '".$sqlHelper->forSql($email, 255)."',
                         '".$sqlHelper->forSql($comm)."',
                         '".$sqlHelper->forSql($inDoc, 1)."',
                         '".$now."', '".$now."')
                ");
                $keepIds[] = (int)$conn->getInsertedId();
            }

            $sort += 10;
        }

        // delete removed
        $toDelete = array_diff($existingIds, $keepIds);
        foreach ($toDelete as $delId) {
            $conn->queryExecute("DELETE FROM ba_tz_contacts WHERE ID = ".(int)$delId." LIMIT 1");
        }
    }

    public function getMainMeta(int $tzIdZ): array
    {
        $conn = $this->conn();
        $row = $conn->query("
        SELECT POSITION, COMMENT, IN_DOC
        FROM ba_tz_contacts
        WHERE TZ_ID_Z = ".(int)$tzIdZ." AND IS_MAIN = 'Y'
        LIMIT 1
    ")->fetch();

        return $row ?: ['POSITION' => '', 'COMMENT' => '', 'IN_DOC' => 'N'];
    }

    public function getExtraRows(int $tzIdZ): array
    {
        $conn = $this->conn();

        $rows = [];
        $rs = $conn->query("
        SELECT ID, SORT, CONTACT_NAME, POSITION, PHONE, EMAIL, COMMENT, IN_DOC
        FROM ba_tz_contacts
        WHERE TZ_ID_Z = ".(int)$tzIdZ." AND IS_MAIN = 'N'
        ORDER BY SORT ASC, ID ASC
    ");
        while ($r = $rs->fetch()) {
            $has = trim((string)$r['CONTACT_NAME']) !== ''
                || trim((string)$r['POSITION']) !== ''
                || trim((string)$r['PHONE']) !== ''
                || trim((string)$r['EMAIL']) !== ''
                || trim((string)$r['COMMENT']) !== ''; // <-- чтобы строка с одним комментом тоже показывалась
            if ($has) $rows[] = $r;
        }

        return $rows;
    }

    public function getMarkedForDoc(int $tzIdZ, array $companyInformation, array $saveMailList): array
    {
        $conn = $this->conn();

        // email(0) из SAVE_MAIL
        $mails = is_array($saveMailList) ? $saveMailList : [];
        $mails = array_values(array_filter(array_map('trim', $mails), fn($v) => $v !== ''));
        $mainEmail = $mails[0] ?? trim((string)($companyInformation['RQ_EMAIL'] ?? ''));

        $result = [];

        // MAIN meta (позиция/коммент/флаг) из новой таблицы
        $mainRow = $conn->query("
        SELECT POSITION, IN_DOC
        FROM ba_tz_contacts
        WHERE TZ_ID_Z = ".(int)$tzIdZ." AND IS_MAIN='Y'
        LIMIT 1
    ")->fetch();

        // main включаем только если галка стоит
        if ($mainRow && $mainRow['IN_DOC'] === 'Y') {
            $result[] = [
                'name'     => (string)($companyInformation['RQ_NAME'] ?? ''),
                'position' => (string)($mainRow['POSITION'] ?? ''),
                'phone'    => (string)($companyInformation['RQ_PHONE'] ?? ''),
                'mail'     => (string)$mainEmail,
            ];
        }

        // EXTRA (только отмеченные)
        $rs = $conn->query("
        SELECT CONTACT_NAME, POSITION, PHONE, EMAIL
        FROM ba_tz_contacts
        WHERE TZ_ID_Z = ".(int)$tzIdZ." AND IS_MAIN='N' AND IN_DOC='Y'
        ORDER BY SORT ASC, ID ASC
    ");

        while ($r = $rs->fetch()) {
            $result[] = [
                'name'     => (string)$r['CONTACT_NAME'],
                'position' => (string)$r['POSITION'],
                'phone'    => (string)$r['PHONE'],
                'mail'     => (string)$r['EMAIL'],
            ];
        }

        // Если вообще ничего не отмечено — вернуть пусто (строго "только по галочкам")
        return $result;
    }

    public function hasAnyRows(int $tzIdZ): bool
    {
        $conn = $this->conn();
        return (bool)$conn->query("
            SELECT 1
            FROM ba_tz_contacts
            WHERE TZ_ID_Z = ".(int)$tzIdZ."
            LIMIT 1
        ")->fetch();
    }

    public function getMainMetaRow(int $tzIdZ): ?array
    {
        $conn = $this->conn();
        $row = $conn->query("
            SELECT POSITION, COMMENT, IN_DOC
            FROM ba_tz_contacts
            WHERE TZ_ID_Z = ".(int)$tzIdZ." AND IS_MAIN='Y'
            LIMIT 1
        ")->fetch();

        return $row ?: null;
    }

    public function getMainMetaRow2(int $tzIdZ): ?array
    {
        $conn = $this->conn();
        $row = $conn->query("
            SELECT POSITION, COMMENT, IN_DOC
            FROM ba_tz_contacts
            WHERE TZ_ID_Z = ".(int)$tzIdZ." AND IS_MAIN='Y'
            LIMIT 1
        ")->fetch();

        return $row ?: null;
    }

    public function getExtraRowsMarked(int $tzIdZ): array
    {
        $conn = $this->conn();
        $rows = [];

        $rs = $conn->query("
            SELECT CONTACT_NAME, POSITION, PHONE, EMAIL, COMMENT
            FROM ba_tz_contacts
            WHERE TZ_ID_Z = ".(int)$tzIdZ."
              AND IS_MAIN='N'
              AND IN_DOC='Y'
            ORDER BY SORT ASC, ID ASC
        ");

        while ($r = $rs->fetch()) {
            $rows[] = $r;
        }

        return $rows;
    }

    public function copyFromTz(int $sourceTzIdZ, int $newTzIdZ): void
    {
        $conn = $this->conn();

        // на всякий случай чистим (если вдруг повторный запуск)
        $conn->queryExecute("
            DELETE FROM ba_tz_contacts
            WHERE TZ_ID_Z = ".(int)$newTzIdZ."
        ");

        // копируем 1-в-1 все строки (main + extra), ID автоинкремент создастся новый
        // DATE_CREATE пусть ставится дефолтом, DATE_UPDATE можно не трогать
        $conn->queryExecute("
            INSERT INTO ba_tz_contacts
                (TZ_ID_Z, IS_MAIN, SORT, CONTACT_NAME, POSITION, PHONE, EMAIL, COMMENT, IN_DOC)
            SELECT
                ".(int)$newTzIdZ." AS TZ_ID_Z,
                IS_MAIN, SORT, CONTACT_NAME, POSITION, PHONE, EMAIL, COMMENT, IN_DOC
            FROM ba_tz_contacts
            WHERE TZ_ID_Z = ".(int)$sourceTzIdZ."
        ");
    }
}