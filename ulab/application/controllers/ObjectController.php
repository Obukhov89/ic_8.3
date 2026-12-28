<?php

use Bitrix\Main\Loader;


class ObjectController extends Controller
{


    public function new()
    {
        $version = rand();

        $this->addJs('/assets/js/object.js?v=' . $version);
        $this->addJs('/assets/plugins/select2/dist/js/select2.min.js');
        $this->addCSS("/assets/plugins/select2/dist/css/select2.min.css");

        $secondment = $this->model('Secondment');

        $this->data["companyList"] = $secondment->getCompanyList();
        $this->data["cityList"] = $secondment->getCityArr();

        echo "<pre>";
      //  var_dump( $this->data["companyList"]);
        //var_dump( $cityList);
        echo "</pre>";

        $this->view("new");
    }

    public function getCityArr()
    {

    }

    // Добавляет новый объект
    public function addAjax()
    {
        global $APPLICATION;
        $APPLICATION->RestartBuffer();

        $object = $this->model('ObjectTest');

        $data["NAME"] = $_POST["NAME"];
        $data["ID_COMPANY"] = $_POST["ID_COMPANY"];
        $data["KM"] = $_POST["KM"];
        $data["CITY_ID"] = $_POST["CITY"];

        // Подведение координат к формату, как в objects.php.
        $coordinates = is_array($_POST['coord'] ?? null) ? $_POST['coord'] : [];
        foreach ($coordinates as $index => $coordinate) {
            if (!is_array($coordinate) || !array_key_exists(0, $coordinate) || !array_key_exists(1, $coordinate)) {
                unset($coordinates[$index]);
                continue;
            }
            $coordinates[$index][0] = (float)$coordinate[0];
            $coordinates[$index][1] = (float)$coordinate[1];
        }
        $coord[] = array_values($coordinates);

        $data["COORD"] = serialize($coord);

        $data["ID"] = $object->add($data);

       // echo json_encode($result);
        echo json_encode($data);
    }

    // Загрузить города
    public function addCities()
    {
        $object = $this->model('ObjectModel');

        $cityJsonPath = '/home/bitrix/www/ulab/assets/json/citiesSQL.json';
        $cityJson = file_get_contents($cityJsonPath);
        $cityArr = json_decode($cityJson, true);

        $cityList = [];

        foreach ($cityArr as $city) {
            $cityList[] = $city["city"];
            $cityName = $city["city"];
        }

//        $this->data["cityList"] = $cityList;
//
//        echo "<pre>";
//        var_dump($this->data["cityList"]);
//        echo "</pre>";






    }
}