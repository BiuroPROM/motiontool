<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\components\UrlHelper;
use app\models\db\{Motion, User, VotingBlock};
use app\models\layoutHooks\{Hooks, Layout};
use app\models\settings\Privileges;
use yii\helpers\Html;

class LayoutHooks extends Hooks
{
    /** The logo is part of the menu */
    public function logoRow(string $before): string
    {
        return '';
    }

    public function beginPage(string $before): string
    {
        $logo = Html::encode(Assets::url('logo-prom.svg'));
        return '<header id="mainmenu" class="promNav"><div class="promNavInner">'
            . Html::a(
                '<img src="' . $logo . '" alt="Platforma PROM – strona główna"><img src="' . $logo . '" alt="">',
                UrlHelper::homeUrl(),
                ['class' => 'promBrand']
            )
            . '<button type="button" class="promMenuToggle" aria-expanded="false" aria-controls="promMenu">Menu</button>'
            . '<nav class="navbar" id="promMenu" aria-label="Menu główne"><div class="navbar-inner">' . Layout::getStdNavbarHeader() . '</div></nav>'
            . '</div></header>'
            . '<script>document.querySelector(".promMenuToggle").addEventListener("click", function () { const open = document.getElementById("promMenu").classList.toggle("open"); this.setAttribute("aria-expanded", String(open)); });</script>';
    }

    public function getAntragsgruenAd(string $before): string
    {
        return ''; // the footer still names the software
    }

    public function footerLine(string $before): string
    {
        return str_replace('</a>, Version ', '</a>, wersja ', $before);
    }

    public function favicons(string $before): string
    {
        return '<link rel="icon" type="image/svg+xml" href="' . Html::encode(Assets::url('ikona-prom.svg')) . '"><meta name="theme-color" content="#0D2B1D">';
    }

    /** Everyday links first; what only administrators need, and seldom, is folded up */
    public function getStdNavbarHeader(string $before): string
    {
        if (!$this->consultation) {
            return $before;
        }
        $rare = [];
        $before = (string)preg_replace_callback('/<li[^>]*>(?:(?!<\/li>).)*(?:class="addPage"|id="(?:motionListLink|adminLink)"|menu_add_btn|\/page")(?:(?!<\/li>).)*<\/li>|<li class="addPage">.*?<\/li>/s', function (array $match) use (&$rare): string {
            $rare[] = $match[0];
            return '';
        }, $before);
        if ($rare) {
            $names = ['addPage' => 'Dodaj stronę w menu', 'motionListLink' => 'Lista projektów i poprawek', 'adminLink' => 'Wszystkie ustawienia'];
            $links = '';
            foreach ($names as $marker => $name) {
                foreach ($rare as $entry) {
                    if (str_contains($entry, $marker) && preg_match('/href="([^"]*)"/', $entry, $href)) {
                        $links .= '<li><a href="' . $href[1] . '"' . ($marker === 'addPage' ? '' : ' id="' . $marker . '"') . '>' . $name . '</a></li>';
                    }
                }
            }
            $before = $this->insertBefore($before, 'id="myAccountLink"', '<li class="promMore"><details><summary>Zaawansowane</summary><ul>' . $links . '</ul></details></li>');
        }
        if (User::havePrivilege($this->consultation, Privileges::PRIVILEGE_VOTINGS, null)) {
            $before = $this->insertBefore($before, 'class="promMore"', '<li>' . Html::a('Panel PROM', UrlHelper::createUrl('/prom/panel/index'), ['id' => 'promPanelLink']) . '</li>');
        }
        return $before;
    }

    /** Puts a menu entry before the one with the given marker, or at the end */
    private function insertBefore(string $menu, string $marker, string $entry): string
    {
        $position = strpos($menu, $marker);
        $position = $position === false ? strrpos($menu, '</ul>') : strrpos(substr($menu, 0, $position + strlen($marker)), '<li');
        return $position === false ? $menu : substr($menu, 0, $position) . $entry . substr($menu, $position);
    }

    private function isHome(): bool
    {
        $controller = \Yii::$app->controller;
        return $controller?->id === 'consultation' && in_array($controller->action?->id, ['index', 'home'], true);
    }

    /** The dark band on top of every page: the Rada and the Zjazdy, and on the home page what can be done there */
    public function beforeContent(string $before): string
    {
        $home = $this->consultation && $this->isHome() && Groups::isPrepared($this->consultation);
        return '<div class="promHero' . ($home ? ' promHeroHome' : '') . '">' . $this->spaces() . ($home ? $this->welcome() : '') . $before . '</div>'
            . ($home ? $this->openZjazdy() : '');
    }

    private function spaces(): string
    {
        $site = $this->consultation?->site;
        $spaces = $site ? Spaces::visible($site) : [];
        if ($spaces === []) {
            return '';
        }
        $main = $older = '';
        $closed = 0;
        foreach ($spaces as $space) {
            $state = Spaces::state($space);
            $current = $space->id === $this->consultation->id;
            $label = Html::encode($space->title);
            if ($state !== Spaces::OPEN) {
                $label .= ' <small>' . ($state === Spaces::CLOSED ? 'zamknięty' : 'niewidoczny dla uczestników') . '</small>';
            }
            $link = '<li' . ($current ? ' class="active"' : '') . '>' . Html::a($label, UrlHelper::createUrl('/consultation/index', $space), $current ? ['aria-current' => 'true'] : []) . '</li>';
            // Only the last closed Zjazd stays next to the others
            if ($state === Spaces::CLOSED && !$current && ++$closed > 1) {
                $older .= $link;
            } else {
                $main .= $link;
            }
        }
        if ($older !== '') {
            $main .= '<li><details><summary>Wcześniejsze Zjazdy</summary><ul>' . $older . '</ul></details></li>';
        }
        return '<nav class="promSpaces" aria-label="Rada i Zjazdy"><ul>' . $main . '</ul></nav>';
    }

    private function welcome(): string
    {
        $consultation = $this->consultation;
        $isRada = Groups::settings($consultation)->promMode === Settings::MODE_RADA;
        $status = $this->status();
        $html = '<div class="promWelcome"><span class="promEyebrow">' . ($isRada ? 'Projekty, poprawki, głosowania' : 'Zjazd Członków') . '</span>'
            . '<h1>' . Html::encode($consultation->title) . '</h1>'
            . ($status ? '<p class="promLead promStatus">' . $status . '</p>' : '') . '</div>';

        $tasks = $this->tasks($isRada);
        if ($tasks) {
            $html .= '<h2 class="promTasksTitle">Co chcesz zrobić?</h2><div class="promTasks">';
            foreach ($tasks as [$title, $text, $action, $url, $urgent]) {
                $html .= Html::a('<b>' . $title . '</b><span>' . $text . '</span><i>' . $action . '</i>', $url, ['class' => 'promTask' . ($urgent ? ' urgent' : '')]);
            }
            $html .= '</div>';
        }
        return $html;
    }

    /** @return array<array{string, string, string, string, bool}> title, explanation, action, URL and whether it cannot wait */
    private function tasks(bool $isRada): array
    {
        $consultation = $this->consultation;
        $state = Spaces::state($consultation);
        if (!User::getCurrentUser()) {
            return [];
        }
        $tasks = [];
        $open = array_filter(Votings::all($consultation), fn (VotingBlock $voting): bool => $voting->votingStatus === VotingBlock::STATUS_OPEN);
        if ($open) {
            $tasks[] = Votings::openPresenceCheck($consultation)
                ? ['Potwierdź obecność', 'Trwa sprawdzanie obecności. Zrób to teraz, bo głosują tylko obecni.', 'Potwierdź →', '#promVote', true]
                : ['Zagłosuj', 'Trwa głosowanie. Możesz zmienić głos do jego zakończenia.', 'Przejdź do głosowania →', '#promVote', true];
        }
        if ($state === Spaces::OPEN) {
            foreach ($consultation->motionTypes as $type) {
                if (!$type->amendmentsOnly && $type->getMotionPolicy()->checkCurrUserMotion(false, true)) {
                    $tasks[] = ['Zgłoś projekt', ($isRada ? 'Napisz projekt stanowiska.' : 'Napisz projekt uchwały.') . ' Pojawi się na liście po sprawdzeniu przez administrację.', 'Napisz projekt →', UrlHelper::createUrl(['/motion/create', 'motionTypeId' => $type->id]), false];
                    break;
                }
            }
        }
        $drafts = count(array_filter($consultation->motions, fn (Motion $motion): bool => $motion->isVisible() && !$motion->isResolution()));
        $tasks[] = ['Czytaj i poprawiaj', $state === Spaces::OPEN ? 'Otwórz projekt, a potem zgłoś poprawkę albo uwagę.' : 'Projekty, poprawki i uwagi do czytania.', $drafts ? 'Projekty (' . $drafts . ') ↓' : 'Nie ma jeszcze projektów', $drafts ? ($isRada ? '#allMotionsTitle' : '#sectionAgendaTitle') : '#mainContent', false];
        $tasks[] = ['Sprawdź głosowania', 'Wyniki i to, jak głosowały organizacje.', 'Zobacz wyniki →', UrlHelper::createUrl('/consultation/voting-results'), false];
        if (User::havePrivilege($consultation, Privileges::PRIVILEGE_VOTINGS, null)) {
            $tasks[] = [$isRada ? 'Prowadź prace Rady' : 'Prowadź Zjazd', 'Obecność, głosowania, uczestnicy i protokoły.', 'Otwórz Panel PROM →', UrlHelper::createUrl('/prom/panel/index'), false];
        } elseif ($state === Spaces::OPEN && $consultation->getSettings()->hasSpeechLists && $consultation->getSettings()->speechPage) {
            $tasks[] = ['Zabierz głos', 'Zapisz się na listę mówców, kiedy jest otwarta.', 'Otwórz mównicę →', UrlHelper::createUrl('/consultation/speech'), false];
        }
        return $tasks;
    }

    /** The way from the Rada to a Zjazd that is open */
    private function openZjazdy(): string
    {
        if (Groups::settings($this->consultation)->promMode !== Settings::MODE_RADA) {
            return '';
        }
        $html = '';
        foreach (Spaces::visible($this->consultation->site) as $space) {
            if ($space->id !== $this->consultation->id && Spaces::state($space) === Spaces::OPEN) {
                $settings = Groups::settings($space);
                $html .= '<div class="promZjazd">'
                    . ($settings->promFirstDay ? '<div class="promDate">' . date('d.m', (int)strtotime($settings->promFirstDay)) . '<small>' . substr($settings->promFirstDay, 0, 4) . '</small></div>' : '')
                    . '<div><h2>' . Html::encode($space->title) . '</h2><p>Zjazd jest otwarty. Możesz już zgłaszać projekty i poprawki'
                    . ($settings->promLastDay ? ', a po ' . date('d.m.Y', Spaces::closesAt($settings->promLastDay)) . ' się zamknie' : '') . '.</p></div>'
                    . Html::a('Przejdź na Zjazd', UrlHelper::createUrl('/consultation/index', $space), ['class' => 'btn btn-primary']) . '</div>';
            }
        }
        return $html;
    }

    /** Tells everybody what they may do here, so that nobody finds out only when a voting is open */
    private function status(): string
    {
        $settings = Groups::settings($this->consultation);
        $notice = match (Spaces::state($this->consultation)) {
            Spaces::CLOSED => 'Ten Zjazd jest zamknięty. Możesz jeszcze czytać dokumenty i wyniki głosowań. Wkrótce zniknie z platformy.',
            Spaces::WAITING => 'Uczestnicy jeszcze tego nie widzą. Zjazd otworzy się ' . date('d.m.Y', Spaces::opensAt((string)$settings->promFirstDay)) . '. Do tego czasu możesz go spokojnie przygotować.',
            default => null,
        };
        if ($notice) {
            return $notice;
        }
        $user = User::getCurrentUser();
        if (!$user) {
            return '';
        }
        $category = Groups::categoryOf($this->consultation, $user);
        if (!$category) {
            return '';
        }
        $text = '<strong>' . Html::encode($category) . '</strong>. ';
        if (in_array($user->id, Groups::ids($this->consultation, Groups::VOTE), true)) {
            $text .= 'Masz prawo głosu. ';
            if (Votings::openPresenceCheck($this->consultation)) {
                $text .= 'Trwa sprawdzanie obecności. Potwierdź ją teraz.';
            } elseif (in_array($user->id, Groups::ids($this->consultation, Groups::PRESENT), true)) {
                $text .= 'Twoja obecność jest potwierdzona.';
            } elseif (Groups::settings($this->consultation)->promMode === Settings::MODE_ZJAZD) {
                $text .= 'Twoja obecność nie jest jeszcze potwierdzona.';
            }
        } elseif (in_array($category, Groups::IZBY, true)) {
            $text .= 'Nie masz zatwierdzonego prawa głosu. W razie wątpliwości skontaktuj się z Zarządem.';
        } elseif (in_array($category, [Groups::ASSOCIATED, Groups::SUPPORTING], true)) {
            $text .= 'Możesz zabierać głos oraz zgłaszać projekty, poprawki i uwagi. Ta kategoria nie bierze udziału w głosowaniach.';
        } elseif ($category === Groups::YOUTH) {
            $text .= 'Możesz zabierać głos i zgłaszać uwagi. Ta kategoria nie bierze udziału w głosowaniach.';
        } else {
            $text .= 'Uczestniczysz bez prawa głosu.';
        }
        return $text;
    }

    /** The voting widget follows right after this text */
    public function getConsultationPreWelcome(string $before): string
    {
        return $before . '<span id="promVote"></span>';
    }
}
