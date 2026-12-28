<?php

use Bitrix\Crm\EntityBankDetail;
use Bitrix\Crm\EntityRequisite;
use Bitrix\Main\Loader;

/**
 * Справочник контрагентов (компании CRM + их реквизиты)
 */
class Counterparty extends Model
{
    /** соответствие полей формы и полей реквизитов */
    const REQUISITE_MAP = [
        'CompanyFullName' => 'RQ_COMPANY_FULL_NAME',
        'INN'             => 'RQ_INN',
        'KPP'             => 'RQ_KPP',
        'OGRNIP'          => 'RQ_OGRNIP',
        'OGRN'            => 'RQ_OGRN',
        'ADDR'            => 'RQ_ACCOUNTANT',
        'mailingAddress'  => 'RQ_COMPANY_NAME',
        'EMAIL'           => 'RQ_FIRST_NAME',
        'Position2'       => 'RQ_COMPANY_REG_DATE',
        'DirectorFIO'     => 'RQ_DIRECTOR',
        'RaschSchet'      => 'RQ_ACC_NUM',
        'KSchet'          => 'RQ_COR_ACC_NUM',
        'BIK'             => 'RQ_BIK',
        'BankName'        => 'RQ_BANK_NAME',
        'l_schet'         => 'COMMENTS',
    ];

    const BANK_FIELDS = ['RQ_ACC_NUM', 'RQ_COR_ACC_NUM', 'RQ_BIK', 'RQ_BANK_NAME', 'COMMENTS'];

    public function __construct()
    {
        parent::__construct();
        Loader::includeModule('crm');
    }

    private function fromSql(): string
    {
        $type = (int)CCrmOwnerType::Company;

        // берем по одному реквизиту на компанию, что бы не было повторов в списках
        return "FROM b_crm_company c
            LEFT JOIN b_crm_requisite r ON r.ID = (
                SELECT MIN(r2.ID) FROM b_crm_requisite r2
                WHERE r2.ENTITY_ID = c.ID AND r2.ENTITY_TYPE_ID = {$type}
            )";
    }

    private function whereSql(string $name, string $inn): string
    {
        $where = ['1 = 1'];

        // нестрогий поиск: каждое слово должно встретиться в наименовании
        foreach (preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $word = $this->DB->ForSql(addcslashes($word, '%_'));
            $where[] = "c.TITLE LIKE '%{$word}%'";
        }

        $inn = preg_replace('/\D/', '', $inn);
        if ($inn !== '') {
            $where[] = "r.RQ_INN LIKE '{$inn}%'";
        }

        return implode(' AND ', $where);
    }

    public function getList(string $name = '', string $inn = '', int $limit = 20, int $offset = 0, string $orderBy = 'TITLE', string $orderDir = 'asc'): array
    {
        $result = [];
        $where = $this->whereSql($name, $inn);
        $from = $this->fromSql();

        // сортировка только по разрешенным колонкам
        $columns = ['TITLE' => 'c.TITLE', 'INN' => 'r.RQ_INN', 'KPP' => 'r.RQ_KPP'];
        $order = $columns[$orderBy] ?? 'c.TITLE';
        $dir = strtolower($orderDir) === 'desc' ? 'DESC' : 'ASC';
        // limit = -1 - все записи
        $limitSql = $limit > 0 ? 'LIMIT ' . max(0, $offset) . ", {$limit}" : '';

        $rows = $this->DB->Query(
            "SELECT c.ID, c.TITLE, r.RQ_INN AS INN, r.RQ_KPP AS KPP
             {$from} WHERE {$where} ORDER BY {$order} {$dir}, c.ID {$limitSql}"
        );

        while ($row = $rows->Fetch()) {
            $result[] = $row;
        }

        return $result;
    }

    public function getCount(string $name = '', string $inn = ''): int
    {
        $where = $this->whereSql($name, $inn);
        $from = $this->fromSql();
        $row = $this->DB->Query("SELECT COUNT(*) AS CNT {$from} WHERE {$where}")->Fetch();

        return (int)$row['CNT'];
    }

    public function getById(int $id): array
    {
        if ($id <= 0) {
            return [];
        }

        $from = $this->fromSql();
        $row = $this->DB->Query(
            "SELECT c.ID, c.TITLE, r.RQ_INN AS INN, r.RQ_KPP AS KPP {$from} WHERE c.ID = {$id}"
        )->Fetch();

        return $row ?: [];
    }

    private function getRequisiteRow(int $companyId): array
    {
        $requisite = new EntityRequisite();

        $row = $requisite->getList([
            'filter' => ['ENTITY_ID' => $companyId, 'ENTITY_TYPE_ID' => CCrmOwnerType::Company],
            'order'  => ['ID' => 'ASC'],
        ])->fetch();

        return $row ?: [];
    }

    /**
     * ИП и "должность в родительном падеже" (в реквизитах CRM таких полей нет).
     * Если в справочнике еще не сохранялись - берем из последней заявки компании.
     */
    public function getInfo(int $companyId): array
    {
        $row = $this->DB->Query(
            "SELECT check_ip, position_genitive FROM ulab_counterparty_info WHERE company_id = {$companyId}"
        )->Fetch();

        if (!$row) {
            $row = $this->DB->Query(
                "SELECT CHECK_IP AS check_ip, POSIT_LEADS AS position_genitive
                 FROM ba_tz WHERE COMPANY_ID = {$companyId} ORDER BY ID_Z DESC LIMIT 1"
            )->Fetch();
        }

        return [
            'check_ip'         => (int)($row['check_ip'] ?? 0),
            'PositionGenitive' => (string)($row['position_genitive'] ?? ''),
        ];
    }

    /**
     * Данные карточки контрагента в именах полей формы
     */
    public function getCard(int $id): array
    {
        $company = $this->getById($id);
        if (empty($company)) {
            return [];
        }

        $companyModel = new Company();
        $requisite = $companyModel->getRequisiteByCompanyId($id);

        $data = ['id' => $id, 'company' => $company['TITLE']];

        foreach (self::REQUISITE_MAP as $field => $column) {
            $data[$field] = (string)($requisite[$column] ?? '');
        }

        $data['ACTUAL_ADDRESS'] = (string)($requisite['address'][1]['ADDRESS_1'] ?? '');
        $data['ACTS_BASIS']     = (string)($requisite['address'][1]['ADDRESS_2'] ?? '');

        return array_merge($data, $this->getInfo($id));
    }

    public function findDuplicate(string $inn, string $kpp, int $excludeId = 0): array
    {
        $inn = $this->DB->ForSql(trim($inn));
        $kpp = $this->DB->ForSql(mb_strtoupper(trim($kpp)));
        $type = (int)CCrmOwnerType::Company;

        if ($inn === '') {
            return [];
        }

        // пустой КПП (ИП) - тоже значение
        $row = $this->DB->Query(
            "SELECT c.ID, c.TITLE, r.RQ_INN AS INN, r.RQ_KPP AS KPP
             FROM b_crm_requisite r
             INNER JOIN b_crm_company c ON c.ID = r.ENTITY_ID
             WHERE r.ENTITY_TYPE_ID = {$type}
                AND TRIM(r.RQ_INN) = '{$inn}'
                AND UPPER(TRIM(COALESCE(r.RQ_KPP, ''))) = '{$kpp}'
                AND c.ID <> {$excludeId}
             LIMIT 1"
        )->Fetch();

        return $row ?: [];
    }

    /**
     * @return string - текст ошибки или пустая строка
     */
    public function validate(array $data, int $id = 0): string
    {
        $name = trim((string)($data['company'] ?? ''));
        $inn  = trim((string)($data['INN'] ?? ''));
        $kpp  = mb_strtoupper(trim((string)($data['KPP'] ?? '')));
        $isIp = !empty($data['check_ip']) || strlen($inn) === 12;

        if ($name === '') {
            return 'Поле «Клиент» обязательно для заполнения';
        }
        if (!preg_match('/^(\d{9}|\d{10}|\d{12})$/', $inn)) {
            return 'Поле «ИНН» обязательно и должно содержать 9, 10 или 12 цифр';
        }
        // у ИП (и 9-значных номеров) КПП не бывает
        if ($kpp === '' && !$isIp && strlen($inn) === 10) {
            return 'Поле «КПП» обязательно для заполнения';
        }

        // старые записи с неизменными ИНН/КПП не блокируем
        $current = $id > 0 ? $this->getById($id) : [];
        if (!empty($current)
            && trim((string)$current['INN']) === $inn
            && mb_strtoupper(trim((string)$current['KPP'])) === $kpp
        ) {
            return '';
        }

        if ($kpp !== '' && !preg_match('/^\d{4}[0-9A-Z]{2}\d{3}$/', $kpp)) {
            return 'КПП должен состоять из 9 знаков';
        }

        $double = $this->findDuplicate($inn, $kpp, $id);
        if (!empty($double)) {
            return "Контрагент с таким ИНН и КПП уже есть в справочнике: {$double['TITLE']} (ID {$double['ID']})";
        }

        return '';
    }

    /**
     * Создание (id = 0) или изменение контрагента
     * @return array ['success' => bool, 'id' => int, 'error' => string]
     */
    public function save(array $data, int $id = 0): array
    {
        // блокировка, что бы два пользователя не создали дубль одновременно
        $lock = $this->DB->Query("SELECT GET_LOCK('ulab_counterparty_save', 10) AS L")->Fetch();
        if ((int)$lock['L'] !== 1) {
            return ['success' => false, 'id' => $id, 'error' => 'Справочник занят, повторите сохранение'];
        }

        try {
            return $this->saveLocked($data, $id);
        } finally {
            $this->DB->Query("SELECT RELEASE_LOCK('ulab_counterparty_save')");
        }
    }

    private function saveLocked(array $data, int $id): array
    {
        $fail = function (string $error) use ($id) {
            return ['success' => false, 'id' => $id, 'error' => $error];
        };

        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = trim($value);
            }
        }
        $data['KPP'] = mb_strtoupper((string)($data['KPP'] ?? ''));

        $error = $this->validate($data, $id);
        if ($error !== '') {
            return $fail($error);
        }

        $company = new CCrmCompany(false);
        $fields = ['TITLE' => $data['company']];

        if ($id > 0) {
            if (empty($this->getById($id))) {
                return $fail('Контрагент не найден');
            }
            if (!$company->Update($id, $fields)) {
                return $fail('Не удалось изменить контрагента: ' . $company->LAST_ERROR);
            }
            $companyId = $id;
        } else {
            $companyId = (int)$company->Add($fields);
            if ($companyId <= 0) {
                return $fail('Не удалось создать контрагента: ' . $company->LAST_ERROR);
            }
        }

        $values = ['NAME' => $data['company']];
        foreach (self::REQUISITE_MAP as $field => $column) {
            $values[$column] = (string)($data[$field] ?? '');
        }
        $values['RQ_ADDR'] = [
            1 => [
                'ADDRESS_1' => (string)($data['ACTUAL_ADDRESS'] ?? ''),
                'ADDRESS_2' => (string)($data['ACTS_BASIS'] ?? ''),
                'REGION'    => (string)($data['OGRNIP'] ?? ''),
            ],
        ];

        $error = $this->saveRequisite($companyId, $values);
        if ($error !== '') {
            // не оставляем пустую компанию без реквизитов
            if ($id === 0) {
                $company->Delete($companyId);
            }
            return $fail($error);
        }

        $checkIp = !empty($data['check_ip']) ? 1 : 0;
        $genitive = $this->DB->ForSql((string)($data['PositionGenitive'] ?? ''));
        $this->DB->Query(
            "INSERT INTO ulab_counterparty_info (company_id, check_ip, position_genitive)
             VALUES ({$companyId}, {$checkIp}, '{$genitive}')
             ON DUPLICATE KEY UPDATE check_ip = {$checkIp}, position_genitive = '{$genitive}'"
        );

        return ['success' => true, 'id' => $companyId, 'error' => ''];
    }

    /**
     * Обновляет реквизиты без удаления: незатронутые поля (в т.ч. контакты) сохраняются
     */
    private function saveRequisite(int $companyId, array $values): string
    {
        $requisite = new EntityRequisite();
        $current = $this->getRequisiteRow($companyId);

        if (!empty($current)) {
            $requisiteId = (int)$current['ID'];
            $result = $requisite->update($requisiteId, $values);
        } else {
            $result = $requisite->add($values + [
                'ENTITY_ID'      => $companyId,
                'ENTITY_TYPE_ID' => CCrmOwnerType::Company,
                'PRESET_ID'      => 1,
                'SORT'           => 500,
                'ACTIVE'         => 'Y',
            ]);
            $requisiteId = $result->isSuccess() ? (int)$result->getId() : 0;
        }

        if (!$result->isSuccess()) {
            return 'Не сохранились реквизиты: ' . implode('; ', $result->getErrorMessages());
        }

        if (!array_key_exists('RQ_BIK', $values)) {
            return '';
        }

        $bank = new EntityBankDetail();
        $bankValues = array_intersect_key($values, array_flip(self::BANK_FIELDS));
        $currentBank = $bank->getList([
            'filter' => ['ENTITY_ID' => $requisiteId, 'ENTITY_TYPE_ID' => CCrmOwnerType::Requisite],
        ])->fetch();

        if ($currentBank) {
            $result = $bank->update($currentBank['ID'], $bankValues);
        } elseif (implode('', $bankValues) !== '') {
            $result = $bank->add($bankValues + [
                'ENTITY_ID'      => $requisiteId,
                'ENTITY_TYPE_ID' => CCrmOwnerType::Requisite,
                'COUNTRY_ID'     => 1,
                'NAME'           => $values['NAME'],
                'SORT'           => 500,
                'ACTIVE'         => 'Y',
            ]);
        }

        return $result->isSuccess() ? '' : 'Не сохранились банковские реквизиты: ' . implode('; ', $result->getErrorMessages());
    }

    /**
     * Основной контакт из заявки (эти поля читают ТЗ, протоколы и письма)
     */
    public function saveMainContact(int $companyId, string $name, string $phone, string $email): string
    {
        $company = $this->getById($companyId);

        return $this->saveRequisite($companyId, [
            'NAME'     => (string)($company['TITLE'] ?? ''),
            'RQ_NAME'  => $name,
            'RQ_PHONE' => $phone,
            'RQ_EMAIL' => $email,
        ]);
    }
}
