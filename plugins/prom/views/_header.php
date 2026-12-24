<?php

use app\components\UrlHelper;
use app\plugins\prom\{Groups, Settings, Spaces};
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

$manages = Spaces::mayManage($consultation);
if ($settings->promMode === Settings::MODE_RADA) {
    $tabs = ($manages ? ['documents' => 'Dokumenty'] : []) + ['index' => 'Głosowania', 'circulations' => 'Głosowania obiegowe', 'members' => 'Uczestnicy i prawo głosu'];
} else {
    $tabs = ['index' => 'Obrady', 'members' => 'Uczestnicy i prawo głosu'];
}
if ($manages) {
    $tabs['spaces'] = 'Rada i Zjazdy';
}
$closed = Spaces::state($consultation) === Spaces::CLOSED;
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
    .promPanel .promLegend { font-size: inherit; font-weight: bold; border: 0; margin: 0 0 4px; }
    .promPanel .promDates { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
    .promPanel summary { display: list-item; cursor: pointer; color: #145214; margin: 8px 0; }
    .promPanel .promDates .form-group { margin: 0; } .promPanel .promDates .wide { flex: 1 1 240px; }
</style>
<h1>Panel PROM: <?= Html::encode($consultation->title) ?></h1>
<div class="content promPanel">
<?= $controller->showErrors() ?>
<ul class="nav nav-tabs promTabs">
    <?php foreach ($tabs as $id => $name) { ?>
        <li class="<?= $id === $active ? 'active' : '' ?>"><?= Html::a($name, UrlHelper::createUrl('/prom/panel/' . $id)) ?></li>
    <?php } ?>
</ul>
<?php if ($closed) { ?>
    <div class="alert alert-info">Ten Zjazd jest zamknięty: można go czytać i pobierać protokoły, ale niczego już się tu nie zgłasza ani nie głosuje.</div>
<?php } ?>
