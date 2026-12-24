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
        <p><?= Html::a(Html::encode($rada->title), UrlHelper::createUrl('/consultation/index', $rada)) ?> – główna przestrzeń, zawsze otwarta. Tu powstają projekty, poprawki i stanowiska.</p>
    <?php } else { ?>
        <p>Rada nie ma jeszcze swojej przestrzeni. To główna i stała część platformy. Uczestnicy przejdą z tej przestrzeni<?= $settings->promVotings !== [] ? ', a dokumenty i głosowania zostaną tutaj' : '' ?>.</p>
        <?= $button('space-rada', 'Utwórz Radę Reprezentantów', $consultation, 'Utworzyć stałą przestrzeń Rady Reprezentantów?') ?>
    <?php } ?>
</section>

<section aria-labelledby="promZjazdy">
    <h2 id="promZjazdy" class="h3">Zjazdy</h2>
    <p>Zjazd otwiera się dla uczestników dwa miesiące przed pierwszym dniem, a zamyka dzień po ostatnim o 23:59. Dwa tygodnie później znika z platformy razem z dokumentami i głosowaniami, ale tylko wtedy, gdy ktoś z administracji pobrał jego archiwum. Trwające głosowanie nigdy nie zostanie przerwane.</p>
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
                        $deletesAt = Spaces::deletesAt($zjazd);
                        $deletion = 'Usunie się sam ' . ($deletesAt ? Circulation::format($deletesAt) : 'po dwóch tygodniach') . '.';
                        echo '<strong>Zamknięty</strong>, tylko do czytania. ' . ($data->promArchivedAt
                            ? 'Archiwum pobrano ' . Circulation::format($data->promArchivedAt) . '. ' . $deletion
                            : (Spaces::isEmpty($zjazd) ? 'Jest pusty. ' . $deletion : '<span class="bad">Pobierz archiwum.</span> Bez tego nie zostanie usunięty.'));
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
            if (!Spaces::isEmpty($zjazd)) {
                echo str_replace('<form ', '<form data-download ', $button('space-archive', 'Pobierz archiwum', $zjazd, 'Pobrać archiwum: projekt protokołu, protokoły głosowań, dokumenty i poprawki?'));
            }
            if ($rada && Spaces::deletionProblem($zjazd) === null) {
                echo str_replace('btn-default', 'btn-danger', $button('space-delete', 'Usuń na stałe', $zjazd, 'Usunąć na stałe ten Zjazd z dokumentami, poprawkami i głosowaniami? Tej operacji nie można cofnąć.'));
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

<script>
    document.querySelectorAll('form[data-download]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!event.defaultPrevented) window.setTimeout(function () { window.location.reload(); }, 3000);
        });
    });
</script>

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
