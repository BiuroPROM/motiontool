<?php

use app\components\UrlHelper;
use yii\helpers\Html;

/** @var \yii\web\View $this */
$controller = $this->context;
$controller->layoutParams->addBreadcrumb('Panel PROM');
$this->title = 'Panel PROM';
?>
<h1>Panel PROM: pierwszy krok</h1>
<div class="content">
    <?= $controller->showErrors() ?>
    <p>Tu powstanie stała przestrzeń Rady Reprezentantów: grupy uczestników i ich uprawnienia. Nikt nie dostanie jeszcze prawa głosu.</p>
    <p>Zjazdy dodasz potem w zakładce „Rada i Zjazdy”. Każdy ma własną przestrzeń, która otwiera się dwa miesiące przed terminem.</p>
    <?= Html::beginForm(UrlHelper::createUrl('/prom/panel/prepare'), 'post', ['id' => 'promPrepare']) ?>
    <button type="submit" class="btn btn-primary">Przygotuj Radę Reprezentantów</button>
    <?= Html::endForm() ?>
</div>
