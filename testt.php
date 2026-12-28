<?php

require_once $_SERVER['DOCUMENT_ROOT']
    . '/bitrix/modules/main/include/prolog_before.php';

if (!CModule::IncludeModule('crm')) {
    die('CRM module not loaded');
}

try {

    // Находим реально загруженный класс
    $class = '\Bitrix\Crm\RequisiteTable';

    $reflection = new ReflectionClass($class);

    echo '<h3>Фактический файл:</h3>';
    echo '<pre>';
    echo htmlspecialchars($reflection->getFileName());
    echo '</pre>';

    // Проверяем объявление поля
    $map = $class::getMap();

    echo '<h3>Описание RQ_PHONE:</h3>';
    echo '<pre>';
    print_r($map['RQ_PHONE']);
    echo '</pre>';

    // Проверяем реальные валидаторы ORM
    $entity = $class::getEntity();
    $field = $entity->getField('RQ_PHONE');

    echo '<h3>Валидаторы RQ_PHONE:</h3>';
    echo '<pre>';
    print_r($field->getValidators());
    echo '</pre>';

    // Проверяем валидаторы всех реквизитов
    echo '<h3>Остальные ограничения:</h3>';
    echo '<pre>';

    foreach ($entity->getFields() as $name => $field) {

        if (strpos($name, 'RQ_') !== 0) {
            continue;
        }

        $validators = $field->getValidators();

        if (!empty($validators)) {
            echo "\nПоле: " . $name . "\n";
            print_r($validators);
        }
    }

    echo '</pre>';

} catch (\Throwable $e) {

    echo '<h3>Ошибка PHP:</h3>';
    echo '<pre>';
    echo htmlspecialchars(
        $e->getMessage() . "\n" .
        $e->getFile() . ':' . $e->getLine()
    );
    echo '</pre>';
}