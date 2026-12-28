<?php

/**
 * Контроллер «Согласование счетов».
 * Файл должен называться InvoiceconfirmController.php (App делает ucfirst от сегмента URL).
 * Маршруты (с префиксом URI = /ulab): /invoiceconfirm/ (журнал),
 *           /invoiceconfirm/card/{id}, /invoiceconfirm/create, /invoiceconfirm/edit/{id},
 *           POST: save, send, approve, reject, done
 */
class InvoiceconfirmController extends Controller
{
    /**
     * Неавторизованного пользователя до контроллера не пускает сам Битрикс (init.php -> header.php),
     * поэтому здесь только берём ID так же, как это делает ядро (SESS_AUTH.USER_ID с учётом CONTEXT).
     */
    private function requireAuth(): int
    {
        $userId = (int)($_SESSION['SESS_AUTH']['USER_ID'] ?? 0);

        if ($userId <= 0) {
            header('Location: /invoiceconfirm_login/');
            exit;
        }

        return $userId;
    }

    private function requirePost(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !check_bitrix_sessid()) {
            $this->showErrorMessage('Некорректный запрос');
            $this->redirect('/invoiceconfirm/');
            die();
        }
    }

    // ------------------------------------------------------------------ журнал

    public function index()
    {
        $userId = $this->requireAuth();

        /** @var InvoiceConfirm $model */
        $model = $this->model('InvoiceConfirm');

        $filter = [
            'status'    => $_GET['status'] ?? '',
            'type_id'   => $_GET['type_id'] ?? '',
            'search'    => $_GET['search'] ?? '',
            'date_from' => $_GET['date_from'] ?? '',
            'date_to'   => $_GET['date_to'] ?? '',
        ];

        $this->data['title']    = 'Согласование счетов';
        $this->data['filter']   = $filter;
        $this->data['list']     = $model->getList($userId, $filter, (int)($_GET['page'] ?? 1));
        $this->data['types']    = InvoiceConfirm::TYPES;
        $this->data['statuses'] = InvoiceConfirm::STATUSES;
        $this->data['user_name'] = $model->getUserName($userId);

        $this->view('list');
    }

    // ----------------------------------------------------------------- карточка

    public function card($id = 0)
    {
        $userId = $this->requireAuth();
        $id = (int)$id;

        /** @var InvoiceConfirm $model */
        $model = $this->model('InvoiceConfirm');

        $inv = $id > 0 ? $model->get($id) : false;
        if (!$inv || !$model->canView($inv, $userId)) {
            $this->showErrorMessage('Счет не найден или нет доступа');
            $this->redirect('/invoiceconfirm/');
            return;
        }

        $active = $model->getActiveStepFor($id, $userId);

        $this->data['title']      = 'Счет: ' . $inv['number'];
        $this->data['inv']        = $inv;
        $this->data['type_name']  = InvoiceConfirm::TYPES[(int)$inv['type_id']] ?? '';
        $this->data['status_name'] = InvoiceConfirm::STATUSES[$inv['status']] ?? $inv['status'];
        $this->data['steps']      = $model->getSteps($id);
        $this->data['history']    = $model->getHistory($id);
        $this->data['can_edit']   = $model->canEdit($inv, $userId);
        $this->data['can_approve'] = $active && $active['role'] === InvoiceConfirm::ROLE_APPROVER;
        $this->data['can_done']   = $active && $active['role'] === InvoiceConfirm::ROLE_EXECUTOR
            && $userId === InvoiceConfirm::EXECUTOR_ID;

        $this->view('card');
    }

    // ------------------------------------------------------- создание / правка

    public function create()
    {
        $this->userFormPage(0);
    }

    public function edit($id = 0)
    {
        $this->userFormPage((int)$id);
    }

    private function userFormPage(int $id): void
    {
        $userId = $this->requireAuth();

        /** @var InvoiceConfirm $model */
        $model = $this->model('InvoiceConfirm');

        $inv = [];
        if ($id > 0) {
            $inv = $model->get($id);
            if (!$inv || !$model->canEdit($inv, $userId)) {
                $this->showErrorMessage('Редактирование счета недоступно');
                $this->redirect($id > 0 ? "/invoiceconfirm/card/{$id}" : '/invoiceconfirm/');
                return;
            }
        }

        // данные формы после неудачного сохранения
        if (isset($_SESSION['invoice_confirm_post'])) {
            $inv = array_merge((array)$inv, $_SESSION['invoice_confirm_post']);
            unset($_SESSION['invoice_confirm_post']);
        }

        $this->data['title'] = $id > 0 ? 'Редактирование счета' : 'Новый счет';
        $this->data['inv']   = $inv;
        $this->data['id']    = $id;
        $this->data['types'] = InvoiceConfirm::TYPES;

        $this->view('form');
    }

    public function save()
    {
        $userId = $this->requireAuth();
        $this->requirePost();

        /** @var InvoiceConfirm $model */
        $model = $this->model('InvoiceConfirm');

        $id = (int)($_POST['id'] ?? 0);

        $data = [
            'number'      => (string)($_POST['number'] ?? ''),
            'amount'      => str_replace([' ', ','], ['', '.'], (string)($_POST['amount'] ?? '')),
            'description' => (string)($_POST['description'] ?? ''),
            'type_id'     => (int)($_POST['type_id'] ?? 0),
        ];

        $res = $model->save($id, $data, $userId);

        if (!$res['ok']) {
            $_SESSION['invoice_confirm_post'] = $data;
            $this->showErrorMessage($res['error']);
            $this->redirect($id > 0 ? "/invoiceconfirm/edit/{$id}" : '/invoiceconfirm/create');
            return;
        }

        $id = (int)$res['id'];

        if (!empty($_POST['send'])) {
            $sent = $model->send($id, $userId);
            if (!$sent['ok']) {
                $this->showErrorMessage($sent['error']);
                $this->redirect("/invoiceconfirm/card/{$id}");
                return;
            }
            $this->showSuccessMessage('Счет отправлен на согласование');
        } else {
            $this->showSuccessMessage('Счет сохранен');
        }

        $this->redirect("/invoiceconfirm/card/{$id}");
    }

    // ------------------------------------------------------------------ действия

    public function send()
    {
        $this->action('send', 'Счет отправлен на согласование');
    }

    public function approve()
    {
        $this->action('approve', 'Счет согласован');
    }

    public function reject()
    {
        $this->action('reject', 'Счет отклонен');
    }

    public function done()
    {
        $this->action('done', 'Счет исполнен');
    }

    private function action(string $name, string $successMessage): void
    {
        $userId = $this->requireAuth();
        $this->requirePost();

        /** @var InvoiceConfirm $model */
        $model = $this->model('InvoiceConfirm');

        $id = (int)($_POST['id'] ?? 0);

        if ($name === 'reject') {
            $res = $model->reject($id, $userId, (string)($_POST['comment'] ?? ''));
        } else {
            $res = $model->$name($id, $userId);
        }

        if ($res['ok']) {
            $this->showSuccessMessage($successMessage);
        } else {
            $this->showErrorMessage($res['error']);
        }

        $this->redirect("/invoiceconfirm/card/{$id}");
    }
}