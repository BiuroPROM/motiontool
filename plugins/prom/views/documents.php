<?php

use app\components\UrlHelper;
use app\plugins\prom\{Circulation, Documents};
use yii\helpers\Html;

/** @var \yii\web\View $this */
$active = 'documents';
include(__DIR__ . '/_header.php');

$documents = Documents::all($consultation);
$statuses = $consultation->getStatuses()->getStatusNames();
?>
<section aria-labelledby="promDocuments">
    <h2 id="promDocuments" class="h3">Dokumenty</h2>
    <p>Usunięty dokument znika uczestnikom razem z poprawkami i wcześniejszymi wersjami. Protokoły głosowań zostają. Dokument możesz przywrócić na dole strony.</p>
    <?php if ($documents === []) { ?>
        <p>Nie ma tu żadnych dokumentów.</p>
    <?php } else { ?>
        <?= Html::beginForm(UrlHelper::createUrl('/prom/panel/documents-delete'), 'post', ['id' => 'promDocumentsForm', 'onsubmit' => 'return confirm("Usunąć zaznaczone dokumenty?")']) ?>
        <?php if (!$closed) { ?>
            <div class="form-group"><label for="promOlder">Zaznacz starsze niż</label>
                <select id="promOlder" class="form-control" style="max-width: 260px">
                    <option value="">– nie zaznaczaj –</option>
                    <option value="6">6 miesięcy</option><option value="12">rok</option><option value="24">2 lata</option><option value="36">3 lata</option>
                </select></div>
        <?php } ?>
        <div class="promTableWrap">
        <table class="table" id="promDocumentsTable">
            <thead><tr><th><span class="sr-only">Zaznacz</span></th><th>Dokument</th><th>Data</th><th>Stan</th></tr></thead>
            <tbody>
            <?php foreach ($documents as $versions) {
                $newest = $versions[0];
                $reason = Documents::inUse($consultation, $versions);
                $date = Documents::date($versions);
                ?>
                <tr data-date="<?= $date ?>">
                    <td><input type="checkbox" name="document[<?= $newest->id ?>]" value="1" aria-label="Zaznacz: <?= Html::encode($newest->getTitleWithPrefix()) ?>" <?= $reason || $closed ? 'disabled' : '' ?>></td>
                    <td><?= Html::a(Html::encode($newest->getTitleWithPrefix()), UrlHelper::createMotionUrl($newest)) ?><?= count($versions) > 1 ? '<br><small>wersji: ' . count($versions) . '</small>' : '' ?></td>
                    <td><?= date('d.m.Y', $date) ?></td>
                    <td><?= Html::encode($statuses[$newest->status] ?? '') ?><?= $reason ? '<br><small>' . Html::encode($reason) . '</small>' : '' ?></td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        </div>
        <?php if (!$closed) { ?>
            <button type="submit" class="btn btn-danger" id="promDocumentsDelete" disabled>Usuń zaznaczone</button>
        <?php } ?>
        <?= Html::endForm() ?>
        <script>
            (function () {
                const boxes = Array.from(document.querySelectorAll('#promDocumentsTable input[type=checkbox]:not(:disabled)'));
                const submit = document.getElementById('promDocumentsDelete'), older = document.getElementById('promOlder');
                if (!submit) return;
                const update = function () {
                    const number = boxes.filter(function (box) { return box.checked; }).length;
                    submit.disabled = number === 0;
                    submit.textContent = 'Usuń zaznaczone' + (number ? ' (' + number + ')' : '');
                };
                boxes.forEach(function (box) { box.addEventListener('change', update); });
                older.addEventListener('change', function () {
                    const limit = new Date();
                    limit.setMonth(limit.getMonth() - Number(older.value));
                    boxes.forEach(function (box) { box.checked = older.value !== '' && box.closest('tr').dataset.date * 1000 < limit.getTime(); });
                    update();
                });
                update();
            })();
        </script>
    <?php } ?>
</section>

<?php if ($settings->promDeleted !== []) { ?>
<section aria-labelledby="promDeleted">
    <h2 id="promDeleted" class="h3">Usunięte dokumenty</h2>
    <div class="promTableWrap">
    <table class="table" id="promDeletedTable">
        <thead><tr><th>Dokument</th><th>Usunięto</th><th></th></tr></thead>
        <tbody>
        <?php foreach (array_reverse($settings->promDeleted, true) as $id => $entry) { ?>
            <tr>
                <td><?= Html::encode((string)$entry['title']) ?></td>
                <td><?= Circulation::format((int)$entry['at']) ?><br><small><?= Html::encode((string)$entry['by']) ?></small></td>
                <td><?php if (!$closed) { ?>
                    <?= Html::beginForm(UrlHelper::createUrl('/prom/panel/documents-restore'), 'post', ['class' => 'inline']) . Html::hiddenInput('documentId', (string)$id) ?>
                    <button type="submit" class="btn btn-default btn-sm">Przywróć</button>
                    <?= Html::endForm() ?>
                <?php } ?></td>
            </tr>
        <?php } ?>
        </tbody>
    </table>
    </div>
</section>
<?php } ?>
</div>
