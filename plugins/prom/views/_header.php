<?php

use app\components\UrlHelper;
use app\plugins\prom\{Groups, Settings};
use yii\helpers\Html;

/** @var \yii\web\View $this */
/** @var string $active */

$controller = $this->context;
$layout = $controller->layoutParams;
$consultation = $controller->consultation;
$settings = Groups::settings($consultation);
$layout->fullWidth = true;
$layout->addCSS('css/backend.css');
$layout->addBreadcrumb('Panel PROM');
$this->title = 'Panel PROM';

$tabs = ['index' => $settings->promMode === Settings::MODE_RADA ? 'Posiedzenie' : 'Obrady', 'members' => 'Uczestnicy i prawo głosu'];
if ($settings->promMode === Settings::MODE_RADA) {
    $tabs['circulations'] = 'Głosowania obiegowe';
}
?>
<style>
    .promPanel { overflow-wrap: anywhere; }
    .promPanel .promTabs { margin-bottom: 20px; }
    .promPanel form.inline { display: inline-block; margin: 0 6px 6px 0; }
    .promPanel .promCards { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 16px; }
    .promPanel .promCard { flex: 1 1 200px; border: 1px solid #ccc; border-radius: 6px; padding: 12px 16px; background: #fff; }
    .promPanel .promCard strong.num { display: block; font-size: 22px; }
    .promPanel .promTableWrap { overflow-x: auto; }
    .promPanel table.table td, .promPanel table.table th { vertical-align: middle; }
    .promPanel .ok { color: #2b7a2b; } .promPanel .bad { color: #b3261e; }
    .promPanel section { margin-top: 28px; }
</style>
<h1>Panel PROM: <?= Html::encode($consultation->title) ?></h1>
<div class="content promPanel">
<?= $controller->showErrors() ?>
<ul class="nav nav-tabs promTabs">
    <?php foreach ($tabs as $id => $name) { ?>
        <li class="<?= $id === $active ? 'active' : '' ?>"><?= Html::a($name, UrlHelper::createUrl('/prom/panel/' . $id)) ?></li>
    <?php } ?>
</ul>
