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
    <p>Zakończony dokument usuwasz w dwóch krokach: zaznacz go, <strong>pobierz protokół</strong>, a potem <strong>usuń na stałe</strong>. Protokół zawiera pełny tekst, wszystkie wersje, poprawki, wyniki i listy głosów. Usunięcia nie można cofnąć.</p>
    <?php if ($documents === []) { ?>
        <p>Nie ma tu żadnych dokumentów.</p>
    <?php } else { ?>
        <?= Html::beginForm(UrlHelper::createUrl('/prom/panel/documents-protocol'), 'post', ['id' => 'promDocumentsForm']) ?>
        <div class="promDates">
            <div class="form-group"><label for="promSelect">Zaznacz</label>
                <select id="promSelect" class="form-control">
                    <option value="">– nic –</option>
                    <option value="finished">zakończone głosowaniem</option>
                    <option value="6">starsze niż 6 miesięcy</option><option value="12">starsze niż rok</option>
                </select></div>
        </div>
        <div class="promTableWrap">
        <table class="table" id="promDocumentsTable">
            <thead><tr><th><span class="sr-only">Zaznacz</span></th><th>Dokument</th><th>Data</th><th>Stan</th><th>Protokół</th></tr></thead>
            <tbody>
            <?php foreach ($documents as $versions) {
                $newest = $versions[0];
                $reason = Documents::inUse($consultation, $versions);
                $result = Documents::result($consultation, $versions);
                $exported = Documents::isExported($consultation, $versions);
                $amendments = count(Documents::items($versions)) - count($versions);
                $date = Documents::date($versions);
                ?>
                <tr data-date="<?= $date ?>" data-finished="<?= $result && !$reason ? 1 : 0 ?>" data-exported="<?= $exported ? 1 : 0 ?>">
                    <td><input type="checkbox" name="document[<?= $newest->id ?>]" value="1" aria-label="Zaznacz: <?= Html::encode($newest->getTitleWithPrefix()) ?>" <?= $reason ? 'disabled' : '' ?>></td>
                    <td><?= Html::a(Html::encode($newest->getTitleWithPrefix()), UrlHelper::createMotionUrl($newest)) ?><br><small>poprawek: <?= $amendments ?><?= count($versions) > 1 ? ', wersji: ' . count($versions) : '' ?></small></td>
                    <td><?= date('d.m.Y', $date) ?></td>
                    <td><?= $result ? '<strong>' . Html::encode($result) . '</strong>' : Html::encode($statuses[$newest->status] ?? '') ?><?= $reason ? '<br><small>' . Html::encode($reason) . '</small>' : '' ?></td>
                    <td><?= $exported ? '<span class="ok">pobrany</span>' : '–' ?></td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        </div>
        <button type="submit" class="btn btn-primary" id="promDocumentsProtocol" disabled>1. Pobierz protokół</button>
        <button type="submit" class="btn btn-danger" id="promDocumentsDelete" disabled formaction="<?= Html::encode(UrlHelper::createUrl('/prom/panel/documents-delete')) ?>">2. Usuń na stałe</button>
        <p class="help-block" id="promDocumentsHint" aria-live="polite"></p>
        <?= Html::endForm() ?>
        <script>
            (function () {
                const form = document.getElementById('promDocumentsForm'), select = document.getElementById('promSelect');
                const protocol = document.getElementById('promDocumentsProtocol'), remove = document.getElementById('promDocumentsDelete'), hint = document.getElementById('promDocumentsHint');
                const boxes = Array.from(document.querySelectorAll('#promDocumentsTable input[type=checkbox]:not(:disabled)'));
                const update = function () {
                    const checked = boxes.filter(function (box) { return box.checked; });
                    const missing = checked.filter(function (box) { return box.closest('tr').dataset.exported !== '1'; }).length;
                    protocol.disabled = checked.length === 0;
                    remove.disabled = checked.length === 0 || missing > 0;
                    hint.textContent = checked.length === 0 ? '' : 'Zaznaczono: ' + checked.length + '.' + (missing ? ' Usuwanie odblokuje się po pobraniu protokołu.' : '');
                };
                boxes.forEach(function (box) { box.addEventListener('change', update); });
                select.addEventListener('change', function () {
                    const limit = new Date();
                    limit.setMonth(limit.getMonth() - Number(select.value));
                    boxes.forEach(function (box) {
                        const row = box.closest('tr').dataset;
                        box.checked = select.value !== '' && (select.value === 'finished' ? row.finished === '1' : row.date * 1000 < limit.getTime());
                    });
                    update();
                });
                form.addEventListener('submit', function (event) {
                    if (event.submitter === remove) {
                        if (!window.confirm('Usunąć na stałe zaznaczone dokumenty, ich poprawki i głosy? Tej operacji nie można cofnąć. Sprawdź najpierw, czy pobrany protokół się otwiera.')) event.preventDefault();
                        return;
                    }
                    // The download leaves this page as it is; what has been selected is ready to be deleted afterwards
                    const ids = boxes.filter(function (box) { return box.checked; }).map(function (box) { return box.name; });
                    window.setTimeout(function () {
                        fetch(window.location.href).then(function (response) { return response.text(); }).then(function (html) {
                            const page = new DOMParser().parseFromString(html, 'text/html');
                            boxes.forEach(function (box) {
                                const fresh = page.querySelector('input[name="' + box.name + '"]');
                                if (!fresh) return;
                                const row = box.closest('tr'), now = fresh.closest('tr');
                                row.dataset.exported = now.dataset.exported;
                                row.lastElementChild.innerHTML = now.lastElementChild.innerHTML;
                                box.checked = ids.includes(box.name);
                            });
                            update();
                        });
                    }, 2500);
                });
                update();
            })();
        </script>
    <?php } ?>
</section>
</div>
