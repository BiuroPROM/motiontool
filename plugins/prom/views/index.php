<?php

use app\components\UrlHelper;
use app\models\db\{IMotion, User, VotingBlock};
use app\models\settings\Privileges;
use app\plugins\prom\{Circulation, Groups, IzbyHalfQuorum, IzbyThirdQuorum, Module, Protocol, Settings, VoteTypes, Votings};
use yii\helpers\Html;

/** @var \yii\web\View $this */
$active = 'index';
include(__DIR__ . '/_header.php');

$isZjazd = $settings->promMode !== Settings::MODE_RADA;
$eligible = array_map('count', Groups::eligible($consultation));
$present = array_map('count', Groups::present($consultation));
$check = Votings::openPresenceCheck($consultation);
$quorumClass = $settings->promSecondDate ? IzbyThirdQuorum::class : IzbyHalfQuorum::class;
$isAdmin = User::havePrivilege($consultation, Privileges::PRIVILEGE_CONSULTATION_SETTINGS, null);

$button = function (string $action, string $label, string $class, array $fields = [], ?string $confirm = null): string {
    $html = Html::beginForm(UrlHelper::createUrl('/prom/panel/' . $action), 'post', ['class' => 'inline'] + ($confirm ? ['onsubmit' => 'return confirm(' . json_encode($confirm) . ')'] : []));
    foreach ($fields as $name => $value) {
        $html .= Html::hiddenInput($name, (string)$value);
    }
    return $html . '<button type="submit" class="btn ' . $class . '">' . Html::encode($label) . '</button>' . Html::endForm();
};
?>
<section aria-labelledby="promPresence">
    <h2 id="promPresence" class="h3">Obecność<?= $isZjazd ? ' i kworum' : '' ?></h2>
    <div class="promCards">
        <?php foreach ($eligible as $izba => $number) {
            $here = $check ? array_sum(Module::countByIzba($check, Votings::item($check))[$izba]) : $present[$izba];
            $ok = $number > 0 && $here >= $quorumClass::threshold($number);
            ?>
            <div class="promCard" data-izba="<?= Html::encode($izba) ?>">
                <?= Html::encode($izba) ?>
                <strong class="num"><?= $here ?> z <?= $number ?></strong>
                <?php if ($isZjazd) { ?>
                    <span class="<?= $ok ? 'ok' : 'bad' ?>"><?= $ok ? 'Jest kworum' : 'Brak kworum' ?></span> (potrzeba <?= $quorumClass::threshold($number) ?>)
                <?php } else { ?>
                    obecnych uprawnionych
                <?php } ?>
            </div>
        <?php } ?>
    </div>
    <?php if ($check) { ?>
        <p><strong>Trwa sprawdzanie obecności.</strong> Delegaci potwierdzają ją na stronie głównej. Liczby odświeżają się co 5 sekund.</p>
        <?= $button('presence-close', 'Zakończ i ustal listę obecnych', 'btn-primary') ?>
        <script>window.setTimeout(function () { window.location.reload(); }, 5000);</script>
    <?php } elseif (!$closed) { ?>
        <p><?= $settings->promPresenceAt ? 'Ostatnie sprawdzenie: ' . Circulation::format($settings->promPresenceAt) . '.' : 'Obecność nie jest teraz potwierdzona.' ?></p>
        <?= $button('presence-start', 'Sprawdź obecność', 'btn-primary') ?>
        <?= $button('break', 'Ogłoś przerwę', 'btn-default', [], 'Ogłosić przerwę? Lista obecnych zostanie wyczyszczona, a po przerwie trzeba będzie sprawdzić obecność.') ?>
    <?php } ?>
</section>

<?php if (!$closed) { ?>
<section aria-labelledby="promNew">
    <h2 id="promNew" class="h3">Nowe głosowanie</h2>
    <?= Html::beginForm(UrlHelper::createUrl('/prom/panel/vote-create'), 'post', ['id' => 'promVoteCreate']) ?>
    <div class="form-group">
        <label for="promType">Rodzaj</label>
        <select name="type" id="promType" class="form-control" required>
            <option value="">– wybierz –</option>
            <?php
            $group = null;
            foreach (VoteTypes::forMode($settings->promMode) as $id => $type) {
                if ($type['group'] !== $group) {
                    echo ($group ? '</optgroup>' : '') . '<optgroup label="' . Html::encode($type['group']) . '">';
                    $group = $type['group'];
                }
                echo '<option value="' . $id . '" data-hint="' . Html::encode(($type['hint'] ?? '') . ' Podstawa: ' . $type['basis'] . '.') . '">' . Html::encode($type['name']) . '</option>';
            }
            ?>
            </optgroup>
        </select>
        <p class="help-block" id="promTypeHint" aria-live="polite"></p>
    </div>
    <?php $selectable = Votings::selectableItems($consultation); ?>
    <fieldset class="form-group" id="promItems">
        <legend class="promLegend">Dokumenty i poprawki (możesz zaznaczyć kilka)</legend>
        <?php if ($selectable === []) { ?>
            <p class="help-block">Nie ma teraz opublikowanych dokumentów, nad którymi można głosować.</p>
        <?php } ?>
        <?php foreach ($selectable as $key => $name) { ?>
            <div class="checkbox"><label><input type="checkbox" name="items[<?= Html::encode($key) ?>]" value="1"> <?= Html::encode($name) ?></label></div>
        <?php } ?>
        <div id="promTogether" hidden>
            <div class="radio"><label><input type="radio" name="together" value="0" checked> Osobny głos na każdą pozycję</label></div>
            <div class="radio"><label><input type="radio" name="together" value="1"> Jeden głos na wszystkie pozycje razem</label></div>
        </div>
    </fieldset>
    <div class="form-group">
        <label for="promTitle">Tytuł (może zostać pusty)</label>
        <input type="text" name="title" id="promTitle" class="form-control" maxlength="140">
    </div>
    <button type="submit" class="btn btn-primary">Dodaj głosowanie</button>
    <?= Html::endForm() ?>
    <?php if ($isZjazd) { ?>
        <p class="help-block">Wybory do Zarządu i Komisji Rewizyjnej oraz inne głosowania tajne przeprowadź na kartach. Ta platforma zapisuje, kto jak głosował.</p>
    <?php } ?>
    <script>
        document.getElementById('promType').addEventListener('change', function () {
            document.getElementById('promTypeHint').textContent = this.selectedOptions[0].dataset.hint || '';
        });
        document.getElementById('promItems').addEventListener('change', function () {
            document.getElementById('promTogether').hidden = this.querySelectorAll('input[type=checkbox]:checked').length < 2;
        });
    </script>
</section>
<?php } ?>

<section aria-labelledby="promList">
    <h2 id="promList" class="h3">Głosowania</h2>
    <?php
    $votings = array_filter(Votings::all($consultation), fn (VotingBlock $voting): bool => !isset(Votings::meta($voting)['circulation']));
    if ($votings === []) {
        echo '<p>Nie ma jeszcze żadnych głosowań.</p>';
    } else {
        ?>
        <div class="promTableWrap">
        <table class="table" id="promVotings">
            <thead><tr><th>Głosowanie</th><th>Zasady</th><th>Stan</th><th>Działania</th></tr></thead>
            <tbody>
            <?php foreach ($votings as $voting) {
                $meta = Votings::meta($voting);
                $definition = VoteTypes::describe($meta['type'], $settings->promMode);
                ?>
                <tr data-voting-id="<?= $voting->id ?>">
                    <td><strong><?= Html::encode($voting->title) ?></strong><br><small><?= Html::encode($definition['name']) ?></small></td>
                    <td><small><?php
                        if (Module::isPresenceCheck($voting)) {
                            echo 'uprawnieni do głosu';
                        } else {
                            echo Html::encode(VoteTypes::majorityName($voting));
                            if (VoteTypes::needsQuorum($meta['rule'])) {
                                echo '<br>Kworum: ' . Html::encode($voting->getQuorumType()::getName());
                            }
                        }
                        ?></small></td>
                    <td><?php
                        if ($voting->votingStatus === VotingBlock::STATUS_PREPARING) {
                            echo 'gotowe do otwarcia';
                        } elseif ($voting->votingStatus === VotingBlock::STATUS_OPEN) {
                            echo '<strong>otwarte</strong>, oddano: ' . count($voting->getVoterUserIds());
                        } elseif (isset($meta['results'])) {
                            $items = Votings::items($voting);
                            foreach ($items as $number => $item) {
                                $good = in_array(Votings::outcome($voting, $item), [IMotion::STATUS_ACCEPTED, IMotion::STATUS_QUORUM_REACHED], true);
                                $data = Votings::result($voting, $item);
                                echo $number > 0 ? '<br>' : '';
                                echo count($items) > 1 ? Html::encode($item instanceof IMotion ? $item->getFormattedTitlePrefix() ?: $item->getTitleWithPrefix() : (string)$item->title) . ': ' : '';
                                echo '<strong class="' . ($good ? 'ok' : 'bad') . '">' . Html::encode(Protocol::decision($voting, $item)) . '</strong>';
                                if ($data->izby && !Module::isPresenceCheck($voting)) {
                                    foreach ($data->izby as $izba => $counts) {
                                        echo '<br><small>' . Html::encode($izba) . ': ' . $counts['yes'] . ' za, ' . $counts['no'] . ' przeciw, ' . $counts['abstention'] . ' wstrz.</small>';
                                    }
                                } elseif (!Module::isPresenceCheck($voting)) {
                                    echo '<br><small>' . (int)$data->votesYes . ' za, ' . (int)$data->votesNo . ' przeciw, ' . (int)$data->votesAbstention . ' wstrz.</small>';
                                }
                            }
                        }
                        ?></td>
                    <td><?php
                        $id = ['votingId' => $voting->id];
                        if ($closed && !$voting->isClosed()) {
                            echo '–';
                        } elseif ($voting->votingStatus === VotingBlock::STATUS_PREPARING) {
                            $problem = Votings::openingProblem($voting);
                            if ($problem) {
                                echo '<small class="bad">' . Html::encode($problem) . '</small><br>';
                                if (array_sum($present) > 0) {
                                    echo $button('vote-open', 'Otwórz mimo to', 'btn-default btn-sm', $id + ['despiteOldPresence' => 1], 'Otworzyć bez ponownego sprawdzenia obecności?');
                                }
                            } else {
                                echo $button('vote-open', 'Otwórz', 'btn-primary btn-sm', $id);
                            }
                            echo $button('vote-delete', 'Usuń', 'btn-link btn-sm', $id, 'Usunąć to głosowanie?');
                        } elseif ($voting->votingStatus === VotingBlock::STATUS_OPEN) {
                            echo $button('vote-close', 'Zakończ', 'btn-primary btn-sm', $id);
                        } else {
                            echo Html::a('Protokół', UrlHelper::createUrl(['/prom/panel/protocol', 'votingId' => $voting->id]), ['class' => 'btn btn-default btn-sm']);
                        }
                        ?></td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        </div>
        <p><?= Html::a($isZjazd ? 'Pobierz projekt protokołu Zjazdu' : 'Pobierz projekt protokołu posiedzenia', UrlHelper::createUrl('/prom/panel/summary'), ['class' => 'btn btn-default', 'id' => 'promSummary']) ?></p>
        <?php if (!$isZjazd && $isAdmin && ($clearable = count(Votings::clearable($consultation))) > 0) { ?>
            <p>Zakończonych głosowań proceduralnych i sprawdzeń obecności: <?= $clearable ?>. <?php
                echo Votings::summaryIsCurrent($consultation)
                    ? '</p>' . $button('votings-clear', 'Usuń je na stałe', 'btn-danger btn-sm', [], 'Usunąć na stałe zakończone głosowania bez dokumentów? Tej operacji nie można cofnąć.')
                    : 'Możesz je usunąć po pobraniu projektu protokołu.</p>';
                ?>
            <script>document.getElementById('promSummary').addEventListener('click', function () { window.setTimeout(function () { window.location.reload(); }, 3000); });</script>
        <?php } ?>
    <?php } ?>
</section>

<?php if ($isAdmin && !$closed) { ?>
<section aria-labelledby="promOptions">
    <h2 id="promOptions" class="h3">Ustawienia</h2>
    <?= Html::beginForm(UrlHelper::createUrl('/prom/panel/options'), 'post', ['id' => 'promOptionsForm']) ?>
    <?php if ($isZjazd) { ?>
        <div class="checkbox"><label><input type="checkbox" name="secondDate" value="1" <?= $settings->promSecondDate ? 'checked' : '' ?>> Drugi termin Zjazdu: kworum 1/3 w każdej Izbie (§ 29 ust. 3). Nie dotyczy zmiany Statutu i rozwiązania Rady. Działa na głosowania dodane po zapisaniu.</label></div>
    <?php } ?>
    <div class="checkbox"><label><input type="checkbox" name="votesPublic" value="all" <?= $settings->promVotesPublic === VotingBlock::VOTES_PUBLIC_ALL ? 'checked' : '' ?>> Wszyscy zalogowani uczestnicy widzą po zakończeniu głosowania, kto jak głosował. Bez zaznaczenia widzi to tylko administracja.</label></div>
    <button type="submit" class="btn btn-default">Zapisz ustawienia</button>
    <?= Html::endForm() ?>
</section>
<?php } ?>
</div>
