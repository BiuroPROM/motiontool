<?php

use app\components\UrlHelper;
use app\models\db\{IMotion, Motion, VotingBlock};
use app\plugins\prom\{Circulation, Protocol};
use yii\helpers\Html;

/** @var \yii\web\View $this */
$active = 'circulations';
include(__DIR__ . '/_header.php');

$day = fn (int $days): string => (new DateTimeImmutable('+' . $days . ' days', Circulation::timezone()))->format('Y-m-d');
$busy = [];
foreach ($settings->promCirculations as $data) {
    if ($data['stage'] !== Circulation::CANCELLED) {
        array_push($busy, $data['motionId'], (int)$data['finalMotionId']);
    }
}
$drafts = array_filter($consultation->motions, fn (Motion $motion): bool => $motion->isVisible() && !in_array($motion->id, $busy, true)
    && !in_array($motion->status, [IMotion::STATUS_WITHDRAWN, IMotion::STATUS_MODIFIED], true) && $motion->votingBlockId === null);
?>
<section aria-labelledby="promCircNew">
    <h2 id="promCircNew" class="h3">Nowe głosowanie obiegowe</h2>
    <?php if ($drafts === []) { ?>
        <p>Najpierw opublikuj projekt stanowiska.</p>
    <?php } else { ?>
        <?= Html::beginForm(UrlHelper::createUrl('/prom/panel/circulation-create'), 'post', ['id' => 'promCirculationCreate']) ?>
        <fieldset class="form-group">
            <legend class="promLegend">Projekty stanowisk (możesz zaznaczyć kilka)</legend>
            <?php foreach ($drafts as $motion) { ?>
                <div class="checkbox"><label><input type="checkbox" name="motions[<?= $motion->id ?>]" value="1" <?= count($drafts) === 1 ? 'checked' : '' ?>> <?= Html::encode($motion->getTitleWithPrefix()) ?></label></div>
            <?php } ?>
            <p class="help-block">Przy kilku projektach terminy są wspólne, a powiadomienia, głosowanie i protokół osobne dla każdego.</p>
        </fieldset>
        <div class="promCards">
            <?php foreach ([
                'amendUntil' => ['1. Poprawki i uwagi do', 7],
                'amendVoteUntil' => ['2. Głosowanie nad poprawkami do', 10],
                'textUntil' => ['3. Tekst końcowy do', 12],
                'finalUntil' => ['4. Głosowanie nad stanowiskiem do', 19],
            ] as $name => [$label, $days]) { ?>
                <div class="promCard">
                    <label for="<?= $name ?>"><?= $label ?></label>
                    <input type="date" class="form-control" name="<?= $name ?>" id="<?= $name ?>" value="<?= $day($days) ?>" required>
                </div>
            <?php } ?>
        </div>
        <p class="help-block">Każdy termin upływa o 23:59. Głosowanie końcowe trwa co najmniej 5 dni od powiadomienia. Przypomnienia wychodzą 48 godzin przed końcem etapu, do osób, które jeszcze nie zagłosowały.</p>
        <button type="submit" class="btn btn-primary">Rozpocznij i wyślij powiadomienia</button>
        <?= Html::endForm() ?>
    <?php } ?>
</section>

<section aria-labelledby="promCircList">
    <h2 id="promCircList" class="h3">Głosowania obiegowe</h2>
    <?php if ($settings->promCirculations === []) { ?>
        <p>Nie ma jeszcze żadnych głosowań obiegowych.</p>
    <?php } ?>
    <?php foreach (array_reverse($settings->promCirculations, true) as $number => $data) {
        $motion = Motion::findOne($data['motionId']);
        ?>
        <div class="promCard" style="margin-bottom: 16px" data-circulation="<?= $number ?>">
            <h3 class="h4">Nr <?= $number + 1 ?>: <?= Html::encode($data['title']) ?></h3>
            <p>Etap: <strong><?= Html::encode(Circulation::STAGES[$data['stage']]) ?></strong></p>
            <ul>
                <?php foreach (array_intersect_key(array_replace(array_flip(array_keys(Circulation::STAGES)), $data['until']), $data['until']) as $stage => $until) { ?>
                    <li><?= Html::encode(Circulation::STAGES[$stage]) ?>: do <?= Circulation::format($until) ?><?php
                        if (isset($data['votings'][$stage]) && ($voting = $consultation->getVotingBlock($data['votings'][$stage]))) {
                            echo ' – zagłosowało ' . count($voting->getVoterUserIds()) . ' z ' . count(Circulation::voters($consultation, $voting));
                            if ($voting->isClosed()) {
                                echo $stage === Circulation::FINAL && $voting->motions ? ', wynik: <strong>' . Html::encode(Protocol::decision($voting, $voting->motions[0])) . '</strong>' : '';
                                echo ' – ' . Html::a('Protokół', UrlHelper::createUrl(['/prom/panel/protocol', 'votingId' => $voting->id]));
                            }
                        }
                        ?></li>
                <?php } ?>
            </ul>
            <?php
            foreach ($data['sent'] as $entry) {
                if ($entry['failed']) {
                    echo '<p class="bad">Nie udało się wysłać e-maila do: ' . Html::encode(implode(', ', $entry['failed'])) . '</p>';
                }
            }
            if ($motion && Circulation::unscreened($motion) > 0) {
                echo '<p class="bad">Poprawki czekające na publikację: ' . Circulation::unscreened($motion) . '. Bez publikacji nie trafią do głosowania.</p>';
            }
            if ($data['stage'] === Circulation::TEXT) {
                echo '<p>Połącz przyjęte poprawki z projektem (na stronie projektu: „Merge amendments”), a potem wybierz wersję do głosowania.</p>';
                echo Html::beginForm(UrlHelper::createUrl('/prom/panel/circulation-final'), 'post', ['class' => 'promCirculationFinal']);
                echo Html::hiddenInput('number', (string)$number);
                echo '<div class="form-group"><label>Tekst do głosowania ' . Html::dropDownList('finalMotionId', null, Circulation::versions($consultation, $data['motionId']), ['class' => 'form-control']) . '</label></div>';
                echo '<button type="submit" class="btn btn-primary">Rozpocznij głosowanie nad stanowiskiem</button>' . Html::endForm();
            }
            if (!in_array($data['stage'], [Circulation::DONE, Circulation::CANCELLED], true)) {
                echo Html::beginForm(UrlHelper::createUrl('/prom/panel/circulation-cancel'), 'post', ['class' => 'inline', 'onsubmit' => 'return confirm("Przerwać to głosowanie obiegowe? Nie da się go wznowić.")']);
                echo Html::hiddenInput('number', (string)$number) . '<button type="submit" class="btn btn-link">Przerwij</button>' . Html::endForm();
            }
            ?>
        </div>
    <?php } ?>
</section>
</div>
