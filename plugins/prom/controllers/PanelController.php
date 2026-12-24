<?php

declare(strict_types=1);

namespace app\plugins\prom\controllers;

use app\components\UrlHelper;
use app\controllers\Base;
use app\models\db\{Consultation, User, VotingBlock};
use app\models\exceptions\{FormError, Internal, ResponseException};
use app\models\http\{HtmlErrorResponse, HtmlResponse, RedirectResponse, ResponseInterface};
use app\models\settings\Privileges;
use app\plugins\prom\{Circulation, Documents, Groups, Protocol, Settings, Spaces, Votings};
use yii\web\Response;

class PanelController extends Base
{
    /** Everything that changes something is only reachable by POST, which Yii checks for a CSRF token */
    private const READ_ONLY = ['index', 'circulations', 'protocol', 'summary', 'spaces', 'documents'];

    /** Who may vote and how the space is set up is up to the administration, not to whoever runs the votings */
    private const ADMIN_ONLY = ['members', 'prepare', 'options', 'circulation-create', 'circulation-final', 'circulation-cancel',
        'spaces', 'space-create', 'space-change', 'space-open', 'space-close', 'space-rada', 'space-archive', 'space-delete',
        'documents', 'documents-protocol', 'documents-delete', 'votings-clear'];

    /** What is still possible in a closed Zjazd */
    private const WHEN_CLOSED = [...self::READ_ONLY, 'space-create', 'space-change', 'space-open', 'space-close', 'space-rada', 'space-archive', 'space-delete'];

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->forceLogin();
        $privilege = in_array($action->id, self::ADMIN_ONLY, true) ? Privileges::PRIVILEGE_CONSULTATION_SETTINGS : Privileges::PRIVILEGE_VOTINGS;
        if (!User::havePrivilege($this->consultation, $privilege, null)) {
            throw new ResponseException(new HtmlErrorResponse(403, 'Brak uprawnień do panelu PROM.'));
        }
        if ($action->id !== 'members' && !in_array($action->id, self::READ_ONLY, true) && !$this->getHttpRequest()->isPost) {
            throw new ResponseException(new HtmlErrorResponse(405, 'Tę operację wykonuje się przyciskiem w panelu PROM.'));
        }
        if (!in_array($action->id, self::WHEN_CLOSED, true) && ($action->id !== 'members' || $this->getHttpRequest()->isPost) && Spaces::state($this->consultation) === Spaces::CLOSED) {
            throw new ResponseException($this->perform('index', '', fn () => Spaces::assertOpen($this->consultation)));
        }
        return true;
    }

    private function perform(string $backTo, string $success, callable $callback): RedirectResponse
    {
        try {
            $callback();
            $this->getHttpSession()->setFlash('success', $success);
        } catch (FormError | Internal $e) {
            $this->getHttpSession()->setFlash('error', $e->getMessage());
        }
        return new RedirectResponse(UrlHelper::createUrl('/prom/panel/' . $backTo));
    }

    private function votingId(): int
    {
        return (int)$this->getPostValue('votingId', 0);
    }

    public function actionIndex(): HtmlResponse
    {
        Votings::completeResults($this->consultation);
        return new HtmlResponse($this->render('@app/plugins/prom/views/' . (Groups::isPrepared($this->consultation) ? 'index' : 'prepare')));
    }

    /** The first space is the Rada; every Zjazd is created from the tab "Rada i Zjazdy" */
    public function actionPrepare(): RedirectResponse
    {
        return $this->perform('members', 'Rada Reprezentantów jest gotowa. Teraz przypisz uczestników i zatwierdź prawo głosu.', function (): void {
            if (Groups::isPrepared($this->consultation)) {
                throw new FormError('Ta przestrzeń jest już przygotowana.');
            }
            Spaces::makeRada($this->consultation);
        });
    }

    public function actionMembers(): ResponseInterface
    {
        if (!Groups::isPrepared($this->consultation)) {
            return new RedirectResponse(UrlHelper::createUrl('/prom/panel/index'));
        }
        if ($this->getHttpRequest()->isPost) {
            return $this->perform('members', 'Zapisano uczestników i prawa głosu.', function (): void {
                $ids = fn (string $name): array => array_map('intval', array_keys((array)$this->getPostValue($name, [])));
                Votings::saveMembers($this->consultation, array_map('strval', (array)$this->getPostValue('category', [])), $ids('vote'), $ids('present'));
            });
        }
        return new HtmlResponse($this->render('@app/plugins/prom/views/members'));
    }

    public function actionOptions(): RedirectResponse
    {
        return $this->perform('index', 'Zapisano ustawienia.', function (): void {
            Votings::assertNothingOpen($this->consultation);
            $settings = Groups::settings($this->consultation);
            $settings->promSecondDate = (bool)$this->getPostValue('secondDate', false);
            $settings->promVotesPublic = $this->getPostValue('votesPublic') === 'all' ? VotingBlock::VOTES_PUBLIC_ALL : VotingBlock::VOTES_PUBLIC_ADMIN;
            Groups::saveSettings($this->consultation, $settings);
        });
    }

    public function actionPresenceStart(): RedirectResponse
    {
        return $this->perform('index', 'Sprawdzanie obecności jest otwarte. Delegaci potwierdzają ją na stronie głównej.', fn () => Votings::startPresence($this->consultation));
    }

    public function actionPresenceClose(): RedirectResponse
    {
        return $this->perform('index', 'Lista obecnych jest gotowa.', fn () => Votings::closePresence($this->consultation));
    }

    public function actionBreak(): RedirectResponse
    {
        return $this->perform('index', 'Ogłoszono przerwę. Po niej sprawdź obecność.', fn () => Votings::startBreak($this->consultation));
    }

    public function actionVoteCreate(): RedirectResponse
    {
        return $this->perform('index', 'Głosowanie jest gotowe do otwarcia.', fn () => Votings::createFromPanel(
            $this->consultation,
            (string)$this->getPostValue('type', ''),
            (string)$this->getPostValue('title', ''),
            array_map('strval', array_keys((array)$this->getPostValue('items', []))),
            $this->getPostValue('together') === '1'
        ));
    }

    public function actionVoteOpen(): RedirectResponse
    {
        return $this->perform('index', 'Głosowanie jest otwarte.', fn () => Votings::open(
            Votings::find($this->consultation, $this->votingId()),
            (bool)$this->getPostValue('despiteOldPresence', false)
        ));
    }

    public function actionVoteClose(): RedirectResponse
    {
        return $this->perform('index', 'Głosowanie jest zakończone.', function (): void {
            $voting = Votings::find($this->consultation, $this->votingId());
            if (isset(Votings::meta($voting)['circulation'])) {
                throw new FormError('Głosowanie obiegowe zamyka się samo w wyznaczonym terminie.');
            }
            if (Votings::openPresenceCheck($this->consultation)?->id === $voting->id) {
                Votings::closePresence($this->consultation);
            } else {
                Votings::close($voting);
            }
        });
    }

    public function actionVoteDelete(): RedirectResponse
    {
        return $this->perform('index', 'Usunięto głosowanie.', fn () => Votings::delete(Votings::find($this->consultation, $this->votingId())));
    }

    private function download(string $filename, callable $callback, ?string $backTo = null): ResponseInterface
    {
        try {
            $content = $callback();
        } catch (FormError $e) {
            return $backTo ? $this->perform($backTo, '', fn () => throw $e) : new HtmlErrorResponse(404, $e->getMessage());
        }
        $response = $this->getHttpResponse();
        $response->format = Response::FORMAT_RAW;
        $response->headers->set('Content-Type', str_ends_with($filename, '.zip') ? 'application/zip' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $response->headers->set('Cache-Control', 'private, no-store');
        return new HtmlResponse($content);
    }

    public function actionProtocol(int $votingId): ResponseInterface
    {
        return $this->download('Protokol glosowania ' . $votingId . '.docx', fn (): string => Protocol::forVoting(Votings::find($this->consultation, $votingId), User::getCurrentUser()));
    }

    public function actionSummary(): ResponseInterface
    {
        return $this->download('Projekt protokolu.docx', function (): string {
            $content = Protocol::summary($this->consultation, User::getCurrentUser());
            $settings = Groups::settings($this->consultation);
            $settings->promSummaryAt = time();
            Groups::saveSettings($this->consultation, $settings);
            return $content;
        });
    }

    public function actionVotingsClear(): RedirectResponse
    {
        return $this->perform('index', 'Usunięto zakończone głosowania.', function (): void {
            if (Groups::settings($this->consultation)->promMode !== Settings::MODE_RADA) {
                throw new FormError('Głosowania Zjazdu znikają razem z całym Zjazdem.');
            }
            Votings::clear($this->consultation);
        });
    }

    public function actionCirculations(): ResponseInterface
    {
        if (!Groups::isPrepared($this->consultation)) {
            return new RedirectResponse(UrlHelper::createUrl('/prom/panel/index'));
        }
        return new HtmlResponse($this->render('@app/plugins/prom/views/circulations'));
    }

    public function actionCirculationCreate(): RedirectResponse
    {
        return $this->perform('circulations', 'Rozpoczęto głosowanie obiegowe. Powiadomienia zostały wysłane.', fn () => Circulation::createAll(
            $this->consultation,
            array_map('intval', array_keys((array)$this->getPostValue('motions', []))),
            (string)$this->getPostValue('amendUntil', ''),
            (string)$this->getPostValue('amendVoteUntil', ''),
            (string)$this->getPostValue('textUntil', ''),
            (string)$this->getPostValue('finalUntil', ''),
            time()
        ));
    }

    public function actionCirculationFinal(): RedirectResponse
    {
        return $this->perform('circulations', 'Rozpoczęto głosowanie nad stanowiskiem.', fn () => Circulation::startFinal(
            $this->consultation,
            (int)$this->getPostValue('number', -1),
            (int)$this->getPostValue('finalMotionId', 0),
            time()
        ));
    }

    public function actionCirculationCancel(): RedirectResponse
    {
        return $this->perform('circulations', 'Przerwano głosowanie obiegowe.', fn () => Circulation::cancel($this->consultation, (int)$this->getPostValue('number', -1)));
    }

    public function actionSpaces(): ResponseInterface
    {
        if (!Groups::isPrepared($this->consultation)) {
            return new RedirectResponse(UrlHelper::createUrl('/prom/panel/index'));
        }
        return new HtmlResponse($this->render('@app/plugins/prom/views/spaces'));
    }

    private function managedSpace(): Consultation
    {
        $space = Spaces::find($this->site, (int)$this->getPostValue('spaceId', 0));
        if (!Spaces::mayManage($space)) {
            throw new FormError('Nie masz uprawnień do tej przestrzeni.');
        }
        return $space;
    }

    public function actionSpaceCreate(): RedirectResponse
    {
        return $this->perform('spaces', 'Dodano Zjazd z uczestnikami przeniesionymi z Rady. Prawo głosu zatwierdź osobno w panelu tego Zjazdu.', fn () => Spaces::createZjazd(
            $this->site,
            (string)$this->getPostValue('title', ''),
            (string)$this->getPostValue('firstDay', ''),
            (string)$this->getPostValue('lastDay', '')
        ));
    }

    public function actionSpaceChange(): RedirectResponse
    {
        return $this->perform('spaces', 'Zapisano Zjazd.', fn () => Spaces::changeZjazd(
            $this->managedSpace(),
            (string)$this->getPostValue('title', ''),
            (string)$this->getPostValue('firstDay', ''),
            (string)$this->getPostValue('lastDay', '')
        ));
    }

    public function actionSpaceOpen(): RedirectResponse
    {
        return $this->perform('spaces', 'Zjazd jest otwarty dla uczestników.', fn () => Spaces::force($this->managedSpace(), Spaces::OPEN));
    }

    public function actionSpaceClose(): RedirectResponse
    {
        return $this->perform('spaces', 'Zjazd jest zamknięty. Uczestnicy mogą go nadal czytać.', fn () => Spaces::force($this->managedSpace(), Spaces::CLOSED));
    }

    /** Leads to the Rada, which may be a new space */
    public function actionSpaceRada(): RedirectResponse
    {
        $rada = null;
        $response = $this->perform('spaces', 'Rada Reprezentantów ma swoją przestrzeń. Sprawdź uczestników i zatwierdź prawo głosu.', function () use (&$rada): void {
            $rada = Spaces::makeRada($this->managedSpace());
        });
        return $rada ? new RedirectResponse(UrlHelper::createUrl('/prom/panel/members', $rada)) : $response;
    }

    public function actionSpaceArchive(): ResponseInterface
    {
        return $this->download('Archiwum Zjazdu.zip', fn (): string => Spaces::archive($this->managedSpace(), User::getCurrentUser()), 'spaces');
    }

    /** This page may belong to the very Zjazd that is deleted, so it always leads to the Rada */
    public function actionSpaceDelete(): RedirectResponse
    {
        $deleted = false;
        $response = $this->perform('spaces', 'Zjazd został usunięty.', function () use (&$deleted): void {
            Spaces::delete($this->managedSpace());
            $deleted = true;
        });
        return $deleted ? new RedirectResponse(UrlHelper::createUrl('/prom/panel/spaces', Spaces::rada($this->site))) : $response;
    }

    public function actionDocuments(): ResponseInterface
    {
        if (!Groups::isPrepared($this->consultation) || Groups::settings($this->consultation)->promMode !== Settings::MODE_RADA) {
            return new RedirectResponse(UrlHelper::createUrl('/prom/panel/index'));
        }
        return new HtmlResponse($this->render('@app/plugins/prom/views/documents'));
    }

    /** @return int[] */
    private function selectedDocuments(): array
    {
        return array_map('intval', array_keys((array)$this->getPostValue('document', [])));
    }

    public function actionDocumentsProtocol(): ResponseInterface
    {
        return $this->download('Protokol dokumentow.docx', fn (): string => Documents::export($this->consultation, $this->selectedDocuments(), User::getCurrentUser()), 'documents');
    }

    public function actionDocumentsDelete(): RedirectResponse
    {
        return $this->perform('documents', 'Usunięto zaznaczone dokumenty razem z poprawkami i głosami.', fn () => Documents::delete($this->consultation, $this->selectedDocuments()));
    }
}
