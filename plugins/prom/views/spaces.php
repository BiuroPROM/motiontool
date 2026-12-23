<?php

use app\components\UrlHelper;
use app\models\db\Consultation;
use app\plugins\prom\{Circulation, Groups, Settings, Spaces};
use yii\helpers\Html;

/** @var \yii\web\View $this */
$active = 'spaces';
include(__DIR__ . '/_header.php');

$site = $controller->site;
$rada = Spaces::rada($site);
$zjazdy = Spaces::zjazdy($site);

$button = function (string $action, string $label, Consultation $space, string $confirm): string {
    return Html::beginForm(UrlHelper::createUrl('/prom/panel/' . $action), 'post', ['class' => 'inline', 'onsubmit' => 'return confirm(' . json_encode($confirm) . ')'])
        . Html::hiddenInput('spaceId', (string)$space->id)
        . '<button type="submit" class="btn btn-default btn-sm">' . Html::encode($label) . '</button>' . Html::endForm();
};
$day = fn (?string $date): string => $date ? implode('.', array_reverse(explode('-', $date))) : '–';
?>
<section aria-labelledby="promRada">
    <h2 id="promRada" class="h3">Rada Reprezentantów</h2>
    <?php if ($rada) { ?>
        <p><?= Html::a(Html::encode($rada->title), UrlHelper::createUrl('/consultation/index', $rada)) ?> – stała przestrzeń, zawsze otwarta. Stare dokumenty usuwasz w jej zakładce „Dokumenty”.</p>
    <?php } else { ?>
        <p>Rada nie ma jeszcze swojej przestrzeni. Możesz przeznaczyć na nią tę, w której teraz jesteś, o ile nie odbyły się w niej głosowania. Uczestnicy i dokumenty zostaną.</p>
        <?= $button('space-rada', 'Zmień tę przestrzeń na Radę Reprezentantów', $consultation, 'Zmienić tę przestrzeń na stałą przestrzeń Rady Reprezentantów?') ?>
    <?php } ?>
</section>

<section aria-labelledby="promZjazdy">
    <h2 id="promZjazdy" class="h3">Zjazdy</h2>
    <p>Zjazd otwiera się dla uczestników dwa miesiące przed pierwszym dniem, a zamyka dzień po ostatnim o 23:59. Zamknięty można dalej czytać. Trwające głosowanie nigdy nie zostanie przerwane.</p>
    <?php if ($zjazdy === []) { ?>
        <p>Nie ma jeszcze żadnego Zjazdu.</p>
    <?php } ?>
    <?php foreach ($zjazdy as $zjazd) {
        $data = Groups::settings($zjazd);
        $state = Spaces::state($zjazd);
        $dated = $data->promFirstDay !== null && $data->promLastDay !== null;
        ?>
        <div class="promCard" style="margin-bottom: 12px" data-space="<?= Html::encode($zjazd->urlPath) ?>">
            <p><strong><?= Html::a(Html::encode($zjazd->title), UrlHelper::createUrl('/consultation/index', $zjazd)) ?></strong>,
                <?= $dated ? $day($data->promFirstDay) . ($data->promLastDay !== $data->promFirstDay ? ' – ' . $day($data->promLastDay) : '') : 'bez daty' ?><br>
                <span class="promState"><?php
                    if ($state === Spaces::WAITING) {
                        echo 'Czeka: otworzy się ' . Circulation::format(Spaces::opensAt($data->promFirstDay));
                    } elseif ($state === Spaces::CLOSED) {
                        echo '<strong>Zamknięty</strong>, tylko do czytania';
                    } else {
                        echo '<strong class="ok">Otwarty</strong>, ' . ($dated && $data->promForced === null || $dated && time() < Spaces::closesAt($data->promLastDay)
                            ? 'zamknie się ' . Circulation::format(Spaces::closesAt($data->promLastDay)) : 'dopóki go nie zamkniesz');
                    }
                    ?></span></p>
            <?= Html::a('Panel tego Zjazdu', UrlHelper::createUrl('/prom/panel/index', $zjazd), ['class' => 'btn btn-default btn-sm']) ?>
            <?php
            if ($state === Spaces::OPEN) {
                echo $button('space-close', 'Zamknij teraz', $zjazd, 'Zamknąć ten Zjazd? Uczestnicy będą mogli go tylko czytać.');
            } else {
                echo $button('space-open', 'Otwórz teraz', $zjazd, 'Otworzyć ten Zjazd dla uczestników już teraz?');
            }
            ?>
            <details>
                <summary>Zmień nazwę lub datę</summary>
                <?= Html::beginForm(UrlHelper::createUrl('/prom/panel/space-change'), 'post', ['class' => 'promDates']) ?>
                <?= Html::hiddenInput('spaceId', (string)$zjazd->id) ?>
                <div class="form-group wide"><label>Nazwa <input type="text" name="title" class="form-control" value="<?= Html::encode($zjazd->title) ?>" maxlength="150" required></label></div>
                <div class="form-group"><label>Pierwszy dzień <input type="date" name="firstDay" class="form-control" value="<?= Html::encode((string)$data->promFirstDay) ?>" required></label></div>
                <div class="form-group"><label>Ostatni dzień <input type="date" name="lastDay" class="form-control" value="<?= Html::encode((string)$data->promLastDay) ?>"></label></div>
                <button type="submit" class="btn btn-primary">Zapisz</button>
                <?= Html::endForm() ?>
            </details>
        </div>
    <?php } ?>
</section>

<?php if ($rada) { ?>
<section aria-labelledby="promNewZjazd">
    <h2 id="promNewZjazd" class="h3">Nowy Zjazd</h2>
    <?= Html::beginForm(UrlHelper::createUrl('/prom/panel/space-create'), 'post', ['id' => 'promSpaceCreate', 'class' => 'promDates']) ?>
    <div class="form-group wide"><label for="promSpaceTitle">Nazwa</label><input type="text" name="title" id="promSpaceTitle" class="form-control" placeholder="np. Zjazd Członków, kwiecień 2027" maxlength="150" required></div>
    <div class="form-group"><label for="promSpaceFirst">Pierwszy dzień</label><input type="date" name="firstDay" id="promSpaceFirst" class="form-control" required></div>
    <div class="form-group"><label for="promSpaceLast">Ostatni dzień</label><input type="date" name="lastDay" id="promSpaceLast" class="form-control"></div>
    <button type="submit" class="btn btn-primary">Dodaj Zjazd</button>
    <?= Html::endForm() ?>
    <p class="help-block">Uczestnicy i ich kategorie przejdą z Rady. Prawo głosu zatwierdzasz osobno dla każdego Zjazdu. Zjazd jednodniowy: ostatni dzień może zostać pusty.</p>
</section>
<?php } ?>
</div>
