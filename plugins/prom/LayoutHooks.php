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
    public function getStdNavbarHeader(string $before): string
    {
        if (!$this->consultation || !User::havePrivilege($this->consultation, Privileges::PRIVILEGE_VOTINGS, null)) {
            return $before;
        }
        $link = '<li>' . Html::a('Panel PROM', UrlHelper::createUrl('/prom/panel/index'), ['id' => 'promPanelLink']) . '</li>';
        $end = strrpos($before, '</ul>');
        return $end === false ? $before : substr($before, 0, $end) . $link . substr($before, $end);
    }

    /** Tells everybody what they may do here, so that nobody finds out only when a voting is open */
    public function getConsultationPreWelcome(string $before): string
    {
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
