<?php

declare(strict_types=1);

namespace app\plugins\prom\commands;

use app\components\{RequestContext, UrlHelper};
use app\models\db\{Consultation, User};
use app\models\settings\Privileges;
use app\plugins\prom\{Circulation, Groups, Votings};
use yii\console\Controller;

/**
 * Moves the circulation votings on and sends reminders. Meant to be run once a minute.
 *
 * @extends Controller<\yii\console\Application>
 */
class TickController extends Controller
{
    public $defaultAction = 'run';

    public function actionRun(): int
    {
        $db = \Yii::$app->db;
        if ((string)$db->createCommand("SELECT GET_LOCK('prom.tick', 0)")->queryScalar() !== '1') {
            return 0; // still running
        }
        $status = 0;
        foreach (Consultation::find()->all() as $consultation) {
            try {
                if (!Groups::isPrepared($consultation) || Groups::settings($consultation)->promCirculations === []) {
                    continue;
                }
                UrlHelper::setCurrentSite($consultation->site);
                UrlHelper::setCurrentConsultation($consultation);
                // The voting log wants to know who opened and closed a voting
                foreach (Votings::people($consultation) as $user) {
                    if ($user->hasPrivilege($consultation, Privileges::PRIVILEGE_CONSULTATION_SETTINGS, null)) {
                        RequestContext::setOverrideUser($user);
                        break;
                    }
                }
                Circulation::tick($consultation, time());
            } catch (\Throwable $e) {
                \Yii::error($e);
                $this->stderr('PROM tick, ' . $consultation->urlPath . ': ' . $e->getMessage() . "\n");
                $status = 1;
            }
        }
        $db->createCommand("SELECT RELEASE_LOCK('prom.tick')")->queryScalar();
        return $status;
    }
}
