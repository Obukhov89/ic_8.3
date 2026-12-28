<?php

/**
 * @desc Справочник контрагентов
 * Class CounterpartyController
 */
class CounterpartyController extends Controller
{
    /**
     * @desc Перенаправляет в список контрагентов
     */
    public function index()
    {
        $this->redirect('/counterparty/list/');
    }

    /**
     * @desc Список контрагентов
     */
    public function list()
    {
        $this->data['title'] = 'Справочник контрагентов';

        /** @var Counterparty $model */
        $model = $this->model('Counterparty');

        $this->addCSS("/assets/plugins/DataTables/datatables.min.css");
        $this->addJS("/assets/plugins/DataTables/DataTables-1.11.3/js/jquery.dataTables.min.js");
        $this->addJS('/assets/js/counterparty-list.js?v=' . rand());

        $this->view('list');
    }

    /**
     * @desc Получает данные для журнала контрагентов через аякс
     */
    public function getListAjax()
    {
        global $APPLICATION;
        $APPLICATION->RestartBuffer();

        /** @var Counterparty $model */
        $model = $this->model('Counterparty');

        $search = ['TITLE' => '', 'INN' => ''];
        foreach ((array)($_POST['columns'] ?? []) as $column) {
            $key = (string)($column['data'] ?? '');
            if (isset($search[$key])) {
                $search[$key] = trim((string)($column['search']['value'] ?? ''));
            }
        }

        $orderIndex = (int)($_POST['order'][0]['column'] ?? 0);

        $data = $model->getList(
            $search['TITLE'],
            $search['INN'],
            (int)($_POST['length'] ?? 25),
            (int)($_POST['start'] ?? 0),
            (string)($_POST['columns'][$orderIndex]['data'] ?? 'TITLE'),
            (string)($_POST['order'][0]['dir'] ?? 'asc')
        );

        echo json_encode([
            'draw'            => (int)($_POST['draw'] ?? 0),
            'recordsTotal'    => $model->getCount(),
            'recordsFiltered' => $model->getCount($search['TITLE'], $search['INN']),
            'data'            => $data,
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * @desc Карточка контрагента (создание и редактирование)
     * @param $id
     */
    public function card($id = 0)
    {
        $id = (int)$id;

        /** @var Counterparty $model */
        $model = $this->model('Counterparty');

        $card = $id > 0 ? $model->getCard($id) : [];

        if ($id > 0 && empty($card)) {
            $this->showErrorMessage('Контрагент не найден');
            $this->redirect('/counterparty/list/');
        }

        // после ошибки сохранения возвращаем введенное
        if (isset($_SESSION['counterparty_post']) && (int)$_SESSION['counterparty_post']['id'] === $id) {
            $card = $_SESSION['counterparty_post'];
        }
        unset($_SESSION['counterparty_post']);

        $this->data['title'] = $id > 0 ? 'Карточка контрагента' : 'Новый контрагент';
        $this->data['card'] = $card;
        $this->data['id'] = $id;

        $r = rand();
        $this->addJS("/assets/js/counterparty-card.js?v={$r}");

        $this->view('card');
    }

    /**
     * @desc Сохранение контрагента
     */
    public function save()
    {
        $id = (int)($_POST['id'] ?? 0);
        $location = $id > 0 ? "/counterparty/card/{$id}" : '/counterparty/card/';

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !check_bitrix_sessid()) {
            $this->showErrorMessage('Сессия устарела, повторите сохранение');
            $this->redirect($location);
        }

        /** @var Counterparty $model */
        $model = $this->model('Counterparty');

        $result = $model->save($_POST, $id);

        if (!$result['success']) {
            $_SESSION['counterparty_post'] = $_POST;
            $this->showErrorMessage(htmlspecialchars($result['error']));
            $this->redirect($location);
        }

        $this->showSuccessMessage($id > 0 ? 'Контрагент изменен' : 'Контрагент создан');
        $this->redirect("/counterparty/card/{$result['id']}");
    }

    /**
     * @desc Поиск контрагента для выбора в заявке и договоре
     */
    public function searchAjax()
    {
        global $APPLICATION;
        $APPLICATION->RestartBuffer();

        $name = trim((string)($_POST['name'] ?? ''));
        $inn = trim((string)($_POST['inn'] ?? ''));

        if (mb_strlen($name) < 2 && mb_strlen($inn) < 3) {
            echo json_encode([]);
            return;
        }

        /** @var Counterparty $model */
        $model = $this->model('Counterparty');

        echo json_encode($model->getList($name, $inn), JSON_UNESCAPED_UNICODE);
    }

    /**
     * @desc Проверка дубля по ИНН и КПП и получение данных по ИНН
     */
    public function checkInnAjax()
    {
        global $APPLICATION;
        $APPLICATION->RestartBuffer();

        $inn = trim((string)($_POST['inn'] ?? ''));
        $kpp = trim((string)($_POST['kpp'] ?? ''));

        /** @var Counterparty $model */
        $model = $this->model('Counterparty');
        /** @var Company $company */
        $company = $this->model('Company');

        $response = [
            'double' => $model->findDuplicate($inn, $kpp, (int)($_POST['id'] ?? 0)),
            'fns'    => [],
        ];

        if (!empty($_POST['need_data']) && in_array(strlen($inn), [10, 12])) {
            try {
                $response['fns'] = $company->getCompanyByInn($inn);
            } catch (\Throwable $e) {
                $response['fns_error'] = true;
            }
        }

        echo json_encode($response, JSON_UNESCAPED_UNICODE);
    }
}
