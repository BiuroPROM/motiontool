<?php

use app\components\UrlHelper;
use yii\helpers\Html;

/** @var \yii\web\View $this */
$controller = $this->context;
$controller->layoutParams->addBreadcrumb('Panel PROM');
$this->title = 'Panel PROM';
?>
<h1>Panel PROM: przygotowanie przestrzeni</h1>
<div class="content">
    <?= $controller->showErrors() ?>
    <p>Powstaną grupy uczestników i ich uprawnienia. Nikt nie dostanie jeszcze prawa głosu, także gdy ta przestrzeń jest kopią poprzedniego Zjazdu.</p>
    <?= Html::beginForm(UrlHelper::createUrl('/prom/panel/prepare'), 'post', ['id' => 'promPrepare']) ?>
    <div class="radio"><label><input type="radio" name="mode" value="zjazd" required> <strong>Zjazd Członków</strong> – uchwały w Izbach, sprawy proceduralne i wnioski formalne</label></div>
    <div class="radio"><label><input type="radio" name="mode" value="rada" required> <strong>Rada Reprezentantów</strong> – stanowiska i głosowania obiegowe</label></div>
    <button type="submit" class="btn btn-primary">Przygotuj przestrzeń</button>
    <?= Html::endForm() ?>
</div>
