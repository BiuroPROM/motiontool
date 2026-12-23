<?php

use app\components\UrlHelper;
use app\plugins\prom\{Groups, Votings};
use yii\helpers\Html;

/** @var \yii\web\View $this */
$active = 'members';
include(__DIR__ . '/_header.php');

$rights = Groups::ids($consultation, Groups::VOTE);
$present = Groups::ids($consultation, Groups::PRESENT);
?>
<p>Prawo głosu zatwierdzasz osobno dla tej przestrzeni. Dotyczy tylko delegatów członków zwyczajnych, po jednej osobie z organizacji. Liczba osób z prawem głosu jest podstawą kworum.</p>
<?php if ($settings->promMode === \app\plugins\prom\Settings::MODE_ZJAZD) { ?>
<p>Lista osób pochodzi z Rady Reprezentantów z dnia założenia tego Zjazdu. Kto doszedł później, tego dodaj tutaj.</p>
<?php } ?>
<p>Zastępca Delegata: odbierz prawo głosu Delegatowi i zatwierdź je zastępcy.</p>
<p><?= Html::a('Dodaj konta uczestników', UrlHelper::createUrl('/admin/users/index')) ?> (także z pliku CSV)</p>
<?= Html::beginForm(UrlHelper::createUrl('/prom/panel/members'), 'post', ['id' => 'promMembers']) ?>
<div class="promTableWrap">
<table class="table">
    <thead><tr><th>Organizacja</th><th>Osoba</th><th>Kategoria</th><th>Prawo głosu</th><th>Obecność</th></tr></thead>
    <tbody>
    <?php foreach (Votings::people($consultation) as $user) {
        $category = Groups::categoryOf($consultation, $user);
        $label = Html::encode($user->name);
        ?>
        <tr data-user-id="<?= $user->id ?>">
            <td><?= Html::encode($user->organization ?: '–') ?></td>
            <td><?= $label ?><br><small><?= Html::encode((string)$user->email) ?></small></td>
            <td><select name="category[<?= $user->id ?>]" class="form-control promCategory" aria-label="Kategoria: <?= $label ?>">
                    <option value="">– bez kategorii –</option>
                    <?php foreach (Groups::CATEGORIES as $name) { ?>
                        <option <?= $name === $category ? 'selected' : '' ?>><?= Html::encode($name) ?></option>
                    <?php } ?>
                </select></td>
            <td><input type="checkbox" class="promVote" name="vote[<?= $user->id ?>]" value="1" aria-label="Prawo głosu: <?= $label ?>" <?= in_array($user->id, $rights, true) ? 'checked' : '' ?>></td>
            <td><input type="checkbox" class="promPresent" name="present[<?= $user->id ?>]" value="1" aria-label="Obecność: <?= $label ?>" <?= in_array($user->id, $present, true) ? 'checked' : '' ?>></td>
        </tr>
    <?php } ?>
    </tbody>
</table>
</div>
<p class="help-block">Obecność zwykle ustala sprawdzenie obecności. Tu możesz ją poprawić, np. gdy ktoś nie ma telefonu albo wyszedł z sali. Zmiana trafi do protokołu.</p>
<button type="submit" class="btn btn-primary" <?= $closed ? 'disabled' : '' ?>>Zapisz</button>
<?= Html::endForm() ?>
<script>
    (function () {
        const izby = <?= json_encode(Groups::IZBY) ?>;
        document.querySelectorAll('#promMembers tbody tr').forEach(function (row) {
            const category = row.querySelector('.promCategory'), vote = row.querySelector('.promVote'), present = row.querySelector('.promPresent');
            const update = function () {
                vote.disabled = izby.indexOf(category.value) === -1;
                if (vote.disabled) vote.checked = false;
                present.disabled = !vote.checked;
                if (present.disabled) present.checked = false;
            };
            category.addEventListener('change', update);
            vote.addEventListener('change', update);
            update();
        });
    })();
</script>
</div>
