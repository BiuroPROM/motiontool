<?php

declare(strict_types=1);

namespace app\plugins\prom;

use app\components\UrlHelper;
use app\models\db\User;
use app\models\layoutHooks\Hooks;
use app\models\settings\Privileges;
use yii\helpers\Html;

class LayoutHooks extends Hooks
{
    /** A logo uploaded in the settings takes precedence */
    public function logoRow(string $before): string
    {
        $logo = '<img src="' . Html::encode(Assets::url('logo-prom.svg')) . '" alt="" width="220" height="80">';
        return str_replace('<span class="logoImg"></span>', $logo, $before);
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
        return '<link rel="icon" type="image/svg+xml" href="' . Html::encode(Assets::url('ikona-prom.svg')) . '"><meta name="theme-color" content="#ffffff">';
    }

    public function getStdNavbarHeader(string $before): string
    {
        if (!$this->consultation || !User::havePrivilege($this->consultation, Privileges::PRIVILEGE_VOTINGS, null)) {
            return $before;
        }
        $link = '<li>' . Html::a('Panel PROM', UrlHelper::createUrl('/prom/panel/index'), ['id' => 'promPanelLink']) . '</li>';
        $end = strrpos($before, '</ul>');
        return $end === false ? $before : substr($before, 0, $end) . $link . substr($before, $end);
    }

    /** The Rada and the Zjazdy on top of every page */
    public function beforeContent(string $before): string
    {
        $site = $this->consultation?->site;
        $spaces = $site ? Spaces::visible($site) : [];
        if ($spaces === []) {
            return $before;
        }
        $main = $older = '';
        $closed = 0;
        foreach ($spaces as $space) {
            $state = Spaces::state($space);
            $current = $space->id === $this->consultation->id;
            $label = Html::encode($space->title);
            if ($state !== Spaces::OPEN) {
                $label .= ' <small>(' . ($state === Spaces::CLOSED ? 'zamknięty' : 'jeszcze niewidoczny dla uczestników') . ')</small>';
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
        return '<nav class="promSpaces" aria-label="Rada i Zjazdy"><ul>' . $main . '</ul></nav>' . $before;
    }

    /** Tells everybody what they may do here, so that nobody finds out only when a voting is open */
    public function getConsultationPreWelcome(string $before): string
    {
        if ($this->consultation && Groups::isPrepared($this->consultation)) {
            $settings = Groups::settings($this->consultation);
            $notice = match (Spaces::state($this->consultation)) {
                Spaces::CLOSED => 'Ten Zjazd jest zamknięty. Możesz czytać dokumenty i wyniki głosowań.',
                Spaces::WAITING => 'Uczestnicy jeszcze tego nie widzą. Zjazd otworzy się ' . date('d.m.Y', Spaces::opensAt((string)$settings->promFirstDay)) . '. Do tego czasu możesz go spokojnie przygotować.',
                default => null,
            };
            if ($notice) {
                return $before . '<div class="content"><div class="alert alert-info promStatus">' . $notice . '</div></div>';
            }
        }
        $user = User::getCurrentUser();
        if (!$user || !$this->consultation || !Groups::isPrepared($this->consultation)) {
            return $before;
        }
        $category = Groups::categoryOf($this->consultation, $user);
        if (!$category) {
            return $before;
        }
        $text = '<strong>' . Html::encode($category) . '</strong>. ';
        if (in_array($user->id, Groups::ids($this->consultation, Groups::VOTE), true)) {
            $text .= 'Masz prawo głosu. ';
            if (Votings::openPresenceCheck($this->consultation)) {
                $text .= 'Trwa sprawdzanie obecności. Potwierdź ją poniżej.';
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
        return $before . '<div class="content"><div class="alert alert-info promStatus">' . $text . '</div></div>';
    }
}
