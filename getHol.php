<?php


function getProductionCalendarHolidaysRu(int $year): array
{
    // isdayoff.ru учитывает праздники и переносы (РФ)
    $data = file_get_contents("https://isdayoff.ru/api/getdata?year={$year}&cc=ru");

    if ($data === false) {
        throw new RuntimeException("Не удалось получить календарь isdayoff.ru");
    }

    $daysInYear = (int)(new DateTime("{$year}-12-31"))->format('z') + 1;
    if (strlen($data) < $daysInYear) {
        throw new RuntimeException("Некорректный ответ календаря: длина не совпадает с числом дней в году");
    }

    $holidays = [];
    $start = new DateTime("{$year}-01-01");

    for ($i = 0; $i < $daysInYear; $i++) {
        // 1 = выходной/праздник, 0 = рабочий, 2 = сокращённый
        if ($data[$i] === '1') {
            $holidays[] = (clone $start)->modify("+{$i} day")->format('Y-m-d');
        }
    }

    return $holidays;
}

// Получаем список на 2026
$holidays = getProductionCalendarHolidaysRu(2026);

// Печать в нужном формате (как у вас)
echo "\$holidays = [\n";
foreach ($holidays as $d) {
    echo "    \"{$d}\",\n";
}
echo "];\n";