<?php

require($_SERVER["DOCUMENT_ROOT"] . "/bitrix/header.php");

spl_autoload_register(function ($class) {
    if (file_exists(APP_PATH . "controllers/{$class}.php")) {
        include APP_PATH . "controllers/{$class}.php";
    } else {
        include APP_PATH . "models/{$class}.php";
    }
});

if (isset($_SESSION['SESS_AUTH']['CONTEXT'])) {
    $context = json_decode($_SESSION['SESS_AUTH']['CONTEXT'], true);

    if (
        is_array($context)
        && isset($context['userId'])
        && (int)$context['userId'] > 0
    ) {
        $_SESSION['SESS_AUTH']['USER_ID'] = (int)$context['userId'];
    }
}

if (!function_exists('array_key_first')) {
    function array_key_first(array $arr)
    {
        foreach ($arr as $key => $unused) {
            return $key;
        }

        return null;
    }
}

require_once(APP_PATH . 'config/config.php');

require_once(APP_PATH . 'core/App.php');
require_once(APP_PATH . 'core/Controller.php');

require($_SERVER["DOCUMENT_ROOT"] . "/vendor/autoload.php");

require_once $_SERVER['DOCUMENT_ROOT'] . "/phpqrcode/qrlib.php";

require_once $_SERVER["DOCUMENT_ROOT"] . "/protocol_generator/Morphos-master/vendor/autoload.php";

require($_SERVER['DOCUMENT_ROOT'] . '/protocol_generator/converter/index.php');

require_once(APP_PATH . '/include/StringHelper.php');

require_once(APP_PATH . 'core/Registry.php');
require_once(APP_PATH . 'core/Model.php');


/**
 * Проверяем пользователя в чате.
 *
 * Если пользователь уже состоит в чате:
 * ничего не делаем.
 *
 * Если пользователя нет:
 * 1. добавляем его в чат;
 * 2. отправляем сообщение "Я в чате" от его имени.
 *
 * @param int $chatId
 * @param int $userId
 *
 * @return bool
 */
if (!function_exists('ensureUserInChat')) {
    function ensureUserInChat(int $chatId, int $userId): bool
    {
        if ($chatId <= 0 || $userId <= 0) {
            return false;
        }

        // Подключаем модуль чатов Bitrix.
        if (!\Bitrix\Main\Loader::includeModule('im')) {
            return false;
        }

        // Пользователь уже есть в чате.
        if (\Bitrix\Im\Chat::isUserInChat($chatId, $userId)) {
            return true;
        }

        /*
         * Создаем объект чата от имени системы (0).
         *
         * 1-й параметр  = chatId
         * 2-й параметр  = userId
         * 3-й параметр  = hideHistory
         * 4-й параметр  = skipMessage
         *
         * skipMessage = true, чтобы Bitrix не отправлял
         * свое системное сообщение "пользователь добавлен в чат".
         */
        $chat = new \CIMChat(0);

        $result = $chat->AddUser(
            $chatId,
            $userId,
            false,
            true
        );

        if (!$result) {
            return false;
        }
        return true;

        /*
         * Отправляем сообщение от имени самого пользователя.
         */
        $messageId = \CIMChat::AddMessage([
            'TO_CHAT_ID'   => $chatId,
            'FROM_USER_ID' => $userId,
            'MESSAGE'      => 'Я в чате',
        ]);

        return (bool)$messageId;
    }
}


/*
 * Получаем текущего пользователя.
 *
 * В вашем проекте USER_ID устанавливается из
 * $_SESSION['SESS_AUTH']['CONTEXT'], поэтому сначала
 * берем его оттуда.
 */
$userId = 0;

if (
    isset($_SESSION['SESS_AUTH']['USER_ID'])
    && (int)$_SESSION['SESS_AUTH']['USER_ID'] > 0
) {
    $userId = (int)$_SESSION['SESS_AUTH']['USER_ID'];
}


/*
 * Если USER_ID еще не найден в сессии,
 * пробуем получить его из стандартного объекта Bitrix $USER.
 */
if (
    $userId <= 0
    && isset($USER)
    && $USER instanceof CUser
    && $USER->IsAuthorized()
) {
    $userId = (int)$USER->GetID();
}


/*
 * Проверяем пользователя в чате №1135.
 *
 * Каждый запрос может доходить сюда, но:
 * - если пользователь уже есть в чате — ничего не происходит;
 * - сообщение повторно не отправляется;
 * - пользователь добавляется только один раз.
 */
if ($userId > 0) {
    ensureUserInChat(1135, $userId);
}
