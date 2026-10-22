<?php

require($_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/prolog_before.php");

if (!CModule::IncludeModule("im"))
{
    die("IM MODULE NOT LOADED");
}

$chatId = 1135;
$userId = 302; // тестовый пользователь, которого нет в чате

echo "<pre>";

echo "CHAT_ID: " . $chatId . PHP_EOL;
echo "USER_ID: " . $userId . PHP_EOL . PHP_EOL;

// Проверяем существование пользователя
$user = CUser::GetByID($userId)->Fetch();

if (!$user)
{
    die("USER NOT FOUND");
}

echo "USER ACTIVE: " . $user["ACTIVE"] . PHP_EOL;

// Проверяем наличие связи
$relation = CIMChat::GetRelationById(
    $chatId,
    $userId,
    true,
    false
);

echo "RELATION BEFORE: ";
var_dump($relation);

echo PHP_EOL;

// Очищаем старую ошибку
global $APPLICATION;

$chat = new CIMChat(0);

$result = $chat->AddUser(
    $chatId,
    $userId,
    false,
    false,
    false
);

echo "ADD RESULT: ";
var_dump($result);

echo PHP_EOL;

$exception = $APPLICATION->GetException();

if ($exception)
{
    echo "EXCEPTION ID: " . $exception->GetID() . PHP_EOL;
    echo "EXCEPTION MESSAGE: " . $exception->GetString() . PHP_EOL;
}
else
{
    echo "NO EXCEPTION" . PHP_EOL;
}

// Проверяем после добавления
$relationAfter = CIMChat::GetRelationById(
    $chatId,
    $userId,
    true,
    false
);

echo PHP_EOL;
echo "RELATION AFTER: ";
var_dump($relationAfter);

echo "</pre>";